/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Item types an administrator defines for everyone: the admin creates one on
 * the Item types section, and a user who picks it in the New secret dialog
 * cannot save while a required field is empty.
 *
 * The types the tests make are removed through the API afterwards.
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
 * Delete every type whose label starts with the e2e prefix.
 *
 * @param page The page.
 */
async function removeE2eTypes(page: Page): Promise<void> {
	for (const ty of await types(page)) {
		if (String(ty.label ?? '').startsWith('__e2e_server')) {
			await api(page, 'DELETE', `/secret-types/${ty.id}`).catch(() => null)
		}
	}
}

test.describe('item types the administrator defines for everyone', () => {
	const stamp = Date.now()
	const LABEL = `__e2e_server_${stamp}`

	test.beforeEach(async ({ page }) => {
		await gotoLockSettled(page)
	})

	test.afterEach(async ({ page }) => {
		await gotoLockSettled(page)
		await removeE2eTypes(page)
	})

	// @e2e admin-secret-types::an-administrator-creates-a-type
	test('a type made on the Item types page is offered in the New secret dialog', async ({
		page,
	}) => {
		await page.goto('/index.php/settings/admin/keepiq#general', {
			waitUntil: 'domcontentloaded',
		})
		const section = page.getByTestId('item-types-section')
		await expect(section).toBeVisible({ timeout: 60_000 })
		await page.getByTestId('item-types-new').click()

		await page.getByRole('dialog').getByLabel('Name').fill(LABEL)

		const addField = page.getByTestId('type-editor-add-field')
		const names = ['Host', 'Port', 'Root password']
		for (let i = 0; i < names.length; i++) {
			await addField.click()
			await page
				.getByTestId(`type-editor-field-${i}`)
				.getByLabel('Field name')
				.fill(names[i])
		}
		const pick = async (index: number, kind: string): Promise<void> => {
			const row = page.getByTestId(`type-editor-field-${index}`)
			await row.locator('.vs__dropdown-toggle').click()
			await page
				.locator('.vs__dropdown-option')
				.filter({ hasText: new RegExp(`^\\s*${kind}\\s*$`) })
				.click()
		}
		await pick(0, 'Web address')
		await pick(2, 'Hidden')
		await page
			.getByTestId('type-editor-field-0')
			.getByText('Required', { exact: true })
			.click()

		await page.getByRole('button', { name: 'Save', exact: true }).click()
		await expect(section.getByText(LABEL)).toBeVisible({ timeout: 15_000 })

		const stored = (await types(page)).find((ty) => ty.label === LABEL)
		expect(stored, 'the type is stored').toBeTruthy()
		expect(stored!.scope, 'it is global, so every user sees it').toBe('global')
		const fields = stored!.fields as Array<Record<string, unknown>>
		expect(fields.map((f) => [f.label, f.kind, Boolean(f.required)])).toEqual([
			['Host', 'url', true],
			['Port', 'text', false],
			['Root password', 'hidden', false],
		])

		// The New secret dialog now lists it as a choice.
		const vault = await api(page, 'POST', '/folders', {
			name: `__e2e_itemtypes_${stamp}`,
		})
		const vaultId = String((vault.body as Row).id)
		try {
			await unlockVault(page)
			await gotoVaultRoute(page, `folders/${vaultId}`)
			await expect(page.locator('.secret-list-view')).toBeVisible({
				timeout: 20_000,
			})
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
			const typeSelect = page.locator('.secret-form .v-select').first()
			await expect(typeSelect).toBeVisible({ timeout: 10_000 })
			await typeSelect.locator('.vs__dropdown-toggle').click()
			await expect(
				page.locator('.vs__dropdown-option').filter({ hasText: LABEL }),
			).toBeVisible()
		} finally {
			await api(page, 'DELETE', `/folders/${vaultId}?cascade=delete`).catch(
				() => null,
			)
		}
	})

	// @e2e admin-secret-types::a-user-fills-a-typed-item
	test('a required field left empty blocks the save and is marked', async ({
		page,
	}) => {
		const created = await api(page, 'POST', '/secret-types', {
			name: `e2e_server_${stamp}`,
			label: LABEL,
			scope: 'global',
			fields: [
				{ key: 'host', label: 'Host', kind: 'url', required: true },
				{ key: 'port', label: 'Port', kind: 'text', required: false },
			],
		})
		expect(created.status, 'the type is created').toBeLessThan(300)
		const vault = await api(page, 'POST', '/folders', {
			name: `__e2e_typed_item_${stamp}`,
		})
		const vaultId = String((vault.body as Row).id)
		try {
			await gotoLockSettled(page)
			await unlockVault(page)
			await gotoVaultRoute(page, `folders/${vaultId}`)
			await expect(page.locator('.secret-list-view')).toBeVisible({
				timeout: 20_000,
			})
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
			await form
				.locator('input[type="text"]')
				.first()
				.fill(`__e2e_typed_item_${stamp}`, { force: true })
			const typeSelect = form.locator('.v-select').first()
			await typeSelect.locator('.vs__dropdown-toggle').click()
			await page
				.locator('.vs__dropdown-option')
				.filter({ hasText: LABEL })
				.click()
			await expect(typeSelect.locator('.vs__selected')).toHaveText(LABEL)

			await expect(page.getByTestId('typed-field-host')).toBeVisible()
			await form
				.locator('input[type="password"]')
				.first()
				.fill('typed-value-0123456789', { force: true })
			await page.waitForTimeout(300)
			await page
				.getByRole('button', { name: 'Create secret' })
				.evaluate((el: HTMLElement) => el.click())

			await expect(form, 'the dialog stays open').toBeVisible()
			await expect(
				page.getByTestId('typed-fields').getByText('This field is required'),
			).toBeVisible()
			const list = await api(page, 'GET', '/secrets?limit=200')
			const body = list.body as Row[] | { items?: Row[] }
			const rows = Array.isArray(body) ? body : (body?.items ?? [])
			expect(
				rows.find((s) => s.name === `__e2e_typed_item_${stamp}`),
				'nothing was saved',
			).toBeFalsy()
		} finally {
			await api(page, 'DELETE', `/folders/${vaultId}?cascade=delete`).catch(
				() => null,
			)
		}
	})
})
