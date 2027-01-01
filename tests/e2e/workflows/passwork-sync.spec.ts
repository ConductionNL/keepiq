/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Sync Passwork dialog (passwork-sync task 4.2) against the synthetic
 * Passwork vault in tests/fixtures/passwork/synthetic/.
 *
 * Keepiq's call proxy (`POST /api/v1/passwork-sync/call`) is answered in the
 * browser by `page.route`, the way integriq would answer it: `{ status, body }`
 * with Passwork's own status and body, or a refusal `{ code, message }`. Every
 * other request reaches the real Keepiq server, so the vault maps, the secrets
 * and the team folder are real. No Passwork server or integriq is needed.
 *
 * The admin is made a sync owner through the admin API before the tests and
 * removed again after them.
 */
import type { Page, Route } from '@playwright/test'

import { expect, test } from '@playwright/test'
import * as fs from 'fs'
import * as path from 'path'
import { BASE_URL } from '../base-url.ts'
import { storeSecret, withStore } from './_vault-actions.ts'
import { adminApi } from './_vault-users.ts'
import {
	clickOverflowAction,
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	openVault,
	unlockVault,
} from './_workflow-helpers.ts'

const FIXTURES = path.resolve(
	__dirname,
	'..',
	'..',
	'fixtures',
	'passwork',
	'synthetic',
)

const PROXY = '**/apps/keepiq/api/v1/passwork-sync/call'

/** The synthetic vault's master password (tests/fixtures/passwork/README.md). */
const SYNTHETIC_MASTER = 'pw-synthetic-master-2026'

/** The name of the synthetic item no log or audit entry may hold (REQ-PWS-003). */
const CANARY = 'pw-canary-7f3a'

/** The synthetic item whose attachment hash does not match. */
const BROKEN_ITEM = '6c0000000000000000000003'

/**
 * Parse one synthetic fixture.
 *
 * @param rel The path below `synthetic/`.
 * @return The parsed JSON.
 */
function synthetic(rel: string): unknown {
	return JSON.parse(fs.readFileSync(path.join(FIXTURES, rel), 'utf8'))
}

/**
 * Answer a proxy payload from the synthetic vault, as integriq would.
 *
 * @param payload The browser's `{ method, path, body }`.
 * @return The `{ status, body }` answer.
 */
function answerFromFixtures(payload: {
	method: string
	path: string
	body?: { requests?: Array<{ relativeUrl: string }> }
}): { status: number; body: unknown } {
	const { method, path: url } = payload
	const parts = url.split('/').filter((part) => part !== '')
	const ok = (body: unknown) => ({ status: 200, body })
	const files: Record<string, string> = {
		'/api/v1/users/master-key/options': 'master-key-options.json',
		'/api/v1/users/keys': 'users-keys.json',
		'/api/v1/vaults': 'vaults.json',
		'/api/v1/folders': 'folders.json',
		'/api/v1/items/search': 'items-search.json',
	}
	if (method === 'GET' && files[url]) {
		return ok(synthetic(files[url]))
	}
	if (method === 'GET' && parts[2] === 'items' && parts.length === 4) {
		return ok(synthetic(`items/${decodeURIComponent(parts[3])}.json`))
	}
	if (method === 'GET' && parts[2] === 'items' && parts[4] === 'attachment') {
		return ok(
			synthetic(
				`attachments/${decodeURIComponent(parts[3])}/${decodeURIComponent(parts[5])}.json`,
			),
		)
	}
	if (method === 'POST' && url === '/api/v1/batch') {
		return ok({
			responses: (payload.body?.requests ?? []).map((request) => {
				const id = decodeURIComponent(
					request.relativeUrl.split('/').pop() ?? '',
				)
				try {
					return { statusCode: 200, body: synthetic(`items/${id}.json`) }
				} catch {
					return {
						statusCode: 404,
						body: { errors: [{ code: 'itemNotFound' }] },
					}
				}
			}),
		})
	}
	// The synthetic vault has no `vaults/{id}` file of every shape; anything
	// else a reader asks for that it does not hold is Passwork's 404.
	if (method === 'GET' && parts[2] === 'vaults' && parts.length === 4) {
		try {
			return ok(synthetic(`vaults/${decodeURIComponent(parts[3])}.json`))
		} catch {
			return { status: 404, body: { errors: [{ code: 'notFound' }] } }
		}
	}
	return { status: 404, body: { errors: [{ code: 'notFound', message: url }] } }
}

/**
 * Answer the proxy with `answer` for every call, and record each payload.
 *
 * @param page The page.
 * @param answer Builds the route's reply from the payload.
 * @return The recorded payloads.
 */
async function stubProxy(
	page: Page,
	answer: (payload: any) => { httpStatus?: number; json: unknown },
): Promise<Array<{ method: string; path: string }>> {
	const calls: Array<{ method: string; path: string }> = []
	await page.route(PROXY, async (route: Route) => {
		const payload = route.request().postDataJSON() ?? {}
		calls.push({ method: payload.method, path: payload.path })
		const reply = answer(payload)
		await route.fulfill({
			status: reply.httpStatus ?? 200,
			contentType: 'application/json',
			body: JSON.stringify(reply.json),
		})
	})
	return calls
}

/**
 * Pick an option in an NcSelect by typing its label.
 *
 * @param page The page.
 * @param scope The NcSelect's root.
 * @param label The option label.
 */
async function pick(
	page: Page,
	scope: ReturnType<Page['locator']>,
	label: string,
): Promise<void> {
	await scope.locator('input').first().click({ force: true })
	await scope.locator('input').first().fill(label)
	await expect(page.locator('.vs__dropdown-option').first()).toBeVisible()
	await scope.locator('input').first().press('Enter')
}

/**
 * Unlock, store the master password secret, open the dialog and pick it.
 *
 * @param page The page.
 * @param secretName The master password secret's name.
 * @param value Its value.
 */
async function openDialogWithSecret(
	page: Page,
	secretName: string,
	value: string,
): Promise<void> {
	await gotoLockSettled(page)
	await unlockVault(page, DEV_MASTER_PASSWORD)
	await openVault(page)
	await storeSecret(page, secretName, value)
	await withStore(page, 'secret', 'async (store) => store.fetchSecrets()')
	await clickOverflowAction(page, 'open-passwork-sync')
	const dialog = page.getByTestId('passwork-sync-dialog')
	await expect(dialog).toBeVisible({ timeout: 20_000 })
	await pick(page, page.getByTestId('passwork-sync-master-secret'), secretName)
	await page.getByTestId('passwork-sync-open').click()
}

test.describe('Sync Passwork dialog', () => {
	/**
	 * Set the sync owners through the admin API.
	 *
	 * @param owners The user ids.
	 * @return The HTTP status.
	 */
	async function setOwners(owners: string[]): Promise<number> {
		const admin = await adminApi(BASE_URL)
		try {
			const res = await admin.put(
				'/index.php/apps/keepiq/api/admin/passwork-sync',
				{
					data: { owners },
				},
			)
			return res.status()
		} finally {
			await admin.dispose()
		}
	}

	test.beforeAll(async () => {
		expect(
			await setOwners(['admin']),
			'admin becomes a sync owner',
		).toBeLessThan(300)
	})

	test.afterAll(async () => {
		await setOwners([])
	})

	test('without a linked source the dialog says so and links to Integriq', async ({
		page,
	}) => {
		// @e2e passwork-sync::without-a-linked-source-the-sync-says-so
		const calls = await stubProxy(page, () => ({
			httpStatus: 503,
			json: { code: 'not-configured', message: 'No source is linked' },
		}))
		await openDialogWithSecret(
			page,
			`pw-e2e-unlinked-${Date.now()}`,
			SYNTHETIC_MASTER,
		)

		await expect(page.getByTestId('passwork-sync-problem')).toContainText(
			'Passwork is not linked yet',
		)
		await expect(page.getByTestId('passwork-sync-link-integriq')).toBeVisible()
		await expect(page.getByTestId('passwork-sync-vaults')).toHaveCount(0)
		// The first call was refused by integriq; Passwork itself was not reached
		// and the dialog did not keep asking.
		expect(calls.length).toBe(1)
	})

	test('a wrong master password stops the run before anything is written', async ({
		page,
	}) => {
		// @e2e passwork-sync::a-wrong-master-password-stops-the-run
		const calls = await stubProxy(page, (payload) => ({
			json: answerFromFixtures(payload),
		}))
		await openDialogWithSecret(
			page,
			`pw-e2e-wrong-${Date.now()}`,
			'not-the-master',
		)

		await expect(page.getByTestId('passwork-sync-problem')).toContainText(
			'The master password does not open Passwork',
		)
		await expect(page.getByTestId('passwork-sync-run')).toHaveCount(0)
		// The key step failed, so no vault, folder or item was read.
		expect(calls.map((call) => call.path)).not.toContain('/api/v1/items/search')
		expect(calls.map((call) => call.path)).not.toContain('/api/v1/batch')
	})

	test('an expired Passwork session asks to renew the token', async ({ page }) => {
		await stubProxy(page, (payload) =>
			payload.path === '/api/v1/vaults'
				? {
						json: {
							status: 401,
							body: { errors: [{ code: 'tokenExpired' }] },
						},
					}
				: { json: answerFromFixtures(payload) },
		)
		await openDialogWithSecret(
			page,
			`pw-e2e-expired-${Date.now()}`,
			SYNTHETIC_MASTER,
		)

		await expect(page.getByTestId('passwork-sync-problem')).toContainText(
			'The Passwork session expired',
		)
	})

	test('a vault syncs into a team folder and a broken attachment is reported', async ({
		page,
	}) => {
		// @e2e passwork-sync::a-broken-attachment-holds-the-item-back
		await stubProxy(page, (payload) => ({ json: answerFromFixtures(payload) }))
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await openVault(page)

		const folderName = `Infra e2e ${Date.now()}`
		await withStore(
			page,
			'folder',
			`async (store, name) => {
				const folder = await store.createFolder(name)
				await store.fetchFolders()
				return folder.id
			}`,
			folderName,
		).then((folderId) =>
			withStore(
				page,
				'teamFolder',
				'async (store, id) => store.shareFolder(id)',
				folderId,
			),
		)

		const secretName = `pw-e2e-master-${Date.now()}`
		await storeSecret(page, secretName, SYNTHETIC_MASTER)
		await withStore(page, 'secret', 'async (store) => store.fetchSecrets()')
		await clickOverflowAction(page, 'open-passwork-sync')
		await expect(page.getByTestId('passwork-sync-dialog')).toBeVisible({
			timeout: 20_000,
		})
		await pick(page, page.getByTestId('passwork-sync-master-secret'), secretName)
		await page.getByTestId('passwork-sync-open').click()

		const infra = page.getByTestId(
			'passwork-sync-vault-6a0000000000000000000001',
		)
		await expect(infra).toBeVisible({ timeout: 30_000 })
		await pick(page, infra, folderName)
		await page.getByTestId('passwork-sync-run').click()

		const report = page.getByTestId('passwork-sync-report')
		await expect(report).toBeVisible({ timeout: 60_000 })
		await expect(report).toContainText(
			// A fresh instance creates the three items; a rerun on the same
			// instance finds them in the item map and leaves them unchanged.
			/(Created|Unchanged):\s*3/,
		)
		await expect(page.getByTestId('passwork-sync-failed')).toContainText(
			BROKEN_ITEM,
		)
		await expect(page.getByTestId('passwork-sync-problem')).toHaveCount(0)

		// @e2e passwork-sync::a-run-leaves-no-item-names-in-the-logs
		// The synthetic vault holds an item named CANARY. After the run neither
		// Keepiq's audit trail nor the Nextcloud log may contain it. integriq's
		// call log is not in this run (the proxy is answered by page.route);
		// integriq's own passwork-source spec covers its withheld bodies.
		const admin = await adminApi(BASE_URL)
		try {
			for (const route of [
				'/index.php/apps/keepiq/api/v1/audit/me',
				'/index.php/apps/keepiq/api/v1/audit',
				'/index.php/apps/keepiq/api/v1/admin/audit',
			]) {
				const res = await admin.get(route)
				expect(
					await res.text(),
					`${route} holds no Passwork item name`,
				).not.toContain(CANARY)
			}
		} finally {
			await admin.dispose()
		}
		const log = nextcloudLog()
		if (log !== null) {
			expect(
				log,
				'the Nextcloud log holds no Passwork item name',
			).not.toContain(CANARY)
		}
	})
})

/**
 * The Nextcloud log as text: NC_LOG_FILE, or data/nextcloud.log of the server
 * this checkout is an app of. Null when neither can be read (a remote stack).
 *
 * @return The log text, or null.
 */
function nextcloudLog(): string | null {
	const candidates = [
		process.env.NC_LOG_FILE,
		path.resolve(
			__dirname,
			'..',
			'..',
			'..',
			'..',
			'..',
			'data',
			'nextcloud.log',
		),
	].filter((file): file is string => typeof file === 'string' && file !== '')
	for (const file of candidates) {
		if (fs.existsSync(file)) {
			return fs.readFileSync(file, 'utf8')
		}
	}
	return null
}
