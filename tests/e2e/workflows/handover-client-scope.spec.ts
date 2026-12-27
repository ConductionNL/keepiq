/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Client organisation scope on the new-handover form (keepiq#2444): the
 * client field, the environment field and the recipients, as staff member
 * Noor sees them.
 *
 * Keepiq keeps no client list of its own. It asks the app that keeps the
 * clients (pipelinq), the app that keeps the installations (stackiq) and the
 * portal (portaliq) through in-process events, and its staff endpoints answer
 * what they said. A CI instance runs keepiq without those apps, so this spec
 * answers the four staff endpoints the form reads (`/context`,
 * `/organisations`, `/organisations/{id}/environments` and
 * `/organisations/{id}/contacts`) with what those apps would have answered.
 * The listeners themselves, and the rows keepiq drops, are covered by the
 * unit tests under tests/Unit/Service/Handover and the answering apps' own
 * tests; the API-level refusals by HandoverServiceTest and
 * PortalHandoverControllerTest.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
 */
import type { Page, Route } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { gotoVaultRoute, unlockVault } from './_workflow-helpers.ts'

const ZUIDDRECHT = { id: 'e2e-client-zuiddrecht', name: 'Gemeente Zuiddrecht' }

const ZUIDDRECHT_ENVIRONMENT = {
	ref: 'stackiq:e2e-installation-zuiddrecht',
	label: 'zuiddrecht.conduction.cloud',
}

const CONTACTS = [
	{
		subjectRef: 'e2e-fatima',
		name: 'Fatima el Idrissi',
		role: 'Administrator',
		isAdministrator: true,
	},
	{
		subjectRef: 'e2e-joris',
		name: 'Joris Smit',
		role: 'Administrator',
		isAdministrator: true,
	},
	{
		subjectRef: 'e2e-bram',
		name: 'Bram Kok',
		role: 'Reader',
		isAdministrator: false,
	},
]

interface Directory {
	organisations: Array<{ id: string; name: string }>
	environments: Array<{ ref: string; label: string }>
	contacts: typeof CONTACTS
}

/**
 * Answer the form's staff endpoints as the client apps would.
 *
 * @param page The signed-in page.
 * @param directory What pipelinq, stackiq and portaliq answer.
 */
async function answerDirectory(page: Page, directory: Directory): Promise<void> {
	const json = (route: Route, body: unknown) =>
		route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify(body),
		})
	await page.route('**/apps/keepiq/api/handovers/context', async (route) => {
		const response = await route.fetch()
		const real = response.ok() ? await response.json() : {}
		// Noor is in the handover staff group and handovers are switched on.
		await json(route, { ...real, enabled: true, isStaff: true })
	})
	await page.route('**/apps/keepiq/api/handovers/organisations', (route) =>
		json(route, { results: directory.organisations }),
	)
	await page.route(
		'**/apps/keepiq/api/handovers/organisations/*/environments',
		(route) => json(route, { results: directory.environments }),
	)
	await page.route(
		'**/apps/keepiq/api/handovers/organisations/*/contacts',
		(route) => json(route, { results: directory.contacts }),
	)
}

/**
 * Open the new-handover form and wait for it to settle.
 *
 * @param page The signed-in page.
 */
async function openNewHandover(page: Page): Promise<void> {
	await unlockVault(page)
	await gotoVaultRoute(page, 'handovers/new')
	await expect(page.locator('[data-testid="handover-form"]')).toBeVisible({
		timeout: 25_000,
	})
}

/**
 * Choose Gemeente Zuiddrecht in the client field.
 *
 * @param page The page with the form open.
 */
async function chooseZuiddrecht(page: Page): Promise<void> {
	await page.locator('[data-testid="handover-client"]').selectOption(ZUIDDRECHT.id)
	await expect(page.locator('[data-testid="handover-recipients"]')).toBeVisible()
}

test.describe('Client organisation scope on the handover form', () => {
	test('Noor picks Gemeente Zuiddrecht from the client list', async ({ page }) => {
		await answerDirectory(page, {
			organisations: [ZUIDDRECHT],
			environments: [ZUIDDRECHT_ENVIRONMENT],
			contacts: CONTACTS,
		})
		await openNewHandover(page)

		const client = page.locator('[data-testid="handover-client"]')
		await expect(
			client.locator('option', { hasText: ZUIDDRECHT.name }),
		).toHaveCount(1)
		// The line under the field says where the list comes from.
		await expect(
			page.locator('[data-testid="handover-section-client"]'),
		).toContainText('From the client register.')
	})

	test('The environment comes from stackiq', async ({ page }) => {
		await answerDirectory(page, {
			organisations: [ZUIDDRECHT],
			environments: [ZUIDDRECHT_ENVIRONMENT],
			contacts: CONTACTS,
		})
		await openNewHandover(page)
		await chooseZuiddrecht(page)

		const environment = page.locator('[data-testid="handover-environment"]')
		await expect(environment).toBeEnabled()
		await expect(
			environment.locator('option', { hasText: ZUIDDRECHT_ENVIRONMENT.label }),
		).toHaveCount(1)
		// The only environment is chosen for Noor.
		await expect(environment).toHaveValue(ZUIDDRECHT_ENVIRONMENT.ref)
		await expect(
			page.locator('[data-testid="handover-no-environments"]'),
		).toHaveCount(0)
	})

	test('stackiq does not answer: no environments, and the handover cannot be sent', async ({
		page,
	}) => {
		await answerDirectory(page, {
			organisations: [ZUIDDRECHT],
			environments: [],
			contacts: CONTACTS,
		})
		await openNewHandover(page)
		await chooseZuiddrecht(page)

		const environment = page.locator('[data-testid="handover-environment"]')
		await expect(environment).toBeDisabled()
		await expect(environment).toContainText('No environments available')
		await expect(
			page.locator('[data-testid="handover-no-environments"]'),
		).toContainText(
			'No environments are available for this client, so nothing can be handed over.',
		)

		await page
			.locator(`[data-testid="handover-recipient-e2e-fatima"] input`)
			.check()
		await page.locator('[data-testid="handover-submit"]').click()
		await expect(
			page.locator('[data-testid="handover-submit-error"]'),
		).toContainText(
			'Choose an environment. Without one nothing can be handed over.',
		)
		await expect(page.locator('[data-testid="handover-created"]')).toHaveCount(0)
	})

	test('Fatima and Joris can receive, Bram cannot', async ({ page }) => {
		await answerDirectory(page, {
			organisations: [ZUIDDRECHT],
			environments: [ZUIDDRECHT_ENVIRONMENT],
			contacts: CONTACTS,
		})
		await openNewHandover(page)
		await chooseZuiddrecht(page)

		for (const ref of ['e2e-fatima', 'e2e-joris']) {
			const box = page.locator(
				`[data-testid="handover-recipient-${ref}"] input`,
			)
			await expect(box).toBeEnabled()
			await box.check()
			await expect(box).toBeChecked()
		}

		const bram = page.locator('[data-testid="handover-recipient-e2e-bram"]')
		await expect(bram).toContainText('Bram Kok')
		await expect(bram).toContainText('no administrator role')
		await expect(bram.locator('input')).toBeDisabled()
		await expect(bram.locator('input')).not.toBeChecked()
	})

	test('pipelinq is not installed: no client organisations and no form', async ({
		page,
	}) => {
		await answerDirectory(page, {
			organisations: [],
			environments: [],
			contacts: [],
		})
		await openNewHandover(page)

		await expect(
			page.locator('[data-testid="handover-no-clients"]'),
		).toContainText('No client organisations are available.')
		await expect(page.locator('[data-testid="handover-client"]')).toHaveCount(0)
		await expect(page.locator('[data-testid="handover-submit"]')).toHaveCount(0)
	})
})
