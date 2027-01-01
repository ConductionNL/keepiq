/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Deleting a secret from its detail panel, finding secrets with the list
 * search, and the invalid-seed state of an authenticator (TOTP) secret.
 *
 * Each test stores its secrets through the app's own store (the value is
 * encrypted in the browser), drives the UI and reads the outcome back from
 * the API or the DOM.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { readSecretValue, withStore } from './_vault-actions.ts'
import {
	gotoLockSettled,
	gotoVaultRoute,
	READ_REQUEST_TOKEN,
	unlockVault,
} from './_workflow-helpers.ts'

type Row = Record<string, unknown> & { id: string; name: string }

/**
 * Call the Keepiq API from inside the page, with the page's request token.
 *
 * @param page   The page, on the instance.
 * @param method The HTTP method.
 * @param path   The path under /index.php/apps/keepiq/api/v1.
 * @param body   An optional JSON body.
 * @return The status and the parsed body.
 */
async function api(
	page: Page,
	method: string,
	path: string,
	body?: unknown,
): Promise<{ status: number; body: unknown }> {
	return page.evaluate(
		async ({ tokExpr, method, path, body }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(`/index.php/apps/keepiq/api/v1${path}`, {
				method,
				credentials: 'include',
				headers: { requesttoken: token, 'Content-Type': 'application/json' },
				body: body === undefined ? undefined : JSON.stringify(body),
			})
			return { status: res.status, body: await res.json().catch(() => null) }
		},
		{ tokExpr: READ_REQUEST_TOKEN, method, path, body },
	)
}

/**
 * Store a secret through the app's store, with an optional type and url.
 *
 * @param page   The unlocked page.
 * @param fields The secret's name, value, type name and url.
 * @return The new secret's id.
 */
async function store(
	page: Page,
	fields: {
		name: string
		value: string
		type: string
		url?: string
		folderId?: string
	},
): Promise<string> {
	const types = (await api(page, 'GET', '/secret-types')).body as
		Row[] | { items?: Row[] }
	const rows = Array.isArray(types) ? types : (types?.items ?? [])
	const type = rows.find((t) => t.name === fields.type)
	expect(type, `the ${fields.type} secret type is seeded`).toBeTruthy()
	return withStore<string>(
		page,
		'secret',
		`async (store, d) => {
			const created = await store.createSecret({ name: d.name, key: d.value, typeId: d.typeId, url: d.url, folderId: d.folderId })
			return created.id
		}`,
		{
			name: fields.name,
			value: fields.value,
			typeId: type?.id,
			url: fields.url,
			folderId: fields.folderId,
		},
	)
}

/**
 * Make a vault for one test.
 *
 * @param page  The page.
 * @param label The vault name.
 * @return The vault id.
 */
async function makeVault(page: Page, label: string): Promise<string> {
	const res = await api(page, 'POST', '/folders', { name: label })
	expect(res.status).toBeLessThan(300)
	return String((res.body as Row).id)
}

/**
 * Whether a secret with this id is still listed by the API.
 *
 * @param page The page.
 * @param id   The secret id.
 * @return The status the detail endpoint answers with.
 */
async function secretStatus(page: Page, id: string): Promise<number> {
	return (await api(page, 'GET', `/secrets/${id}`)).status
}

test.describe('secrets are deleted, searched and shown with a valid authenticator seed', () => {
	const stamp = Date.now()
	let vault = ''

	test.beforeEach(async ({ page }) => {
		await gotoLockSettled(page)
		vault = await makeVault(
			page,
			`__e2e_sds_${stamp}_${test.info().title.length}`,
		)
	})

	// @e2e secrets::owner-deletes-a-secret
	test('the owner deletes a secret from its detail panel and it is gone', async ({
		page,
	}) => {
		await unlockVault(page)
		const id = await store(page, {
			name: `__e2e_del_${stamp}`,
			value: 'to-be-deleted',
			type: 'note',
			folderId: vault,
		})
		expect(await secretStatus(page, id)).toBe(200)

		await gotoVaultRoute(page, `secrets/${id}`)
		const toggle = page.locator('.app-sidebar .action-item__menutoggle').first()
		await expect(toggle).toBeVisible({ timeout: 20_000 })
		await toggle.evaluate((el: HTMLElement) => el.click())
		const del = page
			.getByTestId('secret-detail-delete')
			.locator('button')
			.first()
		await del.waitFor({ state: 'attached', timeout: 10_000 })
		await del.evaluate((el: HTMLElement) => el.click())
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible({ timeout: 10_000 })
		await dialog
			.getByRole('button', { name: 'Delete secret' })
			.evaluate((el: HTMLElement) => el.click())
		await expect(dialog).toHaveCount(0, { timeout: 15_000 })

		// The dialog moves the secret to the trash: it leaves the vault list ...
		const listed = (await api(page, 'GET', '/secrets?limit=200')).body as
			Row[] | { items?: Row[] }
		const rows = Array.isArray(listed) ? listed : (listed?.items ?? [])
		expect(
			rows.some((r) => r.id === id),
			'the deleted secret is not in the vault list',
		).toBe(false)

		// ... and purging it from the trash removes the secret for good.
		expect(
			(await api(page, 'DELETE', `/secrets/${id}/purge`)).status,
		).toBeLessThan(300)
		expect(await secretStatus(page, id), 'the secret no longer exists').toBe(404)
	})

	// @e2e secrets::search-by-name
	test('a search with a typo still finds the secret by its name', async ({
		page,
	}) => {
		await unlockVault(page)
		await store(page, {
			name: `GitHub${stamp}`,
			value: 'v1',
			type: 'note',
			folderId: vault,
		})
		await store(page, {
			name: `Quarterly report ${stamp}`,
			value: 'v2',
			type: 'note',
			folderId: vault,
		})

		await gotoVaultRoute(page, `folders/${vault}`)
		await expect(page.locator('.secret-list-view')).toBeVisible({
			timeout: 20_000,
		})
		const search = page.getByPlaceholder('Search secrets').first()
		await search.fill(`Githb${stamp}`)
		await expect(page.getByText(`GitHub${stamp}`).first()).toBeVisible({
			timeout: 15_000,
		})
		await expect(page.getByText(`Quarterly report ${stamp}`)).toHaveCount(0)
	})

	// @e2e secrets::no-meaningful-match
	test('a search with no similarity to any name or url lists nothing', async ({
		page,
	}) => {
		await unlockVault(page)
		await store(page, {
			name: `Mailbox ${stamp}`,
			value: 'v1',
			type: 'note',
			folderId: vault,
		})

		await gotoVaultRoute(page, `folders/${vault}`)
		await expect(page.locator('.secret-list-view')).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.getByText(`Mailbox ${stamp}`).first()).toBeVisible({
			timeout: 15_000,
		})
		await page.getByPlaceholder('Search secrets').first().fill('zzqxjvkw')
		await expect(page.getByText(`Mailbox ${stamp}`)).toHaveCount(0, {
			timeout: 15_000,
		})
	})

	// @e2e secrets::invalid-seed-shows-an-error-never-a-fabricated-code
	test('a totp secret with an unparseable seed shows the invalid state and no code', async ({
		page,
	}) => {
		await unlockVault(page)
		const id = await store(page, {
			name: `__e2e_badseed_${stamp}`,
			value: 'not a base32 seed!!',
			type: 'totp',
			folderId: vault,
		})

		await gotoVaultRoute(page, `secrets/${id}`)
		const show = page.getByTestId('totp-show')
		if (await show.count()) {
			await show.first().evaluate((el: HTMLElement) => el.click())
		}
		await expect(page.getByTestId('totp-invalid')).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.getByTestId('totp-invalid')).toContainText(
			'Not a valid authenticator secret',
		)
		await expect(page.locator('.totp-display__code')).toHaveCount(0)
	})

	// @e2e secrets::owner-updates-a-secret
	// @e2e secrets-write-ui::edit-a-secret-s-value
	test('the owner edits a secret and the new name and re-encrypted value are stored', async ({
		page,
	}) => {
		await unlockVault(page)
		const id = await store(page, {
			name: `__e2e_upd_${stamp}`,
			value: 'old-value-123',
			type: 'note',
			folderId: vault,
		})
		expect(await readSecretValue(page, id), 'the old value decrypts first').toBe(
			'old-value-123',
		)

		await gotoVaultRoute(page, `secrets/${id}`)
		const edit = page.getByTestId('secret-detail-edit')
		await expect(edit).toBeVisible({ timeout: 20_000 })
		await edit.evaluate((el: HTMLElement) => el.click())
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible({ timeout: 10_000 })
		await dialog
			.locator('input[type="text"]')
			.first()
			.fill(`__e2e_upd_${stamp}_renamed`, { force: true })
		await dialog
			.getByRole('button', { name: 'Show', exact: true })
			.first()
			.evaluate((el: HTMLElement) => el.click())
		const value = dialog.getByRole('textbox', { name: 'Note' })
		await value.click({ force: true })
		await value.press('Control+A')
		await value.press('Delete')
		await value.pressSequentially('new-value-456')
		await page.waitForTimeout(300)
		await dialog
			.getByRole('button', { name: 'Save', exact: true })
			.evaluate((el: HTMLElement) => el.click())
		await expect(dialog).toHaveCount(0, { timeout: 15_000 })

		const after = (await api(page, 'GET', `/secrets/${id}`)).body as Row
		expect(after.name, 'the new name is stored').toBe(
			`__e2e_upd_${stamp}_renamed`,
		)
		expect(
			await readSecretValue(page, id),
			'the stored value decrypts to the new text',
		).toBe('new-value-456')
	})
})
