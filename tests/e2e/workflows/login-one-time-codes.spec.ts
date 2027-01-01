/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow: a login's own one-time code (openspec/specs/login-one-time-codes/spec.md).
 *
 * The logins are stored through the app's own secret store, so the browser
 * encrypts the seed into the login's `totp` field exactly as the create dialog
 * does. Then, on /secrets:
 *
 * - the detail sidebar shows a live 6-digit code with its countdown and a copy
 *   button, and the seed text is nowhere on the page;
 * - a seed that is no TOTP secret shows the invalid state and no code;
 * - in the table view the login with a seed carries the one-time code marker
 *   ("Has a one-time code") and no passkeys marker, and a login without one
 *   carries neither;
 * - in the list view the row with a seed is announced as "Open <name>, has a
 *   one-time code";
 * - in the edit dialog of a login without a seed: a key that is no TOTP secret
 *   is refused and Save stays disabled; a pasted otpauth URI is sent only as
 *   ciphertext and reopening shows "Authenticator key saved" with Replace and
 *   Remove; renaming sends no totp and keeps the code; Remove sends '' and the
 *   code row goes away.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { withStore } from './_vault-actions.ts'
import { api } from './_vault-users.ts'
import { gotoVaultRoute, openVault, unlockVault } from './_workflow-helpers.ts'

const SEED = 'JBSWY3DPEHPK3PXP'
const RUN = Date.now().toString(36)

/**
 * Store a login through the secret store, which encrypts it in the browser.
 *
 * @param page An unlocked page.
 * @param name The login's name.
 * @param totp The plaintext seed, or null for none.
 * @return The new secret's id.
 */
async function storeLogin(
	page: Page,
	name: string,
	totp: null | string,
): Promise<string> {
	const types = await api(page, 'GET', '/secret-types')
	const login = (types.body as Array<{ id: string; name: string }>).find(
		(t) => t.name === 'login',
	)
	expect(login, 'the login secret type').toBeTruthy()
	const id = await withStore<string>(
		page,
		'secret',
		`async (store, data) => {
			const created = await store.createSecret({
				name: data.name,
				url: 'https://example.com',
				key: 'e2e-password',
				typeId: data.typeId,
				...(data.totp === null ? {} : { totp: data.totp }),
			})
			return created.id
		}`,
		{ name, typeId: login?.id, totp },
	)
	expect(id, `the login ${name}`).toBeTruthy()
	return id
}

test.describe("Workflow: a login's one-time code — login-one-time-codes/spec.md", () => {
	test.describe.configure({ mode: 'serial', timeout: 120_000 })

	const made: string[] = []
	const WITH_CODE = `__e2e_totp_${RUN}`
	const BROKEN = `__e2e_totp_bad_${RUN}`
	const PLAIN = `__e2e_totp_none_${RUN}`
	const ids: Record<string, string> = {}

	test.beforeEach(async ({ page }) => {
		await unlockVault(page)
		await openVault(page)
		if (made.length === 0) {
			ids.withCode = await storeLogin(
				page,
				WITH_CODE,
				`otpauth://totp/Example:jan@example.com?secret=${SEED}&issuer=Example`,
			)
			ids.broken = await storeLogin(page, BROKEN, 'not a seed at all!')
			ids.plain = await storeLogin(page, PLAIN, null)
			made.push(ids.withCode, ids.broken, ids.plain)
		}
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		await unlockVault(page)
		for (const id of made) {
			await api(page, 'DELETE', `/secrets/${id}`)
		}
		await page.close()
	})

	// @e2e login-one-time-codes::a-vault-user-reads-the-code-of-a-login
	test('the detail sidebar shows a live code with a countdown and a copy button, never the seed', async ({
		page,
	}) => {
		await gotoVaultRoute(page, `secrets/${ids.withCode}`)
		const totp = page.getByTestId('secret-detail-login-totp')
		await expect(totp).toBeVisible({ timeout: 30_000 })
		await expect(totp.getByTestId('totp-code')).toHaveText(
			/^\s*\d{3}\s?\d{3}\s*$/,
			{ timeout: 15_000 },
		)
		await expect(totp.locator('.totp-display__ring')).toBeVisible()
		await expect(
			totp.getByRole('button', { name: 'Copy one-time code' }),
		).toBeVisible()
		await expect(totp.getByTestId('totp-invalid')).toHaveCount(0)
		await expect(page.locator('body')).not.toContainText(SEED)
		await expect(page.locator('body')).not.toContainText('otpauth://')
	})

	// @e2e login-one-time-codes::a-malformed-seed
	test('a seed that is no TOTP secret shows the invalid state and no code', async ({
		page,
	}) => {
		await gotoVaultRoute(page, `secrets/${ids.broken}`)
		const totp = page.getByTestId('secret-detail-login-totp')
		await expect(totp).toBeVisible({ timeout: 30_000 })
		await expect(totp.getByTestId('totp-invalid')).toHaveText(
			/Not a valid authenticator secret/,
		)
		await expect(totp.getByTestId('totp-code')).toHaveCount(0)
	})

	// @e2e login-one-time-codes::a-login-with-a-code-in-the-table-view
	test('in the table view the login with a seed carries the one-time code marker only', async ({
		page,
	}) => {
		await gotoVaultRoute(page, 'secrets')
		await page
			.getByRole('button', { name: /^table/i })
			.first()
			.click()
		const row = (name: string) => page.locator('tr').filter({ hasText: name })
		await expect(row(WITH_CODE)).toBeVisible({ timeout: 30_000 })
		const marker = row(WITH_CODE).getByTestId('login-marker-totp')
		await expect(marker).toBeVisible()
		await expect(marker.locator('title')).toHaveText('Has a one-time code')
		await expect(
			row(WITH_CODE).getByTestId('login-marker-passkeys'),
		).toHaveCount(0)
		await expect(row(PLAIN)).toBeVisible()
		await expect(row(PLAIN).getByTestId('login-marker-totp')).toHaveCount(0)
	})

	// @e2e login-one-time-codes::a-screen-reader-user-in-the-list-view
	test('in the list view a login with a seed is announced as having a one-time code', async ({
		page,
	}) => {
		await gotoVaultRoute(page, 'secrets')
		await page.getByRole('button', { name: /^list/i }).first().click()
		await expect(
			page.locator('.secret-list-item').filter({ hasText: WITH_CODE }),
		).toHaveAttribute('aria-label', `Open ${WITH_CODE}, has a one-time code`, {
			timeout: 30_000,
		})
		await expect(
			page.locator('.secret-list-item').filter({ hasText: PLAIN }),
		).toHaveAttribute('aria-label', `Open ${PLAIN}`)
	})

	/**
	 * Open the edit dialog of a login from its detail sidebar.
	 *
	 * @param page An unlocked page.
	 * @param id The login's id.
	 * @return The dialog.
	 */
	async function openEdit(page: Page, id: string) {
		await gotoVaultRoute(page, `secrets/${id}`)
		await expect(page.locator('.secret-detail__actions')).toBeVisible({
			timeout: 30_000,
		})
		await page.evaluate(() => {
			const button = Array.from(
				document.querySelectorAll('.secret-detail__actions button'),
			).find((b) => /^\s*Edit\s*$/i.test(b.textContent || '')) as
				HTMLButtonElement | undefined
			button?.click()
		})
		const dialog = page
			.getByRole('dialog')
			.filter({ has: page.getByTestId('authenticator-key') })
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		return dialog
	}

	/**
	 * Save the edit dialog and return the changed fields the update sends.
	 *
	 * @param page The page.
	 * @param dialog The edit dialog.
	 * @param id The login's id.
	 * @return The request body.
	 */
	async function saveEdit(
		page: Page,
		dialog: ReturnType<Page['getByRole']>,
		id: string,
	): Promise<Record<string, unknown>> {
		// A changed value saves through share-save, which carries the fields as
		// `patch`; a change of name alone is a plain update of the secret.
		const url = new RegExp(`/api/v1/secrets/${id}(/share-save)?$`)
		const sent = page.waitForRequest(
			(r) => r.method() === 'PUT' && url.test(r.url()),
		)
		await dialog.getByRole('button', { name: 'Save', exact: true }).click()
		const body = (await sent).postDataJSON() as Record<string, unknown>
		await expect(dialog).toBeHidden({ timeout: 30_000 })
		return (body.patch ?? body) as Record<string, unknown>
	}

	// @e2e login-one-time-codes::a-key-the-generator-cannot-read
	test('a key that is no TOTP secret is refused in the field and not saved', async ({
		page,
	}) => {
		const dialog = await openEdit(page, ids.plain)
		await dialog.getByLabel('Authenticator key (optional)').fill('hello world!')
		await expect(dialog.getByTestId('authenticator-key-error')).toBeVisible()
		await expect(dialog.getByTestId('authenticator-key-error')).not.toHaveText(
			'',
		)
		await expect(
			dialog.getByRole('button', { name: 'Save', exact: true }),
		).toBeDisabled()
		await dialog.getByTestId('secret-edit-cancel').click()
		await expect(dialog).toBeHidden()
	})

	// @e2e login-one-time-codes::a-vault-user-adds-a-seed-to-a-login
	test('a seed pasted in the edit dialog is sent only as ciphertext and is not shown again', async ({
		page,
	}) => {
		const uri = `otpauth://totp/Example:piet@example.com?secret=${SEED}&issuer=Example`
		let dialog = await openEdit(page, ids.plain)
		await dialog.getByLabel('Authenticator key (optional)').fill(uri)
		await expect(dialog.getByTestId('authenticator-key-error')).toHaveCount(0)
		const body = await saveEdit(page, dialog, ids.plain)
		expect(typeof body.totp, 'totp is sent').toBe('string')
		expect(String(body.totp).length).toBeGreaterThan(40)
		expect(JSON.stringify(body)).not.toContain(SEED)
		expect(JSON.stringify(body)).not.toContain('otpauth')

		dialog = await openEdit(page, ids.plain)
		await expect(dialog.getByTestId('authenticator-key-state')).toHaveText(
			/Authenticator key saved/,
		)
		await expect(dialog.getByTestId('authenticator-key-replace')).toBeVisible()
		await expect(dialog.getByTestId('authenticator-key-remove')).toBeVisible()
		await expect(dialog.getByTestId('authenticator-key-input')).toHaveCount(0)
		await expect(page.locator('body')).not.toContainText(SEED)
		await dialog.getByTestId('secret-edit-cancel').click()
	})

	// @e2e login-one-time-codes::editing-a-login-without-touching-the-key
	test('renaming a login with a seed sends no totp and keeps the code', async ({
		page,
	}) => {
		const dialog = await openEdit(page, ids.plain)
		const name = dialog.getByLabel(/^Name/).first()
		await name.fill(`${PLAIN}-renamed`)
		const body = await saveEdit(page, dialog, ids.plain)
		expect(body).not.toHaveProperty('totp')
		await gotoVaultRoute(page, `secrets/${ids.plain}`)
		await expect(
			page.getByTestId('secret-detail-login-totp').getByTestId('totp-code'),
		).toHaveText(/\d{3}\s?\d{3}/, { timeout: 30_000 })
	})

	// @e2e login-one-time-codes::removing-the-key
	test('Remove sends an empty totp and the login shows no code any more', async ({
		page,
	}) => {
		const dialog = await openEdit(page, ids.plain)
		await dialog.getByTestId('authenticator-key-remove').click()
		const body = await saveEdit(page, dialog, ids.plain)
		expect(body.totp).toBe('')
		await gotoVaultRoute(page, `secrets/${ids.plain}`)
		await expect(page.locator('.secret-detail__actions')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByTestId('secret-detail-login-totp')).toHaveCount(0)
		await expect(page.getByTestId('totp-code')).toHaveCount(0)
	})
})
