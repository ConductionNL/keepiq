/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The share save (keepiq#1254): a value change of a shared secret reaches the
 * own row and every copy in one request, with real RSA keys, so each #1253 bug
 * is pinned by what a recipient can actually decrypt.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-sync-on-update
 */
import axios from '@nextcloud/axios'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { importPrivateKey, rsaDecrypt } from '../../src/crypto/rsa.js'
import {
	encryptSparse,
	forgetVerifiedPartners,
	MAX_INCOMPLETE_ROUNDS,
	notifyPartnerNotes,
	notReachedText,
	PARTNER_LIMIT_WAIT_CAP_MS,
	saveShared,
	ShareSaveError,
	shareSaveErrorText,
} from '../../src/services/shareSave.js'
import { useSecretStore } from '../../src/store/modules/secret.js'
import { useSecretVersionStore } from '../../src/store/modules/secretVersion.js'
import { useSessionStore } from '../../src/store/modules/session.js'
import {
	httpError,
	SAVED_AT,
	settleWithTimers,
	shareSaveServer,
} from '../fixtures/shareSaveServer.js'
import {
	RSA4096_PRIVATE_KEY_PKCS8_PEM,
	RSA4096_PUBLIC_KEY_SPKI_PEM,
	RSA4096_SECONDARY_PRIVATE_KEY_PKCS8_PEM,
	RSA4096_SECONDARY_PUBLIC_KEY_SPKI_PEM,
} from '../vitest/fixtures/rsa-fixtures.js'

const showInfo = vi.fn()
const showWarning = vi.fn()
vi.mock('@nextcloud/dialogs', () => ({
	showInfo: (...a) => showInfo(...a),
	showWarning: (...a) => showWarning(...a),
}))

const BASE = '2026-10-01T10:00:00+00:00'
const OWNER_CERT = RSA4096_PUBLIC_KEY_SPKI_PEM
const BOB_CERT = RSA4096_SECONDARY_PUBLIC_KEY_SPKI_PEM

/**
 * A required local recipient copy, as the incomplete answer lists it.
 *
 * @param {string} secretId The copy.
 * @param {string} targetUserId Its holder.
 * @return {object}
 */
function recipient(secretId, targetUserId) {
	return { secretId, holder: 'recipient', targetUserId }
}

/**
 * Decrypt every value field of an entry with a private key.
 *
 * @param {object} entry A copy entry.
 * @param {string} pem The holder's private key.
 * @return {Promise<object>}
 */
async function open(entry, pem) {
	const key = await importPrivateKey(pem)
	const out = {}
	for (const field of ['key', 'login', 'additionalFields']) {
		if (field in entry) {
			out[field] =
				entry[field] === null ? null : await rsaDecrypt(entry[field], key)
		}
	}
	return out
}

/**
 * A server holding `s1` with request-filled members pending. A save from a
 * version it no longer holds is refused as stale; a save moves the row to
 * SAVED_AT and drops the members it merged. The merge write-back is held
 * until released, before the server saves it or, with `saveBeforeHold`,
 * after it did and before its answer reaches the client.
 *
 * @param {Array<string>} fills The pending members, as JSON, oldest first.
 * @param {object} [options] Options.
 * @param {boolean} [options.saveBeforeHold] Save the write-back first and hold only its answer.
 * @return {Promise<{rows: object, log: object, fill: (json: string) => Promise<string>, arrived: Promise<void>, release: () => void}>}
 */
async function serverWithPending(fills, { saveBeforeHold = false } = {}) {
	const { importPublicKey, rsaEncrypt } = await import('../../src/crypto/rsa.js')
	const own = await importPublicKey(OWNER_CERT)
	const fill = (json) => rsaEncrypt(json, own)
	const rows = {
		s1: {
			id: 's1',
			key: await fill('pw'),
			pendingAdditionalFields: await Promise.all(fills.map(fill)),
			updatedAt: BASE,
		},
	}
	const log = shareSaveServer({
		id: 's1',
		rows,
		onSave: (body) => {
			if (body.baseUpdatedAt !== rows.s1.updatedAt) {
				throw httpError(409, { error: 'stale', current: { id: 's1' } })
			}
			rows.s1 = {
				...rows.s1,
				updatedAt: SAVED_AT,
				pendingAdditionalFields: rows.s1.pendingAdditionalFields.slice(
					body.patch.mergedPending ?? 0,
				),
			}
		},
	})
	const serve = axios.put.getMockImplementation()
	let arrive
	const arrived = new Promise((resolve) => (arrive = resolve))
	let release
	const held = new Promise((resolve) => (release = resolve))
	axios.put.mockImplementation(async (url, body) => {
		if (!body.patch?.mergedPending) {
			return serve(url, body)
		}
		const answer = saveBeforeHold ? await serve(url, body) : null
		arrive()
		await held
		return answer ?? serve(url, body)
	})
	return { rows, log, fill, arrived, release }
}

/**
 * Let every promise continuation that is ready run.
 *
 * @return {Promise<void>}
 */
function flush() {
	return new Promise((resolve) => setTimeout(resolve, 0))
}

beforeEach(async () => {
	setActivePinia(createPinia())
	vi.restoreAllMocks()
	showInfo.mockReset()
	showWarning.mockReset()
	forgetVerifiedPartners()
	const session = useSessionStore()
	session.cryptoKey = await importPrivateKey(RSA4096_PRIVATE_KEY_PKCS8_PEM)
	session.certificate = OWNER_CERT
})

describe('encryptSparse', () => {
	it('encrypts only the fields present and keeps a cleared field null', async () => {
		const out = await encryptSparse({ key: 'pw', login: null }, BOB_CERT)

		expect(Object.keys(out).sort()).toEqual(['key', 'login'])
		expect(await open(out, RSA4096_SECONDARY_PRIVATE_KEY_PKCS8_PEM)).toEqual({
			key: 'pw',
			login: null,
		})
	})
})

describe('saveShared on the owner path', () => {
	it('saves an unshared secret in one request with empty lists', async () => {
		const log = shareSaveServer({ id: 's1' })

		const result = await saveShared({
			id: 's1',
			plainDiff: { key: 'new' },
			patch: { key: 'OWN' },
			baseUpdatedAt: BASE,
		})

		expect(result.secret.updatedAt).toBe(SAVED_AT)
		expect(log.saves).toHaveLength(1)
		expect(log.saves[0]).toMatchObject({
			baseUpdatedAt: BASE,
			patch: { key: 'OWN' },
			copies: [],
			skipped: [],
			federated: [],
			suspend: [],
		})
		expect('sourceBaseUpdatedAt' in log.saves[0]).toBe(false)
		expect(log.lookups).toHaveLength(0)
	})

	it('encrypts for every local recipient with certificates looked up by user (#1253 bug 1)', async () => {
		const log = shareSaveServer({
			id: 's1',
			required: [recipient('copy-bob', 'bob')],
			suites: { bob: BOB_CERT },
		})

		await saveShared({
			id: 's1',
			plainDiff: { key: 'new-pw', login: 'alice' },
			patch: { key: 'OWN', login: 'OWN' },
			baseUpdatedAt: BASE,
		})

		expect(log.lookups).toEqual([['bob']])
		expect(log.saves).toHaveLength(2)
		const [copy] = log.saves[1].copies
		expect(copy.secretId).toBe('copy-bob')
		expect(await open(copy, RSA4096_SECONDARY_PRIVATE_KEY_PKCS8_PEM)).toEqual({
			key: 'new-pw',
			login: 'alice',
		})
	})

	it('sends the field names the server reads, never the encrypted* ones (#1253 bug 2)', async () => {
		const log = shareSaveServer({
			id: 's1',
			required: [recipient('copy-bob', 'bob')],
			suites: { bob: BOB_CERT },
		})

		await saveShared({
			id: 's1',
			plainDiff: { key: 'k', login: 'l', additionalFields: '{"a":"1"}' },
			patch: { key: 'K', login: 'L', additionalFields: 'A' },
			baseUpdatedAt: BASE,
		})

		expect(Object.keys(log.saves[1].copies[0]).sort()).toEqual([
			'additionalFields',
			'key',
			'login',
			'secretId',
		])
		expect(JSON.stringify(log.saves)).not.toContain('encrypted')
	})

	it('looks certificates up 100 users at a time and stages more than 100 copies, each for its own holder', async () => {
		const users = Array.from({ length: 230 }, (_, i) => `user-${i}`)
		const { generateKeyPair } = await import('../../src/crypto/rsa.js')
		const others = await generateKeyPair()
		// Two holders on either side of the 100 boundary have their own key.
		const suites = Object.fromEntries(users.map((u) => [u, others.publicKeyPem]))
		suites['user-0'] = OWNER_CERT
		suites['user-150'] = BOB_CERT
		const log = shareSaveServer({
			id: 's1',
			required: users.map((u) => recipient(`copy-${u}`, u)),
			suites,
		})
		// The lookup answers in another order than it was asked.
		const serve = axios.post.getMockImplementation()
		axios.post.mockImplementation(async (url, body) => {
			const answer = await serve(url, body)
			if (url.endsWith('/shares/recipient-certificates')) {
				answer.data.recipients.reverse()
			}
			return answer
		})

		await saveShared({
			id: 's1',
			plainDiff: { key: 'k' },
			patch: { key: 'K' },
			baseUpdatedAt: BASE,
		})

		expect(log.lookups.map((batch) => batch.length)).toEqual([100, 100, 30])
		const [, ...staged] = log.saves
		expect(staged.map((s) => s.stage)).toEqual([
			{ final: false },
			{ id: 'stage-1', final: false },
			{ id: 'stage-1', final: true },
		])
		expect(staged.map((s) => s.copies.length)).toEqual([100, 100, 30])
		expect('patch' in staged[0]).toBe(false)
		expect(staged[2].patch).toEqual({ key: 'K' })
		const copy = (u) =>
			staged.flatMap((st) => st.copies).find((c) => c.secretId === `copy-${u}`)
		expect(await open(copy('user-0'), RSA4096_PRIVATE_KEY_PKCS8_PEM)).toEqual({
			key: 'k',
		})
		expect(
			await open(copy('user-150'), RSA4096_SECONDARY_PRIVATE_KEY_PKCS8_PEM),
		).toEqual({ key: 'k' })
		expect(await rsaDecrypt(copy('user-99').key, others.privateKey)).toBe('k')
	}, 60000)

	describe('a staged save that has to go round again', () => {
		const users = Array.from({ length: 150 }, (_, i) => `user-${i}`)
		const holders = users.map((u) => recipient(`copy-${u}`, u))
		const suites = Object.fromEntries(
			[...users, 'late'].map((u) => [u, BOB_CERT]),
		)
		const save = () =>
			saveShared({
				id: 's1',
				plainDiff: { key: 'k' },
				patch: { key: 'K' },
				baseUpdatedAt: BASE,
			})

		it("resends the final call's own entries plus the missing ones under the same stage", async () => {
			const log = shareSaveServer({
				id: 's1',
				// A recipient arrives after the chunk was staged.
				required: (n) =>
					n >= 3 ? [...holders, recipient('copy-late', 'late')] : holders,
				suites,
			})

			await save()

			expect(log.saves.map((s) => s.stage)).toEqual([
				undefined,
				{ final: false },
				{ id: 'stage-1', final: true },
				{ id: 'stage-1', final: true },
			])
			const last = log.saves[3].copies.map((c) => c.secretId)
			expect(last).toHaveLength(51)
			expect(last).toContain('copy-late')
			expect(log.chunks).toBe(1)
		}, 60000)

		it('starts a new stage when a staged entry is no longer wanted', async () => {
			const log = shareSaveServer({
				id: 's1',
				// copy-user-0 went into the chunk, then its share was revoked.
				required: (n) => (n >= 3 ? holders.slice(1) : holders),
				suites,
			})

			await save()

			expect(log.saves[3].stage).toEqual({ final: false })
			const resent = log.saves
				.slice(3)
				.flatMap((s) => s.copies.map((c) => c.secretId))
			expect(resent).toHaveLength(149)
			expect(resent).not.toContain('copy-user-0')
		}, 60000)

		it('starts a new stage when the server lost the old one', async () => {
			const log = shareSaveServer({
				id: 's1',
				required: holders,
				suites,
				onSave: (_body, n) => {
					if (n === 3) throw httpError(404, { error: 'stage_unknown' })
				},
			})

			await save()

			expect(log.saves.slice(3).map((s) => s.stage)).toEqual([
				{ final: false },
				{ id: 'stage-1', final: true },
			])
			expect(log.saves.at(-1).copies).toHaveLength(50)
		}, 60000)
	})

	it('skips a recipient without a vault key and encrypts after all when the server refuses the skip', async () => {
		const suites = {}
		const log = shareSaveServer({
			id: 's1',
			required: [recipient('copy-carol', 'carol')],
			suites,
			onSave: (_body, n) => {
				// Carol finished setting up her vault between lookup and save.
				if (n === 2) suites.carol = BOB_CERT
			},
		})

		await saveShared({
			id: 's1',
			plainDiff: { key: 'k' },
			patch: { key: 'K' },
			baseUpdatedAt: BASE,
		})

		expect(log.saves[1].skipped).toEqual([
			{ secretId: 'copy-carol', reason: 'no_vault_key' },
		])
		expect(log.saves[2].skipped).toEqual([])
		expect(log.saves[2].copies.map((c) => c.secretId)).toEqual(['copy-carol'])
		expect(log.lookups).toEqual([['carol'], ['carol']])
	})

	it('drops a copy whose share was revoked between rounds', async () => {
		const log = shareSaveServer({
			id: 's1',
			required: (n) =>
				n <= 2
					? [recipient('copy-bob', 'bob'), recipient('copy-dave', 'dave')]
					: [recipient('copy-bob', 'bob')],
			suites: { bob: BOB_CERT, dave: BOB_CERT },
			onSave: (_body, n) => {
				if (n === 2)
					throw httpError(409, {
						error: 'incomplete',
						copies: {
							required: [recipient('copy-bob', 'bob')],
							missing: [],
							unexpected: ['copy-dave'],
							skipRefused: [],
						},
					})
			},
		})

		await saveShared({
			id: 's1',
			plainDiff: { key: 'k' },
			patch: { key: 'K' },
			baseUpdatedAt: BASE,
		})

		expect(log.saves[2].copies.map((c) => c.secretId)).toEqual(['copy-bob'])
	})

	it(`stops after ${MAX_INCOMPLETE_ROUNDS} incomplete answers and writes nothing`, async () => {
		const log = shareSaveServer({
			id: 's1',
			// A new recipient every round: the list never settles.
			required: (n) =>
				Array.from({ length: n }, (_, i) => recipient(`copy-${i}`, `u${i}`)),
			suites: new Proxy({}, { get: () => BOB_CERT }),
		})

		const error = await saveShared({
			id: 's1',
			plainDiff: { key: 'k' },
			patch: { key: 'K' },
			baseUpdatedAt: BASE,
		}).catch((e) => e)

		expect(error).toBeInstanceOf(ShareSaveError)
		expect(error.code).toBe('incomplete')
		expect(log.saves).toHaveLength(MAX_INCOMPLETE_ROUNDS)
		expect(shareSaveErrorText(error)).toContain('Nothing was saved')
	})

	it('passes a stale refusal on untouched, as an error with its own text', async () => {
		shareSaveServer({
			id: 's1',
			onSave: () => {
				throw httpError(409, { error: 'stale', current: { id: 's1' } })
			},
		})

		const error = await saveShared({
			id: 's1',
			plainDiff: { key: 'k' },
			patch: { key: 'K' },
			baseUpdatedAt: BASE,
		}).catch((e) => e)

		expect(error.response.status).toBe(409)
		expect(error.fromShareSave).toBe(true)
		expect(shareSaveErrorText(error)).toContain('changed elsewhere')
		// A plain update's 409 carries no code, only the current row.
		expect(
			shareSaveErrorText(httpError(409, { current: { id: 's1' } })),
		).toContain('changed elsewhere')
		expect(
			shareSaveErrorText(httpError(409, { error: 'stale_source' })),
		).toContain('original')
	})

	it('gives a save that waits for the share check its own text', async () => {
		shareSaveServer({
			id: 's1',
			onSave: () => {
				throw httpError(409, {
					error: 'share_scan_pending',
					message: 'server words',
				})
			},
		})

		const error = await saveShared({
			id: 's1',
			plainDiff: { key: 'k' },
			patch: { key: 'K' },
			baseUpdatedAt: BASE,
		}).catch((e) => e)

		expect(error.response.status).toBe(409)
		const text = shareSaveErrorText(error)
		expect(text).toContain('Nothing was saved')
		expect(text).toContain('background jobs')
		expect(text).not.toContain('changed elsewhere')
	})

	it("gives its own text only to the share save's own refusal", async () => {
		const shareSaveRefusal = (data) =>
			Object.assign(httpError(428, data), { fromShareSave: true })

		expect(
			shareSaveErrorText(shareSaveRefusal({ error: 'forbidden' })),
		).toContain('not allowed')
		expect(
			shareSaveErrorText(shareSaveRefusal({ error: 'not_allowed' })),
		).toContain('not allowed')
		// A vault policy refusal keeps the server's specific message.
		expect(
			shareSaveErrorText(
				shareSaveRefusal({
					error: 'org_ownership_required',
					code: 'org_ownership_required',
				}),
			),
		).toBeNull()
		// So does a refusal of the plain update.
		expect(shareSaveErrorText(httpError(428, { error: 'forbidden' }))).toBeNull()
	})

	it('aborts with an ordinary error when this server fails the partner lookup', async () => {
		for (const [status, message] of [
			[500, 'x'],
			[409, 'x'],
			// A gone reason only counts with the status this server sends it with.
			[500, 'unknown_recipient'],
			[500, 'not_a_partner'],
			[500, 'bad_chain'],
			[404, 'not_a_partner'],
			// So does a reason that stops the save.
			[500, 'outbound_disabled'],
			[502, 'outbound_disabled'],
			[404, 'outbound_disabled'],
			[403, 'partner_unreachable'],
		]) {
			const log = shareSaveServer({
				id: 's1',
				partners: [{ shareId: 'fs-1', recipientCloudId: 'bob@partner' }],
				lookup: {
					'bob@partner': { reject: httpError(status, { message }) },
				},
			})

			const error = await saveShared({
				id: 's1',
				plainDiff: { key: 'k' },
				patch: { key: 'K' },
				baseUpdatedAt: BASE,
			}).catch((e) => e)

			expect(error).not.toBeInstanceOf(ShareSaveError)
			expect(error.response.status).toBe(status)
			expect(log.saves).toHaveLength(1)
			vi.restoreAllMocks()
		}
	})

	describe('a partner lookup limit that does not lift', () => {
		/**
		 * Save against a lookup that always answers 429.
		 *
		 * @param {object} headers The 429's headers.
		 * @return {Promise<{log: object, error: Error, waits: Array<number>}>}
		 */
		async function saveLimited(headers) {
			const log = shareSaveServer({
				id: 's1',
				partners: [
					{ shareId: 'fs-1', recipientCloudId: 'bob@partner' },
					{ shareId: 'fs-2', recipientCloudId: 'carol@partner' },
				],
				lookup: {
					'bob@partner': {
						reject: httpError(
							429,
							{ message: 'Too Many Requests' },
							headers,
						),
					},
				},
			})
			const waits = []
			const error = await settleWithTimers(
				saveShared({
					id: 's1',
					plainDiff: { key: 'k' },
					patch: { key: 'K' },
					baseUpdatedAt: BASE,
					withoutUnreachable: ['fs-1', 'fs-2'],
					onWait: (ms) => waits.push(ms),
				}),
			)
			return { log, error, waits }
		}

		beforeEach(() => {
			vi.useFakeTimers({ toFake: ['setTimeout', 'Date'] })
		})
		afterEach(() => {
			vi.useRealTimers()
		})

		it('waits a minute per 429 without Retry-After up to the cap, then stops with its own text, pausing nobody', async () => {
			const { log, error, waits } = await saveLimited({})

			expect(waits).toEqual(Array(5).fill(60000))
			expect(waits.reduce((a, b) => a + b)).toBe(PARTNER_LIMIT_WAIT_CAP_MS)
			expect(error).toBeInstanceOf(ShareSaveError)
			expect(error.code).toBe('partner_lookup_limit')
			expect(shareSaveErrorText(error)).toContain('try again in a minute')
			// One batch call per try, each asking for both partner shares.
			expect(log.partnerBatches).toEqual(Array(6).fill(['fs-1', 'fs-2']))
			expect(log.saves).toHaveLength(1)
		})

		it('stops at once when the next Retry-After would pass the cap', async () => {
			const { log, error, waits } = await saveLimited({ 'retry-after': '200' })

			expect(waits).toEqual([200000])
			expect(error.code).toBe('partner_lookup_limit')
			expect(log.partnerBatches).toHaveLength(2)
			expect(log.saves).toHaveLength(1)
		})
	})
})

describe('saveShared on the copy-editor path', () => {
	const context = {
		sourceSecretId: 'src',
		effectiveGrade: 'write',
		ownerCertificate: OWNER_CERT,
		sourceUpdatedAt: '2026-09-30T08:00:00+00:00',
	}
	/** The source version the edit was made from, before the write-context's. */
	const EDIT_SOURCE = '2026-09-30T07:00:00+00:00'

	it('sends a password-only edit without login or fields, so nothing unchanged is cleared (#1253 bug 3)', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context,
			required: [
				{ secretId: 'src', holder: 'owner', targetUserId: null },
				recipient('copy-bob', 'bob'),
			],
			suites: { bob: BOB_CERT },
		})

		await saveShared({
			id: 'copy-me',
			plainDiff: { key: 'only-the-password' },
			patch: { key: 'MINE' },
			baseUpdatedAt: BASE,
			sourceBaseUpdatedAt: EDIT_SOURCE,
		})

		const final = log.saves.at(-1)
		expect(final.sourceBaseUpdatedAt).toBe(EDIT_SOURCE)
		expect('federated' in final).toBe(false)
		expect('suspend' in final).toBe(false)
		for (const copy of final.copies) {
			expect(Object.keys(copy).sort()).toEqual(['key', 'secretId'])
		}
		const source = final.copies.find((c) => c.secretId === 'src')
		expect(await open(source, RSA4096_PRIVATE_KEY_PKCS8_PEM)).toEqual({
			key: 'only-the-password',
		})
		const bob = final.copies.find((c) => c.secretId === 'copy-bob')
		expect(await open(bob, RSA4096_SECONDARY_PRIVATE_KEY_PKCS8_PEM)).toEqual({
			key: 'only-the-password',
		})
	})

	it('sends the source version the edit was made from, so a source that moved since is refused as stale_source', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context,
			onSave: (body) => {
				if (body.sourceBaseUpdatedAt !== context.sourceUpdatedAt) {
					throw httpError(409, {
						error: 'stale_source',
						sourceUpdatedAt: context.sourceUpdatedAt,
					})
				}
			},
		})

		const error = await useSecretStore()
			.updateSecret(
				'copy-me',
				{ key: 'x' },
				{ baseUpdatedAt: BASE, sourceBaseUpdatedAt: EDIT_SOURCE },
			)
			.catch((e) => e)

		expect(log.saves.map((s) => s.sourceBaseUpdatedAt)).toEqual([EDIT_SOURCE])
		expect(error.response.data.error).toBe('stale_source')
		expect(shareSaveErrorText(error)).toContain('original')
	})

	it('takes the source version of this moment only when the edit recorded none', async () => {
		const log = shareSaveServer({ id: 'copy-me', context })

		await saveShared({
			id: 'copy-me',
			plainDiff: { key: 'x' },
			patch: { key: 'X' },
			baseUpdatedAt: BASE,
		})

		expect(log.saves[0].sourceBaseUpdatedAt).toBe(context.sourceUpdatedAt)
	})

	it('sends a cleared login as null to every copy', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context,
			required: [{ secretId: 'src', holder: 'owner', targetUserId: null }],
		})

		await saveShared({
			id: 'copy-me',
			plainDiff: { login: null },
			patch: { login: null },
			baseUpdatedAt: BASE,
		})

		expect(log.saves.at(-1).copies).toEqual([{ secretId: 'src', login: null }])
	})

	it.each(['none', 'read'])(
		'refuses an edit of a copy with grade %s before anything is sent',
		async (grade) => {
			const log = shareSaveServer({
				id: 'copy-me',
				context: { ...context, effectiveGrade: grade },
			})

			const error = await saveShared({
				id: 'copy-me',
				plainDiff: { key: 'k' },
				patch: { key: 'K' },
				baseUpdatedAt: BASE,
			}).catch((e) => e)

			expect(error).toBeInstanceOf(ShareSaveError)
			expect(error.code).toBe('view_only')
			expect(shareSaveErrorText(error)).toContain('view only')
			expect(log.saves).toHaveLength(0)
			expect(log.plainPuts).toHaveLength(0)
		},
	)

	it('refuses a restore of a copy without a write grade, sends nothing and shows why', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context: { ...context, effectiveGrade: 'read' },
			rows: { v1: { id: 'v1', name: 'Router', key: null, login: null } },
		})
		useSecretStore().currentSecret = { id: 'copy-me', updatedAt: BASE }
		const store = useSecretVersionStore()

		await expect(store.restore('v1', 'copy-me')).rejects.toBeInstanceOf(
			ShareSaveError,
		)

		expect(log.saves).toHaveLength(0)
		expect(log.plainPuts).toHaveLength(0)
		expect(axios.post).not.toHaveBeenCalled()
		expect(store.error).toContain('Shared with you to view only')
	})

	it('saves a copy with grade manage through the share save', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context: { ...context, effectiveGrade: 'manage' },
			required: [{ secretId: 'src', holder: 'owner', targetUserId: null }],
		})

		await saveShared({
			id: 'copy-me',
			plainDiff: { key: 'k' },
			patch: { key: 'K' },
			baseUpdatedAt: BASE,
		})

		expect(log.saves.at(-1).copies.map((c) => c.secretId)).toEqual(['src'])
		expect(log.plainPuts).toHaveLength(0)
	})

	it('never sends a restore without a base', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context,
			rows: { v1: { id: 'v1', name: 'Router', key: null, login: null } },
		})
		const store = useSecretVersionStore()

		await expect(store.restore('v1', 'copy-me')).rejects.toThrow(
			'No base version',
		)
		expect(log.saves).toEqual([])
	})
})

describe('updateSecret', () => {
	it('sends the base it was given and returns the saved row', async () => {
		const log = shareSaveServer({ id: 's1' })

		const saved = await useSecretStore().updateSecret(
			's1',
			{ key: 'new' },
			{ baseUpdatedAt: BASE },
		)

		expect(log.saves[0].baseUpdatedAt).toBe(BASE)
		expect(
			await open(log.saves[0].patch, RSA4096_PRIVATE_KEY_PKCS8_PEM),
		).toEqual({
			key: 'new',
		})
		expect(saved).toEqual({ id: 's1', updatedAt: SAVED_AT })
	})

	it('takes the base of the open secret and keeps it current after the save', async () => {
		const log = shareSaveServer({ id: 's1' })
		const store = useSecretStore()
		store.currentSecret = { id: 's1', updatedAt: BASE }

		await store.updateSecret('s1', { login: '' })

		expect(log.saves[0].baseUpdatedAt).toBe(BASE)
		expect(log.saves[0].patch).toEqual({ login: null })
		expect(store.currentSecret.updatedAt).toBe(SAVED_AT)
	})

	it('rejects when the share save fails instead of reporting it saved (#1253 bug 4)', async () => {
		shareSaveServer({
			id: 's1',
			required: [recipient('copy-bob', 'bob')],
			suites: { bob: BOB_CERT },
			onSave: (_body, n) => {
				if (n === 2) throw httpError(500, { message: 'boom' })
			},
		})

		await expect(
			useSecretStore().updateSecret(
				's1',
				{ key: 'x' },
				{ baseUpdatedAt: BASE },
			),
		).rejects.toMatchObject({ response: { status: 500 } })
	})

	it("tells a copy editor that partner shares get the change on the owner's next save", async () => {
		shareSaveServer({
			id: 'copy-me',
			context: {
				sourceSecretId: 'src',
				effectiveGrade: 'write',
				ownerCertificate: OWNER_CERT,
				sourceUpdatedAt: BASE,
				ownerOnly: true,
			},
			required: [{ secretId: 'src', holder: 'owner', targetUserId: null }],
		})

		await useSecretStore().updateSecret(
			'copy-me',
			{ key: 'x' },
			{ baseUpdatedAt: BASE },
		)

		expect(showInfo).toHaveBeenCalledTimes(1)
		expect(showInfo.mock.calls[0][0]).toContain('partner organisations')
	})

	it('refuses a value change without a known base instead of fetching one', async () => {
		const log = shareSaveServer({ id: 's1' })

		await expect(
			useSecretStore().updateSecret('s1', { key: 'x' }),
		).rejects.toThrow('No base version')
		expect(log.saves).toHaveLength(0)
	})

	it('opens a secret without waiting for the merge write-back', async () => {
		const { importPublicKey, rsaEncrypt } =
			await import('../../src/crypto/rsa.js')
		const own = await importPublicKey(OWNER_CERT)
		const row = {
			id: 's1',
			key: await rsaEncrypt('pw', own),
			pendingAdditionalFields: [await rsaEncrypt('{"pin":"1234"}', own)],
			updatedAt: BASE,
		}
		shareSaveServer({ id: 's1', rows: { s1: row } })
		const store = useSecretStore()
		let release
		const writeBack = vi
			.spyOn(store, 'updateSecret')
			.mockImplementation(() => new Promise((resolve) => (release = resolve)))

		const opened = await store.fetchSecret('s1')

		expect(opened.additionalFields).toEqual({ pin: '1234' })
		expect(writeBack).toHaveBeenCalledTimes(1)
		release({ id: 's1', updatedAt: SAVED_AT })
	})

	it('holds a save made during the write-back until the write-back settled, and keeps nothing of it afterwards', async () => {
		const { importPublicKey, rsaEncrypt } =
			await import('../../src/crypto/rsa.js')
		const own = await importPublicKey(OWNER_CERT)
		const row = {
			id: 's1',
			key: await rsaEncrypt('pw', own),
			pendingAdditionalFields: [await rsaEncrypt('{"pin":"1234"}', own)],
			updatedAt: BASE,
		}
		const log = shareSaveServer({ id: 's1', rows: { s1: row } })
		const serve = axios.put.getMockImplementation()
		let release
		const held = new Promise((resolve) => (release = resolve))
		axios.put.mockImplementation(async (url, body) => {
			if (body.patch?.mergedPending) await held
			return serve(url, body)
		})
		const store = useSecretStore()

		const opened = await store.fetchSecret('s1')
		expect(opened.additionalFields).toEqual({ pin: '1234' })

		const saving = store.updateSecret(
			's1',
			{ key: 'new' },
			{ baseUpdatedAt: SAVED_AT },
		)
		await new Promise((resolve) => setTimeout(resolve, 0))
		expect(log.saves).toHaveLength(0)
		const settled = store.writeBackSettled('s1')
		release()
		await saving

		expect(await settled).toEqual({ sourceUpdatedAt: SAVED_AT })
		expect(log.saves.map((s) => s.baseUpdatedAt)).toEqual([BASE, SAVED_AT])
		expect(log.saves[0].patch.mergedPending).toBe(1)
		expect(log.saves[1].patch.mergedPending).toBeUndefined()
		expect(await store.writeBackSettled('s1')).toBeNull()
	})

	it('opened again during the write-back, waits for it instead of starting a second, and drops only a fill that came in between on its next save', async () => {
		const { importPublicKey, rsaEncrypt } =
			await import('../../src/crypto/rsa.js')
		const own = await importPublicKey(OWNER_CERT)
		const first = await rsaEncrypt('{"pin":"1234"}', own)
		const rows = {
			s1: {
				id: 's1',
				key: await rsaEncrypt('pw', own),
				additionalFields: await rsaEncrypt('{"note":"x"}', own),
				pendingAdditionalFields: [first],
				updatedAt: BASE,
			},
		}
		const log = shareSaveServer({ id: 's1', rows })
		const serve = axios.put.getMockImplementation()
		let release
		const held = new Promise((resolve) => (release = resolve))
		axios.put.mockImplementation(async (url, body) => {
			if (body.patch?.mergedPending) await held
			return serve(url, body)
		})
		const store = useSecretStore()
		await store.fetchSecret('s1')
		// A fill keeps the version it lands on.
		rows.s1 = {
			...rows.s1,
			pendingAdditionalFields: [
				first,
				await rsaEncrypt('{"puk":"5678"}', own),
			],
		}

		const reopened = await store.fetchSecret('s1')
		expect(reopened.mergedPending).toBe(2)
		release()
		await store.writeBackSettled('s1')
		await new Promise((resolve) => setTimeout(resolve, 0))

		expect(log.saves).toHaveLength(1)
		expect(log.saves[0].patch.mergedPending).toBe(1)
		expect(reopened.mergedPending).toBe(1)
		expect(reopened.updatedAt).toBe(SAVED_AT)

		await store.updateSecret('s1', {
			additionalFields: reopened.additionalFields,
			mergedPending: reopened.mergedPending,
		})

		expect(log.saves[1].baseUpdatedAt).toBe(SAVED_AT)
		expect(log.saves[1].patch.mergedPending).toBe(1)
	})

	it("takes the merged count from the caller, never from the open secret's", async () => {
		const log = shareSaveServer({ id: 's1' })
		const store = useSecretStore()
		store.currentSecret = { id: 's1', mergedPending: 2, updatedAt: BASE }

		await store.updateSecret(
			's1',
			{ additionalFields: { pin: '1234' }, mergedPending: 1 },
			{ baseUpdatedAt: BASE },
		)
		await store.updateSecret(
			's1',
			{ additionalFields: { pin: '4321' } },
			{ baseUpdatedAt: SAVED_AT },
		)

		expect(log.saves[0].patch.mergedPending).toBe(1)
		expect('mergedPending' in log.saves[1].patch).toBe(false)
	})

	it('opened again on a read answered before the write-back saved but handled after it settled, takes that write-back instead of starting a second', async () => {
		const server = await serverWithPending(['{"pin":"1234"}'])
		const store = useSecretStore()
		await store.fetchSecret('s1')
		await server.arrived
		// The reopen's read is answered now, on the version the write-back
		// saves from, and handled only once that write-back settled.
		const serveGet = axios.get.getMockImplementation()
		let deliver
		const delivered = new Promise((resolve) => (deliver = resolve))
		axios.get.mockImplementationOnce(async (url) => {
			const answer = await serveGet(url)
			await delivered
			return answer
		})

		const reopening = store.fetchSecret('s1')
		server.release()
		await store.writeBackSettled('s1')
		await flush()
		deliver()
		const reopened = await reopening
		await flush()
		await store.writeBackSettled('s1')
		await flush()

		expect(server.log.saves).toHaveLength(1)
		expect(reopened.mergedPending).toBe(0)
		expect(reopened.updatedAt).toBe(SAVED_AT)
	})

	it('opened again during a write-back that is refused, keeps the count and version it read', async () => {
		const server = await serverWithPending(['{"pin":"1234"}'])
		const store = useSecretStore()
		await store.fetchSecret('s1')
		await server.arrived
		server.rows.s1 = {
			...server.rows.s1,
			pendingAdditionalFields: [
				...server.rows.s1.pendingAdditionalFields,
				await server.fill('{"puk":"5678"}'),
			],
		}
		const reopened = await store.fetchSecret('s1')
		expect(reopened.mergedPending).toBe(2)

		// Saved elsewhere meanwhile, so the write-back is refused as stale.
		server.rows.s1 = {
			...server.rows.s1,
			updatedAt: '2026-10-01T10:00:03+00:00',
		}
		server.release()
		await store.writeBackSettled('s1')
		await flush()

		expect(server.log.saves).toHaveLength(1)
		expect(reopened.mergedPending).toBe(2)
		expect(reopened.updatedAt).toBe(BASE)
	})

	it('opened again on a read after the write-back saved, keeps the count it read once that write-back settles', async () => {
		const server = await serverWithPending(['{"pin":"1234"}'], {
			saveBeforeHold: true,
		})
		const store = useSecretStore()
		await store.fetchSecret('s1')
		await server.arrived
		// A fill after the save, on the version the save wrote.
		server.rows.s1 = {
			...server.rows.s1,
			pendingAdditionalFields: [await server.fill('{"puk":"5678"}')],
		}
		const reopened = await store.fetchSecret('s1')
		expect(reopened.mergedPending).toBe(1)
		expect(reopened.updatedAt).toBe(SAVED_AT)

		server.release()
		await store.writeBackSettled('s1')
		await flush()

		expect(server.log.saves).toHaveLength(1)
		expect(reopened.mergedPending).toBe(1)
		expect(reopened.updatedAt).toBe(SAVED_AT)
	})

	it('opened again on a read sent during a write-back that saved but handled after it settled, starts its own write-back for a fill that came after', async () => {
		const server = await serverWithPending(['{"pin":"1234"}'], {
			saveBeforeHold: true,
		})
		const store = useSecretStore()
		await store.fetchSecret('s1')
		await server.arrived
		// A fill after the save, on the version the save wrote.
		server.rows.s1 = {
			...server.rows.s1,
			pendingAdditionalFields: [await server.fill('{"puk":"5678"}')],
		}
		// The reopen's read is answered now and handled only once the
		// write-back settled.
		const serveGet = axios.get.getMockImplementation()
		let deliver
		const delivered = new Promise((resolve) => (deliver = resolve))
		axios.get.mockImplementationOnce(async (url) => {
			const answer = await serveGet(url)
			await delivered
			return answer
		})

		const reopening = store.fetchSecret('s1')
		server.release()
		await store.writeBackSettled('s1')
		await flush()
		deliver()
		const reopened = await reopening
		await flush()
		await store.writeBackSettled('s1')
		await flush()

		expect(
			server.log.saves.map((s) => [s.baseUpdatedAt, s.patch.mergedPending]),
		).toEqual([
			[BASE, 1],
			[SAVED_AT, 1],
		])
		expect(reopened.mergedPending).toBe(0)
	})

	it('bases a restore made during the write-back on the write-back, so it is not refused as stale', async () => {
		const { importPublicKey, rsaEncrypt } =
			await import('../../src/crypto/rsa.js')
		const own = await importPublicKey(OWNER_CERT)
		const rows = {
			s1: {
				id: 's1',
				key: await rsaEncrypt('pw', own),
				pendingAdditionalFields: [await rsaEncrypt('{"pin":"1234"}', own)],
				updatedAt: BASE,
			},
			v1: { id: 'v1', name: 'Router', key: await rsaEncrypt('old', own) },
			versions: [],
		}
		const log = shareSaveServer({
			id: 's1',
			rows,
			onSave: (body, n) => {
				if (n > 1 && body.baseUpdatedAt !== SAVED_AT) {
					throw httpError(409, { error: 'stale', current: { id: 's1' } })
				}
			},
		})
		const serve = axios.put.getMockImplementation()
		let release
		const held = new Promise((resolve) => (release = resolve))
		axios.put.mockImplementation(async (url, body) => {
			if (body.patch?.mergedPending) await held
			return serve(url, body)
		})
		const store = useSecretStore()
		await store.fetchSecret('s1')
		// Read after the restore, without pending members to merge again.
		rows.s1 = { id: 's1', updatedAt: SAVED_AT }

		const restoring = useSecretVersionStore().restore('v1', 's1')
		release()
		await restoring

		expect(log.saves.map((s) => s.baseUpdatedAt)).toEqual([BASE, SAVED_AT])
		expect(log.saves[1].restoredFrom).toBe('v1')
	})

	it('restores a version as one share save of its whole value', async () => {
		const { importPublicKey, rsaEncrypt } =
			await import('../../src/crypto/rsa.js')
		const own = await importPublicKey(OWNER_CERT)
		const version = {
			id: 'v1',
			name: 'Router (old)',
			url: 'https://router.example',
			key: await rsaEncrypt('restored-pw', own),
			login: await rsaEncrypt('alice', own),
			additionalFields: null,
		}
		const head = { id: 's1', updatedAt: BASE }
		const log = shareSaveServer({
			id: 's1',
			required: [recipient('copy-bob', 'bob')],
			suites: { bob: BOB_CERT },
			rows: { v1: version, s1: head, versions: [] },
		})
		useSecretStore().currentSecret = head

		await useSecretVersionStore().restore('v1', 's1')

		expect(axios.post.mock.calls.map(([url]) => url)).not.toContainEqual(
			expect.stringContaining('/restore'),
		)
		const final = log.saves.at(-1)
		expect(final.baseUpdatedAt).toBe(BASE)
		expect(final.restoredFrom).toBe('v1')
		expect(final.patch).toMatchObject({
			name: 'Router (old)',
			url: 'https://router.example',
			additionalFields: null,
		})
		expect(await open(final.patch, RSA4096_PRIVATE_KEY_PKCS8_PEM)).toMatchObject(
			{ key: 'restored-pw', login: 'alice' },
		)
		expect(
			await open(final.copies[0], RSA4096_SECONDARY_PRIVATE_KEY_PKCS8_PEM),
		).toEqual({ key: 'restored-pw', login: 'alice', additionalFields: null })
	})

	it('restores nothing when the share save fails', async () => {
		const version = { id: 'v1', name: 'Router', key: null, login: null }
		shareSaveServer({
			id: 's1',
			rows: { v1: version },
			onSave: () => {
				throw httpError(409, { error: 'stale', current: { id: 's1' } })
			},
		})
		useSecretStore().currentSecret = { id: 's1', updatedAt: BASE }
		const store = useSecretVersionStore()

		await expect(store.restore('v1', 's1')).rejects.toBeTruthy()

		expect(axios.post).not.toHaveBeenCalled()
		expect(store.error).toContain('changed elsewhere')
	})

	it('sends restoredFrom only with the patch, never on a chunk', async () => {
		const users = Array.from({ length: 120 }, (_, i) => `user-${i}`)
		const log = shareSaveServer({
			id: 's1',
			required: users.map((u) => recipient(`copy-${u}`, u)),
			suites: Object.fromEntries(users.map((u) => [u, BOB_CERT])),
		})

		await saveShared({
			id: 's1',
			plainDiff: { key: 'k', login: null, additionalFields: null },
			patch: { key: 'K', login: null, additionalFields: null },
			baseUpdatedAt: BASE,
			restoredFrom: 'v1',
		})

		expect(log.saves.map((s) => s.restoredFrom)).toEqual(['v1', undefined, 'v1'])
	}, 60000)

	it('names a refused version in its own words', () => {
		expect(
			shareSaveErrorText(httpError(400, { error: 'version_refused' })),
		).toContain('cannot be restored')
	})

	it('saves a metadata-only change through the plain update', async () => {
		const log = shareSaveServer({ id: 's1' })

		await useSecretStore().updateSecret('s1', { name: 'Renamed' })

		expect(log.saves).toHaveLength(0)
		expect(log.plainPuts[0][1]).toEqual({ name: 'Renamed' })
	})
})

describe("saveShared by the secret's owner through their own copy", () => {
	const F = JSON.parse(
		readFileSync(
			resolve(__dirname, '../fixtures/federation-chain.json'),
			'utf8',
		),
	)
	const PARTNER = 'bob@cloud.partner.example'
	const VALID = {
		cloudId: PARTNER,
		certificate: F.bob,
		chain: [F.intermediateA, F.rootA],
		partnerRootFingerprint: F.rootAFingerprint,
	}
	// The source is still encrypted for the previous owner; the caller owns it.
	const context = {
		sourceSecretId: 'src',
		effectiveGrade: 'owner',
		ownerCertificate: OWNER_CERT,
		sourceUpdatedAt: BASE,
	}
	const required = [{ secretId: 'src', holder: 'owner', targetUserId: null }]
	const save = (options = {}) =>
		saveShared({
			id: 'copy-me',
			plainDiff: { key: 'new-pw' },
			patch: { key: 'MINE' },
			baseUpdatedAt: BASE,
			sourceBaseUpdatedAt: BASE,
			loadFull: async () => ({
				key: 'old',
				login: 'dave',
				additionalFields: null,
				updatedAt: BASE,
			}),
			...options,
		})

	it('looks up and verifies the partner certificates the server requires and sends their ciphertext', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context,
			required,
			partners: [{ shareId: 'fs-1', recipientCloudId: PARTNER }],
			lookup: { [PARTNER]: VALID },
		})

		const result = await save()

		expect(result.federated.written).toBe(1)
		expect(log.partnerBatches).toEqual([['fs-1']])
		const final = log.saves.at(-1)
		expect(final.sourceBaseUpdatedAt).toBe(BASE)
		expect(final.copies.map((c) => c.secretId)).toEqual(['src'])
		expect(final.federated).toHaveLength(1)
		expect(final.federated[0]).toMatchObject({ shareId: 'fs-1' })
		expect(final.federated[0].certFingerprint).toMatch(/^[0-9a-f]{64}$/)
		// The whole value, encrypted: the unchanged login travels too.
		expect(final.federated[0].login).toBeTruthy()
		expect(JSON.stringify(log.saves)).not.toContain('new-pw')
		expect(final.suspend).toEqual([])
	})

	it('stops for a partner root that is not the pinned one, and suspends its share only when the user saves without it', async () => {
		const server = () =>
			shareSaveServer({
				id: 'copy-me',
				context,
				required,
				partners: [{ shareId: 'fs-1', recipientCloudId: PARTNER }],
				lookup: {
					[PARTNER]: {
						...VALID,
						certificate: F.bobOtherRoot,
						chain: [F.intermediateB, F.rootB],
					},
				},
			})
		const stopped = server()

		const error = await save().catch((e) => e)

		expect(error).toBeInstanceOf(ShareSaveError)
		expect(error.code).toBe('partner_unreachable')
		expect(error.partners).toEqual([
			{ shareId: 'fs-1', recipientCloudId: PARTNER, reason: 'untrusted_root' },
		])
		expect(stopped.saves.some((s) => 'federated' in s)).toBe(false)

		vi.restoreAllMocks()
		const log = server()
		await save({ withoutUnreachable: ['fs-1'] })

		expect(log.saves.at(-1).federated).toEqual([])
		expect(log.saves.at(-1).suspend).toEqual([
			{ shareId: 'fs-1', reason: 'untrusted_root' },
		])
	})

	// @spec openspec/specs/federated-sharing/spec.md#scenario-sharing-to-bobs-partner-is-turned-off
	it('stops the save for a partner whose outbound sharing is off, and suspends its share only when the user saves without it', async () => {
		const server = () =>
			shareSaveServer({
				id: 'copy-me',
				context,
				required,
				partners: [{ shareId: 'fs-1', recipientCloudId: PARTNER }],
				lookup: {
					[PARTNER]: {
						reject: httpError(403, { message: 'outbound_disabled' }),
					},
				},
			})
		const stopped = server()

		const error = await save().catch((e) => e)

		expect(error).toBeInstanceOf(ShareSaveError)
		expect(error.code).toBe('partner_unreachable')
		expect(error.partners).toEqual([
			{
				shareId: 'fs-1',
				recipientCloudId: PARTNER,
				reason: 'outbound_disabled',
			},
		])
		expect(stopped.saves.some((s) => 'federated' in s)).toBe(false)
		expect(stopped.saves.some((s) => 'suspend' in s)).toBe(false)
		expect(shareSaveErrorText(error)).toContain('turned off')

		vi.restoreAllMocks()
		const log = server()
		await save({ withoutUnreachable: ['fs-1'] })

		expect(log.saves.at(-1).federated).toEqual([])
		expect(log.saves.at(-1).suspend).toEqual([
			{ shareId: 'fs-1', reason: 'outbound_disabled' },
		])
	})

	// @spec openspec/specs/federated-sharing/spec.md#scenario-alices-clock-is-wrong
	it('refuses the save and keeps the partner share when this device clock is past the certificate validity', async () => {
		const log = shareSaveServer({
			id: 'copy-me',
			context,
			required,
			partners: [{ shareId: 'fs-1', recipientCloudId: PARTNER }],
			lookup: { [PARTNER]: VALID },
		})
		vi.useFakeTimers({ toFake: ['Date'] })
		// The fixture chain is valid for a century; a clock beyond that is wrong
		// whichever way it drifted.
		vi.setSystemTime(new Date(Date.now() + 101 * 366 * 24 * 3600 * 1000))

		let error
		try {
			error = await save().catch((e) => e)
		} finally {
			vi.useRealTimers()
		}

		expect(error).toBeInstanceOf(ShareSaveError)
		expect(error.code).toBe('partner_clock')
		// The text asks Alice to check her device's date and time, and the
		// refusal carries no partner to leave out, so she is not offered to
		// save without Bob.
		expect(error.partners).toEqual([])
		expect(shareSaveErrorText(error)).toContain(
			"check this device's date and time",
		)
		expect(log.saves.some((s) => 'federated' in s)).toBe(false)
	})

	it('stops for a partner whose server is down, and suspends that share only when the user saves without it', async () => {
		const server = () =>
			shareSaveServer({
				id: 'copy-me',
				context,
				required,
				partners: [{ shareId: 'fs-1', recipientCloudId: PARTNER }],
				lookup: {
					[PARTNER]: {
						reject: httpError(502, { message: 'partner_unreachable' }),
					},
				},
			})
		const stopped = server()

		const error = await save().catch((e) => e)

		expect(error).toBeInstanceOf(ShareSaveError)
		expect(error.code).toBe('partner_unreachable')
		expect(error.partners).toEqual([
			{
				shareId: 'fs-1',
				recipientCloudId: PARTNER,
				reason: 'partner_unreachable',
			},
		])
		expect(stopped.saves.some((s) => 'federated' in s)).toBe(false)
		expect(shareSaveErrorText(error)).toContain(PARTNER)
		// Nothing saved, and saving without them stops sharing until shared again.
		expect(shareSaveErrorText(error)).toContain('Nothing was saved')
		expect(shareSaveErrorText(error)).toContain(
			'save without them, which stops sharing this secret with them',
		)

		vi.restoreAllMocks()
		const log = server()
		await save({ withoutUnreachable: ['fs-1'] })

		expect(log.saves.at(-1).federated).toEqual([])
		expect(log.saves.at(-1).suspend).toEqual([
			{ shareId: 'fs-1', reason: 'partner_unreachable' },
		])
	})

	it('waits out the lookup limit for 250 partner shares and saves them in one share-save', async () => {
		vi.useFakeTimers({ toFake: ['setTimeout', 'Date'] })
		try {
			const partners = Array.from({ length: 250 }, (_, i) => ({
				shareId: `fs-${i}`,
				recipientCloudId: PARTNER,
			}))
			const log = shareSaveServer({
				id: 'copy-me',
				context,
				required,
				partners,
				lookup: { [PARTNER]: VALID },
				lookupLimit: { perMinute: 2 },
			})
			const waits = []

			const result = await settleWithTimers(
				save({ onWait: (ms) => waits.push(ms) }),
			)

			// Batches of 100; the third waits for the limit, then goes through.
			expect(log.partnerBatches.map((b) => b.length)).toEqual([
				100, 100, 50, 50,
			])
			expect(waits.length).toBeGreaterThan(0)
			// Staged in chunks under one stage, committed by one final save.
			const staged = log.saves.filter((body) => body.stage)
			expect(new Set(staged.map((body) => body.stage.id ?? 'new')).size).toBe(
				2,
			)
			const finals = staged.filter((body) => body.stage.final === true)
			expect(finals).toHaveLength(1)
			expect(finals[0].patch).toBeDefined()
			const sent = new Set(
				staged.flatMap((body) => body.federated.map((f) => f.shareId)),
			)
			expect(sent.size).toBe(250)
			expect(result.federated.suspended).toBe(0)
		} finally {
			vi.useRealTimers()
		}
	})

	it('sends no partner lists and looks no partner up when the server requires none', async () => {
		const log = shareSaveServer({ id: 'copy-me', context, required })

		await save()

		expect(log.partnerBatches).toEqual([])
		expect(log.partnerLookups).toEqual([])
		for (const body of log.saves) {
			expect('federated' in body).toBe(false)
			expect('suspend' in body).toBe(false)
		}
	})

	describe('once the secret passed on between two attempts', () => {
		// Required of the owner on the first answer only; the server answers the next attempt as it answers any copy editor.
		const partners = (n) =>
			n === 1 ? [{ shareId: 'fs-1', recipientCloudId: PARTNER }] : []

		it('drops the partner shares the server no longer requires and saves again as a copy editor', async () => {
			const log = shareSaveServer({
				id: 'copy-me',
				context,
				required,
				partners,
				lookup: { [PARTNER]: VALID },
				// As ShareSaveScope answers a copy editor who doesn't own the secret while partner shares exist.
				ownerOnly: (n) => n > 1,
			})

			const result = await save()
			await notifyPartnerNotes(result)

			expect(result.federated.written).toBe(0)
			expect(result.federated.ownerOnly).toBe(true)
			expect(showInfo).toHaveBeenCalledTimes(1)
			expect(showInfo.mock.calls[0][0]).toContain('when the owner next saves')
			expect(log.saves).toHaveLength(3)
			expect(log.saves[1].federated.map((f) => f.shareId)).toEqual(['fs-1'])
			expect('federated' in log.saves[2]).toBe(false)
			expect('suspend' in log.saves[2]).toBe(false)
			expect(log.saves[2].copies.map((c) => c.secretId)).toEqual(['src'])
		})

		it('drops them when a stage chunk is answered incomplete, and stages the copies without them', async () => {
			const users = Array.from({ length: 150 }, (_, i) => `user-${i}`)
			const all = [...required, ...users.map((u) => recipient(`copy-${u}`, u))]
			const log = shareSaveServer({
				id: 'copy-me',
				context,
				required: all,
				partners,
				suites: Object.fromEntries(users.map((u) => [u, BOB_CERT])),
				lookup: { [PARTNER]: VALID },
				ownerOnly: (n) => n > 1,
				onSave: (body, n) => {
					const named = [
						...(body.federated ?? []),
						...(body.suspend ?? []),
					]
					if (
						body.stage?.final === false
						&& named.length > 0
						&& partners(n).length === 0
					) {
						throw httpError(409, {
							error: 'incomplete',
							copies: {
								required: all,
								missing: [],
								unexpected: [],
								skipRefused: [],
							},
							federated: {
								required: [],
								missing: [],
								unexpected: named.map((e) => e.shareId),
							},
						})
					}
				},
			})

			const result = await save()

			expect(result.federated.ownerOnly).toBe(true)
			expect(log.saves.map((s) => s.stage)).toEqual([
				undefined,
				{ final: false },
				{ final: false },
				{ id: 'stage-1', final: true },
			])
			expect(log.saves[1].federated.map((f) => f.shareId)).toEqual(['fs-1'])
			for (const body of log.saves.slice(2)) {
				expect('federated' in body).toBe(false)
				expect('suspend' in body).toBe(false)
			}
			expect(log.saves.slice(2).flatMap((s) => s.copies)).toHaveLength(151)
		}, 60000)
	})
})

describe('what a save tells about partner shares it did not write', () => {
	it('names a partner share an administrator must repair before the change saves', () => {
		const text = shareSaveErrorText(
			httpError(409, { error: 'partner_share_owner_mismatch' }),
		)

		expect(text).toContain('Nothing was saved')
		expect(text).toContain('administrator must repair the partner shares')
	})

	it.each([
		[
			1,
			'Saved, but 1 recipient at a partner organisation got this secret from a copy and did not get this change.',
		],
		[
			3,
			'Saved, but 3 recipients at partner organisations got this secret from a copy and did not get this change.',
		],
	])(
		'counts %i recipient(s) at partner organisations who got the secret from a copy',
		(count, text) => {
			expect(notReachedText(count)).toBe(text)
		},
	)

	it.each([
		['the owner', { id: 's1' }],
		[
			'a copy editor',
			{
				id: 'copy-me',
				context: {
					sourceSecretId: 'src',
					effectiveGrade: 'write',
					ownerCertificate: OWNER_CERT,
					sourceUpdatedAt: BASE,
				},
				required: [{ secretId: 'src', holder: 'owner', targetUserId: null }],
			},
		],
	])(
		'warns %s when partner shares hang off a copy the save wrote',
		async (_, server) => {
			shareSaveServer({ ...server, notReached: 2 })

			await useSecretStore().updateSecret(
				server.id,
				{ key: 'x' },
				{ baseUpdatedAt: BASE },
			)

			expect(showWarning).toHaveBeenCalledTimes(1)
			expect(showWarning.mock.calls[0][0]).toContain(
				'2 recipients at partner organisations',
			)
			expect(showInfo).not.toHaveBeenCalled()
		},
	)

	it('says nothing when every partner share was reached', async () => {
		shareSaveServer({ id: 's1', notReached: 0 })

		await useSecretStore().updateSecret(
			's1',
			{ key: 'x' },
			{ baseUpdatedAt: BASE },
		)

		expect(showWarning).not.toHaveBeenCalled()
		expect(showInfo).not.toHaveBeenCalled()
	})
})
