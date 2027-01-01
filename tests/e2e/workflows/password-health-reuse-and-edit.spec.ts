/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Password health findings that depend on the stored values: identical
 * passwords are flagged as reused, a changed password clears the flag and
 * is re-analysed in the same session, and key material is never
 * strength-scored.
 *
 * Secrets are created through the app's own store, so the browser encrypts
 * the values exactly as the New secret dialog does.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { withStore } from './_vault-actions.ts'
import {
	gotoVaultRoute,
	openVault,
	READ_REQUEST_TOKEN,
	unlockVault,
} from './_workflow-helpers.ts'

const API = '/index.php/apps/keepiq/api/v1'
const WEAK = 'Summer2024!'
const STRONG = 'vK9#qL2$wZ7!pR4&xT6@mN8*'
const PEM = '-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----'

async function api(page: Page, method: string, path: string): Promise<any> {
	return page.evaluate(
		async ({ tokExpr, api, method, path }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(`${api}${path}`, {
				method,
				credentials: 'include',
				headers: { requesttoken: token },
			})
			return res.json().catch(() => null)
		},
		{ tokExpr: READ_REQUEST_TOKEN, api: API, method, path },
	)
}

/** Create a login secret whose value the browser encrypts; returns its id. */
async function makeLogin(
	page: Page,
	name: string,
	value: string,
	folderId: string,
): Promise<string> {
	const types = (await api(page, 'GET', '/secret-types')) as Array<{
		id: string
		name: string
	}>
	const login = types.find((t) => t.name === 'login')
	expect(login, 'the login type').toBeTruthy()
	const id = await withStore<string>(
		page,
		'secret',
		`async (store, d) => (await store.createSecret({ name: d.name, key: d.value, typeId: d.typeId, folderId: d.folderId })).id`,
		{ name, value, typeId: login!.id, folderId },
	)
	expect(id, `stored ${name}`).toBeTruthy()
	return id
}

/** Open a secret by name in the list, press Edit, set a new password and save. */
async function editPassword(page: Page, name: string, value: string): Promise<void> {
	await expect(page.locator('.secret-list-item', { hasText: name })).toBeVisible({
		timeout: 20_000,
	})
	await page.evaluate((n) => {
		const r = Array.from(document.querySelectorAll('.secret-list-item')).find(
			(i) => (i.textContent || '').includes(n),
		)
		;(r as HTMLElement | undefined)?.click()
	}, name)
	await expect(page.locator('.secret-detail__card')).toBeVisible({
		timeout: 20_000,
	})
	await nativeClickByText(page, '.secret-detail__actions button', 'Edit')
	const form = page.locator('.secret-form')
	await expect(form).toBeVisible({ timeout: 10_000 })
	await form.locator('input[type="password"]').first().fill(value, { force: true })
	await page.waitForTimeout(300)
	await nativeClickByText(page, 'body button', 'Save')
	await expect(form).toHaveCount(0, { timeout: 15_000 })
}

/** Native DOM click on the first button matching the selector and text. */
async function nativeClickByText(
	page: Page,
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

async function openReport(page: Page): Promise<void> {
	await gotoVaultRoute(page, 'password-health')
	await expect(page.getByTestId('health-score')).toBeVisible({ timeout: 30_000 })
}

test.describe('password health: reuse, edits and key material', () => {
	const stamp = Date.now()
	const ids: string[] = []

	test.afterEach(async ({ page }) => {
		for (const id of ids.splice(0)) {
			await api(page, 'DELETE', `/secrets/${id}`).catch(() => null)
		}
	})

	test('two identical passwords are flagged as reused and a change clears both flags', async ({
		page,
	}) => {
		// @e2e password-health::identical-passwords-flagged
		// @e2e password-health::fix-clears-the-flag
		await unlockVault(page)
		await openVault(page)
		const folders = (await api(page, 'GET', '/folders')) as Array<{ id: string }>
		const folderId = String(folders[folders.length - 1].id)
		const a = await makeLogin(page, `__e2e_reuse_a_${stamp}`, WEAK, folderId)
		const b = await makeLogin(page, `__e2e_reuse_b_${stamp}`, WEAK, folderId)
		ids.push(a, b)

		await openReport(page)
		const reused = page.getByTestId('category-reused')
		await expect(reused.getByTestId(`finding-${a}`)).toBeVisible({
			timeout: 20_000,
		})
		await expect(reused.getByTestId(`finding-${b}`)).toBeVisible()
		await expect(reused.getByTestId(`finding-${a}`)).toContainText(
			'shared with 2 secrets',
		)
		await expect(reused.getByTestId(`finding-${b}`)).toContainText(
			'shared with 2 secrets',
		)

		// Change one of the two, without leaving the session.
		await gotoVaultRoute(page, `folders/${folderId}`)
		await editPassword(page, `__e2e_reuse_b_${stamp}`, STRONG)
		await openReport(page)
		await expect(
			page.getByTestId('category-reused').getByTestId(`finding-${a}`),
		).toHaveCount(0, { timeout: 20_000 })
		await expect(
			page.getByTestId('category-reused').getByTestId(`finding-${b}`),
		).toHaveCount(0)
	})

	test('a private key is neither scored nor listed among the weak passwords', async ({
		page,
	}) => {
		// @e2e password-health::key-material-not-strength-scored
		await unlockVault(page)
		await openVault(page)
		const folders = (await api(page, 'GET', '/folders')) as Array<{ id: string }>
		const folderId = String(folders[folders.length - 1].id)
		const key = await makeLogin(page, `__e2e_pem_${stamp}`, PEM, folderId)
		const weak = await makeLogin(page, `__e2e_pem_weak_${stamp}`, WEAK, folderId)
		ids.push(key, weak)

		await openReport(page)
		await expect(
			page.getByTestId('category-weak').getByTestId(`finding-${weak}`),
		).toBeVisible({ timeout: 20_000 })
		await expect(
			page.getByTestId('category-weak').getByTestId(`finding-${key}`),
		).toHaveCount(0)

		await gotoVaultRoute(page, `folders/${folderId}`)
		await expect(page.getByTestId(`strength-badge-${weak}`)).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByTestId(`strength-badge-${key}`)).toHaveCount(0)
	})
})
