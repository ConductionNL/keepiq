/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin page is one shell with a tab per area the viewer holds (change
 * admin-settings-tabs, hydra row 16, ADR-004 Settings). The open tab is the
 * address fragment, and a link to a section (as lib/Settings/connections.json
 * declares) opens the tab that holds it.
 *
 * @e2e admin-settings::a-fragment-opens-its-area-tab
 * @e2e admin-settings::a-link-to-a-section-opens-its-area-tab
 */
import { expect, test } from '@playwright/test'

const ADMIN = '/index.php/settings/admin/keepiq'

test.describe('admin settings tabs', () => {
	test('a fragment opens its tab, a click writes the fragment', async ({
		page,
	}) => {
		await page.goto(`${ADMIN}#policies`, { waitUntil: 'domcontentloaded' })
		const tabs = page.getByTestId('cn-admin-settings-tabs')
		await expect(tabs).toBeVisible({ timeout: 60_000 })
		await expect(page.locator('.keepiq-settings--policies')).toBeVisible()
		await expect(page.locator('.keepiq-settings--audit')).toHaveCount(0)

		await tabs.getByRole('tab', { name: 'Audit and compliance' }).click()
		await expect(page).toHaveURL(/#audit$/)
		await expect(page.locator('.keepiq-settings--audit')).toBeVisible()
		await expect(page.locator('.keepiq-settings--policies')).toHaveCount(0)
	})

	test('a link to a section opens its tab', async ({ page }) => {
		await page.goto(`${ADMIN}#section-siem`, { waitUntil: 'domcontentloaded' })
		await expect(page).toHaveURL(/\/settings\/admin\/keepiq#audit$/)
		await expect(page.locator('#section-siem')).toBeInViewport({
			timeout: 60_000,
		})
	})
})
