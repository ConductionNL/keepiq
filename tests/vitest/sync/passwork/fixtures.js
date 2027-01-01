/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Reads the Passwork fixtures under tests/fixtures/passwork/.
 */

import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = resolve(
	dirname(fileURLToPath(import.meta.url)),
	'../../../fixtures/passwork',
)

/**
 * Parse one synthetic fixture file.
 *
 * @param {string} rel The path below `synthetic/`.
 * @return {any} The parsed JSON.
 */
export function synthetic(rel) {
	return JSON.parse(readFileSync(resolve(ROOT, 'synthetic', rel), 'utf8'))
}

/**
 * Parse one file recorded by Passwork, from passwork-python's tests.
 *
 * @param {string} rel The file name below `upstream/`.
 * @return {any} The parsed JSON.
 */
export function upstream(rel) {
	return JSON.parse(readFileSync(resolve(ROOT, 'upstream', rel), 'utf8'))
}

/**
 * A stub of Keepiq's proxy answering from the synthetic fixtures, as integriq
 * would: `{ status, body }`. Records every request it gets.
 *
 * @return {{transport: (payload: object) => Promise<object>, requests: Array<object>}} The stub.
 */
export function syntheticProxy() {
	const requests = []
	const answer = (body) => ({ status: 200, body, sourceSlug: 'passwork' })
	const transport = async (payload) => {
		requests.push(payload)
		const { method, path } = payload
		const parts = path.split('/').filter((part) => part !== '')
		if (method === 'GET' && path === '/api/v1/users/master-key/options') {
			return answer(synthetic('master-key-options.json'))
		}
		if (method === 'GET' && path === '/api/v1/users/keys') {
			return answer(synthetic('users-keys.json'))
		}
		if (method === 'GET' && path === '/api/v1/vaults') {
			return answer(synthetic('vaults.json'))
		}
		if (method === 'GET' && path === '/api/v1/folders') {
			return answer(synthetic('folders.json'))
		}
		if (method === 'GET' && path === '/api/v1/items/search') {
			return answer(synthetic('items-search.json'))
		}
		if (method === 'GET' && parts[2] === 'items' && parts.length === 4) {
			return answer(synthetic(`items/${decodeURIComponent(parts[3])}.json`))
		}
		if (method === 'GET' && parts[2] === 'items' && parts[4] === 'attachment') {
			return answer(
				synthetic(
					`attachments/${decodeURIComponent(parts[3])}/${decodeURIComponent(parts[5])}.json`,
				),
			)
		}
		if (method === 'POST' && path === '/api/v1/batch') {
			return answer({
				responses: payload.body.requests.map((request) => {
					const id = decodeURIComponent(
						request.relativeUrl.split('/').pop(),
					)
					try {
						return {
							statusCode: 200,
							body: synthetic(`items/${id}.json`),
						}
					} catch {
						return {
							statusCode: 404,
							body: { errors: [{ code: 'itemNotFound' }] },
						}
					}
				}),
			})
		}
		return {
			status: 404,
			body: { errors: [{ code: 'notFound', message: path }] },
		}
	}
	return { transport, requests }
}
