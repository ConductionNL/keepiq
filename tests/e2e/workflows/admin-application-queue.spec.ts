/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Applications section of the admin settings: pending applications are
 * listed with Approve and Reject, and an empty queue shows an empty state.
 *
 * The tests register their own application through the API. The empty-queue
 * test rejects whatever else is pending and registers it again afterwards,
 * so other specs on the same instance still find their data.
 */
import type { Page } from '@playwright/test'

import { expect, request, test } from '@playwright/test'
import { gotoLockSettled, READ_REQUEST_TOKEN } from './_workflow-helpers.ts'

type Row = Record<string, unknown> & { id: string; name: string }

const ADMIN = '/index.php/settings/admin/keepiq#applications'

/**
 * Call the Keepiq API from inside the page, with the page's request token.
 *
 * @param page   The page, on the instance.
 * @param method The HTTP method.
 * @param path   The path under /index.php/apps/keepiq/api/v1.
 * @param body   An optional JSON body.
 * @return The status and the parsed body.
 */
async function api(
	page: Page,
	method: string,
	path: string,
	body?: unknown,
): Promise<{ status: number; body: unknown }> {
	return page.evaluate(
		async ({ tokExpr, method, path, body }) => {
			// eslint-disable-next-line no-eval
			const token = eval(tokExpr)
			const res = await fetch(`/index.php/apps/keepiq/api/v1${path}`, {
				method,
				credentials: 'include',
				headers: { requesttoken: token, 'Content-Type': 'application/json' },
				body: body === undefined ? undefined : JSON.stringify(body),
			})
			return { status: res.status, body: await res.json().catch(() => null) }
		},
		{ tokExpr: READ_REQUEST_TOKEN, method, path, body },
	)
}

/**
 * The applications waiting for approval.
 *
 * @param page The page.
 * @return The pending rows.
 */
async function pending(page: Page): Promise<Row[]> {
	const res = await api(page, 'GET', '/applications/pending')
	const body = res.body as Row[] | { applications?: Row[] }
	return Array.isArray(body) ? body : (body?.applications ?? [])
}

/**
 * Register an application as the non-admin fixture user. An application an
 * administrator registers is approved at once, so only a plain user's
 * registration waits in the queue.
 *
 * @param baseURL     The instance's base URL.
 * @param name        The application name.
 * @param description The application description.
 * @return The status and the parsed body.
 */
async function registerAsUser(
	baseURL: string,
	name: string,
	description: string,
): Promise<{ status: number; body: Row }> {
	const user = process.env.KEEPIQ_VAULT_USER ?? 'alice'
	const pass = process.env.KEEPIQ_VAULT_PASS ?? 'alice'
	const ctx = await request.newContext({
		baseURL,
		storageState: { cookies: [], origins: [] },
		extraHTTPHeaders: {
			Authorization: `Basic ${Buffer.from(`${user}:${pass}`).toString('base64')}`,
			'OCS-APIRequest': 'true',
		},
	})
	try {
		const res = await ctx.post('/index.php/apps/keepiq/api/v1/applications', {
			data: { name, description },
		})
		return { status: res.status(), body: (await res.json()) as Row }
	} finally {
		await ctx.dispose()
	}
}

test.describe('the admin approval queue for applications', () => {
	const stamp = Date.now()

	test.beforeEach(async ({ page }) => {
		await gotoLockSettled(page)
	})

	// @e2e admin-settings::pending-applications-exist
	test('a pending application is listed with Approve and Reject', async ({
		page,
	}) => {
		const NAME = `__e2e_queue_${stamp}`
		const created = await registerAsUser(
			String(test.info().project.use.baseURL),
			NAME,
			'Queue listing check',
		)
		expect(created.status, 'the application is registered').toBe(201)
		expect(created.body.status, 'a plain user registers pending').toBe('pending')
		const id = String(created.body.id)
		try {
			await page.goto(ADMIN, { waitUntil: 'domcontentloaded' })
			const row = page.locator('.application-queue__row', { hasText: NAME })
			await expect(row).toBeVisible({ timeout: 60_000 })
			await expect(row.getByText('Queue listing check')).toBeVisible()
			await expect(row.getByRole('button', { name: 'Approve' })).toBeVisible()
			await expect(row.getByRole('button', { name: 'Reject' })).toBeVisible()
			await expect(page.getByText('No pending applications')).toHaveCount(0)
		} finally {
			await api(page, 'POST', `/applications/${id}/reject`).catch(() => null)
		}
	})

	// @e2e admin-settings::no-pending-applications
	test('an empty queue shows the empty state', async ({ page }) => {
		const waiting = await pending(page)
		for (const app of waiting) {
			const res = await api(page, 'POST', `/applications/${app.id}/reject`)
			expect(res.status, `${app.name} is rejected`).toBeLessThan(300)
		}
		try {
			expect(await pending(page), 'nothing is pending').toHaveLength(0)
			await page.goto(ADMIN, { waitUntil: 'domcontentloaded' })
			await expect(page.getByText('No pending applications')).toBeVisible({
				timeout: 60_000,
			})
			await expect(page.locator('.application-queue__row')).toHaveCount(0)
		} finally {
			for (const app of waiting) {
				await registerAsUser(
					String(test.info().project.use.baseURL),
					app.name,
					String(app.description ?? ''),
				).catch(() => null)
			}
		}
	})
})
