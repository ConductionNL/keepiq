/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Emergency access, driven through the UI: a grantor designates a contact on
 * the Emergency access page, the contact asks for access from their own
 * browser, and the grantor declines or revokes.
 *
 * @spec openspec/specs/emergency-access/spec.md
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	adminApi,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	signedInContext as signedIn,
} from './_vault-users.ts'
import { gotoVaultRoute } from './_workflow-helpers.ts'

/** A signed-in context that never shows the first-visit dialogs. */
async function signedInContext(
	...args: Parameters<typeof signedIn>
): ReturnType<typeof signedIn> {
	const side = await signedIn(...args)
	await side.context.addInitScript(() => {
		try {
			window.localStorage.setItem('cn-support-dialog-shown:keepiq', '1')
			window.localStorage.setItem('cn-walkthrough-seen:keepiq', '999.0.0')
		} catch {
			// Site data blocked: the dialog then shows, and the spec says so.
		}
	})
	return side
}

/** Open the Emergency access page of an unlocked vault. */
async function openEmergencyPage(page: Page): Promise<void> {
	// Leave the page first so it refetches when it is already open.
	await gotoVaultRoute(page, 'password-health')
	await gotoVaultRoute(page, 'emergency-access')
	await expect(page.getByTestId('emergency-access-view')).toBeVisible({
		timeout: 20_000,
	})
}

/** Fill the designate form and submit it. */
async function designate(
	page: Page,
	contactUid: string,
	masterPassword: string,
	waitLabel?: string,
): Promise<void> {
	const form = page.getByTestId('emergency-access-designate')
	await form.getByLabel('Contact Nextcloud user ID').fill(contactUid)
	if (waitLabel) {
		await form.getByRole('combobox', { name: 'Wait period' }).click()
		await page.getByRole('option', { name: waitLabel, exact: true }).click()
	}
	await form.getByLabel('Your master password').fill(masterPassword)
	await form.getByTestId('emergency-designate-submit').click()
}

test.describe('emergency access, in the UI', () => {
	test('refuses a contact without a vault, then designates one with a wait period, and the contact sees it', async ({
		browser,
		baseURL,
	}) => {
		// @e2e emergency-access::designate-a-contact-with-a-wait-period
		// @e2e emergency-access::grantee-without-an-encryptionsuite-is-rejected
		// @e2e emergency-access::registration-alone-grants-no-access
		test.setTimeout(300_000)
		const admin = await adminApi(baseURL)
		const grantor = newVaultUser('greta')
		const contact = newVaultUser('conny')
		const noVault = newVaultUser('nova')
		await createUsers(admin, [grantor, contact, noVault])
		const sides = []
		try {
			const conny = await signedInContext(browser, contact)
			sides.push(conny)
			await setUpVault(conny.page, contact)
			const greta = await signedInContext(browser, grantor)
			sides.push(greta)
			await setUpVault(greta.page, grantor)
			await openEmergencyPage(greta.page)

			// A grantee who never opened Keepiq has no suite: refused, nothing listed.
			await designate(greta.page, noVault.uid, grantor.masterPassword)
			await expect(greta.page.getByTestId('emergency-error')).toBeVisible({
				timeout: 30_000,
			})
			await expect(
				greta.page.getByTestId('emergency-contact-item'),
			).toHaveCount(0)

			// A contact with a vault is listed, with the chosen wait period.
			await designate(
				greta.page,
				contact.uid,
				grantor.masterPassword,
				'3 days',
			)
			const row = greta.page.getByTestId('emergency-contact-item')
			await expect(row).toHaveCount(1, { timeout: 60_000 })
			await expect(row).toContainText(contact.uid)
			await expect(row).toContainText('3d wait')
			await expect(row.locator('.emergency-access__state')).toHaveText(
				'Granted',
			)

			// The contact sees the grantor under "Vaults you can recover".
			await openEmergencyPage(conny.page)
			const incoming = conny.page.getByTestId('emergency-incoming-item')
			await expect(incoming).toHaveCount(1, { timeout: 30_000 })
			await expect(incoming).toContainText(grantor.uid)
			// Granting alone releases nothing: the contact can only ask, not recover.
			await expect(conny.page.getByTestId('emergency-recover')).toHaveCount(0)
		} finally {
			for (const side of sides) await side.context.close()
			await deleteUsers(admin, [grantor, contact, noVault])
			await admin.dispose()
		}
	})

	test('a contact requests access, the grantor declines it, and no recovery is offered', async ({
		browser,
		baseURL,
	}) => {
		// @e2e emergency-access::contact-requests-emergency-access
		// @e2e emergency-access::grantor-declines-within-the-wait-window
		// @e2e emergency-access::owner-is-notified-immediately-on-request
		test.setTimeout(300_000)
		const admin = await adminApi(baseURL)
		const grantor = newVaultUser('gina')
		const contact = newVaultUser('cora')
		await createUsers(admin, [grantor, contact])
		const sides = []
		try {
			const cora = await signedInContext(browser, contact)
			sides.push(cora)
			await setUpVault(cora.page, contact)
			const gina = await signedInContext(browser, grantor)
			sides.push(gina)
			await setUpVault(gina.page, grantor)
			await openEmergencyPage(gina.page)
			await designate(gina.page, contact.uid, grantor.masterPassword, '7 days')
			await expect(
				gina.page.getByTestId('emergency-contact-item'),
			).toHaveCount(1, { timeout: 60_000 })

			// The contact asks for access.
			await openEmergencyPage(cora.page)
			const incoming = cora.page.getByTestId('emergency-incoming-item')
			await expect(incoming).toHaveCount(1, { timeout: 30_000 })
			await cora.page.getByTestId('emergency-request').click()
			await expect(incoming.locator('.emergency-access__state')).toHaveText(
				'Requested',
				{ timeout: 30_000 },
			)
			// Nothing is released while the timer runs.
			await expect(cora.page.getByTestId('emergency-recover')).toHaveCount(0)
			await expect(cora.page.getByTestId('emergency-request')).toHaveCount(0)

			// The grantor sees the request and declines it.
			await openEmergencyPage(gina.page)
			const row = gina.page.getByTestId('emergency-contact-item')
			await expect(row.locator('.emergency-access__state')).toHaveText(
				'Requested',
				{ timeout: 30_000 },
			)
			await gina.page.getByTestId('emergency-decline').click()
			await expect(row.locator('.emergency-access__state')).not.toHaveText(
				'Requested',
				{ timeout: 30_000 },
			)
			await expect(gina.page.getByTestId('emergency-decline')).toHaveCount(0)

			// The contact gets no access after the veto.
			await openEmergencyPage(cora.page)
			await expect(cora.page.getByTestId('emergency-recover')).toHaveCount(0)
		} finally {
			for (const side of sides) await side.context.close()
			await deleteUsers(admin, [grantor, contact])
			await admin.dispose()
		}
	})

	test('revoking a contact asks for the master password and removes them from both sides', async ({
		browser,
		baseURL,
	}) => {
		// @e2e emergency-access::revoked-contact-cannot-break-glass
		test.setTimeout(300_000)
		const admin = await adminApi(baseURL)
		const grantor = newVaultUser('rita')
		const contact = newVaultUser('remo')
		await createUsers(admin, [grantor, contact])
		const sides = []
		try {
			const remo = await signedInContext(browser, contact)
			sides.push(remo)
			await setUpVault(remo.page, contact)
			const rita = await signedInContext(browser, grantor)
			sides.push(rita)
			await setUpVault(rita.page, grantor)
			await openEmergencyPage(rita.page)
			await designate(rita.page, contact.uid, grantor.masterPassword)
			const row = rita.page.getByTestId('emergency-contact-item')
			await expect(row).toHaveCount(1, { timeout: 60_000 })

			await row.getByTestId('emergency-revoke').click()
			const dialog = rita.page.getByTestId('emergency-revoke-dialog')
			await expect(dialog).toBeVisible()
			// A wrong password keeps the contact.
			await dialog
				.locator('input[type="password"]')
				.fill('not-the-password-1!')
			await dialog.getByTestId('emergency-revoke-confirm').click()
			await expect(row).toHaveCount(1)
			// The right one removes them.
			await dialog
				.locator('input[type="password"]')
				.fill(grantor.masterPassword)
			await dialog.getByTestId('emergency-revoke-confirm').click()
			await expect(row).toHaveCount(0, { timeout: 60_000 })

			// The ex-contact has nothing to request any more.
			await openEmergencyPage(remo.page)
			await expect(remo.page.getByTestId('emergency-request')).toHaveCount(0)
			await expect(
				remo.page.getByTestId('emergency-incoming-item'),
			).toHaveCount(0)
		} finally {
			for (const side of sides) await side.context.close()
			await deleteUsers(admin, [grantor, contact])
			await admin.dispose()
		}
	})
})
