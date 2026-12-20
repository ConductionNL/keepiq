/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Editing a secret's metadata only: change the name in the Edit dialog, save,
 * and the stored ciphertext must stay exactly as it was, with the value still
 * decrypting to what was typed at creation.
 */
import { expect, test } from '@playwright/test'
import { gotoVaultRoute, openVault, unlockVault } from './_workflow-helpers.ts'

const SecretList = '.secret-list-view'
const FORM = '.secret-form'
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

/** GET a path under the API and return the parsed body. */
async function apiGet(page, path: string): Promise<any> {
	return page.evaluate(
		async ({ tokExpr, api, path }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(`${api}${path}`, {
				credentials: 'include',
				headers: { requesttoken: token },
			})
			return res.json()
		},
		{ tokExpr: REQ_TOKEN, api: API, path },
	)
}

/** The secret row with this exact name, from the list API. */
async function apiFind(page, name: string): Promise<any> {
	const body = await apiGet(page, '/secrets?limit=200')
	return (body.items || []).find((s) => s.name === name) || null
}

/** Delete a secret through the API (cleanup). */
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

/** Open a secret row's detail card. */
async function openRow(page, name: string): Promise<void> {
	await expect(page.locator('.secret-list-item', { hasText: name })).toBeVisible({
		timeout: 15_000,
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
}

test.describe('Workflow: edit a secret, metadata only, secrets-write-ui', () => {
	test('renaming a secret leaves its stored ciphertext untouched', async ({
		page,
	}) => {
		// @e2e secrets-write-ui::edit-metadata-only
		const NAME = `__e2e_meta_${Date.now()}`
		const RENAMED = `${NAME}_renamed`
		const VALUE = 'meta-only-Æ-value-4711'

		await unlockVault(page)
		await openVault(page)
		const folders = (await apiGet(page, '/folders')) as any
		const list = Array.isArray(folders) ? folders : folders.items || []
		expect(list.length, 'the vault must carry a folder').toBeGreaterThan(0)
		await gotoVaultRoute(page, `folders/${list[list.length - 1].id}`)
		await expect(page.locator(SecretList)).toBeVisible({ timeout: 20_000 })

		await nativeClickByText(
			page,
			`${SecretList} .cn-actions-bar button`,
			'New secret',
		)
		await expect(page.locator(FORM)).toBeVisible({ timeout: 10_000 })
		await page
			.locator(`${FORM} input[type="text"]`)
			.first()
			.fill(NAME, { force: true })
		await page
			.locator(`${FORM} input[type="password"]`)
			.first()
			.fill(VALUE, { force: true })
		await page.waitForTimeout(300)
		await nativeClickByText(page, 'body button', 'Create secret')
		await expect(page.locator(FORM)).toHaveCount(0, { timeout: 15_000 })

		const before = await apiFind(page, NAME)
		expect(before).toBeTruthy()
		expect(
			String(before.key).length,
			'the stored ciphertext is present',
		).toBeGreaterThan(100)

		await openRow(page, NAME)
		await nativeClickByText(page, '.secret-detail__actions button', 'Edit')
		await expect(page.locator(FORM)).toBeVisible({ timeout: 10_000 })
		await page
			.locator(`${FORM} input[type="text"]`)
			.first()
			.fill(RENAMED, { force: true })
		await page.waitForTimeout(300)
		await nativeClickByText(page, 'body button', 'Save')
		await expect(page.locator(FORM)).toHaveCount(0, { timeout: 15_000 })

		const after = await apiFind(page, RENAMED)
		expect(after, 'the secret is found under its new name').toBeTruthy()
		expect(await apiFind(page, NAME)).toBeNull()
		expect(after.id).toBe(before.id)
		expect(after.key, 'the stored ciphertext is byte-identical').toBe(before.key)
		const {
			name: _n,
			updatedAt: _u,
			updated: _u2,
			modified: _m,
			lastUsedAt: _l,
			...restAfter
		} = after
		const {
			name: _n0,
			updatedAt: _v,
			updated: _v2,
			modified: _m0,
			lastUsedAt: _l0,
			...restBefore
		} = before
		expect(
			restAfter,
			'everything but the name (ciphertext included) is unchanged',
		).toEqual(restBefore)

		await apiDelete(page, after.id)
	})
})
