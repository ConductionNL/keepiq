/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Passwork API reader through Keepiq's call proxy (passwork-sync design D2, D7).
 *
 * The browser never talks to Passwork directly. Every call goes to
 * `POST /apps/keepiq/api/v1/passwork-sync/call` as `{ method, path, query,
 * body, masterKeyHash }`; Keepiq hands it to integriq, which adds the API
 * token and answers `{ status, body }` with Passwork's own status and body, or
 * a refusal `{ code, reason }`. Only read paths are used here; the proxy
 * refuses anything else.
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { deriveMasterKey, masterKeyHash, openPrivateKey } from './crypto.js'

/** Item reads per `POST /api/v1/batch` (design D7). */
export const BATCH_SIZE = 50

/** Keepiq's call proxy route. */
export const PROXY_ROUTE = '/apps/keepiq/api/v1/passwork-sync/call'

/**
 * A proxy call that did not give a Passwork answer.
 *
 * `code` is the proxy's or integriq's refusal code (`not-available`,
 * `not-linked`, `stopped`, `forbidden`, `refused-path`, ...), or
 * `passwork-<status>` when Passwork itself answered with an error.
 */
export class PassworkClientError extends Error {
	/**
	 * @param {string} code The refusal or error code.
	 * @param {number|null} status The HTTP status, when there was one.
	 * @param {string} message A message without any vault data.
	 */
	constructor(code, status, message) {
		super(message)
		this.name = 'PassworkClientError'
		this.code = code
		this.status = status
	}
}

/**
 * Passwork wraps some bodies as `{ format: 'base64', content }`; unwrap them
 * as passwork-python's `_process_response` does.
 *
 * @param {unknown} body The Passwork body.
 * @return {unknown} The unwrapped body.
 */
function unwrapBody(body) {
	if (
		body
		&& typeof body === 'object'
		&& body.format === 'base64'
		&& typeof body.content === 'string'
	) {
		const binary = atob(body.content)
		const bytes = Uint8Array.from(binary, (char) => char.charCodeAt(0))
		return JSON.parse(new TextDecoder().decode(bytes))
	}
	return body
}

/**
 * The first Passwork error code in an error body, if any.
 *
 * @param {unknown} body The Passwork body.
 * @return {string|null} The code, such as `accessTokenExpired`.
 */
function passworkErrorCode(body) {
	const errors =
		body && typeof body === 'object' && Array.isArray(body.errors)
			? body.errors
			: []
	const first = errors.find((error) => error && typeof error.code === 'string')
	return first ? first.code : null
}

/**
 * The default transport: Keepiq's proxy through `@nextcloud/axios`.
 *
 * @param {object} payload The proxy request.
 * @return {Promise<object>} The proxy's JSON answer.
 */
async function proxyTransport(payload) {
	const response = await axios.post(generateUrl(PROXY_ROUTE), payload)
	return response.data
}

/**
 * A path segment for an id, encoded so it cannot change the path.
 *
 * @param {string} id The Passwork id.
 * @return {string} The encoded segment.
 */
function segment(id) {
	const text = String(id ?? '')
	if (text === '') {
		throw new PassworkClientError('bad-request', null, 'Missing Passwork id')
	}
	return encodeURIComponent(text)
}

/**
 * The status and body of a failed proxy request's response, when it had one.
 *
 * @param {object} error What the transport threw.
 * @return {{status: number|null, data: object}} The response's status and data.
 */
function responseOf(error) {
	const response = error?.response
	return { status: response?.status ?? null, data: response?.data ?? {} }
}

/**
 * The error for a proxy request that failed before Passwork answered.
 *
 * @param {object} options The failure.
 * @param {object} options.error What the transport threw.
 * @param {string} options.method `GET` or `POST`.
 * @param {string} options.path The Passwork API path.
 * @return {PassworkClientError} The error to throw.
 */
function transportFailure({ error, method, path }) {
	const { status, data } = responseOf(error)
	const fallback = status === null ? 'network' : `proxy-${status}`
	return new PassworkClientError(
		String(data.code ?? data.error ?? fallback),
		status,
		`Passwork proxy refused ${method} ${path}`,
	)
}

/**
 * Throw when the proxy gave no answer at all.
 *
 * @param {unknown} answer The proxy's answer.
 * @param {string} where `<method> <path>` of the request.
 * @return {void}
 */
function assertAnswered(answer, where) {
	if (!answer || typeof answer !== 'object') {
		throw new PassworkClientError(
			'bad-answer',
			null,
			`Passwork proxy gave no answer for ${where}`,
		)
	}
}

/**
 * Throw when the proxy refused the request itself, before Passwork saw it.
 *
 * @param {object} answer The proxy's answer.
 * @param {string} where `<method> <path>` of the request.
 * @return {void}
 */
function assertNotRefused(answer, where) {
	if (answer.code !== undefined && answer.status === undefined) {
		throw new PassworkClientError(
			String(answer.code),
			null,
			`Passwork proxy refused ${where}`,
		)
	}
}

/**
 * Throw when Passwork's own status says the call failed.
 *
 * @param {object} options The answer.
 * @param {object} options.answer The proxy's answer.
 * @param {unknown} options.body Passwork's unwrapped body.
 * @param {string} options.where `<method> <path>` of the request.
 * @return {void}
 */
function assertSuccess({ answer, body, where }) {
	const status = Number(answer.status)
	if (Number.isInteger(status) && status < 400) {
		return
	}
	throw new PassworkClientError(
		passworkErrorCode(body) ?? `passwork-${answer.status}`,
		Number.isInteger(status) ? status : null,
		`Passwork answered ${answer.status} for ${where}`,
	)
}

/**
 * Passwork's body from the proxy's answer; a refusal or an error status throws.
 *
 * @param {object} options The request.
 * @param {unknown} options.answer The proxy's answer.
 * @param {string} options.method `GET` or `POST`.
 * @param {string} options.path The Passwork API path.
 * @return {unknown} Passwork's body.
 */
function checkedBody({ answer, method, path }) {
	const where = `${method} ${path}`
	assertAnswered(answer, where)
	assertNotRefused(answer, where)
	const body = unwrapBody(answer.body)
	assertSuccess({ answer, body, where })
	return body
}

/**
 * Create a Passwork reader on Keepiq's proxy.
 *
 * @param {object} [options] Options.
 * @param {(payload: object) => Promise<object>} [options.transport] Sends one proxy request and resolves to its JSON answer; the default posts to Keepiq's proxy.
 * @param {number} [options.batchSize] Items per batch call, {@link BATCH_SIZE} by default.
 * @return {object} The client.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-002
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export function createPassworkClient({
	transport = proxyTransport,
	batchSize = BATCH_SIZE,
} = {}) {
	let hash = null

	/**
	 * Make one call through the proxy and return Passwork's body.
	 *
	 * @param {string} method `GET` or `POST`.
	 * @param {string} path The Passwork API path.
	 * @param {object} [extra] Request extras.
	 * @param {object} [extra.query] The query.
	 * @param {object|null} [extra.body] The body, for `POST /api/v1/batch`.
	 * @return {Promise<unknown>} Passwork's body.
	 */
	async function call(method, path, { query = {}, body = null } = {}) {
		const payload = { method, path, query, masterKeyHash: hash }
		if (body !== null) {
			payload.body = body
		}
		let answer
		try {
			answer = await transport(payload)
		} catch (error) {
			throw transportFailure({ error, method, path })
		}
		return checkedBody({ answer, method, path })
	}

	return {
		call,

		/**
		 * The master key hash sent with every call after unlock.
		 *
		 * @return {string|null} The hash, or null before unlock.
		 */
		get masterKeyHash() {
			return hash
		},

		/**
		 * Open the account: derive the master key, prove it with its hash, and
		 * open the private key. A wrong master password throws here, before any
		 * vault or item is read.
		 *
		 * @param {string} masterPassword The Passwork master password.
		 * @return {Promise<{masterKey: string, privateKey: {pem: string, oaepKey: CryptoKey}}>} The opened account, for this run only.
		 * @throws {import('./crypto.js').PassworkCryptoError} `wrong-master-password`.
		 */
		async unlock(masterPassword) {
			hash = null
			const options = await call('GET', '/api/v1/users/master-key/options')
			const masterKey = await deriveMasterKey(
				masterPassword,
				options?.masterKeyOptions,
			)
			hash = await masterKeyHash(masterKey)
			try {
				const keys = await call('GET', '/api/v1/users/keys')
				const privateKey = await openPrivateKey(
					keys?.keys?.privateEncrypted,
					masterKey,
				)
				return { masterKey, privateKey }
			} catch (error) {
				hash = null
				throw error
			}
		},

		/**
		 * The vaults the sync account can open.
		 *
		 * @return {Promise<Array<object>>} The vaults.
		 */
		async listVaults() {
			return listOf(await call('GET', '/api/v1/vaults'))
		},

		/**
		 * One vault, with its `masterKeyEncrypted`.
		 *
		 * @param {string} vaultId The vault id.
		 * @return {Promise<object>} The vault.
		 */
		async getVault(vaultId) {
			return call('GET', `/api/v1/vaults/${segment(vaultId)}`)
		},

		/**
		 * The folders, optionally narrowed by query (for example `{ vaultId }`).
		 *
		 * @param {object} [query] The query.
		 * @return {Promise<Array<object>>} The folders.
		 */
		async listFolders(query = {}) {
			return listOf(await call('GET', '/api/v1/folders', { query }))
		},

		/**
		 * Search items, for example `{ vaultIds: [id] }`.
		 *
		 * @param {object} [query] The query.
		 * @return {Promise<Array<object>>} The items as the search lists them.
		 */
		async searchItems(query = {}) {
			return listOf(await call('GET', '/api/v1/items/search', { query }))
		},

		/**
		 * One item, encrypted.
		 *
		 * @param {string} itemId The item id.
		 * @return {Promise<object>} The item.
		 */
		async getItem(itemId) {
			return call('GET', `/api/v1/items/${segment(itemId)}`)
		},

		/**
		 * Many items through `POST /api/v1/batch`, {@link BATCH_SIZE} per call.
		 * An item Passwork did not answer with 200 comes back as a failure, not
		 * silently dropped.
		 *
		 * @param {Array<string>} itemIds The item ids.
		 * @return {Promise<Array<{id: string, item?: object, status?: number}>>} One entry per id, in order.
		 */
		async getItems(itemIds) {
			const results = []
			for (let start = 0; start < itemIds.length; start += batchSize) {
				const ids = itemIds.slice(start, start + batchSize)
				const requests = ids.map((id) => ({
					method: 'GET',
					relativeUrl: `/api/v1/items/${segment(id)}`,
				}))
				const answer = await call('POST', '/api/v1/batch', {
					body: { requests },
				})
				const responses = Array.isArray(answer?.responses)
					? answer.responses
					: []
				ids.forEach((id, index) => {
					const response = responses[index]
					if (response && Number(response.statusCode) === 200) {
						results.push({ id, item: unwrapBody(response.body) })
					} else {
						results.push({
							id,
							status: response ? Number(response.statusCode) : null,
						})
					}
				})
			}
			return results
		},

		/**
		 * One attachment, encrypted, with its hash.
		 *
		 * @param {string} itemId The item id.
		 * @param {string} attachmentId The attachment id.
		 * @return {Promise<object>} The attachment.
		 */
		async getAttachment(itemId, attachmentId) {
			return call(
				'GET',
				`/api/v1/items/${segment(itemId)}/attachment/${segment(attachmentId)}`,
			)
		},
	}
}

/**
 * A list body: a bare array, or an object holding `items`.
 *
 * @param {unknown} body The Passwork body.
 * @return {Array<object>} The list.
 */
function listOf(body) {
	if (Array.isArray(body)) {
		return body
	}
	if (body && typeof body === 'object' && Array.isArray(body.items)) {
		return body.items
	}
	return []
}
