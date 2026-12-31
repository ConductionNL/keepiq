// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2

package nl.conduction.keepiq.android

import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * Biometric unlock with an enrolled fake fingerprint (task 2.3), scenario
 * "Unlock with a fingerprint or face" of mobile-pairing-and-unlock.
 *
 * android-run.sh sets a screen-lock PIN and enrols fingerprint 1 on the
 * emulator before this class. The instrumentation cannot reach the emulator
 * console, so [touchFinger] leaves a request file that the host's loop in
 * android-run.sh answers with `adb emu finger touch 1`.
 *
 * The account stays paired for [BiometricEnrolmentTest], which runs next,
 * after a second finger was enrolled.
 *
 * @spec openspec/changes/archive/2026-12-30-clients-mobile-apps/tasks.md#task-2.3
 */
@RunWith(AndroidJUnit4::class)
class BiometricUnlockTest {
    @get:Rule
    val compose = createAndroidComposeRule<MainActivity>()

    @Before
    fun setUp() {
        E2e.requireServer()
        check(E2e.appPassword.isNotEmpty()) { "keepiqAppPassword was not passed" }
        check(E2e.app.state.biometric.canUse()) { "no strong biometric is enrolled; android-run.sh enrols one first" }
    }

    @Test
    fun turnOnBiometricUnlockAndUnlockWithTheFinger() {
        // Pair with the app password and unlock with the master password.
        compose.waitForTag("server")
        compose.onNodeWithTag("server").performTextInput(E2e.server)
        compose.onNodeWithTag("useAppPassword").performClick()
        compose.waitForTag("appPassword")
        compose.onNodeWithTag("loginName").performTextInput(E2e.user)
        compose.onNodeWithTag("appPassword").performTextInput(E2e.appPassword)
        compose.onNodeWithTag("connect").performClick()
        compose.waitForTag("masterPassword", 60_000)
        compose.onNodeWithTag("masterPassword").performTextInput(E2e.masterPassword)
        compose.onNodeWithTag("unlock").performClick()
        compose.waitForTag("unlocked", 60_000)
        val accountId = E2e.app.state.client.accounts.accounts().single().id

        // Turn biometric unlock on: the prompt shows and the finger passes it.
        compose.onNodeWithTag("settings").performClick()
        compose.waitForTag("biometricSwitch")
        compose.onNodeWithTag("biometricSwitch").assertIsOff()
        compose.onNodeWithTag("biometricSwitch").performClick()
        Thread.sleep(2_000)
        E2e.shot("30-biometric-prompt")
        touchFinger()
        compose.waitUntil(30_000) { E2e.app.state.biometric.isEnabled(accountId) }
        compose.onNodeWithTag("biometricSwitch").assertIsOn()
        E2e.shot("31-biometric-on")
        compose.onNodeWithTag("back").performScrollTo().performClick()

        // Lock: the unlock screen asks for the finger at once, and the vault opens.
        compose.waitForTag("lock")
        compose.onNodeWithTag("lock").performClick()
        compose.waitForTag("biometric", 30_000)
        Thread.sleep(2_000)
        E2e.shot("32-locked-biometric-prompt")
        touchFinger()
        compose.waitForTag("unlocked", 60_000)
        E2e.shot("33-unlocked-with-fingerprint")
        assertTrue("the wrap is still there after the unlock", E2e.app.state.biometric.isEnabled(accountId))
    }

    /** Asks android-run.sh to touch fingerprint 1, and waits until it did. */
    private fun touchFinger() {
        E2e.shell("touch $FINGER_REQUEST")
        val until = System.currentTimeMillis() + 30_000
        // ls of a missing file prints its path in the error, so list the folder instead.
        while (E2e.shell("ls /data/local/tmp").lines().any { it.trim() == FINGER_REQUEST.substringAfterLast('/') }) {
            check(System.currentTimeMillis() < until) { "android-run.sh did not touch the finger within 30 s" }
            Thread.sleep(500)
        }
    }

    companion object {
        /** Read by the touch loop in android-run.sh. */
        const val FINGER_REQUEST = "/data/local/tmp/keepiq-e2e-finger"
    }
}
