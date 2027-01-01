/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The authenticator (TOTP) secret shows the code the RFC 6238 test vector
 * expects for a fixed clock, computed in the browser.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { withStore } from './_vault-actions.ts'
import {
	gotoLockSettled,
	gotoVaultRoute,
	READ_REQUEST_TOKEN,
	unlockVault,
} from './_workflow-helpers.ts'

type Row = Record<string, unknown> & { id: string; name: string }

/**
 * Call the Keepiq API from inside the page.
 *
 * @param page   The page.
 * @param method The HTTP method.
 * @param path   The path under the API root.
 * @param body   An optional JSON body.
 * @return The status and parsed body.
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

test.describe('an authenticator secret shows the RFC 6238 code', () => {
	const stamp = Date.now()

	// @e2e secrets::current-code-is-generated-in-the-browser
	test('at the RFC 6238 test time the secret shows the vector code', async ({
		page,
	}) => {
		await gotoLockSettled(page)
		const vault = String(
			(
				(
					await api(page, 'POST', '/folders', {
						name: `__e2e_totp_${stamp}`,
					})
				).body as Row
			).id,
		)
		await unlockVault(page)
		const types = (await api(page, 'GET', '/secret-types')).body as
			Row[] | { items?: Row[] }
		const rows = Array.isArray(types) ? types : (types?.items ?? [])
		const type = rows.find((t) => t.name === 'totp')
		expect(type, 'the totp type is seeded').toBeTruthy()
		const id = await withStore<string>(
			page,
			'secret',
			`async (store, d) => (await store.createSecret({ name: d.name, key: d.value, typeId: d.typeId, folderId: d.folderId })).id`,
			{
				name: `__e2e_totp_code_${stamp}`,
				value: 'otpauth://totp/e2e?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&digits=6&period=30&algorithm=SHA1',
				typeId: type?.id,
				folderId: vault,
			},
		)

		// RFC 6238 appendix B: T = 59 s gives 94287082, i.e. 287082 with six digits.
		await page.clock.setFixedTime(59_000)
		await gotoVaultRoute(page, `secrets/${id}`)
		const show = page.getByTestId('totp-show')
		if (await show.count()) {
			await show.first().evaluate((el: HTMLElement) => el.click())
		}
		await expect(page.locator('.totp-display__code').first()).toHaveText(
			'287 082',
			{ timeout: 20_000 },
		)
		await expect(page.getByTestId('totp-invalid')).toHaveCount(0)
	})
})
