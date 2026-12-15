/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Additional fields in the New secret and Edit dialogs: a reserved name is
 * refused with a reason, a member round-trips through encryption, and removing
 * the last member leaves none.
 */
import { expect, test } from '@playwright/test'
import {
	gotoVaultRoute,
	openVault,
	unlockVault,
} from './_workflow-helpers.ts'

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
async function _unused_createDisabled(page): Promise<boolean> {
	return page.evaluate(() => {
		const b = (
			Array.from(document.querySelectorAll('body button')) as HTMLButtonElement[]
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


const FORM = '.secret-form'

/** The input behind a data-testid, whether the id sits on the input or its wrapper. */
const inp = (id: string): string =>
	`input[data-testid="${id}"], textarea[data-testid="${id}"], [data-testid="${id}"] input, [data-testid="${id}"] textarea`

async function setup(page): Promise<string> {
	await unlockVault(page)
	await openVault(page)
	const folders = await apiFolders(page)
	expect(folders.length, 'the vault must carry a folder').toBeGreaterThan(0)
	const folderId = String(folders[folders.length - 1].id)
	await gotoVaultRoute(page, `folders/${folderId}`)
	await expect(page.locator(SecretList)).toBeVisible({ timeout: 20_000 })
	return folderId
}

async function openNewSecret(page): Promise<void> {
	await nativeClickByText(page, `${SecretList} .cn-actions-bar button`, 'New secret')
	await expect(page.locator(FORM)).toBeVisible({ timeout: 10_000 })
}

async function addField(page, name: string, value?: string): Promise<void> {
	const form = page.locator(FORM)
	await form.locator(inp('additional-field-new-name')).fill(name, { force: true })
	await page.evaluate(() => {
		;(document.querySelector('[data-testid="additional-field-add"]') as HTMLButtonElement)?.click()
	})
	if (value !== undefined) {
		await form
			.locator(inp('additional-field-value-0'))
			.first()
			.fill(value, { force: true })
	}
}

async function openRow(page, name: string): Promise<void> {
	await expect(page.locator('.secret-list-item', { hasText: name })).toBeVisible({ timeout: 15_000 })
	await page.evaluate((n) => {
		const r = Array.from(document.querySelectorAll('.secret-list-item')).find((i) =>
			(i.textContent || '').includes(n),
		)
		;(r as HTMLElement | undefined)?.click()
	}, name)
	await expect(page.locator('.secret-detail__card')).toBeVisible({ timeout: 20_000 })
}

test.describe('Workflow: additional fields in the secret dialogs, secrets-write-ui', () => {
	test('a reserved name is refused with a reason and no row is added', async ({ page }) => {
		// @e2e secrets-write-ui::a-reserved-name-is-refused-as-an-additional-field
		await setup(page)
		await openNewSecret(page)
		for (const reserved of ['key', 'login', 'url']) {
			await addField(page, reserved)
			await expect(page.locator('[data-testid="additional-field-error"]')).toBeVisible({ timeout: 5_000 })
			await expect(page.locator('[data-testid="additional-field-row-0"]')).toHaveCount(0)
		}
	})

	test('an additional field round-trips, and removing the last one leaves none', async ({ page }) => {
		// @e2e secrets-write-ui::create-a-secret-with-additional-fields
		// @e2e secrets-write-ui::edit-an-existing-additional-field
		const NAME = `__e2e_addl_${Date.now()}`
		await setup(page)
		await openNewSecret(page)
		const form = page.locator(FORM)
		await form.locator('input[type="text"]').first().fill(NAME, { force: true })
		await form.locator('input[type="password"]').first().fill('main-value', { force: true })
		await addField(page, 'client-id', 'abc-123-Æ')
		await page.waitForTimeout(300)
		await nativeClickByText(page, 'body button', 'Create secret')
		await expect(form).toHaveCount(0, { timeout: 15_000 })

		// Re-open through Edit: the member is shown decrypted.
		await openRow(page, NAME)
		await nativeClickByText(page, '.secret-detail__actions button', 'Edit')
		await expect(form).toBeVisible({ timeout: 10_000 })
		await expect(form.locator(inp('additional-field-name-0'))).toHaveValue('client-id', { timeout: 10_000 })
		await expect(
			form.locator(inp('additional-field-value-0')).first(),
		).toHaveValue('abc-123-Æ')

		// Remove it and save: re-opening shows no additional fields.
		await page.evaluate(() => {
			;(document.querySelector('[data-testid="additional-field-remove-0"]') as HTMLButtonElement)?.click()
		})
		await expect(form.locator('[data-testid="additional-fields-empty"]')).toBeVisible()
		await nativeClickByText(page, 'body button', 'Save')
		await expect(form).toHaveCount(0, { timeout: 15_000 })
		await expect(page.locator('.secret-detail__card')).toBeVisible({ timeout: 20_000 })
		await nativeClickByText(page, '.secret-detail__actions button', 'Edit')
		await expect(form).toBeVisible({ timeout: 10_000 })
		await expect(form.locator('[data-testid="additional-fields-empty"]')).toBeVisible({ timeout: 10_000 })
		await expect(form.locator('[data-testid="additional-field-row-0"]')).toHaveCount(0)
		await nativeClickByText(page, 'body button', 'Cancel')

		const created = await apiFind(page, NAME)
		expect(created).toBeTruthy()
		await apiDelete(page, created.id)
	})
})
