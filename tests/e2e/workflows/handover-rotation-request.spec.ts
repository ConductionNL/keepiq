import type { Page, Route } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The staff rotation request page (client-rotation-request REQ-CRR-003 and
 * REQ-CRR-004, board conduction/CnKqRotationRequest), driven in a real
 * browser.
 *
 * A test stack has no app that keeps clients, so no client contact can file a
 * real request. This spec answers the request read and the step posts in the
 * browser with the rows from the scenarios, as the staff list spec does, and
 * records the steps the page sends. The page, its three steps, the decline,
 * the agreement card and the hand-off to the handover form are the real app.
 * That step 1 is refused while the vault key is unchanged, that a decline puts
 * the item back and that the follow-up's confirmation closes the request are
 * covered by RotationRequestServiceTest and HandoverServiceTest.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-clients-agreement-or-none-req-crr-003
 */
import { expect, test } from '@playwright/test'
import { gotoVaultRoute, unlockVault } from './_workflow-helpers.ts'

type Request = Record<string, unknown>

const REQUEST_ID = 'rv-2026-018'

/**
 * The open request of the scenarios: Fatima's SMTP password, reason "a
 * colleague left", urgency today.
 *
 * @param overrides Fields that differ in one scenario.
 * @return The request as the server reads it.
 */
function openRequest(overrides: Request = {}): Request {
	return {
		id: REQUEST_ID,
		reference: 'RV-2026-018',
		state: 'open',
		label: 'SMTP-wachtwoord mail.zuiddrecht.nl',
		clientOrganisationName: 'Gemeente Zuiddrecht',
		environmentLabel: 'mail.zuiddrecht.nl',
		item: { id: 'item-smtp', type: 'password' },
		secret: { id: 'secret-smtp' },
		requestedByName: 'Fatima el Idrissi',
		reason: 'person_left',
		urgency: 'today',
		note: 'Onze collega die het wachtwoord kende is vertrokken.',
		notify: [
			{ id: 'fatima', name: 'Fatima el Idrissi' },
			{ id: 'joris', name: 'Joris Smit' },
		],
		createdAt: '2026-12-10T08:41:00Z',
		deadlineAt: null,
		agreementLabel: null,
		incident: false,
		canSkipSteps: false,
		stepsSkipped: false,
		stepVaultAt: null,
		stepTargetAt: null,
		timeline: [{ text: 'Rotatie aangevraagd', at: '2026-12-10T08:41:00Z' }],
		...overrides,
	}
}

/**
 * Answer a JSON call in the browser.
 *
 * @param route  The intercepted request.
 * @param body   The JSON body to answer with.
 * @param status The HTTP status.
 */
function answer(route: Route, body: unknown, status = 200): Promise<void> {
	return route.fulfill({
		status,
		contentType: 'application/json',
		body: JSON.stringify(body),
	})
}

/**
 * Stub the request read and the step posts. A step answers with the summary
 * the server would return, unless `refuse` names it: then it answers 409 with
 * that message, as the service does for an unchanged vault key.
 *
 * @param page    The Playwright page.
 * @param request The request the page reads.
 * @param refuse  Steps to refuse, mapped to the server's message.
 * @return The steps the page sent, as name and body.
 */
async function stubRequest(
	page: Page,
	request: Request,
	refuse: Record<string, string> = {},
): Promise<Array<{ step: string; body: Record<string, unknown> }>> {
	const steps: Array<{ step: string; body: Record<string, unknown> }> = []

	await page.route('**/apps/firstrunwizard/**', (route) => route.abort())
	await page.route('**/apps/keepiq/api/handovers/context', async (route) => {
		const real = await route.fetch().catch(() => null)
		const base = real && real.ok() ? await real.json().catch(() => ({})) : {}
		await answer(route, { ...base, enabled: true, isStaff: true })
	})
	await page.route(
		`**/apps/keepiq/api/handovers/rotation-requests/${REQUEST_ID}`,
		(route) => answer(route, request),
	)
	await page.route(
		`**/apps/keepiq/api/handovers/rotation-requests/${REQUEST_ID}/*`,
		async (route) => {
			const step = route.request().url().split('/').pop() ?? ''
			const body = route.request().postDataJSON() ?? {}
			steps.push({ step, body })
			if (refuse[step] !== undefined) {
				await answer(route, { message: refuse[step] }, 409)
				return
			}
			const at = '2026-12-10T11:30:00Z'
			const summaries: Record<string, Request> = {
				vault: { state: 'in_progress', stepVaultAt: at },
				target: { state: 'in_progress', stepTargetAt: at },
				decline: {
					state: 'declined',
					declineReason: String(body.reason ?? ''),
				},
			}
			await answer(route, summaries[step] ?? {})
		},
	)

	return steps
}

/**
 * Open the request page.
 *
 * @param page The Playwright page.
 */
async function openPage(page: Page): Promise<void> {
	await unlockVault(page)
	await gotoVaultRoute(page, `handovers/rotation/${REQUEST_ID}`)
	await expect(page.locator('[data-testid="rotation-view"]')).toBeVisible({
		timeout: 25_000,
	})
	await expect(page.locator('[data-testid="rotation-reference"]')).toHaveText(
		'RV-2026-018',
	)
}

test.describe('Approve a rotation request (conduction/CnKqRotationRequest)', () => {
	test('Noor rotates the SMTP password in three steps', async ({ page }) => {
		const steps = await stubRequest(page, openRequest())
		await openPage(page)

		const handover = page.locator('[data-testid="rotation-handover"]')
		await expect(handover).toBeDisabled()

		await page.locator('[data-testid="rotation-vault"]').click()
		await expect(page.locator('[data-testid="rotation-target"]')).toBeDisabled()
		await page.locator('[data-testid="rotation-statement"]').check()
		await page.locator('[data-testid="rotation-target"]').click()

		await page
			.locator('[data-testid="rotation-message"]')
			.fill('Het nieuwe wachtwoord staat klaar, de testmail kwam aan.')
		await expect(handover).toBeEnabled()
		await handover.click()

		expect(steps.map((entry) => entry.step)).toEqual(['vault', 'target'])
		await expect(page).toHaveURL(/rotationRequestId=rv-2026-018/)
		await expect(page).toHaveURL(/note=Het(\+|%20)nieuwe/)
	})

	test('step 1 stays open while the vault holds the old version', async ({
		page,
	}) => {
		await stubRequest(page, openRequest(), {
			vault: 'The vault still holds version 4 of this secret.',
		})
		await openPage(page)

		await page.locator('[data-testid="rotation-vault"]').click()

		await expect(page.locator('[data-testid="rotation-error"]')).toContainText(
			'version 4',
		)
		await expect(page.locator('[data-testid="rotation-vault"]')).toBeVisible()
		await expect(
			page.locator('[data-testid="rotation-handover"]'),
		).toBeDisabled()
	})
})

test.describe('Decline a rotation request (conduction/CnKqRotationRequest)', () => {
	test('Noor declines a request for a password the client manages', async ({
		page,
	}) => {
		const steps = await stubRequest(page, openRequest())
		await openPage(page)

		const submit = page.locator('[data-testid="rotation-decline-submit"]')
		await expect(submit).toBeDisabled()
		await page
			.locator('[data-testid="rotation-decline-reason"]')
			.fill('Dit wachtwoord beheert de gemeente zelf.')
		await submit.click()

		await expect(
			page.locator('[data-testid="rotation-declined"]'),
		).toContainText('Dit wachtwoord beheert de gemeente zelf.')
		await expect(page.locator('[data-testid="rotation-decline"]')).toHaveCount(0)
		expect(steps).toEqual([
			{
				step: 'decline',
				body: { reason: 'Dit wachtwoord beheert de gemeente zelf.' },
			},
		])
	})
})

test.describe('The deadline of a request (conduction/CnKqRotationRequest)', () => {
	test('an agreement that answered gives a deadline and the time left', async ({
		page,
	}) => {
		const deadline = new Date(Date.now() + 72 * 60 * 1000).toISOString()
		await stubRequest(
			page,
			openRequest({ deadlineAt: deadline, agreementLabel: 'SLA Plus' }),
		)
		await openPage(page)

		const card = page.locator('[data-testid="rotation-agreement"]')
		await expect(card).toContainText('SLA Plus')
		await expect(card).toContainText('left')
		await expect(
			page.locator('[data-testid="rotation-no-deadline"]'),
		).toHaveCount(0)
	})

	test('no agreement answered, so there is no deadline', async ({ page }) => {
		await stubRequest(page, openRequest())
		await openPage(page)

		await expect(
			page.locator('[data-testid="rotation-no-deadline"]'),
		).toBeVisible()
	})
})
