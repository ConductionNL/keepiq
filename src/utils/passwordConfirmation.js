/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * Complete Nextcloud's password confirmation (sudo) before a request whose
 * endpoint carries `#[PasswordConfirmationRequired]`: it resolves at once
 * while sudo is still fresh, otherwise once the user has confirmed, and
 * rejects when the prompt is cancelled or the password is wrong. The rejection
 * is a worded message: the library's own `Dialog closed` is never shown.
 *
 * `@nextcloud/password-confirmation` is imported lazily so its
 * `@nextcloud/vue` dialog stays off the static load path of the stores and
 * sections that use it.
 *
 * @return {Promise<void>}
 * @spec openspec/specs/encryption-suites/spec.md#requirement-re-enrolment-after-a-revocation-requires-a-fresh-password-confirmation
 */
export async function confirmPasswordFirst() {
	const { confirmPassword } = await import('@nextcloud/password-confirmation')
	try {
		await confirmPassword()
	} catch {
		throw new Error(
			t(
				'keepiq',
				'Your Nextcloud password was not confirmed, so nothing was changed.',
			),
		)
	}
}
