// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2

package nl.conduction.keepiq.android

import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import android.os.Build
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertFalse
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * A new enrolment invalidates biometric unlock (task 2.3, design D4),
 * scenario "A new fingerprint is added to the phone" of
 * mobile-pairing-and-unlock.
 *
 * Runs after [BiometricUnlockTest] on the same, still paired app, once
 * android-run.sh enrolled a second finger. The AndroidKeyStore key was made
 * with `setInvalidatedByBiometricEnrollment(true)`, so the unlock screen must
 * say a fingerprint was added, drop the wrap, and open with the master
 * password only.
 *
 * Android 11 (API 30) and later only: the API 28 emulator's fingerprint HAL
 * keeps its authenticator id on enrolment, so its keystore never invalidates
 * the key. android-run.sh does not run this class there either; a real phone
 * of any supported version is checked by hand (task 2.3.1).
 *
 * @spec openspec/changes/archive/2026-12-30-clients-mobile-apps/tasks.md#task-2.3
 */
@RunWith(AndroidJUnit4::class)
class BiometricEnrolmentTest {
    @get:Rule
    val compose = createAndroidComposeRule<MainActivity>()

    @Before
    fun setUp() {
        assumeTrue("the API 28 emulator does not invalidate keys on enrolment", Build.VERSION.SDK_INT >= Build.VERSION_CODES.R)
        E2e.requireServer()
        check(E2e.app.state.client.accounts.accounts().size == 1) { "BiometricUnlockTest must leave its account paired" }
    }

    @Test
    fun aNewFingerprintTurnsBiometricUnlockOff() {
        val accountId = E2e.app.state.client.accounts.accounts().single().id

        compose.waitForText("A fingerprint or face was added to this phone.", 60_000)
        E2e.shot("34-biometric-invalidated")
        assertFalse("the wrap is gone", E2e.app.state.biometric.isEnabled(accountId))
        compose.onNodeWithTag("biometric").assertDoesNotExist()

        compose.waitForTag("masterPassword")
        compose.onNodeWithTag("masterPassword").performTextInput(E2e.masterPassword)
        compose.onNodeWithTag("unlock").performClick()
        compose.waitForTag("unlocked", 60_000)

        // It stays off until the user turns it on again.
        compose.onNodeWithTag("settings").performClick()
        compose.waitForTag("biometricSwitch")
        compose.onNodeWithTag("biometricSwitch").assertIsOff()
        E2e.shot("35-biometric-off-after-enrolment")
    }
}
