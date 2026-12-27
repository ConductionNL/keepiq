import type { Page, Route } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The staff handover list (portal-handover REQ-PHO-007 revoke and REQ-PHO-009
 * remind, board conduction/CnKqHandovers), driven in a real browser.
 *
 * A test stack has no app that keeps clients, so no real handover can be
 * created to a client contact. This spec answers the context and the item
 * list in the browser with the rows from the scenarios, and records the
 * revoke and remind requests the list sends. The list, its one action per status, the
 * revoke dialog and the reload after a revoke are the real app. That the
 * server deletes the ciphertext and answers a later reveal with 404 is
 * covered by the PHPUnit tests of the revoke service, and that a refused
 * reminder sends no notice by those of the reminder service.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-revoke-before-the-reveal-and-only-then-req-pho-007
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
 */
import { expect, test } from '@playwright/test'
import { gotoVaultRoute, unlockVault } from './_workflow-helpers.ts'

type Row = Record<string, unknown>

const SENT_ROW: Row = {
	itemId: 'item-opencatalogi',
	handoverId: 'handover-delta',
	label: 'API-sleutel OpenCatalogi',
	type: 'api_key',
	environmentLabel: 'dedelta.conduction.cloud',
	clientOrganisationName: 'Gemeente De Delta',
	recipients: ['Fatima el Idrissi'],
	sentAt: '2026-12-26T09:00:00Z',
	sentByName: 'Noor de Vries',
	expiresAt: '2027-01-02T09:00:00Z',
	status: 'sent',
	action: 'revoke',
}

const SHOWN_ROW: Row = {
	itemId: 'item-geo',
	handoverId: 'handover-rijnmonden',
	label: 'API-sleutel koppeling GEO',
	type: 'api_key',
	environmentLabel: 'rijnmonden.conduction.cloud',
	clientOrganisationName: 'Waterschap Rijnmonden',
	recipients: ['Ruben Vermeulen'],
	sentAt: '2026-12-25T09:00:00Z',
	sentByName: 'Noor de Vries',
	shownAt: '2026-12-26T17:05:00Z',
	shownByName: 'Ruben Vermeulen',
	status: 'shown',
	action: 'remind',
}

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
 * Stub the context and the item list. A revoke turns the sent row into a
 * revoked one, as the server would, and is recorded for the test.
 *
 * @param page The Playwright page.
 * @return The revoke requests the list sent, as itemId and body.
 */
async function stubList(
	page: Page,
): Promise<Array<{ itemId: string; body: Record<string, unknown> }>> {
	const revokes: Array<{ itemId: string; body: Record<string, unknown> }> = []
	let rows: Row[] = [SENT_ROW, SHOWN_ROW]

	await page.route('**/apps/firstrunwizard/**', (route) => route.abort())
	await page.route('**/apps/keepiq/api/handovers/context', async (route) => {
		const real = await route.fetch().catch(() => null)
		const base = real && real.ok() ? await real.json().catch(() => ({})) : {}
		await answer(route, { ...base, enabled: true, isStaff: true })
	})
	await page.route('**/apps/keepiq/api/handovers/items?**', (route) =>
		answer(route, { results: rows, total: rows.length, page: 1, limit: 8 }),
	)
	await page.route('**/apps/keepiq/api/handovers/items', (route) =>
		answer(route, { results: rows, total: rows.length, page: 1, limit: 8 }),
	)
	await page.route(
		'**/apps/keepiq/api/handovers/items/*/revoke',
		async (route) => {
			const itemId = decodeURIComponent(
				route.request().url().split('/items/')[1].split('/')[0],
			)
			const body = route.request().postDataJSON() ?? {}
			revokes.push({ itemId, body })
			rows = rows.map((row) =>
				row.itemId === itemId
					? {
							...row,
							status: 'revoked',
							action: 'details',
							revokedAt: '2026-12-27T10:00:00Z',
							revokeReason: body.reason,
						}
					: row,
			)
			await answer(route, { itemId, status: 'revoked' })
		},
	)

	return revokes
}

/**
 * Open the staff list.
 *
 * @param page The Playwright page.
 */
async function openList(page: Page): Promise<void> {
	await unlockVault(page)
	await gotoVaultRoute(page, 'handovers')
	await expect(page.locator('[data-testid="handovers-table"]')).toBeVisible({
		timeout: 25_000,
	})
	await expect(page.locator('.lock-screen')).toHaveCount(0)
}

test.describe('Revoke a handover item (conduction/CnKqHandovers)', () => {
	test('Noor revokes an item sent to the wrong environment', async ({ page }) => {
		const revokes = await stubList(page)
		await openList(page)

		const row = page.locator('[data-testid="handovers-row-item-opencatalogi"]')
		await row
			.locator('[data-testid="handovers-action-item-opencatalogi"]')
			.click()

		const dialog = page.locator('[data-testid="handovers-revoke-dialog"]')
		await expect(dialog).toBeVisible()
		const confirm = dialog.locator('[data-testid="handovers-revoke-confirm"]')
		// A revoke needs a reason.
		await expect(confirm).toBeDisabled()
		await dialog
			.locator('[data-testid="handovers-revoke-reason"]')
			.fill('verkeerde omgeving')
		await confirm.click()

		await expect(dialog).toBeHidden()
		expect(revokes).toEqual([
			{ itemId: 'item-opencatalogi', body: { reason: 'verkeerde omgeving' } },
		])
		// The list reloads and shows the reason; revoke is no longer offered.
		await expect(row).toContainText('verkeerde omgeving')
		await expect(
			row.locator('[data-testid="handovers-action-item-opencatalogi"]'),
		).not.toHaveText(/revoke|intrekken/i)
	})

	test('a shown item cannot be revoked', async ({ page }) => {
		const revokes = await stubList(page)
		await openList(page)

		const row = page.locator('[data-testid="handovers-row-item-geo"]')
		await expect(row).toContainText(
			/Only rotation helps now|Alleen rotatie helpt nu/i,
		)
		const action = row.locator('[data-testid="handovers-action-item-geo"]')
		await expect(action).toBeVisible()
		await expect(action).not.toHaveText(/revoke|intrekken/i)
		expect(revokes).toEqual([])
	})
})

test.describe('Remind a client (conduction/CnKqHandovers)', () => {
	test('a second reminder on the same day is refused', async ({ page }) => {
		await stubList(page)
		const reminds: string[] = []
		// Sam already sent a reminder this morning: the server refuses the
		// next one until 24 hours later and says when.
		await page.route(
			'**/apps/keepiq/api/handovers/items/*/remind',
			async (route) => {
				reminds.push(route.request().url())
				await route.fulfill({
					status: 429,
					contentType: 'application/json',
					body: JSON.stringify({
						message: 'Too many reminders',
						nextAt: '2027-01-03T08:15:00Z',
					}),
				})
			},
		)
		await openList(page)

		const row = page.locator('[data-testid="handovers-row-item-geo"]')
		const action = row.locator('[data-testid="handovers-action-item-geo"]')
		await expect(action).toHaveText(/remind|herinner/i)
		await action.click()

		const notice = page.locator('[data-testid="handovers-notice-item-geo"]')
		await expect(notice).toBeVisible()
		await expect(notice).toContainText(
			/already sent|al een herinnering gestuurd/i,
		)
		await expect(notice).not.toContainText(/could not|niet verstuurd/i)
		expect(reminds).toHaveLength(1)
	})
})
