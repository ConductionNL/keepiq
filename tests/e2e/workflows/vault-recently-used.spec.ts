/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow e2e for the dashboard's Recently used widget (vault-recently-used).
 *
 * The listing rules (distinct secrets newest first, deleted ones dropped) are
 * covered by RecentlyUsedServiceTest. This spec drives the one browser-only
 * behaviour: a click on a row opens that secret in the list's sidebar,
 * router-pushed so the memory-only vault key survives.
 *
 * Environment assumptions match the other workflow specs: the admin user owns
 * one active EncryptionSuite seeded with the development master password
 * (tests/e2e/ci-seed.sh).
 */
import { expect, test } from '@playwright/test'
import { readSecretValue, storeSecret } from './_vault-actions.ts'
import {
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
	openVault,
	unlockVault,
} from './_workflow-helpers.ts'

test.describe('recently used', () => {
	test('a row opens the secret in the list sidebar', async ({ page }) => {
		// @e2e vault-recently-used::a-row-opens-the-secret
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await openVault(page)

		// A read through the app's own decrypt is what the widget lists.
		const name = `Recently used ${Date.now()}`
		const id = await storeSecret(page, name, 'recently-used value')
		await readSecretValue(page, id)

		await gotoVaultRoute(page, '')
		// The widget's rows carry the secret id; the activity feed's rows carry audit ids.
		const row = page.locator(
			`[data-testid="cn-object-row"][data-testid-row-id="${id}"]`,
		)
		await expect(row).toBeVisible({ timeout: 20_000 })
		await expect(row).toContainText(name)
		await row.locator('td').first().click()

		await expect(page).toHaveURL(new RegExp(`/secrets/${id}(?:[/?#]|$)`), {
			timeout: 20_000,
		})
		await expect(page.locator('.secret-list-view')).toBeVisible({
			timeout: 20_000,
		})
		await expect(
			page.locator('.app-sidebar').getByText(name).first(),
		).toBeVisible({ timeout: 20_000 })
	})
})
