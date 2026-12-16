/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The key generator's options, driven through the Generate key dialog of the
 * New secret form: defaults, special characters, exclusions, a regex, and the
 * refusals (too short, character set exhausted, regex without a length).
 * The generator runs in the browser, so every outcome is read off the screen.
 */
import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { gotoVaultRoute, unlockVault } from './_workflow-helpers.ts'

const SYMBOLS = '!@#$%^&*()-_=+[]{}|;:,.<>?/'
const ALNUM = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'

/** Open the Generate key dialog from the New secret form. */
async function openGenerator(page: Page): Promise<Locator> {
	await unlockVault(page)
	await gotoVaultRoute(page, 'secrets?action=create')
	const form = page.locator('.secret-form')
	await expect(form).toBeVisible({ timeout: 20_000 })
	await form.getByRole('button', { name: 'Generate a strong key' }).click()
	const dialog = page.getByRole('dialog', { name: 'Generate key' })
	await expect(dialog).toBeVisible({ timeout: 10_000 })
	return dialog
}

/** Press Generate and return the generated key. */
async function generate(dialog: Locator): Promise<string> {
	await dialog.getByRole('button', { name: 'Generate', exact: true }).click()
	const preview = dialog.getByLabel('Generated key')
	await expect(preview).toBeVisible({ timeout: 10_000 })
	return preview.inputValue()
}

test.describe('key generator options', () => {
	test('the defaults give 16 characters from letters, digits and symbols, with no server request', async ({
		page,
	}) => {
		// @e2e key-generator::default-generation
		const server: string[] = []
		page.on('request', (r) => {
			if (r.url().includes('/api/v1/generate-key')) {
				server.push(r.url())
			}
		})
		const dialog = await openGenerator(page)
		await expect(dialog.getByLabel('Length')).toHaveValue('16')
		const key = await generate(dialog)
		expect(key).toHaveLength(16)
		for (const ch of key) {
			expect(ALNUM + SYMBOLS, `${ch} is in the default set`).toContain(ch)
		}
		expect(server).toEqual([])
	})

	test('special characters are drawn from the symbol set only while they are included', async ({
		page,
	}) => {
		// @e2e key-generator::special-characters-included
		const dialog = await openGenerator(page)
		await dialog.getByLabel('Length').fill('128')
		const withSymbols = await generate(dialog)
		expect(withSymbols).toHaveLength(128)
		expect(
			[...withSymbols].some((c) => SYMBOLS.includes(c)),
			'a 128-character key carries a symbol',
		).toBe(true)

		await dialog.getByText('Include special characters', { exact: true }).click()
		const without = await generate(dialog)
		expect(without).toHaveLength(128)
		expect([...without].filter((c) => SYMBOLS.includes(c))).toEqual([])
	})

	test('excluded characters never appear in the key', async ({ page }) => {
		// @e2e key-generator::excluded-characters-removed
		const dialog = await openGenerator(page)
		const excluded = 'aeiouAEIOU0123456789!@#$'
		await dialog.getByLabel('Length').fill('128')
		await dialog.getByLabel('Exclude characters').fill(excluded)
		const key = await generate(dialog)
		expect(key).toHaveLength(128)
		expect([...key].filter((c) => excluded.includes(c))).toEqual([])
	})

	test('a length, special characters and exclusions are accepted together', async ({
		page,
	}) => {
		// @e2e key-generator::configuration-accepted
		const dialog = await openGenerator(page)
		await dialog.getByLabel('Length').fill('24')
		await dialog.getByText('Include special characters', { exact: true }).click()
		await dialog.getByLabel('Exclude characters').fill('xyz')
		const key = await generate(dialog)
		expect(key).toMatch(/^[A-Za-z0-9]{24}$/)
		expect(key).not.toMatch(/[xyz]/)
	})

	test('a length below 8 is refused', async ({ page }) => {
		// @e2e key-generator::length-too-short
		const dialog = await openGenerator(page)
		await dialog.getByLabel('Length').fill('6')
		await dialog.getByRole('button', { name: 'Generate', exact: true }).click()
		await expect(dialog).toContainText('Length must be at least 8 characters', {
			timeout: 10_000,
		})
		await expect(dialog.getByLabel('Generated key')).toHaveCount(0)
	})

	test('a character set reduced to one character is refused', async ({ page }) => {
		// @e2e key-generator::character-set-exhausted
		const dialog = await openGenerator(page)
		const all = ALNUM + SYMBOLS
		await dialog.getByLabel('Exclude characters').fill(all.replace('a', ''))
		await dialog.getByRole('button', { name: 'Generate', exact: true }).click()
		await expect(dialog).toContainText(
			'The character set must contain at least',
			{ timeout: 10_000 },
		)
		await expect(dialog.getByLabel('Generated key')).toHaveCount(0)
	})

	test('a regex with a length quantifier generates a matching key', async ({
		page,
	}) => {
		// @e2e key-generator::valid-regex
		const dialog = await openGenerator(page)
		await dialog.getByText('Advanced', { exact: true }).click()
		await dialog.getByLabel('Regex pattern').fill('^[a-c]{12}$')
		const key = await generate(dialog)
		expect(key).toMatch(/^[a-c]{12}$/)
	})

	test('a regex without a length quantifier is refused with an explanation', async ({
		page,
	}) => {
		// @e2e key-generator::invalid-regex-no-length
		const dialog = await openGenerator(page)
		await dialog.getByText('Advanced', { exact: true }).click()
		await dialog.getByLabel('Regex pattern').fill('^[a-c]$')
		await dialog.getByRole('button', { name: 'Generate', exact: true }).click()
		await expect(dialog).toContainText(
			'The regex must contain a length quantifier',
			{ timeout: 10_000 },
		)
		await expect(dialog.getByLabel('Generated key')).toHaveCount(0)
	})
})
