/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Creating vaults and folders from the navigation, and deleting a vault that
 * still holds secrets or subfolders through the resolution dialog.
 *
 * Each test builds its own folder tree through the API, drives the navigation
 * and the dialogs in the browser, and reads the outcome back from the API.
 * The secrets carry an opaque value: nothing here decrypts one, so no real
 * cipher is needed.
 */
import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	gotoLockSettled,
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
 * The folders the API lists for the signed-in user.
 *
 * @param page The page.
 * @return The folder rows.
 */
async function folders(page: Page): Promise<Row[]> {
	const res = await api(page, 'GET', '/folders')
	return Array.isArray(res.body) ? (res.body as Row[]) : []
}

/**
 * Create a folder through the API.
 *
 * @param page     The page.
 * @param name     The folder name.
 * @param parentId The parent folder, or null for a vault at the root.
 * @return The new folder's id.
 */
async function makeFolder(
	page: Page,
	name: string,
	parentId: string | null = null,
): Promise<string> {
	const res = await api(
		page,
		'POST',
		'/folders',
		parentId === null ? { name } : { name, parentId },
	)
	expect(res.status, `folder ${name} created`).toBeLessThan(300)
	return String((res.body as Row).id)
}

/**
 * Create a secret with an opaque value in a folder through the API.
 *
 * @param page     The page.
 * @param name     The secret name.
 * @param folderId The folder to file it in.
 * @return The new secret's id.
 */
async function makeSecret(
	page: Page,
	name: string,
	folderId: string,
): Promise<string> {
	const res = await api(page, 'POST', '/secrets', {
		name,
		key: btoa('opaque-ciphertext'),
		folderId,
	})
	expect(res.status, `secret ${name} created`).toBe(201)
	return String((res.body as Row).id)
}

/**
 * Read one secret back: its status and its folder.
 *
 * @param page The page.
 * @param id   The secret id.
 * @return The status and the folder id (empty when filed at the root).
 */
async function secretFolder(
	page: Page,
	id: string,
): Promise<{ status: number; folderId: string }> {
	const res = await api(page, 'GET', `/secrets/${id}`)
	const body = (res.body ?? {}) as Row
	return {
		status: res.status,
		folderId: body.folderId ? String(body.folderId) : '',
	}
}

/**
 * Open the menu of a vault in the navigation and click one of its entries.
 *
 * NcActionButton puts the testid on its presentational list item, so the
 * click goes to the inner button, natively (the themed button swallows a
 * synthetic click).
 *
 * @param page   The page, unlocked.
 * @param id     The vault id.
 * @param testid The testid of the menu entry.
 */
async function clickVaultAction(
	page: Page,
	id: string,
	testid: string,
): Promise<void> {
	const item = page.getByTestId(`nav-folder-${id}`)
	await expect(item).toBeVisible({ timeout: 15_000 })
	await item.hover()
	await item
		.locator('.action-item button, button.action-item__menutoggle')
		.first()
		.evaluate((el: HTMLElement) => el.click())
	const inner = page.getByTestId(testid).locator('button').first()
	await inner.waitFor({ state: 'attached', timeout: 10_000 })
	await inner.evaluate((el: HTMLElement) => el.click())
}

/**
 * Open the delete dialog of a vault that is not empty.
 *
 * @param page The page, unlocked.
 * @param id   The vault id.
 * @return The resolution dialog.
 */
async function openResolution(page: Page, id: string): Promise<Locator> {
	await clickVaultAction(page, id, `nav-folder-delete-${id}`)
	const dialog = page.getByRole('dialog', { name: 'Delete folder' })
	await expect(dialog).toBeVisible({ timeout: 10_000 })
	return dialog
}

/**
 * Pick an option in one of the dialog's selects.
 *
 * @param page   The page.
 * @param select The element holding the select.
 * @param option The visible option label.
 */
async function pick(page: Page, select: Locator, option: string): Promise<void> {
	await select.locator('.vs__dropdown-toggle').first().click()
	await page.getByRole('option', { name: option, exact: true }).click()
	await expect(select.locator('.vs__selected').first()).toHaveText(option)
}

/**
 * Press the dialog's "Delete folder" button.
 *
 * @param dialog The resolution dialog.
 */
async function confirmDelete(dialog: Locator): Promise<void> {
	await dialog
		.getByRole('button', { name: 'Delete folder' })
		.evaluate((el: HTMLElement) => el.click())
}

test.describe('vaults and folders are created and deleted from the navigation', () => {
	const stamp = Date.now()
	const created: string[] = []

	test.afterEach(async ({ page }) => {
		const known = new Set((await folders(page).catch(() => [])).map((f) => f.id))
		for (const id of created.splice(0).reverse()) {
			if (known.has(id)) {
				await api(page, 'DELETE', `/folders/${id}?cascade=delete`).catch(
					() => null,
				)
			}
		}
	})

	// @e2e secrets::create-folder
	test('a vault is made at the root and a folder inside the vault whose menu was used', async ({
		page,
	}) => {
		const VAULT = `__e2e_newvault_${stamp}`
		const FOLDER = `__e2e_newfolder_${stamp}`

		await unlockVault(page)

		await page
			.getByTestId('nav-vault-new')
			.locator('button, a')
			.first()
			.evaluate((el: HTMLElement) => el.click())
		const vaultDialog = page.getByRole('dialog', { name: 'New vault' })
		await expect(vaultDialog).toBeVisible({ timeout: 10_000 })
		await vaultDialog
			.locator('.folder-form input[type="text"]')
			.first()
			.fill(VAULT, { force: true })
		await vaultDialog
			.getByRole('button', { name: 'Create vault' })
			.evaluate((el: HTMLElement) => el.click())
		await expect(vaultDialog).toHaveCount(0, { timeout: 15_000 })

		await expect(
			page.getByTestId('nav-folder-tree').getByText(VAULT, { exact: true }),
		).toBeVisible({ timeout: 15_000 })
		const vault = (await folders(page)).find((f) => f.name === VAULT)
		expect(vault, 'the vault is stored').toBeTruthy()
		created.push(vault!.id)
		expect(
			vault!.parentId ?? null,
			'no parent given: the vault sits at the root',
		).toBeNull()

		await clickVaultAction(page, vault!.id, `nav-folder-new-${vault!.id}`)
		const folderDialog = page.getByRole('dialog', { name: 'New folder' })
		await expect(folderDialog).toBeVisible({ timeout: 10_000 })
		await folderDialog
			.locator('.folder-form input[type="text"]')
			.first()
			.fill(FOLDER, { force: true })
		await folderDialog
			.getByRole('button', { name: 'Create folder' })
			.evaluate((el: HTMLElement) => el.click())
		await expect(folderDialog).toHaveCount(0, { timeout: 15_000 })

		const folder = (await folders(page)).find((f) => f.name === FOLDER)
		expect(folder, 'the folder is stored').toBeTruthy()
		created.push(folder!.id)
		expect(
			folder!.parentId,
			'the folder sits under the vault it was made from',
		).toBe(vault!.id)
	})

	// @e2e secrets::list-children-of-a-folder
	test("the delete dialog counts the direct secrets and each subfolder's secrets, and cancel changes nothing", async ({
		page,
	}) => {
		await gotoLockSettled(page)
		const vault = await makeFolder(page, `__e2e_count_${stamp}`)
		created.push(vault)
		await makeSecret(page, `__e2e_count_a_${stamp}`, vault)
		await makeSecret(page, `__e2e_count_b_${stamp}`, vault)
		const sub = await makeFolder(page, `__e2e_count_sub_${stamp}`, vault)
		const nested = await makeFolder(page, `__e2e_count_nested_${stamp}`, sub)
		await makeSecret(page, `__e2e_count_c_${stamp}`, sub)
		await makeSecret(page, `__e2e_count_d_${stamp}`, sub)
		await makeSecret(page, `__e2e_count_e_${stamp}`, nested)

		await unlockVault(page)
		const dialog = await openResolution(page, vault)

		await expect(dialog).toContainText(
			'This folder contains 2 secrets directly.',
		)
		const rows = dialog.locator('.resolution-dialog__row')
		await expect(rows).toHaveCount(1)
		await expect(rows.first().locator('.resolution-dialog__name')).toHaveText(
			`__e2e_count_sub_${stamp}`,
		)
		await expect(rows.first().locator('.resolution-dialog__count')).toHaveText(
			'3 secrets',
		)

		await dialog
			.getByRole('button', { name: 'Cancel' })
			.evaluate((el: HTMLElement) => el.click())
		await expect(dialog).toHaveCount(0, { timeout: 10_000 })
		const after = await folders(page)
		expect(after.some((f) => f.id === vault)).toBe(true)
		expect(after.find((f) => f.id === sub)?.parentId).toBe(vault)
	})

	// @e2e secrets::list-children-of-a-leaf-folder
	// @e2e secrets::delete-folder-without-subfolders-cascademove
	test('a vault of five secrets and no subfolders moves its secrets to the root on delete', async ({
		page,
	}) => {
		await gotoLockSettled(page)
		const vault = await makeFolder(page, `__e2e_leaf_${stamp}`)
		created.push(vault)
		const secrets: string[] = []
		for (let i = 0; i < 5; i++) {
			secrets.push(await makeSecret(page, `__e2e_leaf_${i}_${stamp}`, vault))
		}

		await unlockVault(page)
		const dialog = await openResolution(page, vault)
		await expect(dialog).toContainText(
			'This folder contains 5 secrets directly.',
		)
		await expect(dialog.locator('.resolution-dialog__row')).toHaveCount(0)
		await expect(dialog.locator('.vs__selected').first()).toHaveText(
			'Move to parent folder',
		)

		await confirmDelete(dialog)
		await expect(dialog).toHaveCount(0, { timeout: 15_000 })
		await expect(page.getByTestId(`nav-folder-${vault}`)).toHaveCount(0, {
			timeout: 15_000,
		})

		expect(
			(await folders(page)).some((f) => f.id === vault),
			'the vault is gone',
		).toBe(false)
		for (const id of secrets) {
			const s = await secretFolder(page, id)
			expect(s.status, 'the secret survives').toBe(200)
			expect(s.folderId, 'the secret now sits at the root').toBe('')
		}
	})

	// @e2e secrets::delete-folder-without-subfolders-cascadedelete
	test('choosing "Delete them" deletes the vault and its secrets', async ({
		page,
	}) => {
		await gotoLockSettled(page)
		const vault = await makeFolder(page, `__e2e_purge_${stamp}`)
		created.push(vault)
		const a = await makeSecret(page, `__e2e_purge_a_${stamp}`, vault)
		const b = await makeSecret(page, `__e2e_purge_b_${stamp}`, vault)

		await unlockVault(page)
		const dialog = await openResolution(page, vault)
		await pick(page, dialog, 'Delete them')
		await confirmDelete(dialog)
		await expect(dialog).toHaveCount(0, { timeout: 15_000 })

		expect(
			(await folders(page)).some((f) => f.id === vault),
			'the vault is gone',
		).toBe(false)
		expect((await secretFolder(page, a)).status, 'its secrets are gone').toBe(
			404,
		)
		expect((await secretFolder(page, b)).status).toBe(404)
	})

	// @e2e secrets::delete-folder-with-subfolders-user-directed-resolution
	test('each subfolder gets its own choice: keep, move its secrets up, or delete it', async ({
		page,
	}) => {
		await gotoLockSettled(page)
		const vault = await makeFolder(page, `__e2e_plan_${stamp}`)
		created.push(vault)
		const direct = await makeSecret(page, `__e2e_plan_direct_${stamp}`, vault)
		const kept = await makeFolder(page, `__e2e_plan_keep_${stamp}`, vault)
		const keptNested = await makeFolder(
			page,
			`__e2e_plan_keep_nested_${stamp}`,
			kept,
		)
		created.push(kept, keptNested)
		const keptSecret = await makeSecret(
			page,
			`__e2e_plan_keep_s_${stamp}`,
			keptNested,
		)
		const moved = await makeFolder(page, `__e2e_plan_move_${stamp}`, vault)
		const movedNested = await makeFolder(
			page,
			`__e2e_plan_move_nested_${stamp}`,
			moved,
		)
		const movedSecret = await makeSecret(
			page,
			`__e2e_plan_move_s_${stamp}`,
			movedNested,
		)
		const dropped = await makeFolder(page, `__e2e_plan_drop_${stamp}`, vault)
		const droppedSecret = await makeSecret(
			page,
			`__e2e_plan_drop_s_${stamp}`,
			dropped,
		)

		await unlockVault(page)
		const dialog = await openResolution(page, vault)
		await expect(dialog).toContainText('Choose what happens to each subfolder:')
		await expect(dialog.locator('.resolution-dialog__row')).toHaveCount(3)
		const row = (name: string) =>
			dialog.locator('.resolution-dialog__row').filter({ hasText: name })
		await expect(
			row(`__e2e_plan_keep_${stamp}`).locator('.vs__selected'),
		).toHaveText('Keep (move to parent)')

		await pick(page, dialog, 'Delete them')
		await pick(
			page,
			row(`__e2e_plan_move_${stamp}`),
			'Move its secrets to parent',
		)
		await pick(page, row(`__e2e_plan_drop_${stamp}`), 'Delete it entirely')
		await confirmDelete(dialog)
		await expect(dialog).toHaveCount(0, { timeout: 15_000 })

		const after = await folders(page)
		const ids = new Set(after.map((f) => f.id))
		expect(ids.has(vault), 'the vault is gone').toBe(false)
		expect(
			(await secretFolder(page, direct)).status,
			'direct secrets: deleted',
		).toBe(404)

		expect(
			after.find((f) => f.id === kept)?.parentId ?? null,
			'keep: the subfolder moves to the root',
		).toBeNull()
		expect(
			after.find((f) => f.id === keptNested)?.parentId,
			'keep: its contents stay inside it',
		).toBe(kept)
		expect((await secretFolder(page, keptSecret)).folderId).toBe(keptNested)

		expect(
			ids.has(moved) || ids.has(movedNested),
			'move: the subfolder and its subtree are deleted',
		).toBe(false)
		const ms = await secretFolder(page, movedSecret)
		expect(ms.status, "move: the subtree's secret survives").toBe(200)
		expect(
			ms.folderId,
			"move: it lands at the deleted vault's parent, the root",
		).toBe('')

		expect(ids.has(dropped), 'delete: the subfolder is gone').toBe(false)
		expect(
			(await secretFolder(page, droppedSecret)).status,
			'delete: so is its secret',
		).toBe(404)
	})

	// @e2e secrets::keep-a-subfolder-named-like-the-deleted-folder
	test('keeping a subfolder named like the deleted vault moves it up without a conflict', async ({
		page,
	}) => {
		const NAME = `__e2e_work_${stamp}`
		await gotoLockSettled(page)
		const outer = await makeFolder(page, NAME)
		created.push(outer)
		const inner = await makeFolder(page, NAME, outer)
		created.push(inner)
		const secret = await makeSecret(page, `__e2e_work_s_${stamp}`, inner)

		await unlockVault(page)
		const dialog = await openResolution(page, outer)
		await expect(
			dialog
				.locator('.resolution-dialog__row')
				.filter({ hasText: NAME })
				.locator('.vs__selected'),
		).toHaveText('Keep (move to parent)')
		await confirmDelete(dialog)
		await expect(dialog).toHaveCount(0, { timeout: 15_000 })

		const after = await folders(page)
		expect(
			after.some((f) => f.id === outer),
			'the outer vault is gone',
		).toBe(false)
		const kept = after.find((f) => f.id === inner)
		expect(kept?.name).toBe(NAME)
		expect(
			kept?.parentId ?? null,
			'the kept folder now sits at the root',
		).toBeNull()
		expect((await secretFolder(page, secret)).folderId).toBe(inner)
	})

	// @e2e secrets::delete-folder-all-or-nothing
	test('a refused plan deletes and moves nothing, and the dialog says why', async ({
		page,
	}) => {
		const CLASH = `__e2e_clash_${stamp}`
		await gotoLockSettled(page)
		const other = await makeFolder(page, CLASH)
		created.push(other)
		const vault = await makeFolder(page, `__e2e_atomic_${stamp}`)
		created.push(vault)
		const direct = await makeSecret(page, `__e2e_atomic_direct_${stamp}`, vault)
		const sub = await makeFolder(page, CLASH, vault)
		const subSecret = await makeSecret(page, `__e2e_atomic_sub_${stamp}`, sub)

		await unlockVault(page)
		const dialog = await openResolution(page, vault)
		await pick(page, dialog, 'Delete them')
		await confirmDelete(dialog)

		await expect(
			dialog.locator('.notecard, .notecard--error, [role="alert"]').first(),
		).toBeVisible({ timeout: 15_000 })
		await expect(dialog).toBeVisible()

		const after = await folders(page)
		expect(
			after.some((f) => f.id === vault),
			'the vault is still there',
		).toBe(true)
		expect(
			after.find((f) => f.id === sub)?.parentId,
			'the subfolder did not move',
		).toBe(vault)
		const d = await secretFolder(page, direct)
		expect(d.status, 'the direct secret was not deleted').toBe(200)
		expect(d.folderId).toBe(vault)
		expect((await secretFolder(page, subSecret)).folderId).toBe(sub)
	})
})
