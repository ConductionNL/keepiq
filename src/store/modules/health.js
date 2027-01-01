/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Pinia store for client-side password-health analysis.
 *
 * Holds findings, the vault score, and analysis status in MEMORY ONLY — never
 * localStorage / sessionStorage / IndexedDB / the server. The store fetches the
 * user's own secrets, decrypts them in-browser, runs the {@link analyse} engine
 * (in a web worker when available, otherwise inline), optionally runs the
 * opt-in HIBP breach check, and discards every byte of derived health state plus
 * terminates the worker on lock (password-health design D2/D6). No score,
 * digest, hash (beyond the 5-char prefix the proxy sees), or verdict is ever
 * transmitted or persisted.
 *
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import { rsaDecrypt } from '../../crypto/index.js'
import { isPasswordBearing } from '../../health/classify.js'
import { duplicateGroups } from '../../health/duplicates.js'
import { analyse, sha256Hex } from '../../health/engine.js'
import { checkValue } from '../../health/hibp.js'
import { siteDomain, vaultSiteFacts } from '../../health/siteDirectory.js'
import { rowHasCode, rowHasPasskeys } from '../../utils/valueFieldMarkers.js'
import { useSecretTypeStore } from './secretType.js'
import { onVaultLock, useSessionStore } from './session.js'

/** The server's per-page cap on the secrets list. */
const HEALTH_PAGE_SIZE = 100

/**
 * Fetch every secret the user can read, page by page. The server caps a page
 * at 100, and one page left every secret past the first 100 out of the
 * report (keepiq#745). Stops on a short page, or when the total is reached.
 *
 * @return {Promise<Array<object>>}
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */
/**
 * The version of a secret's value: when its key last changed, else when the row did.
 *
 * @param {object} secret A secret list row.
 * @return {string|null}
 * @spec openspec/specs/password-health/spec.md#requirement-strength-scoring-and-badges
 */
export function valueVersion(secret) {
	return secret?.keyUpdatedAt ?? secret?.updatedAt ?? null
}

/**
 * Fetch every secret and remember the value version of each, so an edit
 * since this pass can be told (password-health: badge updates after edit).
 *
 * @param {object} store The health store.
 * @return {Promise<Array<object>>} The secret list rows.
 * @spec openspec/specs/password-health/spec.md#requirement-strength-scoring-and-badges
 */
async function fetchScoredItems(store) {
	const items = await fetchEverySecret()
	store.analysedVersions = Object.fromEntries(
		items.map((secret) => [String(secret.id), valueVersion(secret)]),
	)
	return items
}

/**
 * Terminate the analysis worker, if one runs.
 *
 * @param {object} store The health store.
 * @return {void}
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */
function stopWorker(store) {
	if (store.worker) {
		store.worker.terminate()
		store.worker = null
	}
}

async function fetchEverySecret() {
	const all = []
	// Defensive bound; 100 * 100000 covers any realistic vault.
	for (let page = 1; page <= 100000; page++) {
		const response = await axios.get(
			generateUrl('/apps/keepiq/api/v1/secrets'),
			{ params: { page, limit: HEALTH_PAGE_SIZE } },
		)
		const batch = response?.data?.items ?? []
		all.push(...batch)
		const total = response?.data?.total
		if (
			batch.length < HEALTH_PAGE_SIZE
			|| (typeof total === 'number' && all.length >= total)
		) {
			break
		}
	}
	return all
}

/**
 * The secret types, fetched when none are loaded yet. A failed fetch is
 * non-fatal: without types no row can be excluded by type.
 *
 * @return {Promise<Array<object>>}
 * @spec openspec/changes/add-totp-secrets/specs/secrets/spec.md#requirement-client-side-totp-code-generation
 */
async function loadedTypes() {
	const typeStore = useSecretTypeStore()
	if (!Array.isArray(typeStore.types) || typeStore.types.length === 0) {
		try {
			await typeStore.fetchTypes()
		} catch {
			// Non-fatal: without types we simply cannot exclude totp rows.
		}
	}
	return Array.isArray(typeStore.types) ? typeStore.types : []
}

/**
 * The ids of the types whose secrets hold machine material: `totp` seeds and
 * `passkey` private keys are high-entropy, so scoring, reuse-matching or
 * breach-checking them is meaningless noise (add-totp-secrets D7,
 * passkey-item-type D6).
 *
 * @param {Array<object>} types The secret types.
 * @return {Set<string|number>}
 * @spec openspec/changes/add-totp-secrets/specs/secrets/spec.md#requirement-client-side-totp-code-generation
 */
function machineMaterialTypeIds(types) {
	return new Set(types.filter(isMachineMaterialType).map((type) => type.id))
}

/**
 * @param {object|null} type A secret type.
 * @return {boolean} Whether it is the totp or the passkey type.
 */
function isMachineMaterialType(type) {
	return Boolean(type && (type.name === 'totp' || type.name === 'passkey'))
}

/**
 * Whether a secret is analysed: not blocked, with a key, and of no type
 * holding machine material.
 *
 * @param {object} secret A listed secret.
 * @param {Set<string|number>} excludedTypeIds The machine-material type ids.
 * @return {boolean}
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */
function isAnalysable(secret, excludedTypeIds) {
	if (secret.blocked || !secret.key) {
		return false
	}
	return !excludedTypeIds.has(secret.typeId)
}

/**
 * A secret's health row with its value decrypted in the browser, or null
 * when the value does not decrypt.
 *
 * @param {object} secret A listed secret.
 * @param {object} session The session store (holds the CryptoKey).
 * @param {{seedDomains: Set<string>, passkeyDomains: Set<string>}} facts The vault's own seed and passkey items by domain.
 * @return {Promise<object|null>}
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */
async function decryptedRow(secret, session, facts) {
	let value
	try {
		value = await rsaDecrypt(secret.key, session.cryptoKey)
	} catch {
		return null
	}
	return healthRow(secret, value, facts, await decryptedLogin(secret, session))
}

/**
 * The decrypted username, or null when there is none or it does not decrypt.
 *
 * @param {object} secret A listed secret.
 * @param {object} session The session store (holds the CryptoKey).
 * @return {Promise<string|null>}
 * @spec openspec/specs/vault-duplicates/spec.md#requirement-detect-duplicates-in-the-browser
 */
async function decryptedLogin(secret, session) {
	if (!secret.login) {
		return null
	}
	try {
		return await rsaDecrypt(secret.login, session.cryptoKey)
	} catch {
		return null
	}
}

/**
 * The ids of the user's recipient copies of other people's secrets: rows in
 * the user's vault whose source lives elsewhere. Read from the vault snapshot
 * the offline cache already fetches, so no request names a single secret.
 * Null when it cannot be read: duplicate detection then stays off.
 *
 * @return {Promise<Set<string>|null>}
 * @spec openspec/specs/vault-duplicates/spec.md#requirement-detect-duplicates-in-the-browser
 */
async function recipientCopyIds() {
	try {
		const response = await axios.get(
			generateUrl('/apps/keepiq/api/v1/offline/manifest'),
		)
		const secrets = response?.data?.secrets
		if (!Array.isArray(secrets)) {
			return null
		}
		return new Set(
			secrets
				.filter(
					(secret) =>
						secret?.sourceUpdatedAt !== null
						&& secret?.sourceUpdatedAt !== undefined,
				)
				.map((secret) => String(secret.id)),
		)
	} catch {
		return null
	}
}

/**
 * @param {object} secret A listed secret.
 * @param {string} value Its decrypted value.
 * @param {{seedDomains: Set<string>, passkeyDomains: Set<string>}} facts The vault's own seed and passkey items by domain.
 * @param {string|null} [login] Its decrypted username.
 * @return {object} The row the engine analyses.
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 * @spec openspec/changes/archive/2026-11-17-health-site-security-checks/tasks.md#task-3.2
 */
function healthRow(secret, value, facts, login = null) {
	return {
		...secondFactorsHeld(secret, facts),
		id: secret.id,
		name: secret.name,
		url: secret.url ?? null,
		folderPath: secret.folderId ?? null,
		login,
		copy: false,
		value,
		keyUpdatedAt: keyChangedAt(secret),
		possiblyCompromisedAt: secret.possiblyCompromisedAt ?? null,
	}
}

/**
 * Whether the vault already holds a second factor or a passkey for this
 * login: on the login itself, or as an item for its site (design D4).
 *
 * @param {object} secret A listed secret.
 * @param {{seedDomains: Set<string>, passkeyDomains: Set<string>}} facts The vault's own seed and passkey items by domain.
 * @return {{hasSeed: boolean, hasPasskey: boolean}}
 * @spec openspec/changes/archive/2026-11-17-health-site-security-checks/tasks.md#task-3.2
 */
function secondFactorsHeld(secret, facts) {
	const domain = siteDomain(secret.url)
	return {
		hasSeed: rowHasCode(secret) || listsDomain(facts.seedDomains, domain),
		hasPasskey:
			rowHasPasskeys(secret) || listsDomain(facts.passkeyDomains, domain),
	}
}

/**
 * @param {Set<string>} domains Registrable domains the vault holds an item for.
 * @param {string|null} domain A row's registrable domain.
 * @return {boolean} Whether the domain is known and in the set.
 * @spec openspec/changes/archive/2026-11-17-health-site-security-checks/tasks.md#task-3.2
 */
function listsDomain(domains, domain) {
	return domain !== null && domains.has(domain)
}

/**
 * @param {object} secret A listed secret.
 * @return {string|null} When its value last changed: its key update, else
 *   its creation.
 */
function keyChangedAt(secret) {
	return secret.keyUpdatedAt ?? secret.createdAt ?? null
}

/**
 * Load the decrypted rows, or record why they could not be loaded.
 *
 * @param {object} store The health store.
 * @param {object} session The session store (holds the CryptoKey).
 * @return {Promise<Array<object>|null>} The rows, or null after a failure.
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */
async function loadRowsOrFail(store, session) {
	try {
		return await store.loadDecryptedRows(session)
	} catch (e) {
		store.status = 'error'
		store.error = e?.message || 'Failed to load vault'
		return null
	}
}

/**
 * Run the engine over the rows and keep its findings, summary and score, or
 * record why it failed; the plaintext rows are dropped either way.
 *
 * @param {object} store The health store.
 * @param {{rows: Array<object>, stalenessThreshold: string|number, breachResults: ?Map, siteDirectory: ?object, copiesKnown: boolean}} analysis The rows, the engine's options, and whether recipient copies could be told apart.
 * @return {Promise<void>}
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */
async function scoreRows(store, analysis) {
	try {
		const result = await store.runEngine(analysis.rows, {
			stalenessThreshold: analysis.stalenessThreshold,
			breachResults: analysis.breachResults,
			siteDirectory: analysis.siteDirectory ?? null,
		})
		store.findings = result.findings
		store.summary = result.summary
		store.score = result.score
		store.duplicates = analysis.copiesKnown
			? (result.duplicates ?? { exact: [], likely: [] })
			: { exact: [], likely: [] }
		store.duplicatesAvailable = analysis.copiesKnown === true
		store.status = 'ready'
	} catch (e) {
		store.status = 'error'
		store.error = e?.message || 'Analysis failed'
	} finally {
		// Drop plaintext references held in this scope after the pass.
		analysis.rows.length = 0
	}
}

/**
 * The site directory copy the server sent, with both lists present, or null
 * when the response is not a directory copy.
 *
 * @param {object|null|undefined} copy The response body.
 * @return {{totp: object, passkeys: object}|null}
 * @spec openspec/changes/archive/2026-11-17-health-site-security-checks/tasks.md#task-3.2
 */
function usableDirectory(copy) {
	if (!isDirectoryCopy(copy)) {
		return null
	}
	return { totp: copy.totp ?? {}, passkeys: copy.passkeys ?? {} }
}

/**
 * @param {object|null|undefined} copy The response body.
 * @return {boolean} Whether it holds an object-typed totp and passkeys list.
 * @spec openspec/changes/archive/2026-11-17-health-site-security-checks/tasks.md#task-3.2
 */
function isDirectoryCopy(copy) {
	return (
		Boolean(copy)
		&& typeof copy.totp === 'object'
		&& typeof copy.passkeys === 'object'
	)
}

/**
 * Fetch the site directory copy and read the answer: `ready` with the copy,
 * `off` on a 404 (the administrator left it off), `unavailable` otherwise.
 *
 * @return {Promise<{directory: object|null, status: string}>}
 * @spec openspec/specs/health-site-checks/spec.md#requirement-the-site-directory-is-fetched-whole-and-taught-nothing
 */
async function fetchSiteDirectory() {
	try {
		const response = await axios.get(
			generateUrl('/apps/keepiq/api/v1/site-directory'),
		)
		const directory = usableDirectory(response?.data)
		return { directory, status: directory === null ? 'unavailable' : 'ready' }
	} catch (e) {
		return {
			directory: null,
			status: e?.response?.status === 404 ? 'off' : 'unavailable',
		}
	}
}

export const useHealthStore = defineStore('health', {
	state: () => ({
		/** @type {Array<object>} Per-secret findings (memory only). */
		findings: [],
		/** @type {object|null} Finding-count summary (memory only). */
		summary: null,
		/** @type {number|null} Vault health score 0–100 (memory only). */
		score: null,
		/** @type {string} Analysis status: idle | analysing | ready | error. */
		status: 'idle',
		/** @type {string} Breach-check status: off | ready | unavailable. */
		breachStatus: 'off',
		/** @type {string} Site directory status: off | ready | unavailable (health-site-security-checks D3). */
		siteDirectoryStatus: 'off',
		/** @type {string|null} Last error message. */
		error: null,
		/** @type {{exact: Array<object>, likely: Array<object>}} Duplicate groups (memory only, vault-duplicate-finder). */
		duplicates: { exact: [], likely: [] },
		/** @type {boolean} Whether duplicate detection ran: recipient copies could be told apart. */
		duplicatesAvailable: false,
		/** @type {Worker|null} The analysis worker (never persisted). */
		worker: null,
		/** @type {Object<string, string|null>} Secret id -> value version the last pass scored. */
		analysedVersions: {},
	}),

	getters: {
		/**
		 * @param state
		 * @return {Array<object>} Weak findings.
		 */
		weakFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('weak')),
		/**
		 * @param state
		 * @return {Array<object>} Reused findings.
		 */
		reusedFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('reused')),
		/**
		 * @param state
		 * @return {Array<object>} Stale findings.
		 */
		staleFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('stale')),
		/**
		 * @param state
		 * @return {Array<object>} Breached findings.
		 */
		breachedFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('breached')),
		/**
		 * @param state
		 * @return {Array<object>} Possibly-compromised findings.
		 */
		compromisedFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('compromised')),
		/**
		 * @param {object} state The store state.
		 * @return {Array<object>} Findings whose address is plain http.
		 * @spec openspec/specs/health-site-checks/spec.md#requirement-flag-logins-saved-with-an-unencrypted-address
		 */
		insecureAddressFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('insecure-address')),
		/**
		 * @param {object} state The store state.
		 * @return {Array<object>} Logins for sites offering one-time codes the vault holds no seed for.
		 * @spec openspec/specs/health-site-checks/spec.md#requirement-flag-unused-two-factor-login-and-available-passkeys
		 */
		twoFactorAvailableFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('two-factor-available')),
		/**
		 * @param {object} state The store state.
		 * @return {Array<object>} Logins for sites offering passkeys the vault holds none for.
		 * @spec openspec/specs/health-site-checks/spec.md#requirement-flag-unused-two-factor-login-and-available-passkeys
		 */
		passkeyAvailableFindings: (state) =>
			state.findings.filter((f) => f.flags.includes('passkey-available')),
		/**
		 * Map of secretId -> zxcvbn score for the StrengthBadge component.
		 *
		 * @param {object} state The store state.
		 * @return {Object<string, number>}
		 */
		scoreById: (state) => {
			const out = {}
			for (const f of state.findings) {
				if (f.score !== null && f.score !== undefined) {
					out[f.id] = f.score
				}
			}
			return out
		},
	},

	actions: {
		/**
		 * Run a full health analysis over the user's vault.
		 *
		 * Fetches the owner-scoped secret list, decrypts each value in-browser,
		 * runs the engine, and (when both breach gates are on) the HIBP check.
		 * Aborts cleanly when the vault is locked.
		 *
		 * @param {object} [opts] Options.
		 * @param {string|number} [opts.stalenessThreshold] User threshold.
		 * @param {boolean} [opts.breachEnabled] Whether breach checking is active.
		 * @return {Promise<void>}
		 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
		 */
		async analyseVault(opts = {}) {
			const session = useSessionStore()
			if (session.isLocked) {
				this.reset()
				return
			}
			this.status = 'analysing'
			this.error = null
			const rows = await loadRowsOrFail(this, session)
			if (rows === null) {
				return
			}
			const breachResults = opts.breachEnabled
				? await this.runBreachChecks(rows)
				: null
			await scoreRows(this, {
				rows,
				stalenessThreshold: opts.stalenessThreshold ?? '365',
				breachResults,
				siteDirectory: await this.loadSiteDirectory(),
				copiesKnown: rows.copiesKnown === true,
			})
		},

		/**
		 * Fetch the user's secrets and decrypt their values in the browser.
		 *
		 * @param {object} session The session store (holds the CryptoKey).
		 * @return {Promise<Array<object>>} Decrypted rows.
		 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
		 * @spec openspec/changes/add-totp-secrets/specs/secrets/spec.md#requirement-client-side-totp-code-generation
		 * @spec openspec/specs/vault-duplicates/spec.md#requirement-detect-duplicates-in-the-browser
		 */
		async loadDecryptedRows(session) {
			const types = await loadedTypes()
			const excludedTypeIds = machineMaterialTypeIds(types)
			const items = await fetchScoredItems(this)
			const facts = vaultSiteFacts(
				items,
				new Map(types.filter(Boolean).map((type) => [type.id, type.name])),
			)
			const copies = await recipientCopyIds()
			const rows = []
			for (const secret of items) {
				if (!isAnalysable(secret, excludedTypeIds)) {
					continue
				}
				const row = await decryptedRow(secret, session, facts)
				if (row !== null) {
					row.copy = copies === null || copies.has(String(secret.id))
					rows.push(row)
				}
			}
			// Not a row: whether copies could be told apart (duplicate detection needs it).
			Object.defineProperty(rows, 'copiesKnown', { value: copies !== null })
			return rows
		},

		/**
		 * Fetch the site directory copy: the whole public list, the same for
		 * every user, so the request says nothing about the vault. 404 means
		 * the administrator left it off; any other failure leaves the two
		 * directory categories unavailable and the rest of the report as is.
		 *
		 * @return {Promise<{totp: Object<string,string>, passkeys: Object<string,string>}|null>}
		 * @spec openspec/specs/health-site-checks/spec.md#requirement-the-site-directory-is-fetched-whole-and-taught-nothing
		 */
		async loadSiteDirectory() {
			// The page says whether the administrator switched it on; while it
			// is off the endpoint can only answer 404, so it is not asked.
			const { directory, status } =
				loadState('keepiq', 'siteDirectoryEnabled', true) === false
					? { directory: null, status: 'off' }
					: await fetchSiteDirectory()
			this.siteDirectoryStatus = status
			return directory
		},

		/**
		 * Run the opt-in HIBP breach check over password-bearing rows.
		 *
		 * Returns a Map of value-digest -> verdict so the engine can flag without
		 * re-seeing the value. Only the 5-char prefix leaves the browser.
		 *
		 * @param {Array<object>} rows Decrypted rows.
		 * @return {Promise<Map<string, object>>}
		 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-opt-in-breach-checking-via-k-anonymity
		 */
		async runBreachChecks(rows) {
			const results = new Map()
			let anyUnavailable = false
			for (const row of rows) {
				if (!isPasswordBearing(row.value)) {
					continue
				}

				const digest = await sha256Hex(row.value)
				if (results.has(digest)) {
					continue
				}

				const verdict = await checkValue(row.value)
				if (verdict.status === 'unavailable') {
					anyUnavailable = true
				}
				results.set(digest, verdict)
			}
			this.breachStatus = anyUnavailable ? 'unavailable' : 'ready'
			return results
		},

		/**
		 * Run the analysis engine, preferring a web worker and falling back to
		 * an inline pass when the Worker API is unavailable (e.g. jsdom tests).
		 *
		 * @param {Array<object>} rows    Decrypted rows.
		 * @param {object}        options Engine options.
		 * @return {Promise<object>} The engine result.
		 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
		 */
		async runEngine(rows, options) {
			if (typeof Worker === 'undefined') {
				return {
					...(await analyse(rows, options)),
					duplicates: duplicateGroups(rows),
				}
			}
			if (!this.worker) {
				this.worker = new Worker(
					new URL('../../health/worker.js', import.meta.url),
				)
			}
			const worker = this.worker
			const requestId = Math.random().toString(36).slice(2)
			const payload = {
				requestId,
				rows,
				options: {
					stalenessThreshold: options.stalenessThreshold,
					breachResults: options.breachResults
						? Array.from(options.breachResults.entries())
						: null,
					siteDirectory: options.siteDirectory ?? null,
				},
			}
			return new Promise((resolve, reject) => {
				const onMessage = (event) => {
					if (event.data?.requestId !== requestId) {
						return
					}
					worker.removeEventListener('message', onMessage)
					if (event.data.ok) {
						resolve(event.data.result)
					} else {
						reject(
							new Error(event.data.error || 'Worker analysis failed'),
						)
					}
				}
				worker.addEventListener('message', onMessage)
				worker.postMessage(payload)
			})
		},

		/**
		 * Discard all health state and terminate the worker. Called on vault
		 * lock and session timeout so no derived signal survives a locked vault.
		 *
		 * @return {void}
		 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
		 */
		reset() {
			this.findings = []
			this.summary = null
			this.score = null
			this.duplicates = { exact: [], likely: [] }
			this.duplicatesAvailable = false
			this.status = 'idle'
			this.analysedVersions = {}
			this.breachStatus = 'off'
			this.siteDirectoryStatus = 'off'
			this.error = null
			stopWorker(this)
		},

		/**
		 * Whether a secret the last pass scored now holds another value, so its
		 * badge would show a stale score (password-health: badge updates after edit).
		 *
		 * @param {Array<object>} secrets The list rows shown.
		 * @return {boolean}
		 * @spec openspec/specs/password-health/spec.md#requirement-strength-scoring-and-badges
		 */
		valueChangedIn(secrets) {
			return (secrets || []).some((secret) => {
				const id = String(secret?.id)
				return (
					Object.hasOwn(this.analysedVersions, id)
					&& this.analysedVersions[id] !== valueVersion(secret)
				)
			})
		},

		/**
		 * Register this store's reset with the session lock lifecycle. Called
		 * once when the store is first used so locking the vault discards health
		 * state and terminates the worker.
		 *
		 * @return {void}
		 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
		 */
		registerLockReset() {
			onVaultLock(() => this.reset())
		},
	},
})
