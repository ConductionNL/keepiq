/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Direct user-to-user sharing in the browser (user-sharing spec).
 *
 * The owner shares one login with two colleagues. Each copy is encrypted by
 * the web app's own share store (`encryptForRecipient` with the recipient's
 * certificate, then `registerBatch`), the calls the share dialog makes; the
 * dialog's fields have their own component tests.
 *
 * Then, in three browsers:
 * - the recipient finds the copy in their vault and it opens to the owner's
 *   value, so it was encrypted for the recipient's own key;
 * - the owner's detail view lists both recipients under "Shared with";
 * - the recipient's detail view lists no other recipient;
 * - the owner revokes one share from that list, and the copy leaves the
 *   recipient's vault while the other share stays.
 *
 * @e2e user-sharing::share-with-valid-recipient
 * @e2e user-sharing::owner-views-share-list
 * @e2e user-sharing::recipient-views-shared-secret
 * @e2e user-sharing::revoke-share
 */
import type { Browser, Page } from '@playwright/test'
import type { VaultUser } from './_vault-users.ts'

import { expect, test } from '@playwright/test'
import { readSecretValue, withStore } from './_vault-actions.ts'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	signedInContext,
	unlockAs,
} from './_vault-users.ts'
import { gotoVaultRoute } from './_workflow-helpers.ts'

/**
 * Share a secret with one user through the app's share store.
 *
 * @param page The owner's unlocked page.
 * @param sourceId The secret.
 * @param targetUserId The recipient.
 * @param masterPassword The owner's master password.
 * @return The id of the recipient's copy.
 */
async function shareWith(
	page: Page,
	sourceId: string,
	targetUserId: string,
	masterPassword: string,
): Promise<string> {
	const certificate = await api(
		page,
		'GET',
		`/shares/recipient-certificate?userId=${encodeURIComponent(targetUserId)}`,
	)
	expect(certificate.status).toBe(200)
	const item = await withStore<{ status: string; recipientSecretId: string }>(
		page,
		'share',
		`async (store, data) => {
			const secrets = document.querySelector('#keepiq-app').__vue_app__.config.globalProperties.$pinia._s.get('secret')
			const plain = await secrets.fetchSecret(data.sourceId)
			const blob = await store.encryptForRecipient(
				{ key: plain.key ?? '', login: plain.login ?? '', additionalFields: '' },
				data.certificate,
			)
			const { items } = await store.registerBatch([{
				sourceSecretId: data.sourceId,
				targetUserId: data.targetUserId,
				encryptedKey: blob.key ?? '',
				encryptedLogin: blob.login ?? null,
				encryptedAdditionalFields: null,
			}], { masterPassword: data.masterPassword })
			return items[0]
		}`,
		{
			sourceId,
			certificate: certificate.body.certificate,
			targetUserId,
			masterPassword,
		},
	)
	expect(item.status).toBe('created')
	return item.recipientSecretId
}

/**
 * Open a secret's detail view and its sharing section.
 *
 * @param page An unlocked page of the app.
 * @param id The secret's id.
 * @param user The account the page is signed in as.
 */
async function openDetail(
	page: Page,
	id: string,
	user: VaultUser,
): Promise<void> {
	// A fresh load and unlock, as when the user comes back to the secret
	// later: the sidebar's lists are read when it mounts.
	await unlockAs(page, user)
	await gotoVaultRoute(page, `secrets/${id}`)
	await expect(page.locator('.secret-detail__card')).toBeVisible({
		timeout: 30_000,
	})
	// The sharing section sits in the "More information" disclosure.
	const more = page.locator('details.secret-detail__accordion', {
		has: page.locator('[data-testid="secret-detail-more-info"]'),
	})
	if (!(await more.evaluate((d) => (d as HTMLDetailsElement).open))) {
		await page.locator('[data-testid="secret-detail-more-info"]').click()
	}
}

/**
 * Sign in without the first-open support dialog and walkthrough on top.
 *
 * @param browser The Playwright browser.
 * @param user The account.
 * @return The context and its page.
 */
async function quietContext(
	browser: Browser,
	user: VaultUser,
): ReturnType<typeof signedInContext> {
	const ctx = await signedInContext(browser, user)
	await ctx.context.addInitScript(() => {
		window.localStorage.setItem('cn-support-dialog-shown:keepiq', '1')
		window.localStorage.setItem('cn-walkthrough-seen:keepiq', '999.0.0')
	})
	return ctx
}

test.describe('sharing a secret with colleagues', () => {
	test('recipients get their own copy, only the owner sees the list, and a revoke removes the copy', async ({
		browser,
		baseURL,
	}) => {
		test.setTimeout(300_000)
		const admin = await adminApi(baseURL)
		const owner = newVaultUser('anna')
		const bob = newVaultUser('bob')
		const carol = newVaultUser('carol')
		await createUsers(admin, [owner, bob, carol])

		try {
			const b = await quietContext(browser, bob)
			await setUpVault(b.page, bob)
			const c = await quietContext(browser, carol)
			await setUpVault(c.page, carol)

			const a = await quietContext(browser, owner)
			await setUpVault(a.page, owner)
			await gotoVaultRoute(a.page, 'secrets')
			await expect(a.page.locator('.secret-list-view')).toBeVisible({
				timeout: 30_000,
			})

			const types = await api(a.page, 'GET', '/secret-types')
			const loginType = (
				types.body as Array<{ id: string; name: string }>
			).find((t) => t.name === 'login')
			const name = `Build server ${owner.uid}`
			const value = `Shared-value-${owner.uid}`
			const sourceId = await withStore<string>(
				a.page,
				'secret',
				`async (store, data) => (await store.createSecret({
					name: data.name, url: 'https://build.example', login: 'ci',
					key: data.value, typeId: data.typeId,
				})).id`,
				{ name, value, typeId: loginType?.id },
			)
			await openDetail(a.page, sourceId, owner)

			const bobCopy = await shareWith(a.page, sourceId, bob.uid, owner.masterPassword)
			await shareWith(a.page, sourceId, carol.uid, owner.masterPassword)

			// Bob finds his copy in his own vault, and it opens to the owner's value.
			await gotoVaultRoute(b.page, 'secrets')
			await expect(
				b.page.locator('.secret-list-item', { hasText: name }),
			).toBeVisible({ timeout: 30_000 })
			expect(bobCopy).not.toBe(sourceId)
			expect(await readSecretValue(b.page, bobCopy)).toBe(value)

			// The owner sees both recipients.
			await openDetail(a.page, sourceId, owner)
			const list = a.page.locator('[data-testid="secret-detail-share-list"]')
			await expect(list).toBeVisible({ timeout: 30_000 })
			const targets = list.locator('[data-testid="share-row-target"]')
			await expect(targets).toHaveCount(2)
			await expect(targets.filter({ hasText: bob.uid })).toHaveCount(1)
			await expect(targets.filter({ hasText: carol.uid })).toHaveCount(1)
			await expect(list.locator('[data-testid="share-list-count"]')).toHaveText('2')

			// Bob's view of his copy names no other recipient.
			await openDetail(b.page, bobCopy, bob)
			await expect(b.page.locator('.secret-detail')).toContainText(name)
			await expect(b.page.locator('[data-testid="share-row-target"]')).toHaveCount(0)
			await expect(b.page.locator('.secret-detail')).not.toContainText(carol.uid)

			// The owner revokes Bob's share from the list.
			await list
				.locator('[data-testid="share-row"]', { hasText: bob.uid })
				.locator('[data-testid="share-row-revoke"]')
				.click()
			await expect(targets).toHaveCount(1)
			await expect(targets.first()).toHaveText(carol.uid)

			// Bob's copy is gone from his vault; Carol's share stays.
			const listed = await api(b.page, 'GET', '/secrets?limit=100')
			expect(listed.status).toBe(200)
			expect(
				(listed.body.items as Array<{ id: string }>).map((s) => s.id),
			).not.toContain(bobCopy)
			await unlockAs(b.page, bob)
			await gotoVaultRoute(b.page, 'secrets')
			await expect(b.page.locator('.secret-list-view')).toBeVisible({
				timeout: 30_000,
			})
			await expect(
				b.page.locator('.secret-list-item', { hasText: name }),
			).toHaveCount(0)

			await a.context.close()
			await b.context.close()
			await c.context.close()
		} finally {
			await deleteUsers(admin, [owner, bob, carol])
		}
	})
})
