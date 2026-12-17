/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The recipient picker of the bulk-share dialog marks a user who has no
 * vault yet: that user is listed with a "No vault yet" note and cannot be
 * picked, while a user with a vault can.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-recipient-search-marks-who-cannot-receive-a-share
 */
import { expect, test } from '@playwright/test'
import { storeSecret } from './_vault-actions.ts'
import {
	adminApi,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	signedInContext as signedIn,
} from './_vault-users.ts'
import { gotoVaultRoute, openVault } from './_workflow-helpers.ts'

/** A signed-in context that never shows the first-visit support dialog. */
async function signedInContext(
	...args: Parameters<typeof signedIn>
): ReturnType<typeof signedIn> {
	const side = await signedIn(...args)
	await side.context.addInitScript(() => {
		try {
			window.localStorage.setItem('cn-support-dialog-shown:keepiq', '1')
			window.localStorage.setItem('cn-walkthrough-seen:keepiq', '999.0.0')
		} catch {
			// Site data blocked: the dialog then shows.
		}
	})
	return side
}

test.describe('the recipient picker marks users without a vault', () => {
	test('a user with a vault is selectable, a user without one is marked and is not', async ({
		browser,
		baseURL,
	}) => {
		// @e2e user-sharing::users-without-a-vault-are-marked
		test.setTimeout(240_000)
		const admin = await adminApi(baseURL)
		const owner = newVaultUser('ola')
		const stem = newVaultUser('pk').uid
		const withVault = { ...newVaultUser('pk'), uid: `${stem}-yes` }
		const withoutVault = { ...newVaultUser('pk'), uid: `${stem}-no` }
		for (const u of [withVault, withoutVault]) {
			u.password = `${u.uid}-Login-pass-2026!`
		}
		await createUsers(admin, [owner, withVault, withoutVault])
		const sides = []
		try {
			// Only one of the two candidates sets up a vault.
			const yes = await signedInContext(browser, withVault)
			sides.push(yes)
			await setUpVault(yes.page, withVault)
			const side = await signedInContext(browser, owner)
			sides.push(side)
			await setUpVault(side.page, owner)
			await gotoVaultRoute(side.page, 'password-health')
			await openVault(side.page)
			await storeSecret(side.page, `Marks note ${owner.uid}`, 'marks-value-1')
			// Reload the list so the stored secret shows.
			await gotoVaultRoute(side.page, 'password-health')
			await openVault(side.page)
			await side.page
				.getByRole('checkbox', { name: /^Select / })
				.first()
				.evaluate((el: HTMLElement) => el.click())
			await side.page.getByTestId('bulk-open-share').click()
			const picker = side.page
				.getByTestId('bulk-share-dialog')
				.getByTestId('recipient-picker')
			await expect(picker).toBeVisible({ timeout: 20_000 })
			await picker.getByRole('combobox').fill(stem)

			const noOption = side.page
				.getByRole('option')
				.filter({ hasText: withoutVault.uid })
			await expect(noOption).toHaveCount(1, { timeout: 30_000 })
			await expect(noOption.getByTestId('recipient-no-vault')).toBeVisible()
			await expect(noOption).toHaveClass(/vs__dropdown-option--disabled/)

			const okOption = side.page
				.getByRole('option')
				.filter({ hasText: withVault.uid })
			await expect(okOption).toHaveCount(1)
			await expect(okOption.getByTestId('recipient-no-vault')).toHaveCount(0)
			await expect(okOption).not.toHaveClass(/vs__dropdown-option--disabled/)
		} finally {
			for (const s of sides) {
				await s.context.close().catch(() => undefined)
			}
			await deleteUsers(admin, [owner, withVault, withoutVault])
			await admin.dispose()
		}
	})
})
