/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Shared steps for the federated-sharing e2e files: two Nextclouds with
 * Keepiq, the one under test (PLAYWRIGHT_BASE_URL, "here", Alice's) and a
 * partner (KEEPIQ_PARTNER_URL, Bob's). See the header of
 * federated-sharing.spec.ts for what the pair needs.
 */
import type { Browser, BrowserContext, Page } from '@playwright/test'
import type { VaultUser } from './_vault-users.ts'

import { expect } from '@playwright/test'
import { readSecretValue, withStore } from './_vault-actions.ts'
import { api, unlockAs } from './_vault-users.ts'
import {
	DEV_MASTER_PASSWORD,
	gotoVaultRoute,
	openVault,
	setupWizardDismissedKey,
} from './_workflow-helpers.ts'

export const HERE = (
	process.env.PLAYWRIGHT_BASE_URL
	?? process.env.BASE_URL
	?? ''
).replace(/\/+$/, '')
export const PARTNER = (process.env.KEEPIQ_PARTNER_URL ?? '').replace(/\/+$/, '')
export const ADMIN_SETTINGS = '/index.php/settings/admin/keepiq'
export const ADMIN: VaultUser = {
	uid: process.env.NC_ADMIN_USER ?? 'admin',
	password: process.env.NC_ADMIN_PASS ?? 'admin',
	masterPassword: DEV_MASTER_PASSWORD,
}

/** host[:port] of a base URL, as a cloud id carries it. */
export function hostOf(base: string): string {
	return new URL(base).host
}

/**
 * The cloud id of a user on an instance. Nextcloud resolves a cloud id
 * without a scheme to https, so a partner served over plain http (a local
 * test pair) has to be named with its scheme.
 */
export function cloudIdOf(uid: string, base: string): string {
	return base.startsWith('http://') ? `${uid}@${base}` : `${uid}@${hostOf(base)}`
}

/**
 * Sign a user in on one of the two instances in a fresh context.
 *
 * @param browser The browser
 * @param baseURL The instance
 * @param user Who
 */
export async function login(
	browser: Browser,
	baseURL: string,
	user: VaultUser,
): Promise<{ context: BrowserContext; page: Page }> {
	const context = await browser.newContext({
		baseURL,
		storageState: { cookies: [], origins: [] },
		viewport: { width: 1600, height: 1000 },
	})
	// The first-visit support dialog, walkthrough and setup wizard would sit
	// over the app.
	await context.addInitScript((setupKey: string) => {
		try {
			window.localStorage.setItem('cn-support-dialog-shown:keepiq', '1')
			window.localStorage.setItem('cn-walkthrough-seen:keepiq', '999.0.0')
			window.localStorage.setItem(setupKey, '1')
		} catch {
			// storage off: the dialogs then show, and the test sees them
		}
	}, setupWizardDismissedKey())
	const page = await context.newPage()
	await page.goto('/index.php/login', { waitUntil: 'domcontentloaded' })
	await page.locator('input[name="user"]').fill(user.uid)
	await page.locator('input[name="password"]').fill(user.password)
	await page.locator('form[name="login"] button[type="submit"]').click()
	await expect(page).not.toHaveURL(/\/login(\?|$|\/)/, { timeout: 40_000 })
	return { context, page }
}

/** Open the admin page with its partner section loaded. */
export async function openPartners(page: Page): Promise<void> {
	await page.goto(ADMIN_SETTINGS, { waitUntil: 'domcontentloaded' })
	await expect(page.getByTestId('federation-own-fingerprint')).toBeVisible({
		timeout: 30_000,
	})
}

/** The instance's own root fingerprint as its admin page shows it. */
export async function ownFingerprint(page: Page): Promise<string> {
	await openPartners(page)
	return (await page.getByTestId('federation-own-fingerprint').innerText()).trim()
}

/** The partner row for a base URL on the open admin page. */
export function partnerRow(page: Page, base: string) {
	return page.getByTestId('federation-partner').filter({ hasText: base })
}

/**
 * Add a partner through the admin page: Check partner, tick the comparison,
 * keep both directions on, Add partner.
 *
 * @param page Admin page on the instance that adds
 * @param base The partner's base URL
 */
export async function addPartner(page: Page, base: string): Promise<string> {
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
export async function removeAllPartners(page: Page): Promise<void> {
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
export async function openList(page: Page): Promise<void> {
	// Leaving and re-entering the list makes it fetch again.
	await gotoVaultRoute(page, 'password-health')
	await openVault(page)
}

/** Open a secret's detail by its name in the list. */
export async function openSecret(page: Page, name: string): Promise<void> {
	await openList(page)
	const row = page.locator('.secret-list-item').filter({ hasText: name }).first()
	await expect(row).toBeVisible({ timeout: 30_000 })
	await row.click()
	await expect(page.getByTestId('secret-detail-share')).toBeVisible({
		timeout: 20_000,
	})
}

/** Open the share dialog of a secret. */
export async function openShareDialog(page: Page, name: string): Promise<void> {
	await openSecret(page, name)
	await page
		.getByTestId('secret-detail-share')
		.evaluate((el: HTMLElement) => el.click())
	await expect(page.locator('.share-dialog')).toBeVisible({ timeout: 15_000 })
}

/** Store a login secret in the unlocked vault; returns its id. */
export async function storeLogin(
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
export async function openIncoming(page: Page): Promise<void> {
	await gotoVaultRoute(page, 'incoming')
	await expect(
		page.getByText('Incoming from other organisations', { exact: true }).first(),
	).toBeVisible({ timeout: 30_000 })
}

/** Open a row's detail view by id, inside the unlocked app. */
export async function openDetail(page: Page, id: string): Promise<void> {
	await openList(page)
	await gotoVaultRoute(page, `secrets/${id}`)
	await expect(page.locator('.secret-detail__card')).toBeVisible({
		timeout: 30_000,
	})
}

/** Reveal the password on an open detail view and return what it shows. */
export async function shownPassword(page: Page): Promise<string> {
	await page
		.locator('.secret-detail button[aria-label="Show"]')
		.first()
		.evaluate((el: HTMLElement) => el.click())
	const field = page.locator('.secret-detail .keepiq-password-field input').first()
	await expect(field).not.toHaveValue('', { timeout: 15_000 })
	return field.inputValue()
}

/** Open the edit dialog of a row. */
export async function openEdit(page: Page, id: string): Promise<void> {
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
export async function saveEdit(page: Page): Promise<void> {
	const save = page.getByRole('button', { name: 'Save', exact: true })
	await expect(save).toBeEnabled()
	await save.evaluate((el: HTMLElement) => el.click())
	await expect(page.locator('.secret-form')).toHaveCount(0, { timeout: 60_000 })
}

/** Bob's rows with this name, as his server lists them. */
export async function rowsNamed(
	page: Page,
	name: string,
): Promise<Array<Record<string, any>>> {
	const list = await api(page, 'GET', '/secrets?limit=200')
	const rows = Array.isArray(list.body) ? list.body : (list.body?.items ?? [])
	return (rows as Array<Record<string, any>>).filter((r) => r.name === name)
}

/**
 * Turn on "Receive secrets from other organisations" in the user's own
 * settings dialog, in the unlocked app.
 *
 * @param page The user's page
 * @param user Who
 */
export async function optInToReceive(page: Page, user: VaultUser): Promise<void> {
	await unlockAs(page, user)
	const toggle = page.getByTestId('federation-receive-toggle')
	await page
		.getByTestId('cn-nav-entry-UserSettings')
		.locator('a, button')
		.first()
		.evaluate((el: HTMLElement) => el.click())
	await expect(toggle).toBeAttached({ timeout: 20_000 })
	// The section reads the saved value after it renders; a click before that
	// is overwritten, so click until the switch stays on.
	await expect
		.poll(
			async () => {
				const on = await toggle.evaluate((el: HTMLInputElement) => {
					if (!el.checked) {
						el.click()
					}
					return el.checked
				})
				await page.waitForTimeout(500)
				return on && (await toggle.isChecked())
			},
			{ timeout: 20_000 },
		)
		.toBe(true)
	await page.keyboard.press('Escape')
	await expect(page.locator('.app-settings.modal-mask')).toHaveCount(0, {
		timeout: 10_000,
	})
	await expect
		.poll(
			async () =>
				String(
					(await api(page, 'GET', '/../settings/user')).body
						?.federation_receive,
				),
			{ timeout: 15_000 },
		)
		.toMatch(/^(1|true)$/)
}

/**
 * Share a secret with a partner user through the share dialog: check the
 * account, Share, confirm with the master password when asked.
 *
 * @param page The owner's page
 * @param name The secret's name
 * @param cloudId The recipient's cloud id
 * @param masterPassword The owner's master password
 */
export async function shareWithPartnerUser(
	page: Page,
	name: string,
	cloudId: string,
	masterPassword: string,
): Promise<void> {
	await openShareDialog(page, name)
	const form = page.getByTestId('federated-share-form')
	await expect(form).toBeVisible({ timeout: 20_000 })
	await form.getByLabel('Their account at the other organisation').fill(cloudId)
	await form.getByTestId('federated-share-check').click()
	await expect(form.getByTestId('federated-share-verified')).toBeVisible({
		timeout: 30_000,
	})
	await form.getByTestId('federated-share-submit').click()
	const prompt = page.getByTestId('key-proof-prompt')
	const done = form.getByTestId('federated-share-done')
	await expect(prompt.or(done)).toBeVisible({ timeout: 30_000 })
	if (await prompt.isVisible()) {
		await prompt.getByLabel('Your master password').fill(masterPassword)
		await page.getByTestId('key-proof-prompt-confirm').click()
	}
	await expect(done).toBeVisible({ timeout: 60_000 })
}

/** The row for a secret on the recipient's "Incoming from other organisations" page. */
export async function incomingRow(page: Page, name: string) {
	// Leaving and re-entering the page makes it fetch again.
	await gotoVaultRoute(page, 'password-health')
	await openIncoming(page)
	const row = page
		.locator('[data-testid^="incoming-share-"]')
		.filter({ hasText: name })
	await expect(row).toHaveCount(1, { timeout: 60_000 })
	return row
}

/**
 * The owner's partner-share row for a recipient in the open share dialog.
 *
 * @param page The owner's page, share dialog open
 * @param uid The recipient's user id
 */
export function partnerShareRow(page: Page, uid: string) {
	return page
		.getByTestId('federated-share-list')
		.locator('[data-testid^="federated-share-row-"]')
		.filter({ hasText: uid })
}

export type Side = { context: BrowserContext; page: Page }

export const DECLINED = /Declined: they removed their copy/
export const SUSPENDED = /Stopped: their organisation could not be reached/

/** Change the password of an owner's secret through the edit dialog. */
export async function typeNewPassword(
	page: Page,
	id: string,
	value: string,
): Promise<void> {
	await openEdit(page, id)
	await page
		.locator('.secret-form input[type="password"]')
		.first()
		.fill(value, { force: true })
}

/** Delete a secret from its detail sidebar (it goes to the trash). */
export async function deleteFromDetail(page: Page, id: string): Promise<void> {
	await openDetail(page, id)
	await page.getByTestId('secret-detail-more').locator('button').first().click()
	await page.getByTestId('secret-detail-delete').locator('button').click()
	const dialog = page.getByTestId('secret-delete-dialog')
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByTestId('secret-delete-confirm').click()
	await expect(dialog).toHaveCount(0, { timeout: 30_000 })
}

/**
 * Run Restore or Delete for good on one row of the trash, through the
 * selection strip and its confirmation dialog. Leaves the dialog open on its
 * result so the caller can read what it says.
 */
export async function runOnTrashed(
	page: Page,
	name: string,
	action: 'restore' | 'purge',
): Promise<void> {
	await gotoVaultRoute(page, 'password-health')
	await gotoVaultRoute(page, 'trash')
	const row = page.locator('.secret-list-item').filter({ hasText: name }).first()
	await expect(row).toBeVisible({ timeout: 30_000 })
	const box = page.getByRole('checkbox', { name: `Select ${name}`, exact: true })
	await box.evaluate((el: HTMLInputElement) => el.click())
	await expect(box).toBeChecked()
	await page.getByTestId(`bulk-open-${action}`).click()
	const dialog = page.getByTestId('bulk-state-dialog')
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByTestId('bulk-state-run').click()
	await expect(dialog.getByTestId('bulk-state-run')).toHaveCount(0, {
		timeout: 60_000,
	})
}

/** Close the bulk dialog left open by runOnTrashed. */
export async function closeBulkDialog(page: Page): Promise<void> {
	await page.getByTestId('bulk-state-close').click()
	await expect(page.getByTestId('bulk-state-dialog')).toHaveCount(0, {
		timeout: 15_000,
	})
}

/** Turn a partner's outbound switch on the open admin page on or off. */
export async function setOutbound(
	page: Page,
	base: string,
	on: boolean,
): Promise<void> {
	await openPartners(page)
	const box = partnerRow(page, base).locator('input[type="checkbox"]').nth(0)
	if ((await box.isChecked()) !== on) {
		const saved = page.waitForResponse(
			(r) =>
				r.url().includes('/federation/partners/')
				&& r.request().method() !== 'GET',
		)
		await box.evaluate((el: HTMLInputElement) => el.click())
		expect((await saved).status()).toBeLessThan(300)
	}
	await openPartners(page)
	await expect(
		partnerRow(page, base).locator('input[type="checkbox"]').nth(0),
	).toBeChecked({ checked: on })
}

/**
 * Alice stores a login and shares it with Bob at the partner; Bob accepts.
 * Returns the source and the copy ids.
 */
export async function sharedAndAccepted(
	aliceSide: Side,
	bobSide: Side,
	alice: VaultUser,
	bobCloudId: string,
	name: string,
	value: string,
): Promise<{ sourceId: string; copyId: string }> {
	const sourceId = await storeLogin(aliceSide.page, name, value)
	await shareWithPartnerUser(
		aliceSide.page,
		name,
		bobCloudId,
		alice.masterPassword,
	)
	const row = await incomingRow(bobSide.page, name)
	await row.getByTestId('incoming-share-accept').click()
	await expect(row.getByTestId('incoming-share-open')).toBeVisible({
		timeout: 60_000,
	})
	await expect
		.poll(async () => (await rowsNamed(bobSide.page, name)).length, {
			timeout: 30_000,
		})
		.toBe(1)
	const copyId = (await rowsNamed(bobSide.page, name))[0].id
	expect(await readSecretValue(bobSide.page, copyId)).toBe(value)
	return { sourceId, copyId }
}

/** The statuses of the owner's partner shares of a secret to one recipient, as the server lists them. */
export async function partnerShareStatuses(
	page: Page,
	sourceId: string,
	uid: string,
): Promise<string[]> {
	const list = await api(page, 'GET', `/secrets/${sourceId}/federated-shares`)
	return (list.body as Array<{ recipientCloudId: string; status: string }>)
		.filter((r) => r.recipientCloudId.includes(uid))
		.map((r) => r.status)
}
