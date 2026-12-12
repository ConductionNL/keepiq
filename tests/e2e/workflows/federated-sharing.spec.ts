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
import type { Browser, BrowserContext, Page } from '@playwright/test'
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
	unlockAs,
} from './_vault-users.ts'
import {
	DEV_MASTER_PASSWORD,
	gotoVaultRoute,
	openVault,
} from './_workflow-helpers.ts'

const HERE = (process.env.PLAYWRIGHT_BASE_URL ?? process.env.BASE_URL ?? '').replace(
	/\/+$/,
	'',
)
const PARTNER = (process.env.KEEPIQ_PARTNER_URL ?? '').replace(/\/+$/, '')
const ADMIN_SETTINGS = '/index.php/settings/admin/keepiq'
const ADMIN: VaultUser = {
	uid: process.env.NC_ADMIN_USER ?? 'admin',
	password: process.env.NC_ADMIN_PASS ?? 'admin',
	masterPassword: DEV_MASTER_PASSWORD,
}

/** host[:port] of a base URL, as a cloud id carries it. */
function hostOf(base: string): string {
	return new URL(base).host
}

/**
 * The cloud id of a user on an instance. Nextcloud resolves a cloud id
 * without a scheme to https, so a partner served over plain http (a local
 * test pair) has to be named with its scheme.
 */
function cloudIdOf(uid: string, base: string): string {
	return base.startsWith('http://') ? `${uid}@${base}` : `${uid}@${hostOf(base)}`
}

/**
 * Sign a user in on one of the two instances in a fresh context.
 *
 * @param browser The browser
 * @param baseURL The instance
 * @param user Who
 */
async function login(
	browser: Browser,
	baseURL: string,
	user: VaultUser,
): Promise<{ context: BrowserContext; page: Page }> {
	const context = await browser.newContext({
		baseURL,
		storageState: { cookies: [], origins: [] },
		viewport: { width: 1600, height: 1000 },
	})
	// The first-visit support dialog and walkthrough would sit over the app.
	await context.addInitScript(() => {
		try {
			window.localStorage.setItem('cn-support-dialog-shown:keepiq', '1')
			window.localStorage.setItem('cn-walkthrough-seen:keepiq', '999.0.0')
		} catch {
			// storage off: the dialogs then show, and the test sees them
		}
	})
	const page = await context.newPage()
	await page.goto('/index.php/login', { waitUntil: 'domcontentloaded' })
	await page.locator('input[name="user"]').fill(user.uid)
	await page.locator('input[name="password"]').fill(user.password)
	await page.locator('form[name="login"] button[type="submit"]').click()
	await expect(page).not.toHaveURL(/\/login(\?|$|\/)/, { timeout: 40_000 })
	return { context, page }
}

/** Open the admin page with its partner section loaded. */
async function openPartners(page: Page): Promise<void> {
	await page.goto(ADMIN_SETTINGS, { waitUntil: 'domcontentloaded' })
	await expect(page.getByTestId('federation-own-fingerprint')).toBeVisible({
		timeout: 30_000,
	})
}

/** The instance's own root fingerprint as its admin page shows it. */
async function ownFingerprint(page: Page): Promise<string> {
	await openPartners(page)
	return (await page.getByTestId('federation-own-fingerprint').innerText()).trim()
}

/** The partner row for a base URL on the open admin page. */
function partnerRow(page: Page, base: string) {
	return page.getByTestId('federation-partner').filter({ hasText: base })
}

/**
 * Add a partner through the admin page: Check partner, tick the comparison,
 * keep both directions on, Add partner.
 *
 * @param page Admin page on the instance that adds
 * @param base The partner's base URL
 */
async function addPartner(page: Page, base: string): Promise<string> {
	await openPartners(page)
	await page.getByLabel('Partner address').fill(base)
	await page.getByTestId('federation-check').click()
	const preview = page.getByTestId('federation-preview')
	await expect(preview).toBeVisible({ timeout: 30_000 })
	const shown = (await preview.locator('code').innerText()).trim()
	await expect(page.getByTestId('federation-add')).toBeDisabled()
	await preview
		.getByText("I compared this fingerprint with the partner's administrator")
		.click()
	await expect(page.getByTestId('federation-add')).toBeEnabled()
	await page.getByTestId('federation-add').click()
	await expect(partnerRow(page, base)).toBeVisible({ timeout: 30_000 })
	return shown
}

/** Remove every partner of an instance through its own API (cleanup only). */
async function removeAllPartners(page: Page): Promise<void> {
	const list = await api(page, 'GET', '/federation/partners')
	const rows = Array.isArray(list.body) ? list.body : (list.body?.partners ?? [])
	for (const row of rows as Array<{ id: number }>) {
		await api(page, 'DELETE', `/federation/partners/${row.id}`)
	}
}

/**
 * Open the vault's list inside the unlocked app. A reload would drop the
 * session key and lock the vault, so this moves the router in place.
 */
async function openList(page: Page): Promise<void> {
	// Leaving and re-entering the list makes it fetch again.
	await gotoVaultRoute(page, 'password-health')
	await openVault(page)
}

/** Open a secret's detail by its name in the list. */
async function openSecret(page: Page, name: string): Promise<void> {
	await openList(page)
	const row = page.locator('.secret-list-item').filter({ hasText: name }).first()
	await expect(row).toBeVisible({ timeout: 30_000 })
	await row.click()
	await expect(page.getByTestId('secret-detail-share')).toBeVisible({
		timeout: 20_000,
	})
}

/** Open the share dialog of a secret. */
async function openShareDialog(page: Page, name: string): Promise<void> {
	await openSecret(page, name)
	await page
		.getByTestId('secret-detail-share')
		.evaluate((el: HTMLElement) => el.click())
	await expect(page.locator('.share-dialog')).toBeVisible({ timeout: 15_000 })
}

/** Store a login secret in the unlocked vault; returns its id. */
async function storeLogin(
	page: Page,
	name: string,
	password: string,
): Promise<string> {
	await openList(page)
	const types = await api(page, 'GET', '/secret-types')
	const login = (types.body as Array<{ id: string; name: string }>).find(
		(t) => t.name === 'login',
	)
	expect(login, 'the login secret type').toBeTruthy()
	return withStore<string>(
		page,
		'secret',
		`async (store, data) => {
			const created = await store.createSecret({ name: data.name, key: data.value, login: 'alice', typeId: data.typeId })
			return created.id
		}`,
		{ name, value: password, typeId: login?.id },
	)
}

/** The incoming row on Bob's "Incoming from other organisations" page. */
async function openIncoming(page: Page): Promise<void> {
	await gotoVaultRoute(page, 'incoming')
	await expect(page.getByTestId('incoming-shares-view')).toBeVisible({
		timeout: 30_000,
	})
}

/** Open a row's detail view by id, inside the unlocked app. */
async function openDetail(page: Page, id: string): Promise<void> {
	await openList(page)
	await gotoVaultRoute(page, `secrets/${id}`)
	await expect(page.locator('.secret-detail__card')).toBeVisible({
		timeout: 30_000,
	})
}

/** Reveal the password on an open detail view and return what it shows. */
async function shownPassword(page: Page): Promise<string> {
	await page
		.locator('.secret-detail button[aria-label="Show"]')
		.first()
		.evaluate((el: HTMLElement) => el.click())
	const field = page.locator('.secret-detail .keepiq-password-field input').first()
	await expect(field).not.toHaveValue('', { timeout: 15_000 })
	return field.inputValue()
}

/** Open the edit dialog of a row. */
async function openEdit(page: Page, id: string): Promise<void> {
	await openDetail(page, id)
	await page
		.getByTestId('secret-detail-edit')
		.evaluate((el: HTMLElement) => el.click())
	await expect(page.locator('.secret-form')).toBeVisible({ timeout: 20_000 })
	await expect(
		page.locator('.secret-form input[type="password"]').first(),
	).not.toHaveValue('', {
		timeout: 20_000,
	})
}

/** Press Save in the open edit dialog and wait for it to close. */
async function saveEdit(page: Page): Promise<void> {
	const save = page.getByRole('button', { name: 'Save', exact: true })
	await expect(save).toBeEnabled()
	await save.evaluate((el: HTMLElement) => el.click())
	await expect(page.locator('.secret-form')).toHaveCount(0, { timeout: 60_000 })
}

/** Bob's rows with this name, as his server lists them. */
async function rowsNamed(
	page: Page,
	name: string,
): Promise<Array<Record<string, any>>> {
	const list = await api(page, 'GET', '/secrets?limit=200')
	const rows = Array.isArray(list.body) ? list.body : (list.body?.items ?? [])
	return (rows as Array<Record<string, any>>).filter((r) => r.name === name)
}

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
