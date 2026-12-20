/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Passwork vaults as team folders (passwork-json-import 2b.6b/c).
 *
 * A Passwork export keeps its vaults as the first folder segment of every
 * row. With the wizard option on, each vault's top-level folder is shared as
 * a team folder after the items are in, the members picked per vault are
 * added, and the existing team folder fan-out encrypts a copy for each of
 * them (per-recipient RSA copies, ADR-003). A failure is per vault: the items
 * stay in the importer's own folder and the summary names the vault.
 */

import { useFolderStore } from '../store/modules/folder.js'
import { useTeamFolderStore } from '../store/modules/teamFolder.js'

/** The import format whose top-level folders are Passwork vaults. */
export const PASSWORK_FORMAT = 'passwork-json'

/**
 * The vault names of a parsed Passwork export, in export order: the first
 * segment of every folder path the parser gave, empty vaults included.
 * Nothing for another format.
 *
 * @param {string|null} format The parsed format id.
 * @param {Array<object>} rows The parsed rows (may carry `folderPaths`).
 * @return {Array<string>} The vault names.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
export function passworkVaults(format, rows) {
	if (format !== PASSWORK_FORMAT || !Array.isArray(rows)) {
		return []
	}
	const paths = [
		...(Array.isArray(rows.folderPaths) ? rows.folderPaths : []),
		...rows.map((row) => row.folderPath),
	]
	const names = paths
		.filter((path) => Array.isArray(path) && path.length > 0)
		.map((path) => String(path[0]).replaceAll('/', '-').trim())
		.filter((name) => name !== '')
	return [...new Set(names)]
}

/**
 * The folder at a path of names, or undefined when one is missing.
 *
 * @param {Array<object>} folders The user's folders ({ id, name, parentId }).
 * @param {Array<string>} path The names, root first.
 * @return {object|undefined} The folder.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
export function folderAt(folders, path) {
	let parentId = null
	let folder
	for (const name of path) {
		folder = folders.find(
			(f) => f.name === name && (f.parentId ?? null) === parentId,
		)
		if (!folder) {
			return undefined
		}
		parentId = folder.id
	}
	return folder
}

/**
 * Share one vault folder as a team folder, add its members and fan out.
 *
 * @param {object} teamFolders The team folder store.
 * @param {object} folder The vault's folder.
 * @param {Array<{type: string, id: string}>} members The picked members.
 * @return {Promise<void>}
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
async function shareVault(teamFolders, folder, members) {
	const teamFolder = await teamFolders.shareFolder(folder.id)
	for (const member of members) {
		await teamFolders.addMember(teamFolder.id, member.type, member.id)
	}
	if (members.length > 0) {
		await teamFolders.runFanOut(teamFolder.id)
	}
}

/**
 * Share each vault's top-level folder as a team folder with its picked
 * members. Runs after the items are created; a vault that fails is listed
 * and the others go on.
 *
 * @param {object} source The vaults to share.
 * @param {Array<string>} source.vaults The vault names.
 * @param {Object<string, Array<{type: string, id: string}>>} source.members The members per vault name.
 * @param {string} source.rootFolder The folder the import went beneath, or ''.
 * @return {Promise<{shared: number, failed: Array<string>}>} The result.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
export async function shareVaultTeamFolders({ vaults, members, rootFolder }) {
	if (vaults.length === 0) {
		return { shared: 0, failed: [] }
	}
	const folderStore = useFolderStore()
	const teamFolders = useTeamFolderStore()
	const prefix = rootFolder !== '' ? [rootFolder] : []
	const result = { shared: 0, failed: [] }
	try {
		await folderStore.fetchFolders()
	} catch {
		return { shared: 0, failed: [...vaults] }
	}
	for (const vault of vaults) {
		const folder = folderAt(folderStore.folders || [], [...prefix, vault])
		try {
			if (!folder) {
				throw new Error('vault folder not found')
			}
			await shareVault(teamFolders, folder, members[vault] ?? [])
			result.shared += 1
		} catch {
			result.failed.push(vault)
		}
	}
	return result
}
