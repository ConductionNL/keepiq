/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Passwork item to Keepiq secret (passwork-sync design D4, D6).
 *
 * | Passwork            | Keepiq                                            |
 * |---------------------|---------------------------------------------------|
 * | name, url, login    | name, url, login (other `urls` → additionalUrls)  |
 * | password            | key                                               |
 * | description         | additional field `Notes`                          |
 * | custom `totp`       | `totp`                                            |
 * | other customs       | additional fields, hidden for `password` customs  |
 * | tags                | additional field `Tags`                           |
 * | attachments         | encrypted attachments                             |
 * | folder path         | folder path below the vault's team folder         |
 *
 * The fingerprint is SHA-256 over the item's Passwork ciphertext and plain
 * fields. Passwork re-encrypts only on change, so an equal fingerprint means
 * an unchanged item. It is computed from the encrypted item and holds no
 * plaintext.
 */

import {
	membersToObject,
	RESERVED_MEMBER_NAMES,
} from '../../utils/additionalFields.js'
import { SCHEMA_MEMBER } from '../../utils/fieldSchema.js'

export const NOTES_FIELD = 'Notes'
export const TAGS_FIELD = 'Tags'

const HIDDEN = Object.freeze({ type: 'string', hidden: true })

/** The Passwork item fields the fingerprint covers, in this order. */
export const FINGERPRINT_FIELDS = Object.freeze([
	'id',
	'vaultId',
	'folderId',
	'name',
	'login',
	'url',
	'urls',
	'description',
	'tags',
	'passwordEncrypted',
	'keyEncrypted',
	'customs',
	'attachments',
])

/**
 * JSON with object keys sorted, so equal data gives equal text.
 *
 * @param {unknown} value The value.
 * @return {string} Canonical JSON.
 */
function canonicalJson(value) {
	if (Array.isArray(value)) {
		return `[${value.map(canonicalJson).join(',')}]`
	}
	if (value && typeof value === 'object') {
		const keys = Object.keys(value).sort()
		return `{${keys.map((key) => `${JSON.stringify(key)}:${canonicalJson(value[key])}`).join(',')}}`
	}
	return JSON.stringify(value ?? null)
}

/**
 * The fingerprint of an encrypted Passwork item (REQ-PWS-007).
 *
 * Fields outside {@link FINGERPRINT_FIELDS}, such as colour or favourite,
 * do not count: they do not reach Keepiq.
 *
 * @param {object} item The encrypted Passwork item.
 * @return {Promise<string>} SHA-256 hex.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-007
 */
export async function fingerprintItem(item) {
	const picked = {}
	for (const field of FINGERPRINT_FIELDS) {
		picked[field] = item?.[field] ?? null
	}
	const digest = await crypto.subtle.digest(
		'SHA-256',
		new TextEncoder().encode(canonicalJson(picked)),
	)
	return Array.from(new Uint8Array(digest), (byte) =>
		byte.toString(16).padStart(2, '0'),
	).join('')
}

/**
 * The folder path of an item below its vault, such as `Mail/Relays`.
 *
 * @param {string|null} folderId The item's `folderId`.
 * @param {Array<{id: string, parentId?: string|null, name: string}>} folders The vault's folders.
 * @return {string} The slash-separated path, '' at the vault root.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-005
 */
export function folderPath(folderId, folders) {
	const byId = new Map((folders || []).map((folder) => [folder.id, folder]))
	const segments = []
	const seen = new Set()
	let current = folderId ? byId.get(folderId) : undefined
	while (current && !seen.has(current.id)) {
		seen.add(current.id)
		segments.unshift(
			String(current.name ?? '')
				.replace(/\//g, '-')
				.trim(),
		)
		current = current.parentId ? byId.get(current.parentId) : undefined
	}
	return segments.filter((name) => name !== '').join('/')
}

/**
 * A member name that is free: not reserved, not taken. A clash gets ` (2)`,
 * ` (3)` and so on, so no Passwork field is lost or shadows another.
 *
 * @param {string} name The wanted name.
 * @param {Set<string>} taken Names already used (lower case).
 * @return {string} A free name.
 */
function freeName(name, taken) {
	const base = String(name ?? '').trim() || 'Field'
	let candidate = base
	for (let n = 2; isTaken(candidate, taken); n++) {
		candidate = `${base} (${n})`
	}
	taken.add(candidate.toLowerCase())
	return candidate
}

/**
 * Whether a member name is reserved or already used.
 *
 * @param {string} name The name.
 * @param {Set<string>} taken Names already used (lower case).
 * @return {boolean} True when it cannot be used.
 */
function isTaken(name, taken) {
	const lower = name.toLowerCase()
	return (
		taken.has(lower)
		|| RESERVED_MEMBER_NAMES.includes(lower)
		|| name === SCHEMA_MEMBER
	)
}

/**
 * Map a Passwork item and its decrypted values to Keepiq secret fields (D6).
 *
 * The result's `secret` is what `secret.createSecret` and `updateSecret`
 * take; `folderPath` is below the vault's team folder; `attachments` go
 * through `attachment.upload` under their own names.
 *
 * @param {object} item The Passwork item (plain fields).
 * @param {{password: string, customs: Array<{name: string, type: string, value: string}>}} decrypted The decrypted values (crypto.decryptItem).
 * @param {object} [context] Context.
 * @param {Array<object>} [context.folders] The vault's folders.
 * @param {Array<{id?: string, name: string, bytes: Uint8Array}>} [context.attachments] The decrypted attachments.
 * @return {{secret: object, folderPath: string, attachments: Array<object>}} The Keepiq fields.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-006
 */
export function mapItem(item, decrypted, { folders = [], attachments = [] } = {}) {
	const members = []
	const taken = new Set()
	let totp = ''

	const description =
		String(item.description ?? '').trim() === '' ? '' : String(item.description)
	if (description !== '') {
		members.push({ name: freeName(NOTES_FIELD, taken), value: description })
	}
	const tags = (Array.isArray(item.tags) ? item.tags : [])
		.map((tag) =>
			String(
				typeof tag === 'object' && tag !== null ? (tag.name ?? '') : tag,
			).trim(),
		)
		.filter((tag) => tag !== '')
	if (tags.length > 0) {
		members.push({ name: freeName(TAGS_FIELD, taken), value: tags.join(', ') })
	}

	for (const custom of decrypted.customs || []) {
		const type = String(custom.type ?? '').toLowerCase()
		if (
			type === 'totp'
			&& totp === ''
			&& String(custom.value ?? '').trim() !== ''
		) {
			totp = String(custom.value).trim()
			continue
		}
		const member = {
			name: freeName(custom.name, taken),
			value: String(custom.value ?? ''),
		}
		if (type === 'password' || type === 'totp') {
			member.schema = HIDDEN
		}
		members.push(member)
	}

	const url = String(item.url ?? '')
	const additionalUrls = (Array.isArray(item.urls) ? item.urls : [])
		.map((entry) => String(entry ?? '').trim())
		.filter(
			(entry, index, list) =>
				entry !== '' && entry !== url && list.indexOf(entry) === index,
		)

	const secret = {
		name: String(item.name ?? ''),
		url: url === '' ? null : url,
		login:
			item.login === null || item.login === undefined || item.login === ''
				? null
				: String(item.login),
		key: String(decrypted.password ?? ''),
		totp,
		additionalFields: membersToObject(members),
	}
	if (additionalUrls.length > 0) {
		secret.additionalUrls = additionalUrls
	}

	return {
		secret,
		folderPath: folderPath(item.folderId ?? null, folders),
		attachments: attachments.map((attachment) => ({
			passworkId: attachment.id ?? null,
			name: attachment.name,
			bytes: attachment.bytes,
		})),
	}
}
