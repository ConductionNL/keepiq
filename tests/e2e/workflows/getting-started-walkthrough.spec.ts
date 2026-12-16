/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The getting-started tour waits for an unlocked vault
 * (openspec/specs/getting-started-walkthrough/spec.md).
 *
 * The global setup suppresses the tour for the admin session every other spec
 * reuses, so this spec signs in a throwaway account in a fresh context: no
 * seen-version in localStorage and no completion preference on the server, a
 * true first visit. While the lock screen shows, no tour may appear and the
 * completion preference may not be asked for; once the vault is set up and
 * unlocked, the welcome step appears.
 */
import type { BrowserContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	adminApi,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	signedInContext,
} from './_vault-users.ts'
import { APP_BASE } from './_workflow-helpers.ts'

test.describe.configure({ mode: 'serial' })

test.describe('the getting-started tour waits for an unlocked vault', () => {
	const user = newVaultUser('tina')
	let context: BrowserContext
	let page: Page
	const preferenceRequests: string[] = []

	test.beforeAll(async ({ browser, baseURL }) => {
		const api = await adminApi(baseURL)
		await createUsers(api, [user])
		await api.dispose()
		;({ context, page } = await signedInContext(browser, user))
		page.on('request', (req) => {
			if (
				/\/api\/preferences\/walkthrough[_a-z]*completed[_a-z]*version/i.test(
					req.url(),
				)
			) {
				preferenceRequests.push(`${req.method()} ${req.url()}`)
			}
		})
	})

	test.afterAll(async ({ baseURL }) => {
		await context?.close()
		const api = await adminApi(baseURL)
		await deleteUsers(api, [user])
		await api.dispose()
	})

	// @e2e getting-started-walkthrough::the-lock-screen-shows-no-tour
	test('the lock screen of a first visit shows no tour and asks for no completion', async () => {
		test.setTimeout(90_000)
		await page.goto(APP_BASE, { waitUntil: 'domcontentloaded' })
		// A new account owns no vault: the lock screen offers the setup form.
		await expect(
			page.locator('.lock-screen input[type="password"]'),
		).toHaveCount(2, { timeout: 40_000 })
		// Give the shell the time it takes to compose and show a tour.
		await page.waitForTimeout(4_000)
		await expect(page.locator('.cn-walkthrough')).toHaveCount(0)
		await expect(page.getByText('Welcome to Keepiq')).toHaveCount(0)
		expect(preferenceRequests).toEqual([])
	})

	// Proves the first test could fail: the same account, once unlocked, does get the tour.
	test('once the vault is set up and unlocked, the welcome step appears', async () => {
		test.setTimeout(120_000)
		await setUpVault(page, user)
		const tour = page.locator('.cn-walkthrough')
		await expect(tour).toBeVisible({ timeout: 30_000 })
		await expect(tour).toContainText('Welcome to Keepiq')
		expect(preferenceRequests.length).toBeGreaterThan(0)
	})
})
