/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Two secrets scenarios driven through the UI:
 *  - a folder's list shows only the secrets filed in that folder;
 *  - a secure note is created from the New secret dialog (type Secure note),
 *    stored as type `note` with its text encrypted, and the detail sidebar
 *    shows the text under the label Note.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	gotoVaultRoute,
	openVault,
	READ_REQUEST_TOKEN,
	unlockVault,
} from './_workflow-helpers.ts'

const SecretList = '.secret-list-view'
const API = '/index.php/apps/keepiq/api/v1'

type Row = Record<string, any> & { id: string; name: string }

/** Call the Keepiq API from inside the page, with the page's request token. */
async function api(
	page: Page,
	method: string,
	path: string,
	body?: unknown,
): Promise<{ status: number; body: any }> {
	return page.evaluate(
		async ({ tokExpr, api, method, path, body }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(`${api}${path}`, {
				method,
				credentials: 'include',
				headers: { requesttoken: token, 'Content-Type': 'application/json' },
				body: body === undefined ? undefined : JSON.stringify(body),
			})
			return { status: res.status, body: await res.json().catch(() => null) }
		},
		{ tokExpr: READ_REQUEST_TOKEN, api: API, method, path, body },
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

test.describe('Workflow: secrets in a folder and secure notes', () => {
	const stamp = Date.now()
	const folderIds: string[] = []
	const secretIds: string[] = []

	test.afterEach(async ({ page }) => {
		for (const id of secretIds.splice(0)) {
			await api(page, 'DELETE', `/secrets/${id}`).catch(() => null)
		}
		for (const id of folderIds.splice(0).reverse()) {
			await api(page, 'DELETE', `/folders/${id}?cascade=delete`).catch(
				() => null,
			)
		}
	})

	// @e2e secrets::list-secrets-in-a-folder
	test('a folder lists only the secrets filed in it', async ({ page }) => {
		const IN_A = `__e2e_list_in_a_${stamp}`
		const IN_B = `__e2e_list_in_b_${stamp}`

		await unlockVault(page)
		await openVault(page)

		const a = await api(page, 'POST', '/folders', {
			name: `__e2e_list_a_${stamp}`,
		})
		const b = await api(page, 'POST', '/folders', {
			name: `__e2e_list_b_${stamp}`,
		})
		expect(a.status).toBeLessThan(300)
		expect(b.status).toBeLessThan(300)
		const folderA = String((a.body as Row).id)
		const folderB = String((b.body as Row).id)
		folderIds.push(folderA, folderB)

		for (const [name, folderId] of [
			[IN_A, folderA],
			[IN_B, folderB],
		] as const) {
			const res = await api(page, 'POST', '/secrets', {
				name,
				key: btoa('opaque-ciphertext'),
				folderId,
			})
			expect(res.status, `${name} created`).toBe(201)
			secretIds.push(String((res.body as Row).id))
		}

		await gotoVaultRoute(page, `folders/${folderA}`)
		await expect(page.locator(SecretList)).toBeVisible({ timeout: 20_000 })
		await expect(
			page.locator('.secret-list-item', { hasText: IN_A }),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			page.locator('.secret-list-item', { hasText: IN_B }),
		).toHaveCount(0)

		await gotoVaultRoute(page, `folders/${folderB}`)
		await expect(
			page.locator('.secret-list-item', { hasText: IN_B }),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			page.locator('.secret-list-item', { hasText: IN_A }),
		).toHaveCount(0)
	})

	// @e2e secrets::a-vault-user-keeps-the-alarm-codes-as-a-secure-note
	test('a secure note is stored as type note and shown under Note', async ({
		page,
	}) => {
		const NAME = `__e2e_note_${stamp}`
		const TEXT = `alarm codes ${stamp}: 4711 / 0815`

		await unlockVault(page)
		await openVault(page)
		const folders = await api(page, 'GET', '/folders')
		const list = Array.isArray(folders.body)
			? folders.body
			: folders.body.items || []
		expect(list.length, 'the vault must carry a folder').toBeGreaterThan(0)
		const folderId = String(list[list.length - 1].id)
		await gotoVaultRoute(page, `folders/${folderId}`)
		await expect(page.locator(SecretList)).toBeVisible({ timeout: 20_000 })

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

		await nativeClickByText(
			page,
			`${SecretList} .cn-actions-bar button`,
			'New secret',
		)
		const form = page.locator('.secret-form')
		await expect(form).toBeVisible({ timeout: 10_000 })

		await form.locator('input[type="text"]').first().fill(NAME, { force: true })
		const typeSelect = form.locator('.v-select').first()
		await form.getByRole('combobox', { name: 'Type' }).click()
		await page.getByRole('option', { name: 'Secure Note', exact: true }).click()
		await expect(typeSelect.locator('.vs__selected').first()).toHaveText(
			'Secure Note',
		)

		// The value field is now the multiline Note field; no username or address is entered.
		const note = form.getByTestId('secret-value-multiline')
		await expect(note).toBeVisible({ timeout: 10_000 })
		await note.locator('textarea').or(note).first().fill(TEXT, { force: true })
		await page.waitForTimeout(300)
		await nativeClickByText(page, 'body button', 'Create secret')
		await expect(form).toHaveCount(0, { timeout: 15_000 })

		const all = await api(page, 'GET', '/secrets?limit=200')
		const created = ((all.body.items || []) as Row[]).find(
			(s) => s.name === NAME,
		)
		expect(created, 'the note is stored').toBeTruthy()
		secretIds.push(created!.id)
		const types = await api(page, 'GET', '/secret-types')
		const typeList = (
			Array.isArray(types.body) ? types.body : types.body.items || []
		) as Row[]
		const noteType = typeList.find((t) => t.name === 'note')
		expect(noteType, 'the system type note exists').toBeTruthy()
		expect(String(created!.typeId)).toBe(String(noteType!.id))
		expect(
			JSON.stringify(created),
			'the text never reaches the API in clear',
		).not.toContain(TEXT)

		await page.evaluate((n) => {
			const r = Array.from(
				document.querySelectorAll('.secret-list-item'),
			).find((i) => (i.textContent || '').includes(n))
			;(r as HTMLElement | undefined)?.click()
		}, NAME)
		const card = page.locator('.secret-detail__card')
		await expect(card).toBeVisible({ timeout: 20_000 })
		await expect(card.getByLabel('Note', { exact: true })).toBeVisible({
			timeout: 15_000,
		})
		const input = card.getByLabel('Note', { exact: true })
		await expect(input, 'the note stays masked until shown').toHaveAttribute(
			'type',
			'password',
		)
		await card
			.getByRole('button', { name: 'Show' })
			.first()
			.evaluate((el: HTMLElement) => el.click())
		await expect(input).toHaveValue(TEXT, { timeout: 15_000 })
	})
})
