/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Federated sharing between two Keepiq instances, driven in the browser on
 * both sides (openspec/specs/federated-sharing/spec.md).
 *
 * WHAT THIS NEEDS
 * ---------------
 * Two Nextclouds with Keepiq: the one under test (PLAYWRIGHT_BASE_URL, "here",
 * Alice's) and a partner (KEEPIQ_PARTNER_URL, Bob's). Both with
 * `allow_local_remote_servers` on, so a partner may be an http URL, and both
 * provisioned by tests/e2e/ci-seed.sh (admin vault with the dev master
 * password). Without KEEPIQ_PARTNER_URL the whole file is skipped: one
 * Nextcloud cannot federate with itself.
 *
 *   PLAYWRIGHT_BASE_URL=http://localhost:8095 \
 *   KEEPIQ_PARTNER_URL=http://localhost:8096 \
 *   npx playwright test --config tests/e2e/playwright.config.ts \
 *     tests/e2e/workflows/federated-sharing.spec.ts
 *
 * Nextcloud's OCM endpoint rate-limits anonymous share posts per address (a
 * handful an hour), so rerunning this file many times in a row against the
 * same pair ends in a 429 ("The other organisation did not answer") until the
 * window passes or `oc_ratelimit_entries` on the partner is emptied.
 *
 * The file is serial: the partner pair, Alice and Bob are set up once and the
 * scenarios follow one share through its life. afterAll removes both partner
 * records and the users again, so a rerun starts from "no partner".
 */
import type { BrowserContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	addPartner,
	ADMIN,
	cloudIdOf,
	HERE,
	hostOf,
	login,
	openDetail,
	openEdit,
	openIncoming,
	openList,
	openPartners,
	openShareDialog,
	ownFingerprint,
	PARTNER,
	partnerRow,
	removeAllPartners,
	rowsNamed,
	saveEdit,
	shownPassword,
	storeLogin,
} from './_federation.ts'
import { readSecretValue } from './_vault-actions.ts'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	unlockAs,
} from './_vault-users.ts'

test.describe.configure({ mode: 'serial' })

test.describe('federated sharing between two Keepiq instances', () => {
	test.skip(
		PARTNER === '' || HERE === '',
		'needs KEEPIQ_PARTNER_URL: a second Keepiq to federate with',
	)
	test.setTimeout(180_000)

	const alice = newVaultUser('fedalice')
	const bob = newVaultUser('fedbob')
	const carol = newVaultUser('fedcarol')
	const secretName = `Partner portal ${Date.now().toString(36)}`
	let here: { context: BrowserContext; page: Page }
	let there: { context: BrowserContext; page: Page }
	let aliceSide: { context: BrowserContext; page: Page }
	let bobSide: { context: BrowserContext; page: Page }
	let secretId = ''
	let bobCopyId = ''
	let bobCloudId = ''
	let carolCloudId = ''

	test.beforeAll(async ({ browser }) => {
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await createUsers(apiHere, [alice])
		await createUsers(apiThere, [bob, carol])
		await apiHere.dispose()
		await apiThere.dispose()
		bobCloudId = cloudIdOf(bob.uid, PARTNER)
		carolCloudId = cloudIdOf(carol.uid, PARTNER)

		here = await login(browser, HERE, ADMIN)
		there = await login(browser, PARTNER, ADMIN)
		await openPartners(here.page)
		await removeAllPartners(here.page)
		await openPartners(there.page)
		await removeAllPartners(there.page)

		aliceSide = await login(browser, HERE, alice)
		await setUpVault(aliceSide.page, alice)
		bobSide = await login(browser, PARTNER, bob)
		await setUpVault(bobSide.page, bob)
		const carolSide = await login(browser, PARTNER, carol)
		await setUpVault(carolSide.page, carol)
		await carolSide.context.close()
	})

	test.afterAll(async () => {
		for (const side of [here, there]) {
			if (side) {
				await openPartners(side.page).catch(() => undefined)
				await removeAllPartners(side.page).catch(() => undefined)
			}
		}

		for (const side of [here, there, aliceSide, bobSide]) {
			await side?.context.close().catch(() => undefined)
		}
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await deleteUsers(apiHere, [alice])
		await deleteUsers(apiThere, [bob, carol])
		await apiHere.dispose()
		await apiThere.dispose()
	})

	test('with no partner the share dialog offers no recipient at another organisation', async () => {
		// @e2e federated-sharing::no-partner-no-federation
		secretId = await storeLogin(aliceSide.page, secretName, 'first-Pa55word!')
		await openShareDialog(aliceSide.page, secretName)
		// The dialog itself is there (user and link sharing) ...
		await expect(aliceSide.page.locator('.share-dialog')).toContainText(/link/i)
		// ... but nothing to share to another organisation.
		await expect(aliceSide.page.getByTestId('federated-share-form')).toHaveCount(
			0,
		)
	})

	test('an administrator adds the partner after comparing its root fingerprint', async () => {
		// @e2e federated-sharing::administrator-adds-a-partner
		const partnerFingerprint = await ownFingerprint(there.page)
		const shown = await addPartner(here.page, PARTNER)
		// What the preview showed is the fingerprint the partner publishes.
		expect(shown).toBe(partnerFingerprint)
		// Stored, after a reload, with that fingerprint and both directions on.
		await openPartners(here.page)
		const row = partnerRow(here.page, PARTNER)
		await expect(row).toBeVisible()
		await expect(row.locator('code').first()).toHaveText(partnerFingerprint)
		const switches = row.locator('input[type="checkbox"]')
		await expect(switches.nth(0)).toBeChecked()
		await expect(switches.nth(1)).toBeChecked()

		// The partner adds us back, the same way.
		await addPartner(there.page, HERE)
	})

	test('re-pin on a partner that still publishes the pinned root offers nothing to confirm', async () => {
		// @e2e federated-sharing::nothing-to-re-pin
		await openPartners(here.page)
		const row = partnerRow(here.page, PARTNER)
		await row.getByTestId('federation-repin').click()
		const preview = here.page.getByTestId('federation-repin-preview')
		await expect(preview).toBeVisible({ timeout: 30_000 })
		await expect(
			preview.getByTestId('federation-repin-unchanged'),
		).toContainText(/still publishes the pinned root/)
		await expect(preview.getByTestId('federation-repin-confirm')).toHaveCount(0)
		await expect(preview.getByTestId('federation-repin-warning')).toHaveCount(0)
	})

	test('a user who has not opted in cannot be found from the partner', async () => {
		// @e2e federated-sharing::opted-out-user-cannot-be-found
		// Carol never turned on "Receive secrets from other organisations".
		await openShareDialog(aliceSide.page, secretName)
		const form = aliceSide.page.getByTestId('federated-share-form')
		await expect(form).toBeVisible({ timeout: 20_000 })
		await form
			.getByLabel('Their account at the other organisation')
			.fill(carolCloudId)
		await form.getByTestId('federated-share-check').click()
		await expect(form.getByTestId('federated-share-error')).toBeVisible({
			timeout: 30_000,
		})
		await expect(form.getByTestId('federated-share-verified')).toHaveCount(0)
	})

	test('the owner sees the verified fingerprint of a partner user before sharing', async () => {
		// @e2e federated-sharing::a-verified-remote-certificate
		// Bob opts in under his personal settings.
		await unlockAs(bobSide.page, bob)
		const toggle = bobSide.page.getByTestId('federation-receive-toggle')
		await bobSide.page
			.getByTestId('cn-nav-entry-UserSettings')
			.locator('a, button')
			.first()
			.evaluate((el: HTMLElement) => el.click())
		await expect(toggle).toBeAttached({ timeout: 20_000 })
		await toggle.evaluate((el: HTMLInputElement) => {
			if (!el.checked) {
				el.click()
			}
		})
		await expect(toggle).toBeChecked()
		await bobSide.page.keyboard.press('Escape')
		await expect(bobSide.page.locator('.app-settings.modal-mask')).toHaveCount(
			0,
			{ timeout: 10_000 },
		)
		const saved = await api(bobSide.page, 'GET', '/../settings/user')
		expect(['1', true]).toContain(saved.body?.federation_receive)

		await openShareDialog(aliceSide.page, secretName)
		const form = aliceSide.page.getByTestId('federated-share-form')
		await form
			.getByLabel('Their account at the other organisation')
			.fill(bobCloudId)
		await form.getByTestId('federated-share-check').click()
		const verified = form.getByTestId('federated-share-verified')
		await expect(verified).toBeVisible({ timeout: 30_000 })
		await expect(verified).toContainText(bob.uid)
		await expect(form.getByTestId('federated-share-fingerprint')).toHaveText(
			/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/i,
		)
		await expect(form.getByTestId('federated-share-error')).toHaveCount(0)
	})
	test('Bob accepts the share and his browser decrypts a read-only copy from Alice', async () => {
		// @e2e federated-sharing::bob-accepts-a-shared-login
		// Alice shares to Bob (the form is still open with Bob verified).
		const form = aliceSide.page.getByTestId('federated-share-form')
		await form.getByTestId('federated-share-submit').click()
		// Sharing with someone new asks for the master password (keepiq#818).
		const prompt = aliceSide.page.getByTestId('key-proof-prompt')
		await expect(prompt).toBeVisible({ timeout: 30_000 })
		await prompt.getByLabel('Your master password').fill(alice.masterPassword)
		await aliceSide.page.getByTestId('key-proof-prompt-confirm').click()
		await expect(form.getByTestId('federated-share-done')).toContainText(
			bob.uid,
			{
				timeout: 60_000,
			},
		)
		await expect(form.getByTestId('federated-share-list')).toContainText(bob.uid)

		// Bob finds it under "Incoming from other organisations", pending.
		await openIncoming(bobSide.page)
		const incoming = bobSide.page
			.locator('[data-testid^="incoming-share-"]')
			.filter({ hasText: secretName })
		await expect(incoming).toHaveCount(1, { timeout: 60_000 })
		await expect(incoming).toContainText(`${alice.uid}@`)
		await expect(incoming).toContainText(hostOf(HERE))
		await incoming.getByTestId('incoming-share-accept').click()
		await expect(incoming.getByTestId('incoming-share-open')).toBeVisible({
			timeout: 60_000,
		})

		// The copy is in Bob's vault and his own key decrypts it.
		await expect
			.poll(async () => (await rowsNamed(bobSide.page, secretName)).length, {
				timeout: 30_000,
			})
			.toBe(1)
		bobCopyId = (await rowsNamed(bobSide.page, secretName))[0].id
		expect(await readSecretValue(bobSide.page, bobCopyId)).toBe(
			'first-Pa55word!',
		)
		await openDetail(bobSide.page, bobCopyId)
		expect(await shownPassword(bobSide.page)).toBe('first-Pa55word!')
		// Read-only: no edit and no share on Bob's copy.
		await expect(bobSide.page.getByTestId('secret-detail-edit')).toHaveCount(0)
		await expect(bobSide.page.getByTestId('secret-detail-share')).toHaveCount(0)
	})

	test("a password Alice changes reaches Bob's copy", async () => {
		// @e2e federated-sharing::a-password-change-reaches-bob
		await openEdit(aliceSide.page, secretId)
		await aliceSide.page
			.locator('.secret-form input[type="password"]')
			.first()
			.fill('second-Pa55word!', { force: true })
		await saveEdit(aliceSide.page)

		await expect
			.poll(async () => readSecretValue(bobSide.page, bobCopyId), {
				timeout: 60_000,
			})
			.toBe('second-Pa55word!')
		await openDetail(bobSide.page, bobCopyId)
		expect(await shownPassword(bobSide.page)).toBe('second-Pa55word!')
	})

	test("a new name Alice gives the secret reaches Bob's copy", async () => {
		// @e2e federated-sharing::a-new-name-reaches-bob
		const renamed = `${secretName} renamed`
		await openEdit(aliceSide.page, secretId)
		await aliceSide.page
			.locator('.secret-form')
			.getByLabel('Name', { exact: true })
			.fill(renamed, { force: true })
		await saveEdit(aliceSide.page)

		await expect
			.poll(async () => (await rowsNamed(bobSide.page, renamed)).length, {
				timeout: 60_000,
			})
			.toBe(1)
		await openDetail(bobSide.page, bobCopyId)
		await expect(bobSide.page.locator('.secret-detail').first()).toContainText(
			renamed,
		)
		// The value did not change with the name.
		expect(await readSecretValue(bobSide.page, bobCopyId)).toBe(
			'second-Pa55word!',
		)
	})

	test("when Alice revokes the share Bob's copy is removed", async () => {
		// @e2e federated-sharing::revocation-removes-bobs-copy
		await openShareDialog(aliceSide.page, `${secretName} renamed`)
		const list = aliceSide.page.getByTestId('federated-share-list')
		await expect(list).toContainText(bob.uid, { timeout: 20_000 })
		await list.getByTestId('federated-share-revoke').first().click()
		// The revoked share leaves Alice's list of active partner shares.
		await expect(
			aliceSide.page.getByTestId('federated-share-form').getByText(bob.uid),
		).toHaveCount(0, { timeout: 60_000 })

		await expect
			.poll(
				async () =>
					(await rowsNamed(bobSide.page, `${secretName} renamed`)).length,
				{
					timeout: 60_000,
				},
			)
			.toBe(0)
		await openList(bobSide.page)
		await expect(
			bobSide.page
				.locator('.secret-list-item')
				.filter({ hasText: `${secretName} renamed` }),
		).toHaveCount(0)
	})
})
