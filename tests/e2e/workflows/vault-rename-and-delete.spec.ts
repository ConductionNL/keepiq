/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Renaming and deleting a vault from its menu in the app navigation.
 *
 * Each test makes its own vault through the API, drives the vault menu in the
 * browser and reads the outcome back from the navigation and from the API.
 * The secret used to prove a rename leaves contents alone carries an opaque
 * value: the rename never decrypts it, so nothing here needs a real cipher.
 */
import type { Page } from '@playwright/test'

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
 * Open the menu of a vault in the navigation and click one of its entries.
 *
 * NcActionButton puts the testid on its presentational list item, so the
 * click goes to the inner button, natively (the themed button swallows a
 * synthetic click).
 *
 * @param page    The page, unlocked.
 * @param id      The vault id.
 * @param testid  The testid of the menu entry.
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

test.describe('a vault is renamed and deleted from its menu', () => {
	const stamp = Date.now()
	const created: string[] = []

	test.afterEach(async ({ page }) => {
		for (const id of created.splice(0)) {
			await api(page, 'DELETE', `/folders/${id}?cascade=delete`).catch(
				() => null,
			)
		}
	})

	// @e2e secrets::rename-folder
	test('renaming a vault changes its name and leaves its secret where it was', async ({
		page,
	}) => {
		const NAME = `__e2e_vault_${stamp}`
		const RENAMED = `__e2e_renamed_${stamp}`
		const SECRET = `__e2e_in_vault_${stamp}`

		await gotoLockSettled(page)

		const folder = await api(page, 'POST', '/folders', { name: NAME })
		expect(folder.status, 'vault created').toBeLessThan(300)
		const folderId = String((folder.body as Row).id)
		created.push(folderId)
		const secret = await api(page, 'POST', '/secrets', {
			name: SECRET,
			key: btoa('opaque-ciphertext'),
			folderId,
		})
		expect(secret.status, 'secret created in the vault').toBe(201)
		const secretId = String((secret.body as Row).id)

		// Unlocking loads the app afresh, so the navigation lists the new vault.
		await unlockVault(page)
		await clickVaultAction(page, folderId, `nav-folder-edit-${folderId}`)

		const form = page.locator('.folder-form')
		await expect(form).toBeVisible({ timeout: 10_000 })
		await form
			.locator('input[type="text"]')
			.first()
			.fill(RENAMED, { force: true })
		await page
			.getByRole('button', { name: 'Save' })
			.evaluate((el: HTMLElement) => el.click())
		await expect(form).toHaveCount(0, { timeout: 15_000 })

		await expect(page.getByTestId(`nav-folder-${folderId}`)).toContainText(
			RENAMED,
			{ timeout: 15_000 },
		)
		await expect(
			page.getByTestId('nav-folder-tree').getByText(NAME, { exact: true }),
		).toHaveCount(0)

		const stored = (await folders(page)).find((f) => f.id === folderId)
		expect(stored?.name).toBe(RENAMED)
		const after = await api(page, 'GET', `/secrets/${secretId}`)
		expect(after.status).toBe(200)
		expect((after.body as Row).folderId).toBe(folderId)
		expect((after.body as Row).name).toBe(SECRET)
	})

	// @e2e secrets::delete-empty-folder
	test('deleting an empty vault removes it', async ({ page }) => {
		const NAME = `__e2e_empty_${stamp}`

		await gotoLockSettled(page)

		const folder = await api(page, 'POST', '/folders', { name: NAME })
		expect(folder.status, 'vault created').toBeLessThan(300)
		const folderId = String((folder.body as Row).id)
		created.push(folderId)

		await unlockVault(page)
		await clickVaultAction(page, folderId, `nav-folder-delete-${folderId}`)

		const dialog = page.getByRole('dialog', { name: 'Delete vault' })
		await expect(dialog).toBeVisible({ timeout: 10_000 })
		await expect(dialog).toContainText(
			'This vault is empty and will be removed permanently.',
		)
		await dialog
			.getByRole('button', { name: 'Delete vault' })
			.evaluate((el: HTMLElement) => el.click())
		await expect(dialog).toHaveCount(0, { timeout: 15_000 })

		await expect(page.getByTestId(`nav-folder-${folderId}`)).toHaveCount(0, {
			timeout: 15_000,
		})
		expect((await folders(page)).some((f) => f.id === folderId)).toBe(false)
	})
})
