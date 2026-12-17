/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Comparing two versions of a secret from the Version history panel in the
 * detail sidebar: a changed password is marked and stays masked until
 * revealed, and two versions that hold the same values say that no field
 * changed.
 *
 * The secret is created through the app's own store (the browser encrypts the
 * value) and then edited through the Edit dialog, so every version is made the
 * way a user makes one.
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
const FIRST = 'first-Pass-4711!'
const SECOND = 'second-Pass-0815?'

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

/** Select the secret by name in the list, so its detail sidebar is open. */
async function openRow(page: Page, name: string): Promise<void> {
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
}

/** Edit the secret's password through the Edit dialog and save. */
async function editPassword(page: Page, name: string, value: string): Promise<void> {
	await openRow(page, name)
	await nativeClickByText(page, '.secret-detail__actions button', 'Edit')
	const form = page.locator('.secret-form')
	await expect(form).toBeVisible({ timeout: 10_000 })
	await form.locator('input[type="password"]').first().fill(value, { force: true })
	await page.waitForTimeout(300)
	await nativeClickByText(page, 'body button', 'Save')
	await expect(form).toHaveCount(0, { timeout: 15_000 })
}

/** Create a login in the last vault folder, open its folder, and return the folder and id. */
async function setUp(
	page: Page,
	name: string,
): Promise<{ folderId: string; id: string }> {
	await unlockVault(page)
	await openVault(page)
	const folders = (await api(page, 'GET', '/folders')) as Array<{ id: string }>
	const folderId = String(folders[folders.length - 1].id)
	const types = (await api(page, 'GET', '/secret-types')) as Array<{
		id: string
		name: string
	}>
	const login = types.find((t) => t.name === 'login')
	const id = await withStore<string>(
		page,
		'secret',
		`async (store, d) => (await store.createSecret({ name: d.name, key: d.value, typeId: d.typeId, folderId: d.folderId })).id`,
		{ name, value: FIRST, typeId: login!.id, folderId },
	)
	expect(id).toBeTruthy()
	await gotoVaultRoute(page, `folders/${folderId}`)
	// A fresh account is greeted by the setup walkthrough and the support dialog; they cover the page.
	for (const title of ['Set up Keepiq', 'Support Keepiq']) {
		const greeting = page.getByRole('dialog', { name: title })
		if (await greeting.isVisible({ timeout: 3_000 }).catch(() => false)) {
			await greeting
				.getByRole('button', { name: 'Close' })
				.first()
				.evaluate((el: HTMLElement) => el.click())
			await expect(greeting).toHaveCount(0, { timeout: 10_000 })
		}
	}
	return { folderId, id }
}

/** Open the version history panel of the selected secret. */
async function openHistory(
	page: Page,
	name: string,
	folderId: string,
): Promise<void> {
	// Leave and come back, so the sidebar loads the versions the edits made.
	await gotoVaultRoute(page, 'secrets')
	await gotoVaultRoute(page, `folders/${folderId}`)
	await openRow(page, name)
	await page
		.locator('.secret-detail__card')
		.locator('summary', { hasText: 'Advanced' })
		.evaluate((el: HTMLElement) => el.click())
	await expect(page.getByTestId('version-history-panel')).toBeVisible({
		timeout: 15_000,
	})
}

test.describe('secret version history: compare', () => {
	const stamp = Date.now()
	const ids: string[] = []

	test.afterEach(async ({ page }) => {
		for (const id of ids.splice(0)) {
			await api(page, 'DELETE', `/secrets/${id}`).catch(() => null)
		}
	})

	test('a changed password is marked in the comparison and stays masked until revealed', async ({
		page,
	}) => {
		// @e2e secret-version-history::an-owner-sees-what-changed-between-two-versions
		const NAME = `__e2e_cmp_${stamp}`
		const { id, folderId } = await setUp(page, NAME)
		ids.push(id)
		await editPassword(page, NAME, SECOND)

		await openHistory(page, NAME, folderId)
		await expect(page.getByTestId('version-1')).toBeVisible({ timeout: 15_000 })
		await page.getByTestId('version-pick-1').check({ force: true })
		await page.getByTestId('version-pick-current').check({ force: true })
		await page
			.getByTestId('version-compare')
			.evaluate((el: HTMLElement) => el.click())

		const dialog = page.getByTestId('version-compare-dialog')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await expect(dialog.getByTestId('version-compare-row-key')).toHaveAttribute(
			'data-changed',
			'true',
		)
		await expect(dialog.getByTestId('version-compare-row-name')).toHaveAttribute(
			'data-changed',
			'false',
		)
		await expect(dialog).not.toContainText(FIRST)
		await expect(dialog).not.toContainText(SECOND)

		await dialog
			.getByTestId('version-compare-reveal')
			.evaluate((el: HTMLElement) => el.click())
		await expect(dialog.getByTestId('version-compare-row-key')).toContainText(
			FIRST,
		)
		await expect(dialog.getByTestId('version-compare-row-key')).toContainText(
			SECOND,
		)
	})

	test('two versions with the same values say that no field changed', async ({
		page,
	}) => {
		// @e2e secret-version-history::two-identical-versions
		const NAME = `__e2e_same_${stamp}`
		const { id, folderId } = await setUp(page, NAME)
		ids.push(id)
		// Version 2 keeps SECOND; the last edit puts SECOND back, so version 2 equals the current value.
		await editPassword(page, NAME, SECOND)
		await editPassword(page, NAME, 'third-Pass-1337#')
		await editPassword(page, NAME, SECOND)

		await openHistory(page, NAME, folderId)
		await expect(page.getByTestId('version-2')).toBeVisible({ timeout: 15_000 })
		await page.getByTestId('version-pick-2').check({ force: true })
		await page.getByTestId('version-pick-current').check({ force: true })
		await page
			.getByTestId('version-compare')
			.evaluate((el: HTMLElement) => el.click())

		const dialog = page.getByTestId('version-compare-dialog')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await expect(dialog.getByTestId('version-compare-same')).toContainText(
			'No field changed',
		)
		await expect(dialog.locator('[data-changed="true"]')).toHaveCount(0)
	})
})
