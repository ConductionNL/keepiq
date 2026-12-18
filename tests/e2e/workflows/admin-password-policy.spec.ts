/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The master password policy an administrator sets on the Policies tab: a
 * raised minimum length or minimum strength score keeps the Set up vault
 * button disabled for a password that met the old floor.
 *
 * Each test makes its own user through the provisioning API (a user with a
 * vault would show the unlock screen, not the setup screen), changes the
 * policy as the administrator, and puts the policy and the user back
 * afterwards. The vault is never created.
 */
import type { Browser, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	APP_BASE,
	gotoLockSettled,
	READ_REQUEST_TOKEN,
} from './_workflow-helpers.ts'

const POLICIES = '/index.php/settings/admin/keepiq#policies'
const SETTINGS = '/index.php/apps/keepiq/api/settings'
const USER_PASSWORD = 'e2e-Pw!user-7392-Zebra'

/** 14 characters, zxcvbn score 4: long enough for 12, too short for 16. */
const FOURTEEN = 'Tr0ub4dor&3xyz'
/** 16 characters, zxcvbn score 4. */
const SIXTEEN = 'Tr0ub4dor&3xyzqq'
/** 17 characters, zxcvbn score 3: strong, but not very strong. */
const SCORE_THREE = 'MonkeyBanana2024!'
/** 27 characters, zxcvbn score 4. */
const SCORE_FOUR = 'purple-monkey-dishwasher-77'

/**
 * Send a JSON request from inside the signed-in admin page.
 *
 * @param page   The admin page.
 * @param method The HTTP method.
 * @param path   The absolute path.
 * @param body   An optional JSON body.
 * @return The HTTP status.
 */
async function send(
	page: Page,
	method: string,
	path: string,
	body?: unknown,
): Promise<number> {
	return page.evaluate(
		async ({ tokExpr, method, path, body }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(path, {
				method,
				credentials: 'include',
				headers: {
					requesttoken: token,
					'Content-Type': 'application/json',
					'OCS-APIRequest': 'true',
				},
				body: body === undefined ? undefined : JSON.stringify(body),
			})
			return res.status
		},
		{ tokExpr: READ_REQUEST_TOKEN, method, path, body },
	)
}

/**
 * Open a fresh browser session as a user and land on the vault setup screen.
 *
 * @param browser The browser.
 * @param userId  The user to sign in as.
 * @return The page, on the setup screen.
 */
async function setupScreenAs(browser: Browser, userId: string): Promise<Page> {
	const context = await browser.newContext({
		storageState: { cookies: [], origins: [] },
	})
	const page = await context.newPage()
	await page.goto('/index.php/login', { waitUntil: 'domcontentloaded' })
	const userField = page.locator('input[name="user"]')
	await userField.waitFor({ state: 'visible', timeout: 40_000 })
	await userField.fill(userId)
	await page.locator('input[name="password"]').fill(USER_PASSWORD)
	await page.locator('form[name="login"] button[type="submit"]').click()
	await expect(page).not.toHaveURL(/\/login(\?|$|\/)/, { timeout: 40_000 })
	await page.goto(`${APP_BASE}/lock`, { waitUntil: 'domcontentloaded' })
	await page
		.locator('.lock-screen__card')
		.waitFor({ state: 'visible', timeout: 30_000 })
	await expect(
		page.locator('.lock-screen input[type="password"]'),
		'a user without a vault sees the setup form with two fields',
	).toHaveCount(2)
	return page
}

/**
 * Type the same master password into both setup fields.
 *
 * @param page     The setup screen.
 * @param password The password.
 */
async function typePassword(page: Page, password: string): Promise<void> {
	const fields = page.locator('.lock-screen input[type="password"]')
	await fields.nth(0).fill(password, { force: true })
	await fields.nth(1).fill(password, { force: true })
	await page.waitForTimeout(600)
}

test.describe('the master password policy the administrator sets', () => {
	const stamp = Date.now()
	let userId = ''

	test.beforeEach(async ({ page }) => {
		userId = `e2epw${stamp}${test.info().title.length}`
		await gotoLockSettled(page)
		const status = await send(page, 'POST', '/ocs/v2.php/cloud/users', {
			userid: userId,
			password: USER_PASSWORD,
		})
		expect(status, 'the fixture user is created').toBeLessThan(300)
	})

	test.afterEach(async ({ page }) => {
		await gotoLockSettled(page)
		await send(page, 'POST', SETTINGS, {
			master_password_min_length: '12',
			master_password_min_score: '3',
		})
		await send(page, 'DELETE', `/ocs/v2.php/cloud/users/${userId}`)
	})

	// @e2e admin-settings::admin-raises-minimum-length
	test('a raised minimum length keeps a shorter password from setting up the vault', async ({
		page,
		browser,
	}) => {
		await page.goto(POLICIES, { waitUntil: 'domcontentloaded' })
		const length = page.locator('#min-length')
		await expect(length).toBeVisible({ timeout: 60_000 })
		const saved = page.waitForResponse(
			(r) =>
				r.url().includes('/api/settings') && r.request().method() === 'POST',
		)
		await length.fill('16')
		await length.press('Tab')
		expect((await saved).status(), 'the policy is saved').toBeLessThan(300)

		const user = await setupScreenAs(browser, userId)
		try {
			const setup = user.getByRole('button', { name: 'Set up vault' })
			await typePassword(user, FOURTEEN)
			await expect(setup, '14 characters are refused at 16').toBeDisabled()
			await expect(
				user.getByText('At least 16 characters required'),
			).toBeVisible()

			await typePassword(user, SIXTEEN)
			await expect(setup, '16 characters are accepted').toBeEnabled()
		} finally {
			await user.context().close()
		}
	})

	// @e2e admin-settings::admin-raises-minimum-score
	test('a raised minimum score keeps a strong password from setting up the vault', async ({
		page,
		browser,
	}) => {
		await page.goto(POLICIES, { waitUntil: 'domcontentloaded' })
		const score = page.locator('#min-score')
		await expect(score).toBeVisible({ timeout: 60_000 })
		const saved = page.waitForResponse(
			(r) =>
				r.url().includes('/api/settings') && r.request().method() === 'POST',
		)
		await score.selectOption('4')
		expect((await saved).status(), 'the policy is saved').toBeLessThan(300)

		const user = await setupScreenAs(browser, userId)
		try {
			const setup = user.getByRole('button', { name: 'Set up vault' })
			await typePassword(user, SCORE_THREE)
			await expect(setup, 'score 3 is refused at 4').toBeDisabled()

			await typePassword(user, SCORE_FOUR)
			await expect(setup, 'score 4 is accepted').toBeEnabled()
		} finally {
			await user.context().close()
		}
	})
})
