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
 * @e2e user-sharing::secret-shared-with-user
 *
 * And a share request: a recipient asks the owner to share the secret with a
 * third colleague from their copy's sidebar; the owner is notified, opens the
 * approval from the notification and approves one request and denies
 * another; the requester hears both answers.
 *
 * @e2e user-sharing::recipient-requests-a-share
 * @e2e user-sharing::owner-approves-share-request
 * @e2e user-sharing::owner-denies-share-request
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
async function openDetail(page: Page, id: string, user: VaultUser): Promise<void> {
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

			const bobCopy = await shareWith(
				a.page,
				sourceId,
				bob.uid,
				owner.masterPassword,
			)
			await shareWith(a.page, sourceId, carol.uid, owner.masterPassword)

			// Bob hears of it in Nextcloud's notifications, by the secret's name.
			const bell = await b.context.newPage()
			await bell.goto('/index.php/apps/dashboard/')
			await bell.getByRole('button', { name: 'Notifications' }).click()
			await expect(
				bell.getByText(`${owner.uid} shared the secret "${name}" with you.`),
			).toBeVisible({ timeout: 30_000 })
			await bell.close()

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
			await expect(
				list.locator('[data-testid="share-list-count"]'),
			).toHaveText('2')

			// Bob's view of his copy names no other recipient.
			await openDetail(b.page, bobCopy, bob)
			await expect(b.page.locator('.secret-detail')).toContainText(name)
			await expect(
				b.page.locator('[data-testid="share-row-target"]'),
			).toHaveCount(0)
			await expect(b.page.locator('.secret-detail')).not.toContainText(
				carol.uid,
			)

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

	test('a recipient asks the owner to share with a colleague; the owner approves one request and denies another', async ({
		browser,
		baseURL,
	}) => {
		test.setTimeout(360_000)
		const admin = await adminApi(baseURL)
		const owner = newVaultUser('anna')
		const bob = newVaultUser('bob')
		const carol = newVaultUser('carol')
		const dave = newVaultUser('dave')
		await createUsers(admin, [owner, bob, carol, dave])

		try {
			const b = await quietContext(browser, bob)
			await setUpVault(b.page, bob)
			const c = await quietContext(browser, carol)
			await setUpVault(c.page, carol)
			const d = await quietContext(browser, dave)
			await setUpVault(d.page, dave)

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
			const name = `Mail relay ${owner.uid}`
			const value = `Relay-value-${owner.uid}`
			const sourceId = await withStore<string>(
				a.page,
				'secret',
				`async (store, data) => (await store.createSecret({
					name: data.name, url: 'https://relay.example', login: 'relay',
					key: data.value, typeId: data.typeId,
				})).id`,
				{ name, value, typeId: loginType?.id },
			)
			await openDetail(a.page, sourceId, owner)
			const bobCopy = await shareWith(
				a.page,
				sourceId,
				bob.uid,
				owner.masterPassword,
			)

			// recipient-requests-a-share: Bob asks from his copy's sidebar.
			await requestShare(b.page, bobCopy, bob, carol.uid)

			// The owner is notified, and the notification's Approve opens the
			// approval page for this request.
			const approve = await approvalLink(a.page, carol.uid)
			await openApproval(a.page, owner, approve)
			const view = a.page.locator('[data-testid="share-approval-view"]')
			await expect(
				view.locator('[data-testid="share-approval-question"]'),
			).toContainText(bob.uid, { timeout: 30_000 })
			await expect(
				view.locator('[data-testid="share-approval-question"]'),
			).toContainText(carol.uid)

			// owner-approves-share-request: Carol gets her own copy, as if the
			// owner shared it directly, and it opens to the owner's value.
			await view.locator('[data-testid="share-approval-approve"]').click()
			// Sharing needs the owner's vault key: confirm with the master password.
			const confirm = a.page.getByRole('dialog', {
				name: 'Confirm with your master password',
			})
			await confirm
				.getByLabel('Your master password')
				.fill(owner.masterPassword)
			await confirm.getByRole('button', { name: 'Confirm' }).click()
			await expect(
				view.locator('[data-testid="share-approval-outcome"]'),
			).toBeVisible({ timeout: 30_000 })
			await expect(
				view.locator('[data-testid="share-approval-approve"]'),
			).toHaveCount(0)
			await unlockAs(c.page, carol)
			await gotoVaultRoute(c.page, 'secrets')
			const carolRow = c.page.locator('.secret-list-item', { hasText: name })
			await expect(carolRow).toBeVisible({ timeout: 30_000 })
			const carolList = await api(c.page, 'GET', '/secrets?limit=100')
			const carolCopy = (
				carolList.body.items as Array<{ id: string; name?: string }>
			).find((s) => s.id !== sourceId && s.id !== bobCopy)
			expect(carolCopy?.id).toBeTruthy()
			expect(await readSecretValue(c.page, String(carolCopy?.id))).toBe(value)
			await openDetail(a.page, sourceId, owner)
			await expect(
				a.page
					.locator(
						'[data-testid="secret-detail-share-list"] [data-testid="share-row-target"]',
					)
					.filter({ hasText: carol.uid }),
			).toHaveCount(1, { timeout: 30_000 })

			// Bob hears that the owner approved.
			await expect
				.poll(
					async () =>
						(await notificationsOf(b.page)).some(
							(n) =>
								n.message
								=== `Your share request for "${name}" was approved.`,
						),
					{ timeout: 30_000 },
				)
				.toBe(true)

			// owner-denies-share-request: Bob asks for Dave; the owner denies.
			await requestShare(b.page, bobCopy, bob, dave.uid)
			const second = await approvalLink(a.page, dave.uid)
			await openApproval(a.page, owner, second)
			await expect(
				view.locator('[data-testid="share-approval-question"]'),
			).toContainText(dave.uid, { timeout: 30_000 })
			await view.locator('[data-testid="share-approval-deny"]').click()
			await expect(
				view.locator('[data-testid="share-approval-outcome"]'),
			).toBeVisible({ timeout: 30_000 })
			await expect(
				view.locator('[data-testid="share-approval-deny"]'),
			).toHaveCount(0)

			// No share was made for Dave, and Bob hears the denial.
			const daveList = await api(d.page, 'GET', '/secrets?limit=100')
			expect(daveList.status).toBe(200)
			expect((daveList.body.items as Array<{ name?: string }>).length).toBe(0)
			await openDetail(a.page, sourceId, owner)
			await expect(
				a.page.locator(
					'[data-testid="secret-detail-share-list"] [data-testid="share-row-target"]',
				),
			).toHaveCount(2, { timeout: 30_000 })
			await expect(
				a.page
					.locator(
						'[data-testid="secret-detail-share-list"] [data-testid="share-row-target"]',
					)
					.filter({ hasText: dave.uid }),
			).toHaveCount(0)
			await expect
				.poll(
					async () =>
						(await notificationsOf(b.page)).some(
							(n) =>
								n.message
								=== `Your share request for "${name}" was denied.`,
						),
					{ timeout: 30_000 },
				)
				.toBe(true)

			await a.context.close()
			await b.context.close()
			await c.context.close()
			await d.context.close()
		} finally {
			await deleteUsers(admin, [owner, bob, carol, dave])
		}
	})
})

/**
 * Ask the owner, from a received copy's sidebar, to share it with someone.
 *
 * @param page The recipient's page.
 * @param copyId The recipient's copy.
 * @param user The recipient.
 * @param target Whom the request is for.
 */
async function requestShare(
	page: Page,
	copyId: string,
	user: VaultUser,
	target: string,
): Promise<void> {
	await openDetail(page, copyId, user)
	await page.locator('[data-testid="secret-detail-share-request-open"]').click()
	// The sidebar names the form secret-detail-share-request.
	const form = page.locator('[data-testid="secret-detail-share-request"]')
	await expect(form).toBeVisible()
	await form.locator('[data-testid="share-request-form-target"]').fill(target)
	await form.locator('[data-testid="share-request-form-submit"]').click()
	await expect(form).toHaveCount(0, { timeout: 30_000 })
	await expect(
		page.locator('[data-testid="secret-detail-share-request-sent"]'),
	).toContainText(target)
}

/** The signed-in user's Nextcloud notifications. */
async function notificationsOf(page: Page): Promise<
	Array<{
		app: string
		subject: string
		message: string
		actions: Array<{ label: string; link: string; type: string }>
	}>
> {
	return await page.evaluate(async () => {
		const res = await fetch(
			'/ocs/v2.php/apps/notifications/api/v2/notifications?format=json',
			{
				headers: { 'OCS-APIREQUEST': 'true', Accept: 'application/json' },
			},
		)
		const body = await res.json()
		return body?.ocs?.data ?? []
	})
}

/**
 * The Approve link of the owner's share-request notification for one target.
 *
 * @param page The owner's page.
 * @param target The user the request is for.
 * @return The link the notification's Approve action opens.
 */
async function approvalLink(page: Page, target: string): Promise<string> {
	let link = ''
	await expect
		.poll(
			async () => {
				const found = (await notificationsOf(page)).find(
					(n) =>
						n.app === 'keepiq'
						&& n.actions?.some(
							(x) =>
								x.link?.includes('approvals/share-request')
								&& x.link.includes(encodeURIComponent(target)),
						),
				)
				link =
					found?.actions.find((x) =>
						x.link.includes('approvals/share-request'),
					)?.link ?? ''
				return link
			},
			{ timeout: 30_000 },
		)
		.not.toBe('')
	return link
}

/**
 * Open the page a notification's Approve action links to, in the owner's
 * unlocked vault: approving encrypts the copy in this tab.
 *
 * @param page The owner's page.
 * @param user The owner.
 * @param link The notification's Approve link.
 */
async function openApproval(
	page: Page,
	user: VaultUser,
	link: string,
): Promise<void> {
	const route = link.replace(/^.*\/apps\/keepiq\//, '')
	expect(route).toMatch(/^approvals\/share-request\?/)
	await unlockAs(page, user)
	await gotoVaultRoute(page, route)
}
