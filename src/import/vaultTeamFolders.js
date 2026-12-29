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

import { defineStore } from 'pinia'
import { useFolderStore } from '../store/modules/folder.js'
import { useSecretStore } from '../store/modules/secret.js'
import { useTeamFolderStore } from '../store/modules/teamFolder.js'
import { DESTINATION_EXISTING, DESTINATION_NEW, DESTINATION_NONE, destinationCollisions, proposeDestinations } from './vaultDestinations.js'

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
 * The wizard's choice: whether the vaults become team folders (on by
 * default) and the members picked per vault name. Plain metadata, no
 * secrets.
 */
export const useVaultSharingStore = defineStore('importVaultSharing', {
	state: () => ({
		/** @type {boolean} Whether each Passwork vault becomes a team folder. */
		enabled: true,
		/** @type {Object<string, Array<{type: string, id: string, label: string}>>} */
		members: {},
		/** @type {Object<string, {kind: string, teamFolderId?: string, name: string}>} Where each vault lands (keepiq#2962). */
		destinations: {},
		/** @type {boolean} Whether the importer confirmed that colliding vaults merge into one place (keepiq#2962). */
		mergeConfirmed: false,
	}),

	getters: {
		/**
		 * Whether the folders step may go on: no two vaults land in one place
		 * without the importer confirming the merge.
		 *
		 * @param {object} state The store state.
		 * @return {boolean}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		mayGoOn(state) {
			return !state.enabled || state.mergeConfirmed || destinationCollisions(state.destinations).length === 0
		},
	},

	actions: {
		/**
		 * Set the members picked for one vault.
		 *
		 * @param {string} vault The vault name.
		 * @param {Array<{type: string, id: string, label: string}>} members The members.
		 * @return {void}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		setMembers(vault, members) {
			this.members = { ...this.members, [vault]: [...members] }
		},

		/**
		 * Propose a destination for every vault by matching its name with the
		 * writable team folders, keeping a choice already made for a vault.
		 *
		 * @param {Array<string>} vaults The vault names.
		 * @param {Array<object>} teamFolders The writable team folders.
		 * @return {void}
		 */
		proposeDestinations(vaults, teamFolders) {
			this.destinations = { ...proposeDestinations(vaults, teamFolders), ...this.destinations }
		},

		/**
		 * Set where one vault lands.
		 *
		 * @param {string} vault The vault name.
		 * @param {{kind: string, teamFolderId?: string, name: string}} destination The destination.
		 * @return {void}
		 */
		setDestination(vault, destination) {
			this.destinations = { ...this.destinations, [vault]: { ...destination } }
			this.mergeConfirmed = false
		},
	},
})

/**
 * Share one vault folder as a team folder, add its members and fan out.
 *
 * @param {object} folder The vault's folder.
 * @param {Array<{type: string, id: string}>} members The picked members.
 * @return {Promise<void>}
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
async function shareVault(folder, members) {
	const teamFolders = useTeamFolderStore()
	const teamFolder = await teamFolders.shareFolder(folder.id)
	for (const member of members) {
		await teamFolders.addMember(teamFolder.id, member.type, member.id)
	}
	if (members.length > 0) {
		await teamFolders.runFanOut(teamFolder.id)
	}
}

/**
 * Whether one vault became a team folder: its folder found and shared.
 *
 * @param {object|undefined} folder The vault's folder, if it exists.
 * @param {Array<{type: string, id: string}>|undefined} members The picked members, if any.
 * @return {Promise<boolean>} Whether it was shared.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
async function sharedVault(folder, members) {
	if (!folder) {
		return false
	}
	try {
		await shareVault(folder, members ?? [])
		return true
	} catch {
		return false
	}
}

/**
 * Give a vault's folder the name the importer chose for its new team folder.
 * Nothing to do for another destination or an unchanged name.
 *
 * @param {object|undefined} folder The vault's folder, if it exists.
 * @param {{kind: string, name: string}|undefined} destination The vault's destination.
 * @return {Promise<boolean>} False only when the rename failed.
 */
async function renamedForNewTeamFolder(folder, destination) {
	const name = String(destination?.name ?? '').trim()
	if (!folder || destination?.kind !== DESTINATION_NEW || name === '' || name === folder.name) {
		return true
	}
	try {
		await useFolderStore().updateFolder(folder.id, { name })
		return true
	} catch {
		return false
	}
}

/**
 * A team folder the user owns or is a member of, with whether they own it; null when unknown.
 *
 * @param {string} teamFolderId The team folder.
 * @return {{folderId: string, owned: boolean}|null} The folder its items sit in, and ownership.
 */
function knownTeamFolder(teamFolderId) {
	const teamFolders = useTeamFolderStore()
	const owned = (teamFolders.owned ?? []).find((tf) => String(tf.id) === String(teamFolderId))
	if (owned) {
		return { folderId: owned.folderId ?? null, owned: true }
	}
	const member = (teamFolders.memberOf ?? []).find((tf) => String(tf.id) === String(teamFolderId))
	return member ? { folderId: member.folderId ?? null, owned: false } : null
}

/**
 * Move the items of a vault matched to an existing team folder into that team
 * folder (keepiq#2962). Into a team folder the user owns, the vault's
 * sub-folders move beneath the team folder's folder, each top-level item moves
 * into it, and the members get their copies through the fan-out, as the
 * ownership findings do: the contribution route refuses the owner. Into a team
 * folder the user is a member of, each item is opened, saved into the team
 * folder for its owner and every member, and only then removed from the
 * vault's own folder; a vault with sub-folders is refused there before
 * anything moves, because their items cannot follow, so it is listed as failed
 * rather than reported as moved. A failure stops the move and keeps every item
 * not yet moved.
 *
 * @param {object|undefined} folder The vault's folder, if it exists.
 * @param {{kind: string, teamFolderId?: string}} destination The vault's destination.
 * @param {Array<object>} folders The user's folders ({ id, name, parentId }).
 * @return {Promise<boolean>} False when the folder is missing or a move failed.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
async function movedIntoTeamFolder(folder, destination, folders = []) {
	if (!folder || !destination?.teamFolderId) {
		return false
	}
	try {
		const secrets = useSecretStore()
		const known = knownTeamFolder(destination.teamFolderId)
		const children = folders.filter((f) => (f.parentId ?? null) === folder.id)
		if (known?.owned !== true && children.length > 0) {
			return false
		}
		const items = (await secrets.fetchAllSecrets({ folderId: folder.id }))
			.filter((it) => it.folderId === folder.id)
		if (known?.owned === true) {
			if (!known.folderId) {
				return false
			}
			for (const child of children) {
				await useFolderStore().updateFolder(child.id, { parentId: known.folderId, move: true })
			}
			for (const item of items) {
				await secrets.updateSecret(item.id, { folderId: known.folderId })
			}
			await useTeamFolderStore().runFanOut(destination.teamFolderId)
			return true
		}
		for (const item of items) {
			const plain = await secrets.decryptSecret(item)
			await secrets.contributeSecret(destination.teamFolderId, { ...plain, folderId: known?.folderId ?? null })
			await secrets.deleteSecret(item.id)
		}
		return true
	} catch {
		return false
	}
}

/**
 * Where a vault went, for the summary: its destination kind and the team folder's name.
 *
 * @param {string} vault The vault name.
 * @param {{kind: string, name: string}|undefined} destination The vault's destination.
 * @return {{vault: string, kind: string, name: string}} The placement.
 */
function placement(vault, destination) {
	const name = String(destination?.name ?? '').trim()
	return { vault, kind: destination?.kind ?? DESTINATION_NEW, name: name === '' ? vault : name }
}

/**
 * The user's folders, freshly read; none when they cannot be read.
 *
 * @return {Promise<Array<object>>} The folders.
 */
async function currentFolders() {
	const folderStore = useFolderStore()
	try {
		await folderStore.fetchFolders()
		return folderStore.folders || []
	} catch {
		return []
	}
}

/**
 * The folder path of a vault: beneath the one-folder root when there is one.
 *
 * @param {string} rootFolder The folder the import went beneath, or ''.
 * @param {string} vault The vault name.
 * @return {Array<string>} The path of names.
 */
function vaultPath(rootFolder, vault) {
	return rootFolder !== '' ? [rootFolder, vault] : [vault]
}

/**
 * Share each vault's top-level folder as a team folder with its picked
 * members. Runs after the items are created; a vault that fails is listed
 * and the others go on.
 *
 * @param {Array<string>} vaults The vault names.
 * @param {string} rootFolder The folder the import went beneath, or ''.
 * @return {Promise<{shared: number, failed: Array<string>, kept: Array<string>, placed: Array<{vault: string, kind: string, name: string}>}>} The result; `kept` names the vaults the importer chose not to share, `placed` says per vault where it went.
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */
export async function shareVaultTeamFolders(vaults, rootFolder) {
	const sharing = useVaultSharingStore()
	const wanted = sharing.enabled ? vaults : []
	const folders = wanted.length > 0 ? await currentFolders() : []
	const result = { shared: 0, failed: [], kept: [], placed: [] }
	for (const vault of wanted) {
		const destination = sharing.destinations[vault]
		if (destination?.kind === DESTINATION_NONE) {
			result.kept.push(vault)
			result.placed.push({ vault, kind: DESTINATION_NONE, name: vault })
			continue
		}
		const folder = folderAt(folders, vaultPath(rootFolder, vault))
		const done = destination?.kind === DESTINATION_EXISTING
			? await movedIntoTeamFolder(folder, destination, folders)
			: await renamedForNewTeamFolder(folder, destination) && await sharedVault(folder, sharing.members[vault])
		if (done) {
			result.shared += 1
			result.placed.push(placement(vault, destination))
		} else {
			result.failed.push(vault)
		}
	}
	return result
}
