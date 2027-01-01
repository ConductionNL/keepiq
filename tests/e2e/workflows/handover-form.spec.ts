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
	// Nextcloud's first-run wizard opens a modal over the form on a fresh
	// account; it is not part of keepiq.
	await page.route('**/apps/firstrunwizard/**', (route) => route.abort())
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

	test('only ciphertext of the secret reaches the server', async ({ page }) => {
		// The seeded GitHub login (lib/Repair/SeedDevelopmentSecrets.php).
		const plaintext = 'gh_dev_P@ssw0rd!2024'
		let sent: string | null = null
		await page.route('**/apps/keepiq/api/handovers', async (route) => {
			if (route.request().method() !== 'POST') {
				return route.fallback()
			}
			sent = route.request().postData()
			const body = JSON.parse(sent ?? '{}')
			return answer(route, {
				id: 'handover-1',
				items: body.items.map((item: { id: string; label: string }) => ({
					id: item.id,
					label: item.label,
					status: 'sent',
					expiresAt: new Date(Date.now() + 7 * 86_400_000).toISOString(),
				})),
			})
		})
		await openFormForZuiddrecht(page)

		await page
			.locator('[data-testid="handover-environment"]')
			.selectOption(ENVIRONMENT.ref)
		await page
			.locator(
				'[data-testid="handover-recipients"] input[value="contact-fatima"]',
			)
			.check()
		await page.locator('[data-testid="handover-secret-search"]').fill('GitHub')
		const add = page
			.locator(
				'[data-testid="handover-secret-results"] [data-testid^="handover-add-"]',
			)
			.first()
		await expect(add).toBeVisible({ timeout: 15_000 })
		await add.click()
		await expect(page.locator('[data-testid^="handover-item-"]')).toHaveCount(
			1,
			{
				timeout: 15_000,
			},
		)
		await page.locator('[data-testid="handover-submit"]').click()

		await expect(page.locator('[data-testid="handover-created"]')).toBeVisible({
			timeout: 15_000,
		})
		expect(sent, 'the form sent no create request').not.toBeNull()
		expect(sent).not.toContain(plaintext)
		const body = JSON.parse(sent ?? '{}')
		expect(body.clientOrganisationId).toBe(ZUIDDRECHT.id)
		expect(body.recipients).toEqual(['contact-fatima'])
		expect(body.items).toHaveLength(1)
		const [item] = body.items
		expect(item.ciphertext).toMatch(/^[A-Za-z0-9+/]+=*$/)
		expect(item.nonce).toMatch(/^[A-Za-z0-9+/]+=*$/)
		expect(atob(item.ciphertext)).not.toContain(plaintext)
	})

	test('a note that holds a secret of the handover is refused', async ({
		page,
	}) => {
		// The seeded GitHub login (lib/Repair/SeedDevelopmentSecrets.php).
		const plaintext = 'gh_dev_P@ssw0rd!2024'
		let creates = 0
		await page.route('**/apps/keepiq/api/handovers', async (route) => {
			if (route.request().method() !== 'POST') {
				return route.fallback()
			}
			creates++
			return answer(route, { id: 'handover-1', items: [] })
		})
		await openFormForZuiddrecht(page)

		await page
			.locator('[data-testid="handover-environment"]')
			.selectOption(ENVIRONMENT.ref)
		await page
			.locator(
				'[data-testid="handover-recipients"] input[value="contact-fatima"]',
			)
			.check()
		await page.locator('[data-testid="handover-secret-search"]').fill('GitHub')
		const add = page
			.locator(
				'[data-testid="handover-secret-results"] [data-testid^="handover-add-"]',
			)
			.first()
		await expect(add).toBeVisible({ timeout: 15_000 })
		await add.click()
		await expect(page.locator('[data-testid^="handover-item-"]')).toHaveCount(
			1,
			{
				timeout: 15_000,
			},
		)

		const note = page.locator('[data-testid="handover-note"]')
		await note.fill(`Het wachtwoord is ${plaintext}, succes!`)
		const warning = page.locator('[data-testid="handover-note-secret"]')
		await expect(warning).toBeVisible()
		await page.locator('[data-testid="handover-submit"]').click()
		await expect(page.locator('[data-testid="handover-created"]')).toHaveCount(0)
		expect(creates, 'a handover was sent with the secret in its note').toBe(0)

		// Without the value the note is fine again.
		await note.fill('Het wachtwoord staat in het portaal.')
		await expect(warning).toHaveCount(0)
	})

	test('the form offers only API keys, client secrets, passwords and logins', async ({
		page,
	}) => {
		// The development seed (lib/Repair/SeedDevelopmentSecrets.php) holds
		// a login (GitHub) and an API key (AWS Console), which may be handed
		// over, and a database, an SSH key, a certificate and a note, which
		// may not.
		await openFormForZuiddrecht(page)
		const search = page.locator('[data-testid="handover-secret-search"]')
		const results = page.locator('[data-testid="handover-secret-results"]')

		for (const name of ['GitHub', 'AWS Console']) {
			await search.fill(name)
			await expect(results, `${name} is offered`).toContainText(name, {
				timeout: 15_000,
			})
		}

		for (const name of [
			'Production Database',
			'SSH Deploy Key',
			'TLS Wildcard Certificate',
			'Server Room WiFi',
		]) {
			await search.fill(name)
			await expect(
				page.getByText(
					/No API keys, client secrets, passwords or logins match|Geen API-sleutels/i,
				),
				`${name} is not offered`,
			).toBeVisible({ timeout: 15_000 })
			await expect(results).toHaveCount(0)
		}
	})

	test("Noor hands the client's secrets over for 7 days with confirmation and rotation on", async ({
		page,
	}) => {
		// The scenario names three secrets; the development seed holds two of
		// the four handover types (the GitHub login and the AWS Console API
		// key), so the handover carries those two. What is checked is the
		// same: one request with one item per secret, the 7-day expiry, both
		// choices on, the two administrators, and every item shown as sent.
		let sent: string | null = null
		await page.route('**/apps/keepiq/api/handovers', async (route) => {
			if (route.request().method() !== 'POST') {
				return route.fallback()
			}
			sent = route.request().postData()
			const body = JSON.parse(sent ?? '{}')
			return answer(route, {
				id: 'handover-1',
				items: body.items.map((item: { id: string; label: string }) => ({
					id: item.id,
					label: item.label,
					status: 'sent',
					expiresAt: new Date(
						Date.now() + body.expiryHours * 3_600_000,
					).toISOString(),
				})),
			})
		})
		await openFormForZuiddrecht(page)

		await page
			.locator('[data-testid="handover-environment"]')
			.selectOption(ENVIRONMENT.ref)
		for (const contact of ['contact-fatima', 'contact-joris']) {
			await page
				.locator(
					`[data-testid="handover-recipients"] input[value="${contact}"]`,
				)
				.check()
		}
		for (const [index, name] of ['GitHub', 'AWS Console'].entries()) {
			await page.locator('[data-testid="handover-secret-search"]').fill(name)
			const add = page
				.locator('[data-testid="handover-secret-results"] li', {
					hasText: name,
				})
				.locator('[data-testid^="handover-add-"]')
			await expect(add).toBeVisible({ timeout: 15_000 })
			await add.click()
			await expect(
				page.locator('[data-testid^="handover-item-"]'),
			).toHaveCount(index + 1, {
				timeout: 15_000,
			})
		}
		await page.locator('[data-testid="handover-expiry-168"]').check()
		await page.locator('[data-testid="handover-confirmation"]').check()
		await page.locator('[data-testid="handover-rotation"]').check()
		await page
			.locator('[data-testid="handover-note"]')
			.fill('De sleutels voor de livegang van zuiddrecht.conduction.cloud.')
		await expect(page.locator('[data-testid="handover-views"]')).toContainText(
			'1',
		)
		await page.locator('[data-testid="handover-submit"]').click()

		const created = page.locator('[data-testid="handover-created"]')
		await expect(created).toBeVisible({ timeout: 15_000 })
		await expect(created.locator('li')).toHaveCount(2)
		expect(sent, 'the form sent no create request').not.toBeNull()
		const body = JSON.parse(sent ?? '{}')
		expect(body.clientOrganisationId).toBe(ZUIDDRECHT.id)
		expect(body.environmentRef).toBe(ENVIRONMENT.ref)
		expect([...body.recipients].sort()).toEqual([
			'contact-fatima',
			'contact-joris',
		])
		expect(body.items).toHaveLength(2)
		expect(body.expiryHours).toBe(168)
		expect(body.confirmationRequired).toBe(true)
		expect(body.rotationAllowed).toBe(true)
		expect(body.note).toContain('livegang')
	})
})
