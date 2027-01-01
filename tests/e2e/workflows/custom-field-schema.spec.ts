/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow: a custom field's schema in the browser
 * (openspec/specs/vault-custom-fields/spec.md).
 *
 * Logins are stored through the app's own secret store, so the browser
 * encrypts the additional fields and their `@schema` exactly as the dialogs
 * do. Then, on the detail sidebar and in the edit dialog:
 *
 * - an object field without `hidden` shows in the read-only JSON viewer with
 *   a Copy action, not masked;
 * - a login saved without any `@schema` shows every field as plain text;
 * - an owner makes Port a number from 1 to 65535 in Advanced and saves; the
 *   edit dialog then reads that schema back, and the sidebar lists Port and
 *   no `@schema` field;
 * - 70000 in that Port field is refused with "Enter at most 65535." and Save
 *   stays disabled;
 * - lowering a text field's maximum length below its stored value blocks
 *   Save until the limit is raised again.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { withStore } from './_vault-actions.ts'
import { api } from './_vault-users.ts'
import { gotoVaultRoute, openVault, unlockVault } from './_workflow-helpers.ts'

const RUN = Date.now().toString(36)
const LONG = 'abcdefghij'.repeat(4)

/**
 * Store a login with additional fields through the secret store.
 *
 * @param page An unlocked page.
 * @param name The login's name.
 * @param additionalFields The fields, `@schema` included when wanted.
 * @return The new secret's id.
 */
async function storeLogin(
	page: Page,
	name: string,
	additionalFields: Record<string, unknown>,
): Promise<string> {
	const types = await api(page, 'GET', '/secret-types')
	const login = (types.body as Array<{ id: string; name: string }>).find(
		(t) => t.name === 'login',
	)
	expect(login, 'the login secret type').toBeTruthy()
	const id = await withStore<string>(
		page,
		'secret',
		`async (store, data) => {
			const created = await store.createSecret({
				name: data.name,
				url: 'https://example.com',
				key: 'e2e-password',
				typeId: data.typeId,
				additionalFields: data.fields,
			})
			return created.id
		}`,
		{ name, typeId: login?.id, fields: additionalFields },
	)
	expect(id, `stored ${name}`).toBeTruthy()
	return id
}

/**
 * Open a secret's detail sidebar and return the item of one custom field.
 *
 * @param page An unlocked page.
 * @param id The secret.
 * @param field The field's name.
 */
async function sidebarField(page: Page, id: string, field: string) {
	await gotoVaultRoute(page, `secrets/${id}`)
	await expect(page.locator('.secret-detail__card')).toBeVisible({
		timeout: 30_000,
	})
	const item = page.locator('.secret-detail__extra-item').filter({
		has: page.locator('dt', { hasText: new RegExp(`^\\s*${field}\\s*$`) }),
	})
	await expect(item).toBeVisible({ timeout: 15_000 })
	return item
}

/**
 * Open the edit dialog of a login from its detail sidebar.
 *
 * @param page An unlocked page.
 * @param id The login's id.
 */
async function openEdit(page: Page, id: string) {
	await gotoVaultRoute(page, `secrets/${id}`)
	await expect(page.locator('.secret-detail__actions')).toBeVisible({
		timeout: 30_000,
	})
	await page.evaluate(() => {
		const button = Array.from(
			document.querySelectorAll('.secret-detail__actions button'),
		).find((b) => /^\s*Edit\s*$/i.test(b.textContent || '')) as
			HTMLButtonElement | undefined
		button?.click()
	})
	const dialog = page
		.getByRole('dialog')
		.filter({ has: page.getByTestId('additional-fields-editor') })
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	return dialog
}

/**
 * Fill one input of the Advanced panel, found by its test id.
 *
 * @param scope The Advanced panel.
 * @param testid The input's test id.
 * @param value The value.
 */
async function fillAdvanced(
	scope: ReturnType<Page['getByTestId']>,
	testid: string,
	value: string,
) {
	const input = scope
		.locator(`[data-testid="${testid}"] input, input[data-testid="${testid}"]`)
		.first()
	await input.fill(value)
	await input.blur()
}

test.describe('Workflow: custom field schemas — vault-custom-fields/spec.md', () => {
	test.setTimeout(180_000)
	const ids: string[] = []

	test.beforeEach(async ({ page }) => {
		await unlockVault(page)
		await openVault(page)
	})

	test.afterEach(async ({ page }) => {
		while (ids.length > 0) {
			await api(page, 'DELETE', `/secrets/${ids.pop()}`)
		}
	})

	// @e2e vault-custom-fields::a-json-object-on-the-sidebar
	test('an object field without hidden shows in the JSON viewer with Copy', async ({
		page,
	}) => {
		const value = JSON.stringify({ region: 'eu-west', replicas: 3 })
		const id = await storeLogin(page, `__e2e_json_${RUN}`, {
			Config: value,
			'@schema': { Config: { type: 'object' } },
		})
		ids.push(id)
		const view = (await sidebarField(page, id, 'Config')).locator(
			'.schema-value-view',
		)
		await expect(view).toHaveAttribute('data-input', 'json')
		await expect(view.locator('.schema-value-view__masked')).toHaveCount(0)
		await expect(view).toContainText('eu-west', { timeout: 15_000 })
		await expect(
			view.getByRole('button', { name: 'Copy to clipboard' }),
		).toBeVisible()
	})

	// @e2e vault-custom-fields::an-old-secret-still-opens
	test('a login saved without any schema shows its fields as plain text', async ({
		page,
	}) => {
		const id = await storeLogin(page, `__e2e_old_${RUN}`, {
			Host: 'db.example.test',
			Port: '5432',
		})
		ids.push(id)
		for (const [field, value] of [
			['Host', 'db.example.test'],
			['Port', '5432'],
		]) {
			const item = await sidebarField(page, id, field)
			await expect(item.locator('.schema-value-view__text')).toHaveText(value)
			await expect(item.getByTestId('schema-value-misfit')).toHaveCount(0)
		}
		await expect(
			page.locator('.secret-detail__extra-item dt', { hasText: '@schema' }),
		).toHaveCount(0)
	})

	// @e2e vault-custom-fields::an-owner-limits-a-port-number
	// @e2e vault-custom-fields::a-port-out-of-range
	test('Port becomes a number from 1 to 65535, and 70000 is refused', async ({
		page,
	}) => {
		const id = await storeLogin(page, `__e2e_port_${RUN}`, { Port: '5432' })
		ids.push(id)

		let dialog = await openEdit(page, id)
		const row = dialog.getByTestId('additional-field-row-0')
		await expect(
			row
				.locator(
					'[data-testid="additional-field-name-0"] input, input[data-testid="additional-field-name-0"]',
				)
				.first(),
		).toHaveValue('Port')
		await row.getByTestId('additional-field-advanced-0').click()
		const advanced = row.getByTestId('additional-field-schema-0')
		await expect(advanced).toBeVisible()
		await advanced.getByTestId('schema-type').click()
		await page
			.getByRole('option', { name: /^integer$/i })
			.first()
			.click()
		await fillAdvanced(advanced, 'schema-minimum', '1')
		await fillAdvanced(advanced, 'schema-maximum', '65535')

		const save = dialog.getByRole('button', { name: 'Save', exact: true })
		await expect(save).toBeEnabled()
		await save.click()
		await expect(dialog).toBeHidden({ timeout: 30_000 })

		// The sidebar lists Port and never a field called @schema.
		const item = await sidebarField(page, id, 'Port')
		await expect(item).toContainText('5432')
		await expect(
			page.locator('.secret-detail__extra-item dt', { hasText: '@schema' }),
		).toHaveCount(0)

		// The stored schema comes back in the dialog.
		dialog = await openEdit(page, id)
		const again = dialog.getByTestId('additional-field-row-0')
		await again.getByTestId('additional-field-advanced-0').click()
		const reread = again.getByTestId('additional-field-schema-0')
		await expect(
			reread
				.locator(
					'[data-testid="schema-minimum"] input, input[data-testid="schema-minimum"]',
				)
				.first(),
		).toHaveValue('1')
		await expect(
			reread
				.locator(
					'[data-testid="schema-maximum"] input, input[data-testid="schema-maximum"]',
				)
				.first(),
		).toHaveValue('65535')

		// Out of range: refused in the field, Save stays disabled.
		const value = again
			.locator(
				'[data-testid="additional-field-value-0"] input, input[data-testid="additional-field-value-0"]',
			)
			.first()
		await value.fill('70000')
		await expect(again).toContainText('Enter at most 65535.')
		await expect(
			dialog.getByRole('button', { name: 'Save', exact: true }),
		).toBeDisabled()
		await value.fill('5433')
		await expect(again).not.toContainText('Enter at most 65535.')
		await expect(
			dialog.getByRole('button', { name: 'Save', exact: true }),
		).toBeEnabled()
		await dialog.getByTestId('secret-edit-cancel').click()
	})

	// @e2e vault-custom-fields::tightening-a-schema
	test('a maximum length below the stored value blocks Save until it is raised', async ({
		page,
	}) => {
		const id = await storeLogin(page, `__e2e_tight_${RUN}`, {
			Token: LONG,
			'@schema': { Token: { type: 'string' } },
		})
		ids.push(id)
		const dialog = await openEdit(page, id)
		const row = dialog.getByTestId('additional-field-row-0')
		await row.getByTestId('additional-field-advanced-0').click()
		const advanced = row.getByTestId('additional-field-schema-0')
		const save = dialog.getByRole('button', { name: 'Save', exact: true })

		await fillAdvanced(advanced, 'schema-max-length', '32')
		await expect(row).toContainText('Use at most 32 characters.')
		await expect(save).toBeDisabled()

		await fillAdvanced(advanced, 'schema-max-length', '40')
		await expect(row).not.toContainText('Use at most')
		await expect(save).toBeEnabled()
		await dialog.getByTestId('secret-edit-cancel').click()
	})
})
