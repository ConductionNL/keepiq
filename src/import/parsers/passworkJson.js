/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Passwork JSON export parser (fallback route next to passwork-sync).
 *
 * Passwork (Settings → Export, or a vault's / folder's "Export data" action)
 * writes a JSON file that keeps the vault and folder structure; attachments are
 * never in it. Passwork publishes no schema for that file, so this parser is
 * written defensively and reads the two shapes seen in the wild:
 *
 *  - flat: `{ vaults: [{ id, name, folders: [{ id, name, parentId }] }],
 *    passwords: [{ vaultName | vaultId, path: [{ id, name }], folderId,
 *    fields: { name, login, password, url, note, custom: [{ name, value, type }] },
 *    tags, attachments }] }`
 *  - nested: vaults (or folders) holding `folders` / `children` and their own
 *    `passwords` / `items`, with the password fields either inside `fields` or
 *    on the password itself.
 *
 * Mapping: the vault name is the first folder segment and the folder chain
 * follows it; name/login/password/url → the row's fields; note or description
 * → notes; a custom field of type `totp` (or a field named like a one-time
 * code) → the login's own `totp` field; tags → a `tags` additional field;
 * every other custom or unknown text field → an additional field, never
 * dropped. A password that had attachments gets a note saying they are not in
 * the export.
 *
 * All parsing is in-browser; plaintext never leaves the page (ADR-003).
 *
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */

import { attachTotp, keepAsAdditionalField } from '../loginValueFields.js'
import { joinFolderPath, makeRow, validateRow } from '../model.js'

/** The note added to a password whose attachments the export left out. */
export const ATTACHMENT_NOTE = 'attachment not included in the Passwork export'

/** Password keys that are mapped explicitly or are structure, not content. */
const KNOWN_KEYS = new Set([
	'id',
	'name',
	'title',
	'login',
	'username',
	'password',
	'cryptedPassword',
	'url',
	'note',
	'notes',
	'description',
	'custom',
	'customs',
	'customFields',
	'tags',
	'attachments',
	'fields',
	'path',
	'folderId',
	'folder',
	'vaultId',
	'vaultName',
	'vault',
	'parentId',
	'color',
	'shortcut',
	'createdAt',
	'updatedAt',
	'lastPasswordUpdate',
	'access',
	'accessCode',
	'isFavorite',
])

/** Custom-field names that hold a one-time-code seed. */
const TOTP_NAMES =
	/^(totp|otp|2fa|one[- ]?time[- ]?(code|password)|authenticator)\b/i

/**
 * Whether a value is present (neither null nor undefined).
 *
 * @param {unknown} value The value.
 * @return {boolean} True when it is set.
 */
function isSet(value) {
	return value !== null && value !== undefined
}

/**
 * Parse a Passwork JSON export into normalized rows.
 *
 * @param {object|string} input The export object or its JSON text.
 * @return {Array<object>} Normalized rows.
 * @throws {Error} When the file is not a Passwork JSON export.
 */
export function parsePassworkJson(input) {
	const data = typeof input === 'string' ? JSON.parse(input) : input
	const entries = collectEntries(data)
	if (entries === null) {
		throw new Error(
			'Not a Passwork JSON export (no vaults, folders or passwords found)',
		)
	}
	return entries.map((entry, index) => validateRow(passwordRow(entry, index + 1)))
}

/**
 * Every password in the export with the folder segments it sits under.
 *
 * @param {unknown} data The parsed export.
 * @return {Array<{password: object, segments: Array<string>}>|null} The
 *   entries, or null when the data has neither a passwords list nor vaults.
 */
function collectEntries(data) {
	if (Array.isArray(data)) {
		return walkNested(data, [])
	}
	if (!data || typeof data !== 'object') {
		return null
	}
	const nested = walkNested(listOf(data.vaults ?? data.folders), [])
	if (Array.isArray(data.passwords) || Array.isArray(data.items)) {
		const index = folderIndex(data)
		const flat = listOf(data.passwords ?? data.items).map((password) => ({
			password,
			segments: flatSegments(password, index),
		}))
		return [...flat, ...nested]
	}
	return Array.isArray(data.vaults) || Array.isArray(data.folders) ? nested : null
}

/**
 * The value as a list; none when it is not one.
 *
 * @param {unknown} value The value.
 * @return {Array} The list.
 */
function listOf(value) {
	return Array.isArray(value) ? value : []
}

/**
 * Walk nested vaults / folders and collect the passwords inside them.
 *
 * @param {Array<object>} nodes The vaults or folders at this level.
 * @param {Array<string>} parent The folder segments of the level.
 * @param {number} depth Recursion guard.
 * @return {Array<{password: object, segments: Array<string>}>} The entries.
 */
function walkNested(nodes, parent, depth = 0) {
	const out = []
	if (depth > 100) {
		return out
	}
	for (const node of nodes) {
		if (!node || typeof node !== 'object') {
			continue
		}
		const segments = node.name ? [...parent, String(node.name)] : parent
		for (const password of listOf(node.passwords ?? node.items)) {
			out.push({ password, segments })
		}
		const children = [...listOf(node.folders), ...listOf(node.children)]
		out.push(...walkNested(children, segments, depth + 1))
	}
	return out
}

/**
 * Index the vaults and their folders of a flat export by id.
 *
 * @param {object} data The export.
 * @return {{vaults: Map<string, string>, folders: Map<string, object>}} The index.
 */
function folderIndex(data) {
	const vaults = new Map()
	const folders = new Map()
	for (const vault of listOf(data.vaults)) {
		if (vault && isSet(vault.id)) {
			vaults.set(String(vault.id), String(vault.name ?? ''))
		}
		for (const folder of listOf(vault?.folders)) {
			if (folder && isSet(folder.id)) {
				folders.set(String(folder.id), folder)
			}
		}
	}
	for (const folder of listOf(data.folders)) {
		if (folder && isSet(folder.id)) {
			folders.set(String(folder.id), folder)
		}
	}
	return { vaults, folders }
}

/**
 * The folder segments of a password in a flat export: its vault, then its
 * `path` when present (root to leaf), else the parent chain of its folder.
 *
 * @param {object} password The Passwork password.
 * @param {{vaults: Map<string, string>, folders: Map<string, object>}} index The folder index.
 * @return {Array<string>} The segments.
 */
function flatSegments(password, index) {
	if (!password || typeof password !== 'object') {
		return []
	}
	const vault =
		password.vaultName ?? index.vaults.get(String(password.vaultId ?? '')) ?? ''
	const path = Array.isArray(password.path)
		? password.path.map((step) => step?.name ?? '')
		: folderChain(password.folderId, index.folders)
	return [vault, ...path]
}

/**
 * A folder's names from the root down, following parentId links.
 *
 * @param {string|null|undefined} id The folder id.
 * @param {Map<string, object>} folders The folders by id.
 * @return {Array<string>} The names.
 */
function folderChain(id, folders) {
	const chain = []
	let current = isSet(id) ? folders.get(String(id)) : undefined
	while (current && chain.length < 100) {
		chain.unshift(String(current.name ?? ''))
		current = isSet(current.parentId)
			? folders.get(String(current.parentId))
			: undefined
	}
	return chain
}

/**
 * The row of one password.
 *
 * @param {{password: object, segments: Array<string>}} entry The password and its folder.
 * @param {number} sourceRow The 1-based position in the export.
 * @return {object} The normalized row.
 */
function passwordRow(entry, sourceRow) {
	const password =
		entry.password && typeof entry.password === 'object' ? entry.password : {}
	const fields = { ...password, ...(password.fields ?? {}) }
	const row = makeRow(
		{
			name: fields.name ?? fields.title ?? '',
			url: fields.url || null,
			login: fields.login ?? fields.username ?? null,
			password: fields.password ?? null,
			folder: joinFolderPath(entry.segments),
			type: 'login',
			additionalFields: null,
		},
		sourceRow,
	)
	addNotes(row, fields)
	addCustomFields(row, customList(fields))
	addTags(row, fields.tags)
	addUnknownFields(row, fields)
	if (listOf(fields.attachments).length > 0 || fields.attachments === true) {
		appendNote(row, ATTACHMENT_NOTE)
	}
	return row
}

/**
 * Copy the note and description onto the row's notes.
 *
 * @param {object} row The row (mutated).
 * @param {object} fields The password fields.
 * @return {void}
 */
function addNotes(row, fields) {
	for (const key of ['note', 'notes', 'description']) {
		if (typeof fields[key] === 'string' && fields[key] !== '') {
			appendNote(row, fields[key])
		}
	}
}

/**
 * Append a paragraph to the row's notes.
 *
 * @param {object} row The row (mutated).
 * @param {string} text The text.
 * @return {void}
 */
function appendNote(row, text) {
	const current = row.additionalFields?.notes
	keepAsAdditionalField(row, 'notes', current ? `${current}\n\n${text}` : text)
}

/**
 * The custom fields as a list, from whichever key the export used.
 *
 * @param {object} fields The password fields.
 * @return {Array<object>} The custom fields.
 */
function customList(fields) {
	return [
		...listOf(fields.custom),
		...listOf(fields.customs),
		...listOf(fields.customFields),
	]
}

/**
 * Put the custom fields on the row: a one-time code on the login's `totp`
 * field when it is an authenticator key, everything else as an additional
 * field under its name (numbered when the name repeats).
 *
 * @param {object} row The row (mutated).
 * @param {Array<object>} custom The custom fields.
 * @return {void}
 */
function addCustomFields(row, custom) {
	for (const field of custom) {
		if (!field || !isSet(field.value) || field.value === '') {
			continue
		}
		const name = String(field.name ?? field.label ?? 'Custom field')
		const value = String(field.value)
		if (isTotp(field, name) && attachTotp(row, value) === null) {
			continue
		}
		keepAsAdditionalField(row, freeName(row, name), value)
	}
}

/**
 * Whether a custom field holds a one-time-code seed.
 *
 * @param {object} field The custom field.
 * @param {string} name Its name.
 * @return {boolean} True for a TOTP field.
 */
function isTotp(field, name) {
	return String(field.type ?? '').toLowerCase() === 'totp' || TOTP_NAMES.test(name)
}

/**
 * A field name not yet used on the row: the name, or the name with a number.
 *
 * @param {object} row The row.
 * @param {string} name The wanted name.
 * @return {string} A free name.
 */
function freeName(row, name) {
	const taken = row.additionalFields ?? {}
	if (!(name in taken)) {
		return name
	}
	let n = 2
	while (`${name} (${n})` in taken) {
		n++
	}
	return `${name} (${n})`
}

/**
 * Keep the tags as one comma-separated additional field.
 *
 * @param {object} row The row (mutated).
 * @param {unknown} tags The tags: a list of strings or of `{ name }`, or text.
 * @return {void}
 */
function addTags(row, tags) {
	const names = (Array.isArray(tags) ? tags : tags ? [tags] : [])
		.map((tag) =>
			tag && typeof tag === 'object' ? (tag.name ?? tag.title) : tag,
		)
		.filter((tag) => isSet(tag) && String(tag).trim() !== '')
		.map((tag) => String(tag).trim())
	if (names.length > 0) {
		keepAsAdditionalField(row, freeName(row, 'tags'), names.join(', '))
	}
}

/**
 * Keep every other text or number field of the password, so a field this
 * parser does not know is never dropped.
 *
 * @param {object} row The row (mutated).
 * @param {object} fields The password fields.
 * @return {void}
 */
function addUnknownFields(row, fields) {
	for (const [key, value] of Object.entries(fields)) {
		if (KNOWN_KEYS.has(key) || !isSet(value) || value === '') {
			continue
		}
		if (typeof value === 'string' || typeof value === 'number') {
			keepAsAdditionalField(row, freeName(row, key), String(value))
		}
	}
}

/** The Passwork JSON parser descriptor. */
export const passworkJsonParser = {
	id: 'passwork-json',
	label: 'Passwork (JSON export)',
	requiresPassphrase: false,
	adjustableMapping: false,
	/**
	 * Parse entry point matching the registry contract.
	 *
	 * @param {object|string} input The export text or object.
	 * @return {Promise<Array<object>>} Normalized rows.
	 */
	parse: async (input) => parsePassworkJson(input),
}
