/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Searching the vault list from its search field.
 *
 * Reads the development seed that `tests/e2e/ci-seed.sh` provisions: a "GitHub"
 * login at https://github.com, an "SSH Deploy Key" at ssh://git@github.com and
 * an "AWS Console" at https://aws.amazon.com. The test types into the list's
 * search field and reads the rows the list then shows.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { openVault, unlockVault } from './_workflow-helpers.ts'

/**
 * The list row whose own name text is exactly `name`.
 *
 * The name cell also holds a strength badge, so the match is on the row's
 * name element rather than on the whole row text, and the name must end at
 * whitespace or the end of the cell: other specs store names such as
 * `GitHub<timestamp>` in the same instance.
 *
 * @param page The page.
 * @param name The secret name.
 * @return The row locator.
 */
function row(page: Page, name: string) {
	return page.locator('.secret-list-item').filter({
		has: page.locator('.secret-list-item__name', {
			hasText: new RegExp(`^\\s*${name}(?!\\S)`),
		}),
	})
}

/**
 * Type a query into the list's search field.
 *
 * @param page  The page, on the vault list.
 * @param query The query.
 */
async function search(page: Page, query: string): Promise<void> {
	const field = page.getByPlaceholder('Search secrets')
	await field.fill(query)
}

test.describe('searching the vault list', () => {
	test.beforeEach(async ({ page }) => {
		await unlockVault(page)
		await openVault(page)
		await expect(row(page, 'GitHub')).toBeVisible({ timeout: 20_000 })
		await expect(row(page, 'AWS Console')).toBeVisible()
	})

	// @e2e secrets::search-by-name
	test('a misspelt name still finds the secret', async ({ page }) => {
		await search(page, 'Githb')

		await expect(row(page, 'AWS Console')).toHaveCount(0, { timeout: 15_000 })
		await expect(row(page, 'GitHub')).toBeVisible()
	})

	// @e2e secrets::search-by-url
	test('an address finds every secret at that host', async ({ page }) => {
		await search(page, 'github.com')

		await expect(row(page, 'AWS Console')).toHaveCount(0, { timeout: 15_000 })
		await expect(row(page, 'GitHub')).toBeVisible()
		await expect(row(page, 'SSH Deploy Key')).toBeVisible()
	})

	// @e2e secrets::no-meaningful-match
	test('a query like nothing in the vault lists nothing', async ({ page }) => {
		await search(page, 'qzxwvkjq')

		await expect(page.locator('.secret-list-item')).toHaveCount(0, {
			timeout: 15_000,
		})
	})
})
