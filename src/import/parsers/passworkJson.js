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
 * code) → the login's own `totp` field; a custom field of type `password`
 * → an additional field that starts masked; tags → the item's Keepiq tags;
 * every other custom or unknown text field → an additional field, never
 * dropped. The folder names are kept verbatim as path segments
 * (`row.folderPath`), so a `/` inside a vault or folder name does not split
 * it into nested folders. A password that had attachments gets a note saying they are not in
 * the export.
 *
 * All parsing is in-browser; plaintext never leaves the page (ADR-003).
 *
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */

import {
	attachTotp,
	keepAsAdditionalField,
	keepAsHiddenField,
} from '../loginValueFields.js'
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
	'folderName',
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

/** The keys a password's custom fields may sit under. */
const CUSTOM_KEYS = ['custom', 'customs', 'customFields']

/** The keys a password's notes may sit under, in the order they are joined. */
const NOTE_KEYS = ['note', 'notes', 'description']

/** How deep the folder walks go before they stop (a cycle guard). */
const MAX_DEPTH = 100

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
 * Whether a value is a non-null object.
 *
 * @param {unknown} value The value.
 * @return {boolean} True for an object.
 */
function isObject(value) {
	return Boolean(value) && typeof value === 'object'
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
 * The first of the values that is set, or the fallback.
 *
 * @param {Array<unknown>} values The candidates, in order.
 * @param {unknown} fallback The value when none is set.
 * @return {unknown} The first set value.
 */
function firstSet(values, fallback) {
	const found = values.find(isSet)
	return isSet(found) ? found : fallback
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
	const rows = entries.map((entry, index) =>
		validateRow(passwordRow(entry, index + 1)),
	)
	return withFolderPaths(rows, folderPaths(data))
}

/**
 * Hang the export's folder paths on the rows list as `folderPaths`, so the
 * commit also creates a vault or folder that holds no password. Not
 * enumerable: the list still reads as rows only.
 *
 * @param {Array<object>} rows The rows.
 * @param {Array<Array<string>>} paths The folder paths.
 * @return {Array<object>} The same rows.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
function withFolderPaths(rows, paths) {
	Object.defineProperty(rows, 'folderPaths', {
		value: paths,
		configurable: true,
		writable: true,
		enumerable: false,
	})
	return rows
}

/**
 * Every vault and folder of the export as a path of verbatim names, also
 * the empty ones.
 *
 * @param {unknown} data The parsed export.
 * @return {Array<Array<string>>} The paths, each once.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
export function folderPaths(data) {
	const paths = isFlat(data) ? flatPaths(data) : nestedPaths(topNodes(data), [])
	const unique = new Map(
		paths
			.map(verbatimSegments)
			.filter((path) => path.length > 0)
			.map((path) => [JSON.stringify(path), path]),
	)
	return [...unique.values()]
}

/**
 * Whether the export is flat: a top-level passwords list next to vaults and
 * folders that point at their parent by id.
 *
 * @param {unknown} data The parsed export.
 * @return {boolean} True for a flat export.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
function isFlat(data) {
	return (
		isObject(data)
		&& !Array.isArray(data)
		&& (Array.isArray(data.passwords) || Array.isArray(data.items))
	)
}

/**
 * The vault and folder paths of a flat export, from the ids.
 *
 * @param {object} data The export.
 * @return {Array<Array<string>>} The paths.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
function flatPaths(data) {
	const index = folderIndex(data)
	const vaultPaths = [...index.vaults.values()].map((name) => [name])
	const vaultOf = folderVaults(data)
	const folderPathsList = [...index.folders.keys()].map((id) => [
		firstSet([index.vaults.get(vaultOf.get(id))], ''),
		...folderChain(id, index.folders),
	])
	return [...vaultPaths, ...folderPathsList]
}

/**
 * The vault id of each folder in a flat export: the vault that lists it,
 * else the folder's own `vaultId`.
 *
 * @param {object} data The export.
 * @return {Map<string, string>} Vault ids by folder id.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
function folderVaults(data) {
	const map = new Map()
	listOf(data.vaults)
		.filter(hasId)
		.forEach((vault) =>
			listOf(vault.folders)
				.filter(hasId)
				.forEach((folder) => map.set(String(folder.id), String(vault.id))),
		)
	listOf(data.folders)
		.filter(hasId)
		.filter((folder) => isSet(folder.vaultId) && !map.has(String(folder.id)))
		.forEach((folder) => map.set(String(folder.id), String(folder.vaultId)))
	return map
}

/**
 * The paths of nested vaults / folders, each node's own and its children's.
 *
 * @param {Array<object>} nodes The vaults or folders at this level.
 * @param {Array<string>} parent The path of the level.
 * @return {Array<Array<string>>} The paths.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
function nestedPaths(nodes, parent) {
	if (parent.length > MAX_DEPTH) {
		return []
	}
	return nodes
		.filter((node) => isObject(node) && node.name)
		.flatMap((node) => {
			const path = [...parent, String(node.name)]
			const children = [...listOf(node.folders), ...listOf(node.children)]
			return [path, ...nestedPaths(children, path)]
		})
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
		return walkNested(topNodes(data), [])
	}
	if (!isObject(data)) {
		return null
	}
	if (!hasStructure(data)) {
		return null
	}
	return [...flatEntries(data), ...walkNested(topNodes(data), [])]
}

/**
 * Whether the export holds a passwords list or a vaults or folders list.
 *
 * @param {object} data The export.
 * @return {boolean} True when there is something to read.
 */
function hasStructure(data) {
	return ['passwords', 'items', 'vaults', 'folders'].some((key) =>
		Array.isArray(data[key]),
	)
}

/**
 * The top-level vaults, or the folders when there are no vaults.
 *
 * @param {object} data The export.
 * @return {Array<object>} The nodes.
 */
function topNodes(data) {
	const nodes = Array.isArray(data)
		? data
		: listOf(firstSet([data.vaults, data.folders], []))
	return distinctNames(nodes)
}

/**
 * The nodes with a distinct name each, in export order: a second and later
 * node with a name already used gets ` (2)`, ` (3)`, so two Passwork vaults
 * with the same name stay two folders instead of merging.
 *
 * @param {Array<unknown>} nodes The vaults or folders at one level.
 * @return {Array<unknown>} The nodes, renamed copies where a name repeats.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
function distinctNames(nodes) {
	const seen = new Map()
	return nodes.map((node) => {
		if (!isObject(node) || !isSet(node.name)) {
			return node
		}
		const name = String(node.name)
		const count = (seen.get(name) ?? 0) + 1
		seen.set(name, count)
		return count === 1 ? node : { ...node, name: `${name} (${count})` }
	})
}

/**
 * The passwords of a flat export, each with its folder segments.
 *
 * @param {object} data The export.
 * @return {Array<{password: object, segments: Array<string>}>} The entries.
 */
function flatEntries(data) {
	const index = folderIndex(data)
	return listOf(firstSet([data.passwords, data.items], [])).map((password) => ({
		password,
		segments: flatSegments(password, index),
	}))
}

/**
 * Walk nested vaults / folders and collect the passwords inside them.
 *
 * @param {Array<object>} nodes The vaults or folders at this level.
 * @param {Array<string>} parent The folder segments of the level.
 * @return {Array<{password: object, segments: Array<string>}>} The entries.
 */
function walkNested(nodes, parent) {
	if (parent.length > MAX_DEPTH) {
		return []
	}
	return nodes.filter(isObject).flatMap((node) => nodeEntries(node, parent))
}

/**
 * The passwords of one vault or folder and of everything beneath it.
 *
 * @param {object} node The vault or folder.
 * @param {Array<string>} parent The folder segments above it.
 * @return {Array<{password: object, segments: Array<string>}>} The entries.
 */
function nodeEntries(node, parent) {
	const segments = node.name ? [...parent, String(node.name)] : parent
	const own = listOf(firstSet([node.passwords, node.items], [])).map(
		(password) => ({ password, segments }),
	)
	const children = [...listOf(node.folders), ...listOf(node.children)]
	return [...own, ...walkNested(children, segments)]
}

/**
 * Index the vaults and their folders of a flat export by id.
 *
 * @param {object} data The export.
 * @return {{vaults: Map<string, string>, folders: Map<string, object>}} The index.
 */
function folderIndex(data) {
	const vaults = distinctNames(listOf(data.vaults)).filter(hasId)
	const folders = [
		...vaults.flatMap((vault) => listOf(vault.folders)),
		...listOf(data.folders),
	].filter(hasId)
	return {
		vaults: new Map(
			vaults.map((v) => [String(v.id), String(firstSet([v.name], ''))]),
		),
		folders: new Map(folders.map((f) => [String(f.id), f])),
	}
}

/**
 * Whether a vault or folder carries an id.
 *
 * @param {unknown} node The vault or folder.
 * @return {boolean} True when it has one.
 */
function hasId(node) {
	return isObject(node) && isSet(node.id)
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
	if (!isObject(password)) {
		return []
	}
	return [
		vaultName(password, index.vaults),
		...folderPath(password, index.folders),
	]
}

/**
 * The name of a password's vault: by id first, so a same-named vault keeps
 * its distinct name, else by name.
 *
 * @param {object} password The Passwork password.
 * @param {Map<string, string>} vaults The vault names by id.
 * @return {string} The name, or '' when unknown.
 */
function vaultName(password, vaults) {
	return firstSet([vaults.get(String(password.vaultId)), password.vaultName], '')
}

/**
 * A password's folder names from the root down: its `path`, else its folder's chain.
 *
 * @param {object} password The Passwork password.
 * @param {Map<string, object>} folders The folders by id.
 * @return {Array<string>} The names.
 */
function folderPath(password, folders) {
	if (Array.isArray(password.path)) {
		return password.path.map((step) =>
			isObject(step) ? String(firstSet([step.name], '')) : '',
		)
	}
	return folderChain(password.folderId, folders)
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
	let current = folders.get(String(id))
	while (current && chain.length < MAX_DEPTH) {
		chain.unshift(String(firstSet([current.name], '')))
		current = folders.get(String(current.parentId))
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
	const fields = passwordFields(entry.password)
	const row = makeRow(rowFields(fields, entry.segments), sourceRow)
	row.folderPath = verbatimSegments(entry.segments)
	addNotes(row, fields)
	addCustomFields(row, customList(fields))
	addTags(row, fields.tags)
	addUnknownFields(row, fields)
	addAttachmentNote(row, fields.attachments)
	return row
}

/**
 * A password's own keys with its `fields` block laid over them.
 *
 * @param {unknown} password The Passwork password.
 * @return {object} The fields.
 */
function passwordFields(password) {
	if (!isObject(password)) {
		return {}
	}
	return { ...password, ...(isObject(password.fields) ? password.fields : {}) }
}

/**
 * The row fields read straight off the password.
 *
 * @param {object} fields The password fields.
 * @param {Array<string>} segments The folder segments.
 * @return {object} The row fields.
 */
function rowFields(fields, segments) {
	return {
		name: firstSet([fields.name, fields.title], ''),
		url: fields.url || null,
		login: firstSet([fields.login, fields.username], null),
		password: firstSet([fields.password], null),
		folder: joinFolderPath(segments),
		type: 'login',
		additionalFields: null,
	}
}

/**
 * The folder names as path segments, trimmed and without empty ones, each
 * kept whole even when it holds a `/`.
 *
 * @param {Array<string>} segments The folder segments.
 * @return {Array<string>} The segments.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
function verbatimSegments(segments) {
	return segments.map((s) => String(s).trim()).filter((s) => s !== '')
}

/**
 * Copy the note and description onto the row's notes.
 *
 * @param {object} row The row (mutated).
 * @param {object} fields The password fields.
 * @return {void}
 */
function addNotes(row, fields) {
	NOTE_KEYS.map((key) => fields[key])
		.filter((text) => typeof text === 'string' && text !== '')
		.forEach((text) => appendNote(row, text))
}

/**
 * Note on the row that the export left its attachments out.
 *
 * @param {object} row The row (mutated).
 * @param {unknown} attachments The password's attachments.
 * @return {void}
 */
function addAttachmentNote(row, attachments) {
	if (attachments === true || listOf(attachments).length > 0) {
		appendNote(row, ATTACHMENT_NOTE)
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
	return CUSTOM_KEYS.flatMap((key) => listOf(fields[key]))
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
	custom.filter(hasValue).forEach((field) => addCustomField(row, field))
}

/**
 * Whether a custom field carries a value.
 *
 * @param {unknown} field The custom field.
 * @return {boolean} True when it has one.
 */
function hasValue(field) {
	return isObject(field) && isSet(field.value) && field.value !== ''
}

/**
 * Put one custom field on the row.
 *
 * @param {object} row The row (mutated).
 * @param {object} field The custom field.
 * @return {void}
 */
function addCustomField(row, field) {
	const name = String(firstSet([field.name, field.label], 'Custom field'))
	const value = String(field.value)
	if (isTotp(field, name) && attachTotp(row, value) === null) {
		return
	}
	if (isPasswordField(field)) {
		keepAsHiddenField(row, { name: freeName(row, name), value })
		return
	}
	keepAsAdditionalField(row, freeName(row, name), value)
}

/**
 * Whether a custom field holds a one-time-code seed.
 *
 * @param {object} field The custom field.
 * @param {string} name Its name.
 * @return {boolean} True for a TOTP field.
 */
function isTotp(field, name) {
	return (
		String(firstSet([field.type], '')).toLowerCase() === 'totp'
		|| TOTP_NAMES.test(name)
	)
}

/**
 * Whether a custom field holds a password, so it must start masked.
 *
 * @param {object} field The custom field.
 * @return {boolean} True for a password field.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */
function isPasswordField(field) {
	return String(firstSet([field.type], '')).toLowerCase() === 'password'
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
	let candidate = name
	for (let n = 2; candidate in taken; n++) {
		candidate = `${name} (${n})`
	}
	return candidate
}

/**
 * Put the tags on the row's `tags` list; the commit stores them as the
 * item's Keepiq tags.
 *
 * @param {object} row The row (mutated).
 * @param {unknown} tags The tags: a list of strings or of `{ name }`, or text.
 * @return {void}
 */
function addTags(row, tags) {
	const names = (Array.isArray(tags) ? tags : [tags])
		.map(tagName)
		.filter((tag) => tag !== '')
	if (names.length > 0) {
		row.tags = [...new Set(names)]
	}
}

/**
 * The name of one tag, trimmed; '' for none.
 *
 * @param {unknown} tag A tag: text, or `{ name }` / `{ title }`.
 * @return {string} The name.
 */
function tagName(tag) {
	const name = isObject(tag)
		? firstSet([tag.name, tag.title], '')
		: firstSet([tag], '')
	return String(name).trim()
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
	Object.entries(fields)
		.filter(([key, value]) => !KNOWN_KEYS.has(key) && isKeepable(value))
		.forEach(([key, value]) =>
			keepAsAdditionalField(row, freeName(row, key), String(value)),
		)
}

/**
 * Whether an unknown field's value is text or a number worth keeping.
 *
 * @param {unknown} value The value.
 * @return {boolean} True to keep it.
 */
function isKeepable(value) {
	return (typeof value === 'string' && value !== '') || typeof value === 'number'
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
