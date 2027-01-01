/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Who sees an item type and what happens when one goes away: a type made with
 * user scope belongs to its maker alone, a global type reaches every user, a
 * system type cannot be changed or deleted, and a secret whose custom type is
 * deleted falls back to the login type.
 *
 * Each test signs a throw-away user in through the browser and reads the
 * outcome back from the API; the users and types are removed afterwards.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	signedInContext,
} from './_vault-users.ts'
import { gotoLockSettled } from './_workflow-helpers.ts'

type Row = Record<string, unknown> & { id: string; name: string }

/**
 * The item types the signed-in user can see.
 *
 * @param page The page, on the instance.
 * @return The type rows.
 */
async function visibleTypes(page: Page): Promise<Row[]> {
	const res = await api(page, 'GET', '/secret-types')
	const body = res.body as Row[] | { items?: Row[] }
	return Array.isArray(body) ? body : (body?.items ?? [])
}

/**
 * Make an item type with one text field.
 *
 * @param page  The page, signed in as the maker.
 * @param name  The machine name and label.
 * @param scope The scope to ask for.
 * @return The status and the stored type.
 */
async function makeType(
	page: Page,
	name: string,
	scope: 'user' | 'global',
): Promise<{ status: number; type: Row }> {
	const res = await api(page, 'POST', '/secret-types', {
		name,
		label: name,
		scope,
		fields: [{ key: 'host', label: 'Host', kind: 'text', required: false }],
	})
	return { status: res.status, type: res.body as Row }
}

test.describe('item type scope and removal', () => {
	const stamp = Date.now()
	const ann = newVaultUser('typesann')
	const made: string[] = []

	test.beforeAll(async ({ baseURL }) => {
		const admin = await adminApi(baseURL)
		await createUsers(admin, [ann])
		await admin.dispose()
	})

	test.afterAll(async ({ baseURL }) => {
		const admin = await adminApi(baseURL)
		await deleteUsers(admin, [ann])
		await admin.dispose()
	})

	test.afterEach(async ({ page }) => {
		await gotoLockSettled(page)
		for (const id of made.splice(0)) {
			await api(page, 'DELETE', `/secret-types/${id}`).catch(() => null)
		}
	})

	// @e2e secrets::user-creates-custom-type
	test('a user-scope type is listed for its maker and hidden from everyone else', async ({
		browser,
		page,
	}) => {
		const NAME = `__e2e_own_${stamp}`
		const session = await signedInContext(browser, ann)
		try {
			await session.page.goto('/index.php/apps/keepiq/lock', {
				waitUntil: 'domcontentloaded',
			})
			const { status, type } = await makeType(session.page, NAME, 'user')
			expect(status, 'the user may make a type for themselves').toBe(201)
			expect(type.scope).toBe('user')
			const own = await visibleTypes(session.page)
			expect(
				own.some((ty) => ty.id === type.id),
				'the maker sees it',
			).toBe(true)

			await gotoLockSettled(page)
			const others = await visibleTypes(page)
			expect(
				others.some((ty) => ty.id === type.id || ty.name === NAME),
				'the administrator does not see it',
			).toBe(false)
			await api(session.page, 'DELETE', `/secret-types/${type.id}`)
		} finally {
			await session.context.close()
		}
	})

	// @e2e secrets::admin-creates-global-type
	test('a global type made by the administrator is listed for another user', async ({
		browser,
		page,
	}) => {
		const NAME = `__e2e_global_${stamp}`
		await gotoLockSettled(page)
		const { status, type } = await makeType(page, NAME, 'global')
		expect(status).toBe(201)
		made.push(type.id)
		expect(type.scope).toBe('global')

		const session = await signedInContext(browser, ann)
		try {
			await session.page.goto('/index.php/apps/keepiq/lock', {
				waitUntil: 'domcontentloaded',
			})
			const seen = await visibleTypes(session.page)
			expect(
				seen.some((ty) => ty.id === type.id),
				'a user other than the maker sees it',
			).toBe(true)
		} finally {
			await session.context.close()
		}
	})

	// @e2e secrets::delete-system-type-blocked
	test('a system type can be neither deleted nor relabelled', async ({ page }) => {
		await gotoLockSettled(page)
		const system = (await visibleTypes(page)).find((ty) => ty.scope === 'system')
		expect(system, 'the instance ships a system type').toBeTruthy()

		const del = await api(page, 'DELETE', `/secret-types/${system!.id}`)
		expect(del.status, 'delete is refused').toBeGreaterThanOrEqual(400)
		expect(del.status).toBeLessThan(500)

		const put = await api(page, 'PUT', `/secret-types/${system!.id}`, {
			label: `__e2e_renamed_${stamp}`,
		})
		expect(put.status, 'relabel is refused').toBeGreaterThanOrEqual(400)
		expect(put.status).toBeLessThan(500)

		const after = (await visibleTypes(page)).find((ty) => ty.id === system!.id)
		expect(after, 'the type is still there').toBeTruthy()
		expect(after!.label, 'its label is unchanged').toBe(system!.label)
	})

	// @e2e secrets::delete-custom-type-with-secrets-assigned
	test('deleting a custom type moves its secrets to the login type', async ({
		page,
	}) => {
		await gotoLockSettled(page)
		const { status, type } = await makeType(page, `__e2e_fall_${stamp}`, 'user')
		expect(status).toBe(201)
		made.push(type.id)
		const login = (await visibleTypes(page)).find(
			(ty) => ty.scope === 'system' && ty.name === 'login',
		)
		expect(login, 'the login system type exists').toBeTruthy()

		const folder = await api(page, 'POST', '/folders', {
			name: `__e2e_fall_${stamp}`,
		})
		const folderId = String((folder.body as Row).id)
		try {
			const secret = await api(page, 'POST', '/secrets', {
				name: `__e2e_fall_secret_${stamp}`,
				key: btoa('opaque-ciphertext'),
				folderId,
				typeId: type.id,
			})
			expect(secret.status).toBe(201)
			const secretId = String((secret.body as Row).id)
			expect(
				(await api(page, 'GET', `/secrets/${secretId}`)).body.typeId,
				'the secret starts on the custom type',
			).toBe(type.id)

			const del = await api(page, 'DELETE', `/secret-types/${type.id}`)
			expect(del.status).toBe(200)
			made.splice(made.indexOf(type.id), 1)

			const after = await api(page, 'GET', `/secrets/${secretId}`)
			expect(after.status, 'the secret survives').toBe(200)
			expect(after.body.typeId, 'and now carries the login type').toBe(
				login!.id,
			)
		} finally {
			await api(page, 'DELETE', `/folders/${folderId}?cascade=delete`).catch(
				() => null,
			)
		}
	})
})
