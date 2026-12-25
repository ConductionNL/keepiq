import type { APIRequestContext } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow e2e for platform-properties: the language follows the user's
 * Nextcloud setting.
 *
 * Sets the admin's Nextcloud language to Dutch through the provisioning API,
 * reopens Keepiq, unlocks and reads the navigation, the secret list and the
 * user-settings dialog. The language is put back to English afterwards, so the
 * other workflow specs keep reading English copy.
 */
import { expect, test } from '@playwright/test'
import { BASE_URL } from '../base-url.ts'
import {
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
} from './_workflow-helpers.ts'

const ADMIN = process.env.NC_ADMIN_USER ?? 'admin'
const ADMIN_PASS = process.env.NC_ADMIN_PASS ?? 'admin'

/**
 * Set the admin's Nextcloud language.
 *
 * @param request The Playwright request context.
 * @param language A Nextcloud language code.
 */
async function setLanguage(
	request: APIRequestContext,
	language: string,
): Promise<void> {
	const response = await request.put(
		`${BASE_URL}/ocs/v2.php/cloud/users/${ADMIN}?format=json`,
		{
			headers: {
				Authorization: `Basic ${Buffer.from(`${ADMIN}:${ADMIN_PASS}`).toString('base64')}`,
				'OCS-APIRequest': 'true',
				Accept: 'application/json',
			},
			form: { key: 'language', value: language },
		},
	)
	expect(response.ok(), `set language ${language}`).toBe(true)
}

test.describe('platform properties: language', () => {
	test('a user who switches Nextcloud to Dutch reads Keepiq in Dutch', async ({
		page,
	}) => {
		// @e2e platform-properties::a-user-switches-to-dutch
		await setLanguage(page.request, 'nl')
		try {
			await gotoLockSettled(page)
			await page
				.locator('.lock-screen input[type="password"]')
				.first()
				.fill(DEV_MASTER_PASSWORD, { force: true })
			await page.waitForTimeout(300)
			// Native click: the themed NcButton swallows Playwright's synthetic click.
			await page.evaluate(() => {
				const buttons = Array.from(
					document.querySelectorAll('.lock-screen button'),
				) as HTMLButtonElement[]
				buttons.find((b) => /Ontgrendel/i.test(b.textContent || ''))?.click()
			})
			await expect(page.locator('.lock-screen')).toHaveCount(0, {
				timeout: 20_000,
			})

			// The navigation.
			const navigation = page.locator('.app-navigation').first()
			await expect(
				navigation.getByText('Alle geheimen', { exact: true }).first(),
			).toBeVisible({ timeout: 20_000 })
			await expect(
				navigation.getByText('All secrets', { exact: true }),
			).toHaveCount(0)

			// The secret list.
			await gotoVaultRoute(page, 'secrets')
			const list = page.locator('.secret-list-view')
			await expect(list).toBeVisible({ timeout: 20_000 })
			await expect(
				page.getByRole('heading', { name: 'Geheimen', exact: true }).first(),
			).toBeVisible({ timeout: 20_000 })
			await expect(
				page
					.getByRole('button', { name: 'Nieuw geheim', exact: true })
					.first(),
			).toBeVisible()
			await expect(
				list.getByRole('button', { name: 'Wachtwoord kopiëren' }).first(),
			).toBeVisible()

			// A dialog: the user settings.
			await page
				.getByTestId('cn-nav-entry-UserSettings')
				.locator('a, button')
				.first()
				.evaluate((el: HTMLElement) => el.click())
			await expect(page.getByText('Sessietime-out').first()).toBeVisible({
				timeout: 20_000,
			})
			await expect(
				page.getByText('Beveiliging', { exact: true }).first(),
			).toBeVisible()
		} finally {
			await setLanguage(page.request, 'en')
		}
	})
})
