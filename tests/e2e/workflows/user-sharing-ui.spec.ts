/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Direct sharing to a Nextcloud user, driven through the UI: the bulk-share
 * dialog's recipient picker, the sidebar's "Shared with" list and its revoke.
 * The recipient's own browser checks what arrives and what is gone.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
 */
import type { Page } from '@playwright/test'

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
			// Site data blocked: the dialog then shows, and the spec says so.
		}
	})
	return side
}

/** Open the vault list inside the unlocked app. */
async function openList(page: Page): Promise<void> {
	await gotoVaultRoute(page, 'password-health')
	await openVault(page)
}

/** Open the recipient picker and type a user id. */
async function searchRecipient(page: Page, uid: string): Promise<void> {
	const picker = page
		.getByTestId('bulk-share-dialog')
		.getByTestId('recipient-picker')
	await expect(picker).toBeVisible({ timeout: 20_000 })
	await picker.getByRole('combobox').fill(uid)
}

/** Select every secret of the list and open the bulk-share dialog. */
async function openBulkShare(page: Page): Promise<void> {
	await openList(page)
	await page
		.getByRole('checkbox', { name: /^Select / })
		.first()
		.evaluate((el: HTMLElement) => el.click())
	await page.getByTestId('bulk-open-share').click()
	await expect(page.getByTestId('bulk-share-dialog')).toBeVisible({
		timeout: 15_000,
	})
}

test.describe('sharing a secret with a user, in the UI', () => {
	test('the owner shares, sees the recipient listed, the recipient gets a copy, revoking removes it', async ({
		browser,
		baseURL,
	}) => {
		// @e2e user-sharing::share-with-valid-recipient
		// @e2e user-sharing::owner-views-share-list
		// @e2e user-sharing::revoke-share
		test.setTimeout(240_000)
		const admin = await adminApi(baseURL)
		const owner = newVaultUser('olga')
		const recipient = newVaultUser('rene')
		await createUsers(admin, [owner, recipient])
		const sides = []
		try {
			const rene = await signedInContext(browser, recipient)
			sides.push(rene)
			await setUpVault(rene.page, recipient)
			const olga = await signedInContext(browser, owner)
			sides.push(olga)
			await setUpVault(olga.page, owner)

			const name = `Shared note ${owner.uid}`
			await openList(olga.page)
			await storeSecret(olga.page, name, 'shared-value-1')

			await openBulkShare(olga.page)
			await searchRecipient(olga.page, recipient.uid)
			await olga.page
				.getByRole('option', { name: new RegExp(recipient.uid) })
				.first()
				.click()
			await olga.page.getByTestId('bulk-share-run').click()
			const prompt = olga.page.getByTestId('key-proof-prompt')
			await expect(prompt).toBeVisible({ timeout: 30_000 })
			await prompt
				.getByLabel('Your master password')
				.fill(owner.masterPassword)
			await olga.page.getByTestId('key-proof-prompt-confirm').click()
			await expect(olga.page.getByTestId('bulk-share-error')).toHaveCount(0)
			await olga.page
				.getByTestId('bulk-share-close')
				.click({ timeout: 60_000 })

			// The owner's share list names the recipient.
			await openList(olga.page)
			await olga.page
				.locator('.secret-list-item')
				.filter({ hasText: name })
				.first()
				.click()
			await olga.page.getByTestId('secret-detail-more-info').click()
			const rows = olga.page.getByTestId('share-row')
			await expect(rows).toHaveCount(1, { timeout: 30_000 })
			await expect(olga.page.getByTestId('share-row-target')).toContainText(
				recipient.uid,
			)

			// The recipient holds a copy.
			await openList(rene.page)
			await expect(
				rene.page.locator('.secret-list-item').filter({ hasText: name }),
			).toHaveCount(1, { timeout: 30_000 })

			// Revoke: the list empties and the copy is gone for the recipient.
			await olga.page.getByTestId('share-row-revoke').click()
			const confirm = olga.page
				.getByRole('button', { name: /^(Revoke|Confirm|Yes)/i })
				.last()
			if (await confirm.isVisible().catch(() => false)) {
				await confirm.click()
			}
			await expect(olga.page.getByTestId('share-list-empty')).toBeVisible({
				timeout: 30_000,
			})
			await openList(rene.page)
			await expect(
				rene.page.locator('.secret-list-item').filter({ hasText: name }),
			).toHaveCount(0, { timeout: 30_000 })
		} finally {
			for (const s of sides) {
				await s.context.close().catch(() => undefined)
			}
			await deleteUsers(admin, [owner, recipient])
			await admin.dispose()
		}
	})

	test('the recipient sees the copy but not the list of other recipients, and cannot edit it', async ({
		browser,
		baseURL,
	}) => {
		// @e2e user-sharing::recipient-views-shared-secret
		test.setTimeout(240_000)
		const admin = await adminApi(baseURL)
		const owner = newVaultUser('otto')
		const recipient = newVaultUser('rita')
		await createUsers(admin, [owner, recipient])
		const sides = []
		try {
			const rita = await signedInContext(browser, recipient)
			sides.push(rita)
			await setUpVault(rita.page, recipient)
			const otto = await signedInContext(browser, owner)
			sides.push(otto)
			await setUpVault(otto.page, owner)

			const name = `Received note ${owner.uid}`
			await openList(otto.page)
			await storeSecret(otto.page, name, 'received-value-1')
			await openBulkShare(otto.page)
			await searchRecipient(otto.page, recipient.uid)
			await otto.page
				.getByRole('option', { name: new RegExp(recipient.uid) })
				.first()
				.click()
			await otto.page.getByTestId('bulk-share-run').click()
			const prompt = otto.page.getByTestId('key-proof-prompt')
			await expect(prompt).toBeVisible({ timeout: 30_000 })
			await prompt
				.getByLabel('Your master password')
				.fill(owner.masterPassword)
			await otto.page.getByTestId('key-proof-prompt-confirm').click()
			await expect(otto.page.getByTestId('bulk-share-error')).toHaveCount(0)
			await otto.page
				.getByTestId('bulk-share-close')
				.click({ timeout: 60_000 })

			// The recipient opens the copy.
			await openList(rita.page)
			const copy = rita.page
				.locator('.secret-list-item')
				.filter({ hasText: name })
			await expect(copy).toHaveCount(1, { timeout: 30_000 })
			await copy.first().click()
			await expect(
				rita.page.getByTestId('secret-detail-more-info'),
			).toBeVisible({
				timeout: 30_000,
			})
			await rita.page.getByTestId('secret-detail-more-info').click()
			// No list of the other recipients, no revoke, no Edit on the received copy.
			await expect(rita.page.getByTestId('share-row')).toHaveCount(0)
			await expect(rita.page.getByTestId('share-row-revoke')).toHaveCount(0)
			await expect(rita.page.getByTestId('secret-detail-edit')).toHaveCount(0)
		} finally {
			for (const sd of sides) {
				await sd.context.close().catch(() => undefined)
			}
			await deleteUsers(admin, [owner, recipient])
			await admin.dispose()
		}
	})

	test('a user who never opened Keepiq is marked and cannot be picked', async ({
		browser,
		baseURL,
	}) => {
		// @e2e user-sharing::share-with-user-without-encryptionsuite
		test.setTimeout(90_000)
		const admin = await adminApi(baseURL)
		const owner = newVaultUser('opal')
		const novice = newVaultUser('nils')
		await createUsers(admin, [owner, novice])
		let side
		try {
			side = await signedInContext(browser, owner)
			await setUpVault(side.page, owner)
			await openList(side.page)
			await storeSecret(side.page, `Note ${owner.uid}`, 'v')
			await openBulkShare(side.page)
			await searchRecipient(side.page, novice.uid)
			const option = side.page
				.getByRole('option', { name: new RegExp(novice.uid) })
				.first()
			await expect(option).toBeVisible({ timeout: 30_000 })
			await expect(side.page.getByTestId('recipient-no-vault')).toBeVisible()
			await option.click({ force: true }).catch(() => undefined)
			await expect(side.page.getByTestId('bulk-share-run')).toBeDisabled()
		} finally {
			await side?.context.close().catch(() => undefined)
			await deleteUsers(admin, [owner, novice])
			await admin.dispose()
		}
	})
})
