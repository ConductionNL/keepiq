/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Where each Passwork vault lands (keepiq#2962): an existing team folder the
 * importer can write to, a new team folder with a name, or no team folder
 * (the vault stays a folder in the importer's own vault). On load a vault is
 * matched one to one by name with the writable team folders; a vault without
 * a match proposes a new team folder with the vault's name.
 */

/** A vault matched to a team folder that already exists. */
export const DESTINATION_EXISTING = 'existing'
/** A vault that becomes a new team folder. */
export const DESTINATION_NEW = 'new'
/** A vault that is not shared. */
export const DESTINATION_NONE = 'none'

/**
 * The display name of a team folder row.
 *
 * @param {object} teamFolder A team folder row of the team folder store.
 * @return {string} Its name, trimmed; '' when it has none.
 */
export function teamFolderName(teamFolder) {
	return String(teamFolder?.name ?? teamFolder?.folderName ?? '').trim()
}

/**
 * The team folders an importer can write into: the ones they own, and the
 * ones shared to them with the write or manage grade.
 *
 * @param {Array<object>} owned Team folders the user owns.
 * @param {Array<object>} memberOf Team folders shared to the user.
 * @return {Array<object>} The writable team folders.
 */
export function writableTeamFolders(owned, memberOf) {
	const shared = (memberOf ?? []).filter((tf) => tf.grade === 'write' || tf.grade === 'manage')
	return [...(owned ?? []), ...shared]
}

/**
 * The comparison form of a name: trimmed and case-folded.
 *
 * @param {string} name A name.
 * @return {string} The key.
 */
function nameKey(name) {
	return String(name ?? '').trim().toLocaleLowerCase()
}

/**
 * The proposed destination per vault: the writable team folder with the same
 * name when exactly one has it, else a new team folder named after the vault.
 *
 * @param {Array<string>} vaults The vault names, in export order.
 * @param {Array<object>} teamFolders The writable team folders.
 * @return {Object<string, {kind: string, teamFolderId?: string, name: string}>} The destinations by vault name.
 */
export function proposeDestinations(vaults, teamFolders) {
	const byName = new Map()
	for (const tf of teamFolders ?? []) {
		const key = nameKey(teamFolderName(tf))
		if (key !== '') {
			byName.set(key, byName.has(key) ? null : tf)
		}
	}
	const destinations = {}
	for (const vault of vaults ?? []) {
		const match = byName.get(nameKey(vault))
		destinations[vault] = match
			? { kind: DESTINATION_EXISTING, teamFolderId: String(match.id), name: teamFolderName(match) }
			: { kind: DESTINATION_NEW, name: vault }
	}
	return destinations
}

/**
 * The place a destination points at, or null when it shares nothing.
 *
 * @param {{kind: string, teamFolderId?: string, name: string}} destination A destination.
 * @return {string|null} A key that two colliding destinations share.
 */
function placeOf(destination) {
	if (destination?.kind === DESTINATION_EXISTING) {
		return `existing:${destination.teamFolderId}`
	}
	if (destination?.kind === DESTINATION_NEW) {
		return `new:${nameKey(destination.name)}`
	}
	return null
}

/**
 * The groups of vaults that would land in one place: two or more pointing at
 * the same existing team folder, or new ones with the same name.
 *
 * @param {Object<string, {kind: string, teamFolderId?: string, name: string}>} destinations By vault name.
 * @return {Array<Array<string>>} Each group's vault names, in the order given.
 */
export function destinationCollisions(destinations) {
	const groups = new Map()
	for (const [vault, destination] of Object.entries(destinations ?? {})) {
		const place = placeOf(destination)
		if (place !== null) {
			groups.set(place, [...(groups.get(place) ?? []), vault])
		}
	}
	return [...groups.values()].filter((group) => group.length > 1)
}

/**
 * The number of passwords per vault: rows counted by the first segment of
 * their folder path, named the way passworkVaults names them.
 *
 * @param {Array<object>} rows The parsed rows.
 * @return {Object<string, number>} The counts by vault name.
 */
export function vaultPasswordCounts(rows) {
	const counts = {}
	for (const row of Array.isArray(rows) ? rows : []) {
		const path = row?.folderPath
		if (!Array.isArray(path) || path.length === 0) {
			continue
		}
		const vault = String(path[0]).replaceAll('/', '-').trim()
		if (vault !== '') {
			counts[vault] = (counts[vault] ?? 0) + 1
		}
	}
	return counts
}

/**
 * The choices for one vault's destination: every writable team folder, a new
 * team folder with the vault's name, and not sharing the vault.
 *
 * @param {string} vault The vault name.
 * @param {Array<object>} teamFolders The writable team folders.
 * @param {function(string, string, object=): string} translate The translator, t('keepiq', ...) shaped.
 * @return {Array<{key: string, label: string, destination: object}>} The options.
 */
export function destinationOptions(vault, teamFolders, translate) {
	const existing = (teamFolders ?? []).map((tf) => ({
		key: `existing:${tf.id}`,
		label: translate('keepiq', 'Existing: {name}', { name: teamFolderName(tf) }),
		destination: { kind: DESTINATION_EXISTING, teamFolderId: String(tf.id), name: teamFolderName(tf) },
	}))
	return [
		...existing,
		{
			key: 'new',
			label: translate('keepiq', 'New: {name}', { name: vault }),
			destination: { kind: DESTINATION_NEW, name: vault },
		},
		{
			key: 'none',
			label: translate('keepiq', 'Do not share (stays in my vault)'),
			destination: { kind: DESTINATION_NONE, name: vault },
		},
	]
}

/**
 * The option key of a destination, to select it in the list.
 *
 * @param {{kind: string, teamFolderId?: string}|undefined} destination A destination.
 * @return {string} The key.
 */
export function destinationKey(destination) {
	if (destination?.kind === DESTINATION_EXISTING) {
		return `existing:${destination.teamFolderId}`
	}
	return destination?.kind === DESTINATION_NONE ? 'none' : 'new'
}
