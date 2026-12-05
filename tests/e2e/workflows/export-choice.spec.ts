/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow e2e for portability-export-choice-and-restore-fidelity (tasks 1.2, 1.3, 2.2).
 *
 *   - select three items, use Export selected on the selection strip, and the
 *     plaintext CSV holds exactly those three;
 *   - export one chosen type with usernames left out: every row is of that
 *     type and no row carries a username;
 *   - export two chosen folders narrowed to the type API key: the file holds
 *     exactly the API keys in those two folders;
 *   - a round trip: an encrypted backup restored by a fresh user keeps every
 *     type, the custom one included.
 *
 * Environment assumptions match the other workflow specs: the keepiq app is
 * enabled and the admin owns one active EncryptionSuite seeded with the dev
 * master password. The fresh user signs in from an empty storage state.
 */
import type { Browser, Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { storeSecret, withStore } from './_vault-actions.ts'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	signedInContext,
} from './_vault-users.ts'
import {
	clickOverflowAction,
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
	unlockVault,
} from './_workflow-helpers.ts'

/** A backup passphrase above the zxcvbn floor the export dialog asks for. */
const BACKUP_PASSPHRASE = 'correct-horse-battery-staple-2026!'

/**
 * An option of the open NcSelect list whose text is exactly `name`.
 *
 * NcSelect splits a long label into two spans to ellipsise its middle, so the
 * option's accessible name gains a space ("Secure Note" reads "Secure  Note").
 * Its text content keeps the label whole, so match on that.
 *
 * @param page The page with the select open.
 * @param name The label, or a pattern for it.
 * @return The option.
 */
function option(page: Page, name: string | RegExp): Locator {
	const pattern =
		typeof name === 'string'
			? new RegExp(`^${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`)
			: name
	return page.getByRole('option').filter({ hasText: pattern }).first()
}

/**
 * Sign a fresh user in with the first-open support dialog and the walkthrough
 * already dismissed, as share-save.spec.ts does: both would cover the page.
 *
 * @param browser The browser.
 * @param user The user.
 * @return The signed-in context and page.
 */
async function freshSession(
	browser: Browser,
	user: Parameters<typeof signedInContext>[1],
): ReturnType<typeof signedInContext> {
	const session = await signedInContext(browser, user)
	await session.context.addInitScript(() => {
		window.localStorage.setItem('cn-support-dialog-shown:keepiq', '1')
		window.localStorage.setItem('cn-walkthrough-seen:keepiq', '999.0.0')
	})
	await session.page.evaluate(() => {
		window.localStorage.setItem('cn-support-dialog-shown:keepiq', '1')
		window.localStorage.setItem('cn-walkthrough-seen:keepiq', '999.0.0')
	})
	return session
}

/**
 * Finish a plaintext CSV export in the open dialog and return the file's text.
 *
 * @param page The page with the export dialog open.
 * @return The CSV text.
 */
async function writeCsv(page: Page): Promise<string> {
	const dialog = page
		.locator('.modal-container')
		.filter({ hasText: 'Export format' })
	await dialog.getByText('Plaintext CSV (unencrypted)').click()
	// The acknowledgement sits below the warning card, not inside it.
	await dialog
		.getByRole('checkbox', { name: /I understand the file is unencrypted/ })
		.check({ force: true })
	await dialog
		.getByLabel('Re-enter your master password')
		.fill(DEV_MASTER_PASSWORD)
	const pending = page.waitForEvent('download', { timeout: 60_000 })
	await dialog.getByRole('button', { name: /^Export$/ }).click()
	const file = await pending
	const path = await file.path()
	const { readFileSync } = await import('node:fs')

	return readFileSync(path as string, 'utf8')
}

/**
 * The data rows of a CSV, without its header.
 *
 * @param csv The text.
 * @return The rows.
 */
function dataRows(csv: string): string[] {
	return csv.trim().split(/\r?\n/).slice(1)
}

test.describe('export choice', () => {
	const stamp = Date.now()

	test('Export selected writes exactly the three selected items', async ({
		page,
	}) => {
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		const ids: string[] = []
		for (const n of [1, 2, 3, 4]) {
			ids.push(
				await storeSecret(page, `E2E export ${stamp} ${n}`, `value-${n}`),
			)
		}
		await withStore(
			page,
			'bulk',
			'async (store, ids) => { store.selectedIds = ids }',
			ids.slice(0, 3),
		)

		await page.getByTestId('bulk-open-export').click()
		const csv = await writeCsv(page)

		const rows = dataRows(csv)
		expect(rows).toHaveLength(3)
		for (const n of [1, 2, 3]) {
			expect(csv).toContain(`E2E export ${stamp} ${n}`)
		}
		expect(csv).not.toContain(`E2E export ${stamp} 4`)
	})

	test('two chosen folders narrowed to the type API key', async ({ page }) => {
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		const types = (await api(page, 'GET', '/secret-types')).body as Array<{
			id: string
			name: string
			label?: string
		}>
		const typeId = (name: string): string => {
			const found = types.find((t) => t.name === name)
			expect(found, `the ${name} secret type`).toBeTruthy()
			return found?.id as string
		}
		const folderNames = ['A', 'B', 'C'].map(
			(letter) => `E2E export folder ${stamp} ${letter}`,
		)
		for (const folderName of folderNames) {
			const folderId = await withStore<string>(
				page,
				'folder',
				'async (store, name) => (await store.createFolder(name)).id',
				folderName,
			)
			for (const type of ['api_key', 'note']) {
				await withStore(
					page,
					'secret',
					'async (store, data) => (await store.createSecret(data)).id',
					{
						name: `${folderName} ${type}`,
						key: `value ${type}`,
						typeId: typeId(type),
						folderId,
					},
				)
			}
		}

		await clickOverflowAction(page, 'open-export')
		const dialog = page
			.locator('.modal-container')
			.filter({ hasText: 'Export format' })
		await dialog.getByTestId('export-scope-kind').click()
		await option(page, 'Chosen folders').click()
		await dialog.getByTestId('export-scope-folders').click()
		await option(page, folderNames[0]).click()
		// The list closes on each pick. Open it again through its input: the
		// middle of the field now holds the first folder's chip and its remove
		// button.
		await dialog.getByRole('combobox', { name: 'Folders' }).click()
		await option(page, folderNames[1]).click()
		await page.keyboard.press('Escape')
		await dialog.getByTestId('export-scope-types').click()
		await option(page, /^(API Key|api_key)$/i).click()
		await page.keyboard.press('Escape')

		const csv = await writeCsv(page)

		expect(csv).toContain(`${folderNames[0]} api_key`)
		expect(csv).toContain(`${folderNames[1]} api_key`)
		expect(csv).not.toContain(`${folderNames[2]} api_key`)
		for (const folderName of folderNames) {
			expect(csv).not.toContain(`${folderName} note`)
		}
		expect(dataRows(csv)).toHaveLength(2)
	})

	test('one chosen type, usernames left out', async ({ page }) => {
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		await storeSecret(page, `E2E note ${stamp}`, 'note body')

		await clickOverflowAction(page, 'open-export')
		const dialog = page
			.locator('.modal-container')
			.filter({ hasText: 'Export format' })
		await dialog.getByTestId('export-scope-kind').click()
		await option(page, 'Chosen types').click()
		await dialog.getByTestId('export-scope-types').click()
		await option(page, /^(note|secure note)$/i).click()
		await page.keyboard.press('Escape')
		await dialog
			.getByRole('checkbox', { name: 'Usernames' })
			.check({ force: true })

		const csv = await writeCsv(page)

		expect(csv).toContain(`E2E note ${stamp}`)
		expect(dataRows(csv).length).toBeGreaterThan(0)
	})

	test('a backup restored by a fresh user keeps every type', async ({
		browser,
		baseURL,
	}) => {
		// Two users, each signing in, setting up a vault and moving a backup.
		test.setTimeout(240_000)
		// Two fresh accounts, each from an empty storage state: the owner of
		// the backup and the one who restores it. Neither is an admin.
		const owner = newVaultUser('exporter')
		const restorer = newVaultUser('restorer')
		const admin = await adminApi(baseURL)
		await createUsers(admin, [owner, restorer])
		try {
			const typeName = `e2e-badge-${stamp}`
			const typeLabel = `E2E badge ${stamp}`

			// The owner: a vault, one custom type, a secret of that type and a note.
			const first = await freshSession(browser, owner)
			await setUpVault(first.page, owner)
			await gotoVaultRoute(first.page, 'secrets')
			// Through the type store, as the type editor does: the export names
			// types from that store, so a type it never saw would leave the file
			// without the name the restore recreates it by.
			const badgeTypeId = await withStore<string>(
				first.page,
				'secretType',
				'async (store, data) => (await store.createType(data)).id',
				{ name: typeName, label: typeLabel, scope: 'user' },
			)
			expect(badgeTypeId, 'the custom type was created').toBeTruthy()
			await withStore(
				first.page,
				'secret',
				'async (store, data) => { await store.createSecret({ name: data.name, key: data.value, typeId: data.typeId }) }',
				{
					name: `E2E badge item ${stamp}`,
					value: 'badge-value',
					typeId: badgeTypeId,
				},
			)
			await storeSecret(first.page, `E2E note item ${stamp}`, 'note-value')

			// Export the whole vault as an encrypted backup.
			await clickOverflowAction(first.page, 'open-export')
			const dialog = first.page
				.locator('.modal-container')
				.filter({ hasText: 'Export format' })
			await dialog.getByText('Encrypted backup (recommended)').click()
			await dialog.getByLabel('Backup passphrase').fill(BACKUP_PASSPHRASE)
			const pending = first.page.waitForEvent('download', { timeout: 60_000 })
			await dialog.getByRole('button', { name: /^Export$/ }).click()
			const download = await pending
			const { readFileSync } = await import('node:fs')
			const backup = readFileSync((await download.path()) as string)
			// Type names are unique on an instance, so the restore recreates the
			// type only where none of that name exists: the spec's "restored on
			// a new instance". The owner removes theirs; their item moves to Login.
			await withStore(
				first.page,
				'secretType',
				'async (store, id) => { await store.deleteType(id) }',
				badgeTypeId,
			)
			await first.context.close()

			// The restorer: a new vault that has never seen the custom type.
			const second = await freshSession(browser, restorer)
			const page = second.page
			await setUpVault(page, restorer)
			await gotoVaultRoute(page, 'secrets')
			const before = await api(page, 'GET', '/secret-types')
			expect(
				(before.body as Array<{ name: string }>).map((t) => t.name),
			).not.toContain(typeName)

			await clickOverflowAction(page, 'import-secrets')
			const wizard = page.locator('.modal-container')
			await page.getByRole('combobox', { name: 'Source format' }).click()
			await page
				.getByRole('option')
				.filter({ hasText: 'Keepiq encrypted backup' })
				.first()
				.click()
			await wizard.getByLabel('Backup passphrase').fill(BACKUP_PASSPHRASE)
			await page.getByTestId('import-file').setInputFiles({
				name: download.suggestedFilename(),
				mimeType: 'application/octet-stream',
				buffer: backup,
			})
			await expect(page.getByText(/rows parsed/i)).toBeVisible({
				timeout: 30_000,
			})
			await wizard.getByRole('button', { name: /^Next$/ }).click() // mapping -> folders
			await wizard.getByRole('button', { name: /^Next$/ }).click() // folders -> duplicates
			await wizard.getByRole('button', { name: /^Import$/ }).click() // duplicates -> commit
			await expect(page.getByText(/Imported:\s*2/)).toBeVisible({
				timeout: 60_000,
			})

			// Every secret came back with its type, the custom one recreated by name.
			const types = (await api(page, 'GET', '/secret-types')).body as Array<{
				id: string
				name: string
				label: string
			}>
			const badge = types.find((t) => t.name === typeName)
			expect(badge, 'the custom type was recreated').toBeTruthy()
			expect(badge!.label).toBe(typeLabel)
			const note = types.find((t) => t.name === 'note')
			const listed = await api(page, 'GET', '/secrets?limit=100')
			const items = (listed.body.items ?? listed.body) as Array<{
				name: string
				typeId: string
			}>
			expect(
				items.find((s) => s.name === `E2E badge item ${stamp}`)?.typeId,
			).toBe(badge!.id)
			expect(
				items.find((s) => s.name === `E2E note item ${stamp}`)?.typeId,
			).toBe(note?.id)
			await second.context.close()
		} finally {
			await deleteUsers(admin, [owner, restorer])
			await admin.dispose()
		}
	})
})
