import type { Page, Route } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The staff handover form (portal-handover, board conduction/CnKqHandover),
 * driven in a real browser.
 *
 * Keepiq does not keep clients. The client organisations, their environments
 * and their contacts come from the app that keeps clients, through the
 * directory events of client-organisation-scope. A test stack has no such app,
 * so this spec answers those three directory reads in the browser with
 * Gemeente Zuiddrecht from the scenarios, and stubs the context read so the
 * signed-in admin is handover staff. Everything else (the router, the vault
 * gate, the form, its fixed reveal count and its conditions) is the real app.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md
 */
import { expect, test } from '@playwright/test'
import { gotoVaultRoute, unlockVault } from './_workflow-helpers.ts'

const ZUIDDRECHT = { id: 'org-zuiddrecht', name: 'Gemeente Zuiddrecht' }

const ENVIRONMENT = {
	ref: 'env-zuiddrecht',
	label: 'zuiddrecht.conduction.cloud',
}

const CONTACTS = [
	{
		subjectRef: 'contact-fatima',
		name: 'Fatima el Idrissi',
		role: 'Applicatiebeheerder',
		isAdministrator: true,
	},
	{
		subjectRef: 'contact-joris',
		name: 'Joris Smit',
		role: 'Functioneel beheerder',
		isAdministrator: true,
	},
	{
		subjectRef: 'contact-tom',
		name: 'Tom Bakker',
		role: 'Medewerker',
		isAdministrator: false,
	},
]

/**
 * Answer a JSON read in the browser.
 *
 * @param route The intercepted request.
 * @param body  The JSON body to answer with.
 */
function answer(route: Route, body: unknown): Promise<void> {
	return route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify(body),
	})
}

/**
 * Stub the handover context and the client directory with Gemeente Zuiddrecht.
 *
 * @param page The Playwright page.
 */
async function stubDirectory(page: Page): Promise<void> {
	await page.route('**/apps/keepiq/api/handovers/context', async (route) => {
		const real = await route.fetch().catch(() => null)
		const base = real && real.ok() ? await real.json().catch(() => ({})) : {}
		await answer(route, { ...base, enabled: true, isStaff: true })
	})
	await page.route('**/apps/keepiq/api/handovers/organisations', (route) =>
		answer(route, { results: [ZUIDDRECHT] }),
	)
	await page.route(
		'**/apps/keepiq/api/handovers/organisations/*/environments',
		(route) => answer(route, { results: [ENVIRONMENT] }),
	)
	await page.route(
		'**/apps/keepiq/api/handovers/organisations/*/contacts',
		(route) => answer(route, { results: CONTACTS }),
	)
}

/**
 * Open the handover form for Gemeente Zuiddrecht.
 *
 * @param page The Playwright page.
 */
async function openFormForZuiddrecht(page: Page): Promise<void> {
	await stubDirectory(page)
	await unlockVault(page)
	await gotoVaultRoute(page, `handovers/new?clientId=${ZUIDDRECHT.id}`)
	await expect(page.locator('[data-testid="handover-form"]')).toBeVisible({
		timeout: 25_000,
	})
	await expect(page.locator('.lock-screen')).toHaveCount(0)
	const client = page.locator('[data-testid="handover-client"]')
	await expect(client).toBeVisible()
	await client.selectOption(ZUIDDRECHT.id)
}

test.describe('Portal handover form (conduction/CnKqHandover)', () => {
	test('the reveal count is fixed at one', async ({ page }) => {
		await openFormForZuiddrecht(page)

		const views = page.locator('[data-testid="handover-views"]')
		await expect(views).toContainText('1')
		// Fixed means there is nothing to change: no input in the block.
		await expect(views.locator('input, select')).toHaveCount(0)
	})

	test('the form says the admin account is not needed', async ({ page }) => {
		await openFormForZuiddrecht(page)

		const line = page.locator('[data-testid="handover-admin-account"]')
		await expect(line).toBeVisible()
		await expect(line).toContainText(/not needed|niet nodig/i)
		await expect(line).toContainText(/never shared|nooit gedeeld/i)
	})

	test('only administrators of the client can be chosen as recipients', async ({
		page,
	}) => {
		await openFormForZuiddrecht(page)

		const recipients = page.locator('[data-testid="handover-recipients"]')
		await expect(recipients).toContainText('Fatima el Idrissi')
		await expect(recipients).toContainText('Joris Smit')
		await expect(
			recipients.locator('input[value="contact-fatima"]'),
		).toBeEnabled()
		await expect(
			recipients.locator('input[value="contact-joris"]'),
		).toBeEnabled()
		await expect(recipients.locator('input[value="contact-tom"]')).toBeDisabled()
	})
})
