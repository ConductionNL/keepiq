/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The "New secret" dialog: Create stays disabled until a name and a value are
 * entered, and a secret created from inside a folder lands in that folder.
 */
import { expect, test } from '@playwright/test'
import { gotoVaultRoute, openVault, unlockVault } from './_workflow-helpers.ts'

const SecretList = '.secret-list-view'
const API = '/index.php/apps/keepiq/api/v1'

const REQ_TOKEN = `(() => {
	const head = document.querySelector('head[data-requesttoken]');
	return (head && head.getAttribute('data-requesttoken'))
		|| (window.OC && window.OC.requestToken) || '';
})()`

/** Native DOM click on the first button matching the selector and text. */
async function nativeClickByText(
	page,
	selector: string,
	text: string,
): Promise<void> {
	await page.evaluate(
		({ selector, text }) => {
			const b = (
				Array.from(
					document.querySelectorAll(selector),
				) as HTMLButtonElement[]
			).find((x) => new RegExp(text, 'i').test(x.textContent || ''))
			if (b) {
				b.click()
			}
		},
		{ selector, text },
	)
}

/** The Create button state, read from the DOM (the themed button swallows synthetic clicks). */
async function createDisabled(page): Promise<boolean> {
	return page.evaluate(() => {
		const b = (
			Array.from(
				document.querySelectorAll('body button'),
			) as HTMLButtonElement[]
		).find((x) => /create secret/i.test(x.textContent || ''))
		return b ? b.disabled : true
	})
}

async function apiFolders(page): Promise<Array<{ id: string }>> {
	return page.evaluate(
		async ({ tokExpr, api }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(`${api}/folders`, {
				credentials: 'include',
				headers: { requesttoken: token },
			})
			const body = await res.json()
			return body.items || body || []
		},
		{ tokExpr: REQ_TOKEN, api: API },
	)
}

async function apiFind(page, name: string) {
	return page.evaluate(
		async ({ tokExpr, api, name }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(`${api}/secrets?limit=200`, {
				credentials: 'include',
				headers: { requesttoken: token },
			})
			const body = await res.json()
			return (body.items || []).find((s) => s.name === name) || null
		},
		{ tokExpr: REQ_TOKEN, api: API, name },
	)
}

async function apiDelete(page, id: string): Promise<void> {
	await page.evaluate(
		async ({ tokExpr, api, id }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			await fetch(`${api}/secrets/${id}`, {
				method: 'DELETE',
				credentials: 'include',
				headers: { requesttoken: token },
			})
		},
		{ tokExpr: REQ_TOKEN, api: API, id },
	)
}

test.describe('Workflow: New secret dialog validation, secrets-write-ui', () => {
	test('Create stays disabled until name and value are entered, and sends no request', async ({
		page,
	}) => {
		// @e2e secrets-write-ui::name-and-value-are-required
		const posts: string[] = []
		page.on('request', (req) => {
			if (req.method() === 'POST' && req.url().includes(`${API}/secrets`)) {
				posts.push(req.url())
			}
		})

		await unlockVault(page)
		await openVault(page)
		const folders = await apiFolders(page)
		expect(folders.length, 'the vault must carry a folder').toBeGreaterThan(0)
		await gotoVaultRoute(page, `folders/${folders[0].id}`)
		await expect(page.locator(SecretList)).toBeVisible({ timeout: 20_000 })

		await nativeClickByText(
			page,
			`${SecretList} .cn-actions-bar button`,
			'New secret',
		)
		const form = page.locator('.secret-form')
		await expect(form).toBeVisible({ timeout: 10_000 })

		// Empty name and empty value.
		expect(await createDisabled(page)).toBe(true)

		// A name alone is not enough.
		await form
			.locator('input[type="text"]')
			.first()
			.fill('__e2e_required', { force: true })
		await page.waitForTimeout(300)
		expect(await createDisabled(page)).toBe(true)

		// A value alone is not enough either.
		await form.locator('input[type="text"]').first().fill('', { force: true })
		await form
			.locator('input[type="password"]')
			.first()
			.fill('only-a-value', { force: true })
		await page.waitForTimeout(300)
		expect(await createDisabled(page)).toBe(true)

		// Both together enable it.
		await form
			.locator('input[type="text"]')
			.first()
			.fill('__e2e_required', { force: true })
		await page.waitForTimeout(300)
		expect(await createDisabled(page)).toBe(false)

		// Forcing the click on the disabled state sends nothing: clear the value again.
		await form
			.locator('input[type="password"]')
			.first()
			.fill('', { force: true })
		await page.waitForTimeout(300)
		expect(await createDisabled(page)).toBe(true)
		await nativeClickByText(page, 'body button', 'Create secret')
		await page.waitForTimeout(500)
		expect(posts, 'no create request may leave the page').toEqual([])
		expect(await apiFind(page, '__e2e_required')).toBeFalsy()
	})

	test('a secret created from a folder defaults to and persists that folder', async ({
		page,
	}) => {
		// @e2e secrets-write-ui::create-a-secret-inside-the-current-folder
		const NAME = `__e2e_infolder_${Date.now()}`
		await unlockVault(page)
		await openVault(page)
		const folders = await apiFolders(page)
		expect(folders.length).toBeGreaterThan(0)
		const folderId = String(folders[folders.length - 1].id)
		await gotoVaultRoute(page, `folders/${folderId}`)
		await expect(page.locator(SecretList)).toBeVisible({ timeout: 20_000 })

		await nativeClickByText(
			page,
			`${SecretList} .cn-actions-bar button`,
			'New secret',
		)
		const form = page.locator('.secret-form')
		await expect(form).toBeVisible({ timeout: 10_000 })
		await form.locator('input[type="text"]').first().fill(NAME, { force: true })
		await form
			.locator('input[type="password"]')
			.first()
			.fill('in-folder-value', { force: true })
		await page.waitForTimeout(300)
		await nativeClickByText(page, 'body button', 'Create secret')
		await expect(form).toHaveCount(0, { timeout: 15_000 })

		const created = await apiFind(page, NAME)
		expect(created, 'the secret must exist').toBeTruthy()
		expect(String(created.folderId)).toBe(folderId)
		await apiDelete(page, created.id)
	})
})
