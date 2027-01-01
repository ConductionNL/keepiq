/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow: more of a login's one-time code and passkeys
 * (openspec/specs/login-one-time-codes/spec.md), next to
 * login-one-time-codes.spec.ts.
 *
 * - The create dialog reads the key from a QR code image in the browser: an
 *   otpauth QR fills the field with no request that carries the image, a QR
 *   holding a web address and an image over 10 MB are refused in the field.
 * - A login created with the key left empty sends no encrypted empty string.
 * - Replace, chosen with the keyboard, moves focus to the new key input.
 * - The detail sidebar lists a login's passkeys by site, account and created
 *   date, never a private key; Delete behind its confirmation keeps the other
 *   passkey exactly as stored, Cancel keeps both.
 * - An additional field named totp stays an additional field, no code row.
 * - The version details show "Authenticator key set", never the seed, and a
 *   restored version brings the seed back.
 * - A login's passkeys decrypt to a JSON array of credentials and no dialog
 *   offers a passkey field; locking the vault drops the code, and neither the
 *   seed nor the code was sent or left in browser storage.
 * - The Passkey type filter lists a standalone passkey and a login with a
 *   passkey; the Login filter lists such a login once.
 */
import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import qrcode from 'qrcode-generator'
import { withStore } from './_vault-actions.ts'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	signedInContext,
} from './_vault-users.ts'
import { gotoVaultRoute, openVault, unlockVault } from './_workflow-helpers.ts'

const SEED = 'JBSWY3DPEHPK3PXP'
const URI = `otpauth://totp/Example:jan@example.com?secret=${SEED}&issuer=Example`
const RUN = Date.now().toString(36)

const BANK = {
	credentialId: 'Y3JlZC1iYW5rLTAwMDE',
	rpId: 'bank.example',
	rpName: 'Bank',
	userName: 'alice@example.org',
	userHandle: 'dXNlcg',
	privateKey: 'PRIVATE-KEY-BANK-e2e',
	algorithm: -7,
	counter: 3,
	transports: ['internal'],
	createdAt: '2026-09-01T10:00:00Z',
}
const MAIL = {
	...BANK,
	credentialId: 'Y3JlZC1tYWlsLTAwMDI',
	rpId: 'mail.example',
	rpName: 'Mail',
	userName: 'bob@example.org',
	privateKey: 'PRIVATE-KEY-MAIL-e2e',
	createdAt: '2026-10-02T10:00:00Z',
}

/**
 * A QR code of the text, as a GIF file for the file input.
 *
 * @param text What the QR code holds.
 * @return The file payload.
 */
function qrFile(text: string): { name: string; mimeType: string; buffer: Buffer } {
	const qr = qrcode(0, 'M')
	qr.addData(text)
	qr.make()
	const url = qr.createDataURL(8, 4)
	return {
		name: 'qr.gif',
		mimeType: 'image/gif',
		buffer: Buffer.from(url.split(',')[1], 'base64'),
	}
}

/**
 * Store a login through the secret store, which encrypts it in the browser.
 *
 * @param page An unlocked page.
 * @param data The login's plaintext fields.
 * @return The new secret's id.
 */
async function storeLogin(
	page: Page,
	data: Record<string, unknown>,
	typeName = 'login',
): Promise<string> {
	const types = await api(page, 'GET', '/secret-types')
	const login = (types.body as Array<{ id: string; name: string }>).find(
		(t) => t.name === typeName,
	)
	expect(login, `the ${typeName} secret type`).toBeTruthy()
	const id = await withStore<string>(
		page,
		'secret',
		`async (store, data) => (await store.createSecret(data)).id`,
		{
			url: 'https://example.com',
			key: 'e2e-password',
			typeId: login?.id,
			...data,
		},
	)
	expect(id, `the login ${String(data.name)}`).toBeTruthy()
	return id
}

/**
 * The decrypted fields of a stored secret, read back through the store.
 *
 * @param page An unlocked page.
 * @param id The secret.
 * @return The decrypted secret.
 */
async function readBack(page: Page, id: string): Promise<Record<string, unknown>> {
	return withStore<Record<string, unknown>>(
		page,
		'secret',
		`async (store, id) => {
			const s = await store.fetchSecret(id)
			return { totp: s.totp, passkeys: s.passkeys, name: s.name }
		}`,
		id,
	)
}

/**
 * Change a stored secret through the store, from its current version.
 *
 * @param page An unlocked page.
 * @param id The secret.
 * @param data The plaintext fields to change.
 * @return Nothing.
 */
async function update(
	page: Page,
	id: string,
	data: Record<string, unknown>,
): Promise<void> {
	await withStore(
		page,
		'secret',
		`async (store, [id, data]) => {
			await store.fetchSecret(id)
			await store.updateSecret(id, data)
		}`,
		[id, data],
	)
}

/**
 * Open the "New secret" dialog from a folder (a secret lives in a folder).
 *
 * @param page An unlocked page.
 * @return The dialog.
 */
async function openCreate(page: Page): Promise<Locator> {
	const folders = await api(page, 'GET', '/folders')
	const list = (
		Array.isArray(folders.body)
			? folders.body
			: ((folders.body as { results?: unknown[] }).results ?? [])
	) as Array<{ id: string }>
	expect(list.length, 'the vault carries a folder').toBeGreaterThan(0)
	await gotoVaultRoute(page, `folders/${list[0].id}`)
	await expect(page.locator('.secret-list-view')).toBeVisible({ timeout: 30_000 })
	await page.evaluate(() => {
		const button = Array.from(
			document.querySelectorAll('.secret-list-view .cn-actions-bar button'),
		).find((b) => /New secret/.test(b.textContent || '')) as
			HTMLButtonElement | undefined
		button?.click()
	})
	const dialog = page.locator('.secret-form')
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await expect(dialog.getByTestId('authenticator-key')).toBeVisible({
		timeout: 15_000,
	})
	return dialog
}

/**
 * Open the edit dialog of a login from its detail sidebar.
 *
 * @param page An unlocked page.
 * @param id The login's id.
 * @return The dialog.
 */
async function openEdit(page: Page, id: string): Promise<Locator> {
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

test.describe("Workflow: a login's one-time code and passkeys, more — login-one-time-codes/spec.md", () => {
	test.describe.configure({ mode: 'serial', timeout: 120_000 })

	const made: string[] = []
	const folders: string[] = []

	test.beforeEach(async ({ page }) => {
		await unlockVault(page)
		await openVault(page)
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		await unlockVault(page)
		for (const id of made) {
			await api(page, 'DELETE', `/secrets/${id}`)
		}
		for (const id of folders) {
			await api(page, 'DELETE', `/folders/${id}`)
		}
		await page.close()
	})

	// @e2e login-one-time-codes::a-vault-user-reads-the-seed-from-a-qr-image
	test('a QR image picked in the create dialog fills the key field, read in the browser', async ({
		page,
	}) => {
		const dialog = await openCreate(page)
		const requests: string[] = []
		page.on('request', (r) => {
			// The decoder is code loaded on first use; anything else, or any
			// request with a body, would be the image leaving the browser. A
			// blob: or data: URL is the picked file read in the page itself.
			if (/^(blob|data):/.test(r.url())) {
				return
			}
			if (r.method() !== 'GET' || !/\.m?js(\?|$)/.test(r.url())) {
				requests.push(`${r.method()} ${r.url()}`)
			}
		})
		await dialog.getByTestId('authenticator-key-file').setInputFiles(qrFile(URI))
		const field = dialog.getByLabel('Authenticator key (optional)')
		await expect(field).toHaveValue(URI, { timeout: 15_000 })
		await expect(dialog.getByTestId('authenticator-key-error')).toHaveCount(0)
		expect(requests, 'no request while reading the image').toEqual([])
	})

	// @e2e login-one-time-codes::a-qr-code-that-is-not-an-authenticator-key
	test('a QR code of a web address is refused and sets no key', async ({
		page,
	}) => {
		const dialog = await openCreate(page)
		await dialog
			.getByTestId('authenticator-key-file')
			.setInputFiles(qrFile('https://example.com/welcome'))
		await expect(dialog.getByTestId('authenticator-key-error')).toHaveText(
			/authenticator key/i,
			{ timeout: 15_000 },
		)
		await expect(dialog.getByLabel('Authenticator key (optional)')).toHaveValue(
			'',
		)
	})

	// @e2e login-one-time-codes::a-qr-image-that-is-too-large
	test('an image over 10 MB is refused as too large and sets no key', async ({
		page,
	}) => {
		const dialog = await openCreate(page)
		await dialog.getByTestId('authenticator-key-file').setInputFiles({
			name: 'huge.png',
			mimeType: 'image/png',
			buffer: Buffer.alloc(10 * 1024 * 1024 + 1024, 1),
		})
		await expect(dialog.getByTestId('authenticator-key-error')).toHaveText(
			/too large/i,
			{ timeout: 15_000 },
		)
		await expect(dialog.getByLabel('Authenticator key (optional)')).toHaveValue(
			'',
		)
	})

	// @e2e login-one-time-codes::a-login-saved-without-a-seed
	test('a login created with the key left empty sends no encrypted empty string', async ({
		page,
	}) => {
		const name = `__e2e_totp_create_${RUN}`
		const dialog = await openCreate(page)
		await dialog
			.locator('input[type="text"]')
			.first()
			.fill(name, { force: true })
		await dialog
			.locator('input[type="password"]')
			.first()
			.fill('Create-pass-2026!', { force: true })
		await expect(dialog.getByLabel('Authenticator key (optional)')).toHaveValue(
			'',
		)
		const sent = page.waitForRequest(
			(r) => r.method() === 'POST' && /\/api\/v1\/secrets$/.test(r.url()),
		)
		await page.evaluate(() => {
			const button = Array.from(document.querySelectorAll('body button')).find(
				(b) => /Create secret/.test(b.textContent || ''),
			) as HTMLButtonElement | undefined
			button?.click()
		})
		const request = await sent
		const body = request.postDataJSON() as Record<string, unknown>
		const response = await request.response()
		const created = (await response?.json()) as { id?: string }
		if (created?.id) {
			made.push(created.id)
		}
		expect(
			body.totp ?? null,
			'totp is null, never ciphertext of an empty string',
		).toBeNull()
		expect(body.passkeys ?? null).toBeNull()
		expect(created?.id, 'the login was created').toBeTruthy()
	})

	// @e2e login-one-time-codes::choosing-replace-with-the-keyboard
	test('Replace chosen with the keyboard moves focus to the new key input', async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_totp_kbd_${RUN}`,
			totp: URI,
		})
		made.push(id)
		const dialog = await openEdit(page, id)
		const replace = dialog.getByTestId('authenticator-key-replace')
		await expect(replace).toBeVisible()
		await replace.focus()
		await page.keyboard.press('Enter')
		await expect(dialog.getByTestId('authenticator-key-replace')).toHaveCount(0)
		const input = dialog.getByLabel('New authenticator key')
		await expect(input).toBeVisible()
		await expect(input).toBeFocused()
		expect(
			await page.evaluate(() => document.activeElement === document.body),
		).toBe(false)
	})

	// @e2e login-one-time-codes::a-saved-key-on-an-item-that-is-not-a-login
	test('an Authenticator item with a saved key offers Remove only, no field to enter a key', async ({
		page,
	}) => {
		const id = await storeLogin(
			page,
			{ name: `__e2e_totp_item_${RUN}`, key: SEED, totp: URI },
			'totp',
		)
		made.push(id)
		const dialog = await openEdit(page, id)
		await expect(dialog.getByTestId('authenticator-key-state')).toHaveText(
			/Authenticator key saved/,
		)
		await expect(dialog.getByTestId('authenticator-key-remove')).toBeVisible()
		await expect(dialog.getByTestId('authenticator-key-replace')).toHaveCount(0)
		await expect(dialog.getByTestId('authenticator-key-input')).toHaveCount(0)
		await expect(dialog.getByTestId('authenticator-key-qr')).toHaveCount(0)
	})

	// @e2e login-one-time-codes::a-vault-user-sees-the-passkeys-of-a-login
	test('the sidebar lists both passkeys by site, account and date, never a private key', async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_pk_list_${RUN}`,
			passkeys: JSON.stringify([BANK, MAIL]),
		})
		made.push(id)
		await gotoVaultRoute(page, `secrets/${id}`)
		const list = page.getByTestId('secret-detail-login-passkeys')
		await expect(list.getByTestId('passkey-list-item')).toHaveCount(2, {
			timeout: 30_000,
		})
		const items = list.getByTestId('passkey-list-item')
		await expect(items.nth(0).getByTestId('passkey-site')).toContainText(
			'bank.example',
		)
		await expect(items.nth(0).getByTestId('passkey-account')).toContainText(
			'alice@example.org',
		)
		await expect(items.nth(0).getByTestId('passkey-created')).toContainText(
			'2026',
		)
		await expect(items.nth(1).getByTestId('passkey-site')).toContainText(
			'mail.example',
		)
		await expect(items.nth(1).getByTestId('passkey-account')).toContainText(
			'bob@example.org',
		)
		await expect(items.nth(1).getByTestId('passkey-created')).toContainText(
			'2026',
		)
		await expect(list.getByTestId('passkey-private-key')).toHaveCount(0)
		await expect(list.getByTestId('passkey-reveal')).toHaveCount(0)
		await expect(list.getByTestId('passkey-copy-key')).toHaveCount(0)
		await expect(page.locator('body')).not.toContainText('PRIVATE-KEY-')
	})

	// @e2e login-one-time-codes::a-vault-user-deletes-one-passkey
	test('Delete with confirmation keeps the other passkey as stored; Cancel keeps both', async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_pk_del_${RUN}`,
			passkeys: JSON.stringify([BANK, MAIL]),
		})
		made.push(id)
		const stored = JSON.parse(
			String((await readBack(page, id)).passkeys),
		) as unknown[]
		expect(stored).toHaveLength(2)

		await gotoVaultRoute(page, `secrets/${id}`)
		const list = page.getByTestId('secret-detail-login-passkeys')
		await expect(list.getByTestId('passkey-list-item')).toHaveCount(2, {
			timeout: 30_000,
		})

		// Cancel: nothing is saved.
		await list.getByTestId('passkey-list-delete').first().click()
		const confirm = page.getByTestId('passkey-delete-dialog')
		await expect(confirm).toBeVisible()
		await confirm.getByRole('button', { name: 'Cancel' }).click()
		await expect(confirm).toBeHidden()
		expect(JSON.parse(String((await readBack(page, id)).passkeys))).toEqual(
			stored,
		)

		// Confirm: the second passkey stays, exactly as stored.
		await gotoVaultRoute(page, `secrets/${id}`)
		await expect(list.getByTestId('passkey-list-item')).toHaveCount(2, {
			timeout: 30_000,
		})
		await list.getByTestId('passkey-list-delete').first().click()
		await expect(confirm).toBeVisible()
		await confirm.getByTestId('passkey-delete-confirm').click()
		await expect(list.getByTestId('passkey-list-item')).toHaveCount(1, {
			timeout: 30_000,
		})
		await expect(list.getByTestId('passkey-site')).toContainText('mail.example')
		const after = JSON.parse(
			String((await readBack(page, id)).passkeys),
		) as unknown[]
		expect(after).toEqual([stored[1]])
	})

	// @e2e login-one-time-codes::a-custom-field-that-happens-to-be-named-totp
	test('an additional field named totp is listed as a field and makes no code row', async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_totp_field_${RUN}`,
			additionalFields: { totp: SEED },
		})
		made.push(id)
		await gotoVaultRoute(page, `secrets/${id}`)
		const sidebar = page.getByTestId('secret-detail-sidebar')
		await expect(
			sidebar.locator('.secret-detail__extra-item', { hasText: 'totp' }),
		).toBeVisible({ timeout: 30_000 })
		await expect(page.getByTestId('secret-detail-login-totp')).toHaveCount(0)
		await expect(page.getByTestId('totp-code')).toHaveCount(0)
	})

	// @e2e login-one-time-codes::the-passkeys-field-of-a-login
	test("a login's passkeys field decrypts to a JSON array of credentials; the dialogs offer no passkey field", async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_pk_field_${RUN}`,
			passkeys: JSON.stringify([BANK]),
		})
		made.push(id)
		const plain = JSON.parse(
			String((await readBack(page, id)).passkeys),
		) as Array<Record<string, unknown>>
		expect(Array.isArray(plain)).toBe(true)
		expect(plain).toHaveLength(1)
		expect(plain[0]).toMatchObject({
			credentialId: BANK.credentialId,
			rpId: BANK.rpId,
			userName: BANK.userName,
			privateKey: BANK.privateKey,
		})

		const edit = await openEdit(page, id)
		await expect(edit.getByLabel(/passkey/i)).toHaveCount(0)
		await expect(
			edit.locator('textarea, input').filter({ hasText: /passkey/i }),
		).toHaveCount(0)
		await edit.getByTestId('secret-edit-cancel').click()
		await expect(edit).toBeHidden()

		const create = await openCreate(page)
		await expect(create.getByLabel(/passkey/i)).toHaveCount(0)
	})

	// @e2e login-one-time-codes::locking-the-vault-while-a-code-is-shown
	test('locking the vault drops the code; neither seed nor code was sent or stored in the browser', async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_totp_lock_${RUN}`,
			totp: URI,
		})
		made.push(id)
		const bodies: string[] = []
		page.on('request', (r) => {
			bodies.push(`${r.url()} ${r.postData() ?? ''}`)
		})
		await gotoVaultRoute(page, `secrets/${id}`)
		const code = page
			.getByTestId('secret-detail-login-totp')
			.getByTestId('totp-code')
		await expect(code).toHaveText(/^\s*\d{3}\s?\d{3}\s*$/, { timeout: 30_000 })
		const shown = (await code.innerText()).replace(/\s/g, '')

		await gotoVaultRoute(page, 'lock')
		await expect(page.locator('.lock-screen')).toBeVisible({ timeout: 30_000 })
		await expect(page.getByTestId('totp-code')).toHaveCount(0)
		const locked = await withStore<boolean>(
			page,
			'session',
			'async (store) => store.isLocked',
		)
		expect(locked).toBe(true)

		const stored = await page.evaluate(async () => {
			const out: string[] = []
			for (const area of [localStorage, sessionStorage]) {
				for (let i = 0; i < area.length; i++) {
					const k = area.key(i) as string
					out.push(`${k}=${area.getItem(k)}`)
				}
			}
			const dbs = (await indexedDB.databases?.()) ?? []
			for (const info of dbs) {
				if (!info.name) {
					continue
				}
				const db = await new Promise<IDBDatabase>((resolve, reject) => {
					const req = indexedDB.open(info.name as string)
					req.onsuccess = () => resolve(req.result)
					req.onerror = () => reject(req.error)
				})
				for (const name of Array.from(db.objectStoreNames)) {
					const all = await new Promise<unknown[]>((resolve) => {
						const req = db
							.transaction(name, 'readonly')
							.objectStore(name)
							.getAll()
						req.onsuccess = () => resolve(req.result)
						req.onerror = () => resolve([])
					})
					out.push(JSON.stringify(all))
				}
				db.close()
			}
			return out.join('\n')
		})
		expect(stored).not.toContain(SEED)
		expect(stored).not.toContain('otpauth')
		const sent = bodies.join('\n')
		expect(sent).not.toContain(SEED)
		expect(sent).not.toContain(shown)
	})

	/**
	 * Narrow the vault list to one type from the filter menu.
	 *
	 * @param page The page, on the vault list.
	 * @param label The type's label.
	 * @return Nothing.
	 */
	async function filterOn(page: Page, label: string): Promise<void> {
		await page
			.getByTestId('secret-type-filter-menu')
			.getByRole('button')
			.first()
			.click()
		await page.getByRole('menuitemradio', { name: label, exact: true }).click()
	}

	/**
	 * A folder of its own, so the list holds only this test's items.
	 *
	 * @param page An unlocked page.
	 * @param name The folder's name.
	 * @return The folder's id.
	 */
	async function newFolder(page: Page, name: string): Promise<string> {
		const folder = await api(page, 'POST', '/folders', { name })
		expect(folder.status, JSON.stringify(folder.body)).toBeLessThan(300)
		folders.push((folder.body as { id: string }).id)
		return (folder.body as { id: string }).id
	}

	// @e2e login-one-time-codes::filtering-on-passkey
	test('filtering on Passkey lists a standalone passkey and a login with a passkey', async ({
		page,
	}) => {
		// In a folder of its own and without a search term: a search answers
		// from the fuzzy matcher, which does not apply the type filter.
		const prefix = `__e2e_pkf_${RUN}`
		const folderId = await newFolder(page, prefix)
		made.push(
			await storeLogin(
				page,
				{ name: `${prefix}_item`, key: JSON.stringify(MAIL), folderId },
				'passkey',
			),
		)
		made.push(
			await storeLogin(page, {
				name: `${prefix}_login`,
				passkeys: JSON.stringify([BANK]),
				folderId,
			}),
		)
		made.push(await storeLogin(page, { name: `${prefix}_plain`, folderId }))
		await gotoVaultRoute(page, `folders/${folderId}`)
		await page.getByRole('button', { name: /^list/i }).first().click()
		const rows = page.locator('.secret-list-item').filter({ hasText: prefix })
		await expect(rows).toHaveCount(3, { timeout: 30_000 })
		await filterOn(page, 'Passkey')
		await expect(rows).toHaveCount(2, { timeout: 30_000 })
		await expect(rows.filter({ hasText: `${prefix}_item` })).toHaveCount(1)
		await expect(rows.filter({ hasText: `${prefix}_login` })).toHaveCount(1)
		await expect(rows.filter({ hasText: `${prefix}_plain` })).toHaveCount(0)
	})

	// @e2e login-one-time-codes::filtering-on-another-type
	test('filtering on Login lists a login with a passkey once, as a login', async ({
		page,
	}) => {
		const prefix = `__e2e_pkl_${RUN}`
		const folderId = await newFolder(page, prefix)
		made.push(
			await storeLogin(page, {
				name: `${prefix}_login`,
				passkeys: JSON.stringify([BANK]),
				folderId,
			}),
		)
		made.push(
			await storeLogin(
				page,
				{ name: `${prefix}_item`, key: JSON.stringify(MAIL), folderId },
				'passkey',
			),
		)
		await gotoVaultRoute(page, `folders/${folderId}`)
		await page.getByRole('button', { name: /^list/i }).first().click()
		const rows = page.locator('.secret-list-item').filter({ hasText: prefix })
		await expect(rows).toHaveCount(2, { timeout: 30_000 })
		await filterOn(page, 'Login')
		await expect(rows.filter({ hasText: `${prefix}_item` })).toHaveCount(0, {
			timeout: 30_000,
		})
		await expect(rows).toHaveCount(1)
		await expect(rows.filter({ hasText: `${prefix}_login` })).toHaveCount(1)
	})

	/**
	 * Open the version history in the sidebar's Advanced section.
	 *
	 * @param page The page.
	 * @param id The secret.
	 * @return The history panel.
	 */
	async function openHistory(page: Page, id: string): Promise<Locator> {
		await gotoVaultRoute(page, `secrets/${id}`)
		const advanced = page.getByTestId('secret-detail-advanced')
		await expect(advanced).toBeVisible({ timeout: 30_000 })
		await advanced.evaluate((el: HTMLElement) => el.click())
		const panel = page.getByTestId('version-history-panel')
		await expect(panel.getByTestId('version-list')).toBeVisible({
			timeout: 30_000,
		})
		return panel
	}

	// @e2e login-one-time-codes::the-version-details-hide-the-seed
	test('the version details say "Authenticator key set" and list the passkey without its key', async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_totp_ver_${RUN}`,
			totp: URI,
			passkeys: JSON.stringify([BANK]),
		})
		made.push(id)
		// A value change writes the version that holds the seed and passkey.
		await update(page, id, { key: 'e2e-password-2' })
		const panel = await openHistory(page, id)
		const view = panel.locator('[data-testid^="version-view-"]').first()
		await expect(view).toBeVisible({ timeout: 30_000 })
		await view.evaluate((el: HTMLElement) => el.click())
		const details = page.getByTestId('version-details-dialog')
		await expect(details).toBeVisible({ timeout: 15_000 })
		await expect(details.getByTestId('version-totp')).toHaveText(
			/Authenticator key set/,
		)
		await expect(details.getByTestId('passkey-site')).toContainText(
			'bank.example',
		)
		await expect(details.getByTestId('passkey-private-key')).toHaveCount(0)
		await expect(details).not.toContainText(SEED)
		await expect(details).not.toContainText('otpauth')
		await expect(details).not.toContainText('PRIVATE-KEY-')
	})

	// @e2e login-one-time-codes::restoring-a-version-restores-the-seed
	test('restoring the version from before the seed was removed brings the code back', async ({
		page,
	}) => {
		const id = await storeLogin(page, {
			name: `__e2e_totp_restore_${RUN}`,
			totp: URI,
		})
		made.push(id)
		await update(page, id, { key: 'e2e-password-2' })
		await update(page, id, { totp: '' })
		expect((await readBack(page, id)).totp ?? '').toBe('')
		await gotoVaultRoute(page, `secrets/${id}`)
		await expect(page.locator('.secret-detail__actions')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByTestId('secret-detail-login-totp')).toHaveCount(0)

		const panel = await openHistory(page, id)
		// The newest versions come first; the oldest one still holds the seed.
		const restore = panel.locator('[data-testid^="version-restore-"]').last()
		await expect(restore).toBeVisible({ timeout: 30_000 })
		await restore.evaluate((el: HTMLElement) => el.click())
		const dialog = page.getByTestId('version-restore-dialog')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await dialog.getByTestId('version-restore-confirm').click()
		await expect(dialog).toBeHidden({ timeout: 30_000 })

		await expect(
			page.getByTestId('secret-detail-login-totp').getByTestId('totp-code'),
		).toHaveText(/\d{3}\s?\d{3}/, { timeout: 30_000 })
		expect((await readBack(page, id)).totp).toBe(URI)
	})

	// @e2e login-one-time-codes::restoring-a-version-without-a-seed-takes-the-seed-away
	test('restoring the version saved before the login had a seed leaves no seed and no code', async ({
		page,
	}) => {
		const id = await storeLogin(page, { name: `__e2e_totp_unseed_${RUN}` })
		made.push(id)
		await update(page, id, { key: 'e2e-password-2' })
		await update(page, id, { totp: URI })
		expect((await readBack(page, id)).totp).toBe(URI)

		const panel = await openHistory(page, id)
		await expect(
			page.getByTestId('secret-detail-login-totp').getByTestId('totp-code'),
		).toHaveText(/\d{3}\s?\d{3}/, { timeout: 30_000 })
		// The oldest version is the one saved without a seed.
		const restore = panel.locator('[data-testid^="version-restore-"]').last()
		await expect(restore).toBeVisible({ timeout: 30_000 })
		await restore.evaluate((el: HTMLElement) => el.click())
		const dialog = page.getByTestId('version-restore-dialog')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await dialog.getByTestId('version-restore-confirm').click()
		await expect(dialog).toBeHidden({ timeout: 30_000 })

		await expect(page.getByTestId('secret-detail-login-totp')).toHaveCount(0, {
			timeout: 30_000,
		})
		expect((await readBack(page, id)).totp ?? '').toBe('')
	})
})

test.describe('Workflow: a use-only copy of a login — login-one-time-codes/spec.md', () => {
	// @e2e login-one-time-codes::a-use-only-recipient-copies-the-code
	test('a use-only recipient sees and copies the code and the passkey, never the seed or a private key', async ({
		browser,
		baseURL,
	}) => {
		test.setTimeout(300_000)
		const admin = await adminApi(baseURL)
		const owner = newVaultUser('olga')
		const recipient = newVaultUser('bob')
		await createUsers(admin, [owner, recipient])
		try {
			const bob = await signedInContext(browser, recipient)
			await setUpVault(bob.page, recipient)
			const olga = await signedInContext(browser, owner)
			await setUpVault(olga.page, owner)
			await gotoVaultRoute(olga.page, 'secrets')
			await expect(olga.page.locator('.secret-list-view')).toBeVisible({
				timeout: 30_000,
			})

			const name = `Bank login ${owner.uid}`
			const sourceId = await storeLogin(olga.page, {
				name,
				totp: URI,
				passkeys: JSON.stringify([BANK]),
			})
			await gotoVaultRoute(olga.page, `secrets/${sourceId}`)
			await expect(olga.page.locator('.secret-detail__card')).toBeVisible({
				timeout: 30_000,
			})

			// Share it use-only, the seed and passkey encrypted for Bob in the browser.
			const certificate = await api(
				olga.page,
				'GET',
				`/shares/recipient-certificate?userId=${encodeURIComponent(recipient.uid)}`,
			)
			expect(certificate.status).toBe(200)
			const item = await withStore<{
				status: string
				recipientSecretId: string
			}>(
				olga.page,
				'share',
				`async (store, data) => {
					const secrets = document.querySelector('#keepiq-app').__vue_app__.config.globalProperties.$pinia._s.get('secret')
					const plain = await secrets.fetchSecret(data.sourceId)
					const blob = await store.encryptForRecipient(
						{ key: plain.key ?? '', login: plain.login ?? '', totp: plain.totp ?? '', passkeys: plain.passkeys ?? '' },
						data.certificate,
					)
					const { items } = await store.registerBatch([{
						sourceSecretId: data.sourceId,
						targetUserId: data.targetUserId,
						encryptedKey: blob.key ?? '',
						encryptedLogin: blob.login ?? null,
						encryptedAdditionalFields: null,
						encryptedTotp: blob.totp ?? null,
						encryptedPasskeys: blob.passkeys ?? null,
						useOnly: true,
					}], { masterPassword: data.masterPassword })
					return items[0]
				}`,
				{
					sourceId,
					certificate: certificate.body.certificate,
					targetUserId: recipient.uid,
					masterPassword: owner.masterPassword,
				},
			)
			expect(item.status).toBe('created')

			// Bob opens his copy from the list at /secrets.
			await gotoVaultRoute(bob.page, 'secrets')
			await expect(bob.page.locator('.secret-list-view')).toBeVisible({
				timeout: 30_000,
			})
			await expect(bob.page.getByText(name).first()).toBeVisible({
				timeout: 30_000,
			})
			await gotoVaultRoute(bob.page, `secrets/${item.recipientSecretId}`)
			await expect(bob.page.getByTestId('secret-detail-use-only')).toBeVisible(
				{ timeout: 30_000 },
			)

			const totp = bob.page.getByTestId('secret-detail-login-totp')
			const code = totp.getByTestId('totp-code')
			await expect(code).toHaveText(/^\s*\d{3}\s?\d{3}\s*$/, {
				timeout: 30_000,
			})
			await bob.page
				.context()
				.grantPermissions(['clipboard-read', 'clipboard-write'])
			await bob.page.evaluate(() => navigator.clipboard.writeText(''))
			await totp
				.getByRole('button', { name: 'Copy one-time code' })
				.evaluate((el: HTMLElement) => el.click())
			await expect
				.poll(
					() => bob.page.evaluate(() => navigator.clipboard.readText()),
					{ timeout: 15_000 },
				)
				.toMatch(/^\d{6}$/)

			const passkeys = bob.page.getByTestId('secret-detail-login-passkeys')
			await expect(passkeys.getByTestId('passkey-list-item')).toHaveCount(1)
			await expect(passkeys.getByTestId('passkey-site')).toContainText(
				'bank.example',
			)
			await expect(passkeys.getByTestId('passkey-account')).toContainText(
				'alice@example.org',
			)
			await expect(passkeys.getByTestId('passkey-created')).toContainText(
				'2026',
			)
			await expect(passkeys.getByTestId('passkey-list-delete')).toHaveCount(0)
			await expect(passkeys.getByTestId('passkey-private-key')).toHaveCount(0)
			await expect(bob.page.locator('body')).not.toContainText(SEED)
			await expect(bob.page.locator('body')).not.toContainText('otpauth')
			await expect(bob.page.locator('body')).not.toContainText('PRIVATE-KEY-')
		} finally {
			await deleteUsers(admin, [owner, recipient])
		}
	})
})
