#!/usr/bin/env bash
#
# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
# SPDX-License-Identifier: EUPL-1.2
#
# Runs the Android end-to-end tests on a booted emulator, against the test
# server behind mobile/e2e/server.mjs proxy (https://10.0.2.2:8443 from the
# emulator). Called by .github/workflows/mobile-e2e.yml inside
# reactivecircus/android-emulator-runner.
#
#   bash mobile/e2e/android-run.sh <out dir> <compose project> <app password file>
#
# Writes screenshots (PNG), a video per test class (each under 3 minutes) and
# the instrumentation output to <out dir>. Fails when a test class did not
# report exactly its one test as passed: a class that did not run is a
# failure, not a pass. The vault test needs the demo vault of
# `server.mjs seed`.
set -euo pipefail

OUT="$(mkdir -p "${1:?out dir}" && cd "$1" && pwd)"
PROJECT="${2:?compose project}"
APP_PASSWORD="$(tr -d '[:space:]' < "${3:?app password file}")"
HERE="$(cd "$(dirname "$0")" && pwd)"
APK_DIR="$HERE/../android/app/build/outputs/apk"
PKG=nl.conduction.keepiq
SERVER=https://10.0.2.2:8443

occ() { docker exec -u www-data "${PROJECT}-nc-1" php occ "$@"; }

# The web server can keep an app setting cached for a while after occ changes
# it. Wait until the suites answer no longer reports the two-factor block, so
# the next test class does not start against a vault that is still withheld.
wait_until_unblocked() {
	local answer
	for _ in $(seq 1 60); do
		answer="$(curl -sk -u "admin:$APP_PASSWORD" -H 'OCS-APIRequest: true' \
			https://localhost:8443/index.php/apps/keepiq/api/v1/suites || true)"
		case "$answer" in
			*unlockBlocked*) sleep 2 ;;
			'') sleep 2 ;;
			*) return 0 ;;
		esac
	done
	echo "::error::the two-factor block was still reported 120 s after the setting was removed"
	return 1
}

adb wait-for-device
adb install -r -t "$APK_DIR/fdroid/e2e/app-fdroid-e2e.apk"
adb install -r -t "$APK_DIR/androidTest/fdroid/e2e/app-fdroid-e2e-androidTest.apk"
# An ordinary app that does not instrument Keepiq (PackageVisibilityTest).
adb install -r -t "$HERE/../android/otherapp/build/outputs/apk/debug/otherapp-debug.apk"
adb shell input keyevent KEYCODE_WAKEUP
adb shell wm dismiss-keyguard || true
adb shell settings put system screen_off_timeout 1800000 || true

pull_shots() {
	adb exec-out run-as "$PKG" sh -c 'cd files 2>/dev/null && tar -cf - e2e-shots 2>/dev/null' | tar -xf - -C "$OUT" 2>/dev/null || true
}

# The video is recorded by the emulator itself, on this host, under 3 minutes.
video_start() {
	adb emu screenrecord start --time-limit 175 "$OUT/$1.webm" || echo "::warning::the emulator did not start a recording"
}

video_stop() {
	adb emu screenrecord stop || true
	sleep 3
	if [ -f "$OUT/$1.webm" ] && command -v ffmpeg >/dev/null; then
		ffmpeg -loglevel error -y -i "$OUT/$1.webm" -c:v libx264 -pix_fmt yuv420p -movflags +faststart "$OUT/$1.mp4" \
			&& rm "$OUT/$1.webm"
	fi
}

run_class() {
	local class="$1"; shift
	local log="$OUT/$class.txt"
	adb logcat -c || true
	adb shell am instrument -w \
		-e class "$PKG.android.$class" \
		-e keepiqServer "$SERVER" \
		-e keepiqUser admin \
		-e keepiqMasterPassword Oj \
		"$@" \
		"$PKG.test/androidx.test.runner.AndroidJUnitRunner" | tee "$log"
	pull_shots
	adb logcat -d > "$OUT/logcat-$class.txt" || true
	grep -q '^OK (1 test)' "$log"
}

status=0
video_start keepiq-android-pairing
run_class PairUnlockUnpairTest || status=1
video_stop keepiq-android-pairing

# The vault flows, over the seeded demo vault, with an app password of their own.
adb shell pm clear "$PKG" >/dev/null
VAULT_PASSWORD="$(docker exec -u www-data -e NC_PASS=admin "${PROJECT}-nc-1" \
	php occ user:auth-tokens:add --password-from-env --name 'Keepiq e2e vault' admin | tail -n 1 | tr -d '[:space:]')"
video_start keepiq-android-vault
run_class VaultFlowsTest -e keepiqAppPassword "$VAULT_PASSWORD" || status=1
video_stop keepiq-android-vault

# The two-factor block: the organisation requires two-factor, and admin has
# none, so the server withholds the key.
adb shell pm clear "$PKG" >/dev/null
occ config:app:set keepiq vault_require_two_factor --value=true --type=boolean
run_class ManualPairingAndBlockTest -e keepiqAppPassword "$APP_PASSWORD" || status=1
occ config:app:delete keepiq vault_require_two_factor
wait_until_unblocked

# System autofill (task group 4): the test APK's forms and a WebView page
# on the test server.
adb shell pm clear "$PKG" >/dev/null
video_start keepiq-android-autofill
run_class SystemAutofillTest -e keepiqAppPassword "$APP_PASSWORD" || status=1
video_stop keepiq-android-autofill

# Package visibility: Keepiq fills an app that the test APK does not stand in for.
adb shell pm clear "$PKG" >/dev/null
run_class PackageVisibilityTest -e keepiqAppPassword "$APP_PASSWORD" || status=1

# Passkeys in Credential Manager (task group 5): Android 14 and later only.
# The test app asks for the rpId 10.0.2.2, whose assetlinks.json the https
# front serves on port 443 (mobile-e2e.yml redirects it to 8443).
if [ "$(adb shell getprop ro.build.version.sdk | tr -d '\r')" -ge 34 ]; then
	adb shell pm clear "$PKG" >/dev/null
	video_start keepiq-android-passkeys
	run_class PasskeyProviderTest -e keepiqAppPassword "$APP_PASSWORD" || status=1
	video_stop keepiq-android-passkeys
	adb shell dumpsys credential > "$OUT/dumpsys-credential.txt" 2>&1 || true
fi

# Offline reading (task 3.4): sync, cut the network, read from the store,
# edits refused, network back. The test restores the network itself; these
# three lines are the fallback for a run that crashed half way.
adb shell pm clear "$PKG" >/dev/null
video_start keepiq-android-offline
run_class OfflineReadingTest -e keepiqAppPassword "$APP_PASSWORD" || status=1
video_stop keepiq-android-offline
adb shell cmd connectivity airplane-mode disable >/dev/null 2>&1 || true
adb shell svc wifi enable || true
adb shell svc data enable || true

# The accessibility audit of the main screens (task 3.1). Compose's
# accessibility checks need Android 14, so the API 34 job only. Its findings
# land in e2e-shots/a11y-findings.txt.
if [ "$(adb shell getprop ro.build.version.sdk | tr -d '\r')" -ge 34 ]; then
	adb shell pm clear "$PKG" >/dev/null
	run_class AccessibilityAuditTest -e keepiqAppPassword "$APP_PASSWORD" || status=1
	cat "$OUT/e2e-shots/a11y-findings.txt" 2>/dev/null || echo "::warning::no a11y-findings.txt"
fi

# Biometric unlock (task 2.3) with a fake fingerprint. The emulator console
# (`adb emu finger touch <id>`) stands in for the finger; the instrumentation
# cannot reach it, so the test leaves a request file and the loop below
# touches the finger for it. Enrolment needs a screen lock, which also makes
# the keyguard secure, so these classes run after every other class and the
# lock is removed again at the end (removing it deletes the fingerprints).
SCREEN_PIN=1357
FINGER_REQUEST=/data/local/tmp/keepiq-e2e-finger

# Taps the first node whose text matches the extended regex $1; returns 1 when none shows.
tap_text() {
	local xml bounds
	xml="$(adb exec-out uiautomator dump /dev/tty 2>/dev/null || true)"
	bounds="$(printf '%s' "$xml" | tr '>' '\n' | grep -Ei "text=\"($1)\"" | head -n 1 \
		| sed -nE 's/.*bounds="\[([0-9]+),([0-9]+)\]\[([0-9]+),([0-9]+)\]".*/\1 \2 \3 \4/p')"
	[ -n "$bounds" ] || return 1
	set -- $bounds
	adb shell input tap $(( ($1 + $3) / 2 )) $(( ($2 + $4) / 2 ))
}

# How many fingerprints the emulator has enrolled for user 0.
finger_count() {
	adb shell dumpsys fingerprint 2>/dev/null | tr -d '\r' | grep -oE '"count":[0-9]+' | head -n 1 | cut -d: -f2 || true
}

# Enrols fingerprint $1 through the Settings app: confirm the screen PIN,
# click through the intro, and touch the finger until Settings says done.
# After a test the screen can be off behind the PIN keyguard, and with one
# finger enrolled Settings may open its fingerprint list instead of the
# intro: wake and dismiss the keyguard first, and tap "Add fingerprint".
enrol_finger() {
	local id="$1" before after
	before="$(finger_count)"; before="${before:-0}"
	adb shell input keyevent KEYCODE_WAKEUP >/dev/null 2>&1 || true
	adb shell wm dismiss-keyguard >/dev/null 2>&1 || true
	# An earlier test's app (the passkey test app on API 34) can still be in
	# front and keep Settings behind it: go home first.
	adb shell input keyevent KEYCODE_HOME >/dev/null 2>&1 || true
	sleep 1
	# With a finger already enrolled, API 34 refuses or ignores the enrol
	# action: go through Security, Device unlock, Fingerprint, Add fingerprint.
	local via_security=""
	if ! adb shell am start -W -a android.settings.FINGERPRINT_ENROLL >/dev/null 2>&1; then
		adb shell am start -W -a android.settings.SECURITY_SETTINGS >/dev/null
		via_security=1
	fi
	sleep 2
	if [ -z "$via_security" ] && ! adb shell dumpsys window 2>/dev/null | grep -E 'mCurrentFocus|mFocusedApp' | grep -q 'com.android.settings'; then
		adb shell am start -W -a android.settings.SECURITY_SETTINGS >/dev/null 2>&1 || true
		via_security=1
		sleep 2
	fi
	for _ in $(seq 1 60); do
		after="$(finger_count)"; after="${after:-0}"
		[ "$after" -gt "$before" ] && break
		if adb exec-out uiautomator dump /dev/tty 2>/dev/null | grep -q 'password_entry\|pinEntry\|Re-enter your PIN\|Confirm your PIN\|Enter your PIN'; then
			adb shell input text "$SCREEN_PIN"
			adb shell input keyevent KEYCODE_ENTER
			sleep 2
			continue
		fi
		tap_text 'Add fingerprint|I agree|Agree|More|Next|Start|Got it|Continue' && { sleep 2; continue; }
		if [ -n "$via_security" ]; then
			tap_text 'Face &amp; Fingerprint Unlock|Face & Fingerprint Unlock|Fingerprint Unlock|Fingerprint unlock|Fingerprint|Device unlock' \
				&& { sleep 2; continue; }
		fi
		adb emu finger touch "$id" >/dev/null 2>&1 || true
		sleep 1
	done
	[ "$after" -gt "$before" ] || adb exec-out screencap -p > "$OUT/biometric-enrol-$id-stalled.png" || true
	tap_text 'Done|DONE' || true
	adb shell input keyevent KEYCODE_HOME
	after="$(finger_count)"; after="${after:-0}"
	[ "$after" -gt "$before" ]
}

# Answers the test's touch requests until killed.
finger_loop() {
	while :; do
		if adb shell "[ -f $FINGER_REQUEST ] && echo yes" 2>/dev/null | grep -q yes; then
			sleep 1
			adb emu finger touch 1 >/dev/null 2>&1 || true
			adb shell rm -f "$FINGER_REQUEST" >/dev/null 2>&1 || true
		fi
		sleep 1
	done
}

adb shell pm clear "$PKG" >/dev/null
adb shell rm -f "$FINGER_REQUEST" >/dev/null 2>&1 || true
if adb shell locksettings set-pin "$SCREEN_PIN" >/dev/null && enrol_finger 1; then
	adb exec-out screencap -p > "$OUT/biometric-enrolled-1.png" || true
	adb shell input keyevent KEYCODE_WAKEUP
	finger_loop & FINGER_LOOP=$!
	video_start keepiq-android-biometric
	run_class BiometricUnlockTest -e keepiqAppPassword "$APP_PASSWORD" || status=1
	video_stop keepiq-android-biometric
	kill "$FINGER_LOOP" 2>/dev/null || true
	# A second finger: the AndroidKeyStore key of the first class is invalidated.
	# Not below API 30: the API 28 emulator's fingerprint HAL keeps its
	# authenticator id when a finger is enrolled, so the keystore never
	# invalidates the key (cipher.init succeeds and a normal prompt opens,
	# run 52054618070). A real Android 9 phone does invalidate it; that is
	# the manual check of task 2.3.1.
	if [ "$(adb shell getprop ro.build.version.sdk | tr -d '\r')" -lt 30 ]; then
		echo "BiometricEnrolmentTest skipped below API 30: the emulator does not invalidate keys on enrolment"
	elif enrol_finger 2; then
		adb shell input keyevent KEYCODE_WAKEUP
		video_start keepiq-android-biometric-enrolment
		run_class BiometricEnrolmentTest -e keepiqAppPassword "$APP_PASSWORD" || status=1
		video_stop keepiq-android-biometric-enrolment
	else
		adb exec-out screencap -p > "$OUT/biometric-enrol-2-failed.png" || true
		echo "::error::the emulator did not enrol a second fingerprint; see biometric-enrol-2-failed.png"
		status=1
	fi
else
	adb exec-out screencap -p > "$OUT/biometric-enrol-1-failed.png" || true
	echo "::error::the emulator did not enrol a fingerprint; see biometric-enrol-1-failed.png"
	status=1
fi
adb shell locksettings clear --old "$SCREEN_PIN" >/dev/null 2>&1 || true
adb shell rm -f "$FINGER_REQUEST" >/dev/null 2>&1 || true
adb shell input keyevent KEYCODE_WAKEUP

# The R8 release build (API 34 job only): it starts, shows its first screen
# and stays up while another app asks it for autofill. R8 removes code that only
# reflection or JNI reaches; the e2e build above is not shrunk, so this is
# the one run of shrunk code.
RELEASE_APK="$APK_DIR/fdroid/release/app-fdroid-release.apk"
if [ -f "$RELEASE_APK" ]; then
	adb uninstall "$PKG" >/dev/null || true
	adb install -r "$RELEASE_APK"
	adb logcat -c || true
	adb shell am start -W -n "$PKG/$PKG.android.MainActivity"
	sleep 8
	adb shell settings put secure autofill_service "$PKG/$PKG.android.autofill.KeepiqAutofillService"
	adb shell am start -W -n nl.conduction.keepiq.e2e.otherapp/nl.conduction.keepiq.otherapp.LoginActivity
	sleep 5
	adb shell am start -W -n "$PKG/$PKG.android.MainActivity"
	sleep 3
	adb exec-out screencap -p > "$OUT/release-smoke.png" || true
	adb logcat -d > "$OUT/logcat-release-smoke.txt" || true
	adb shell settings delete secure autofill_service || true
	if grep -A20 "FATAL EXCEPTION" "$OUT/logcat-release-smoke.txt" | grep -q "$PKG"; then
		echo "::error::the R8 release build crashed; see logcat-release-smoke.txt"
		status=1
	elif ! adb shell pidof "$PKG" >/dev/null; then
		echo "::error::the R8 release build is not running after the smoke check"
		status=1
	else
		echo "The R8 release build started and stayed up through an autofill request."
	fi
fi

ls -la "$OUT" "$OUT/e2e-shots" 2>/dev/null || true
exit "$status"
