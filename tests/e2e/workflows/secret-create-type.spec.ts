/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The type a secret is created with in the "New secret" dialog: the type the
 * user picks, or Login when they leave the type alone.
 *
 * Each test makes its own vault through the API, creates the secret through
 * the dialog (the value is encrypted in the browser) and reads the stored
 * typeId back from the API.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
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
 * The secret types the API lists.
 *
 * @param page The page.
 * @return The type rows.
 */
async function types(page: Page): Promise<Row[]> {
	const res = await api(page, 'GET', '/secret-types')
	const body = res.body as Row[] | { items?: Row[] }
	return Array.isArray(body) ? body : (body?.items ?? [])
}

/**
 * Find a secret by exact name through the list API.
 *
 * @param page The page.
 * @param name The secret name.
 * @return The secret row, or undefined.
 */
async function findSecret(page: Page, name: string): Promise<Row | undefined> {
	const res = await api(page, 'GET', '/secrets?limit=200')
	const body = res.body as Row[] | { items?: Row[] }
	const rows = Array.isArray(body) ? body : (body?.items ?? [])
	return rows.find((s) => s.name === name)
}

/**
 * Open the "New secret" dialog from a vault, fill the name and the value.
 *
 * @param page    The page, unlocked.
 * @param folder  The vault to create in.
 * @param name    The secret name.
 * @return Resolves with the dialog open and filled.
 */
async function openCreate(page: Page, folder: string, name: string): Promise<void> {
	await gotoVaultRoute(page, `folders/${folder}`)
	await expect(page.locator('.secret-list-view')).toBeVisible({ timeout: 20_000 })
	await page.evaluate(() => {
		const b = (
			Array.from(
				document.querySelectorAll(
					'.secret-list-view .cn-actions-bar button',
				),
			) as HTMLButtonElement[]
		).find((x) => /New secret/i.test(x.textContent || ''))
		b?.click()
	})
	const form = page.locator('.secret-form')
	await expect(form).toBeVisible({ timeout: 10_000 })
	await form.locator('input[type="text"]').first().fill(name, { force: true })
}

/**
 * Fill the value and press "Create secret".
 *
 * @param page The page, with the dialog open.
 */
async function submit(page: Page): Promise<void> {
	const form = page.locator('.secret-form')
	await form
		.locator('input[type="password"]')
		.first()
		.fill('typed-value-0123456789', { force: true })
	await page.waitForTimeout(300)
	await page
		.getByRole('button', { name: 'Create secret' })
		.evaluate((el: HTMLElement) => el.click())
	await expect(form).toHaveCount(0, { timeout: 15_000 })
}

test.describe('a secret is created with the type the user picks, Login otherwise', () => {
	const stamp = Date.now()
	let vault = ''

	test.beforeEach(async ({ page }) => {
		await gotoLockSettled(page)
		const res = await api(page, 'POST', '/folders', {
			name: `__e2e_types_${stamp}_${test.info().title.length}`,
		})
		expect(res.status).toBeLessThan(300)
		vault = String((res.body as Row).id)
	})

	test.afterEach(async ({ page }) => {
		await api(page, 'DELETE', `/folders/${vault}?cascade=delete`).catch(
			() => null,
		)
	})

	// @e2e secrets::create-secret-with-type
	test('the type picked in the dialog is the type the secret is stored with', async ({
		page,
	}) => {
		const NAME = `__e2e_typed_${stamp}`
		await unlockVault(page)
		const apiKey = (await types(page)).find((t) => t.name === 'api_key')
		expect(apiKey, 'the api_key system type is seeded').toBeTruthy()

		await openCreate(page, vault, NAME)
		const typeSelect = page.locator('.secret-form .v-select').first()
		await typeSelect.locator('.vs__dropdown-toggle').click()
		const label = String(apiKey!.label || apiKey!.name)
		await page.getByRole('option', { name: label, exact: true }).click()
		await expect(typeSelect.locator('.vs__selected')).toHaveText(label)
		await submit(page)

		const stored = await findSecret(page, NAME)
		expect(stored, 'the secret is stored').toBeTruthy()
		expect(String(stored!.typeId), 'it references the picked type').toBe(
			String(apiKey!.id),
		)
	})

	// @e2e secrets::create-secret-without-type
	test('leaving the type alone stores the secret as a Login', async ({ page }) => {
		const NAME = `__e2e_untyped_${stamp}`
		await unlockVault(page)
		const login = (await types(page)).find((t) => t.name === 'login')
		expect(login, 'the login system type is seeded').toBeTruthy()

		await openCreate(page, vault, NAME)
		await expect(
			page.locator('.secret-form .v-select').first().locator('.vs__selected'),
		).toHaveText(String(login!.label || login!.name))
		await submit(page)

		const stored = await findSecret(page, NAME)
		expect(stored, 'the secret is stored').toBeTruthy()
		expect(String(stored!.typeId), 'it defaults to the login type').toBe(
			String(login!.id),
		)
	})
})
