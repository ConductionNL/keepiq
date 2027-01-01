/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * keepiq#2962: each Passwork vault is matched to a writable team folder by
 * name, proposes a new one otherwise, and two vaults landing in one place are
 * reported as a collision.
 */

import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import {
	DESTINATION_EXISTING,
	DESTINATION_NEW,
	DESTINATION_NONE,
	destinationCollisions,
	destinationKey,
	destinationOptions,
	proposeDestinations,
	vaultPasswordCounts,
	writableTeamFolders,
} from '../../src/import/vaultDestinations.js'
import { useVaultSharingStore } from '../../src/import/vaultTeamFolders.js'

describe('writableTeamFolders', () => {
	it('keeps owned team folders and shared ones with the write or manage grade', () => {
		const owned = [{ id: 'o1', name: 'Mine' }]
		const memberOf = [
			{ id: 'r1', name: 'Read', grade: 'read' },
			{ id: 'w1', name: 'Write', grade: 'write' },
			{ id: 'm1', name: 'Manage', grade: 'manage' },
		]
		expect(writableTeamFolders(owned, memberOf).map((tf) => tf.id)).toEqual([
			'o1',
			'w1',
			'm1',
		])
	})
})

describe('proposeDestinations', () => {
	it('matches a vault to the team folder of the same name and proposes a new one otherwise', () => {
		const destinations = proposeDestinations(
			['Algemeen', 'Backoffice'],
			[{ id: 7, name: 'Algemeen' }],
		)

		expect(destinations.Algemeen).toEqual({
			kind: DESTINATION_EXISTING,
			teamFolderId: '7',
			name: 'Algemeen',
		})
		expect(destinations.Backoffice).toEqual({
			kind: DESTINATION_NEW,
			name: 'Backoffice',
		})
	})

	it('ignores case and surrounding spaces when matching', () => {
		const destinations = proposeDestinations(
			['algemeen'],
			[{ id: 'a', name: ' Algemeen ' }],
		)

		expect(destinations.algemeen).toEqual({
			kind: DESTINATION_EXISTING,
			teamFolderId: 'a',
			name: 'Algemeen',
		})
	})

	it('proposes a new team folder when two team folders share the name', () => {
		const destinations = proposeDestinations(
			['Ops'],
			[
				{ id: 'a', name: 'Ops' },
				{ id: 'b', name: 'ops' },
			],
		)

		expect(destinations.Ops).toEqual({ kind: DESTINATION_NEW, name: 'Ops' })
	})
})

describe('destinationCollisions', () => {
	it('reports vaults that point at the same existing team folder', () => {
		const collisions = destinationCollisions({
			A: { kind: DESTINATION_EXISTING, teamFolderId: '1', name: 'X' },
			B: { kind: DESTINATION_EXISTING, teamFolderId: '1', name: 'X' },
			C: { kind: DESTINATION_EXISTING, teamFolderId: '2', name: 'Y' },
		})

		expect(collisions).toEqual([['A', 'B']])
	})

	it('reports new team folders with the same name, ignoring case', () => {
		const collisions = destinationCollisions({
			A: { kind: DESTINATION_NEW, name: 'Shared' },
			B: { kind: DESTINATION_NEW, name: 'shared ' },
		})

		expect(collisions).toEqual([['A', 'B']])
	})

	it('never reports vaults that are not shared', () => {
		const collisions = destinationCollisions({
			A: { kind: DESTINATION_NONE, name: 'A' },
			B: { kind: DESTINATION_NONE, name: 'A' },
		})

		expect(collisions).toEqual([])
	})
})

describe('the vault sharing store', () => {
	it('proposes destinations on load and keeps a choice the importer made', () => {
		setActivePinia(createPinia())
		const sharing = useVaultSharingStore()
		sharing.setDestination('Algemeen', {
			kind: DESTINATION_NONE,
			name: 'Algemeen',
		})

		sharing.proposeDestinations(
			['Algemeen', 'Backoffice'],
			[{ id: 'a', name: 'Algemeen' }],
		)

		expect(sharing.destinations.Algemeen).toEqual({
			kind: DESTINATION_NONE,
			name: 'Algemeen',
		})
		expect(sharing.destinations.Backoffice).toEqual({
			kind: DESTINATION_NEW,
			name: 'Backoffice',
		})
	})
})

describe('vaultPasswordCounts', () => {
	it('counts the rows of each vault by the first folder segment', () => {
		const rows = [
			{ folderPath: ['Algemeen'] },
			{ folderPath: ['Algemeen', 'Mail'] },
			{ folderPath: ['Backoffice'] },
			{ folderPath: [] },
			{},
		]

		expect(vaultPasswordCounts(rows)).toEqual({ Algemeen: 2, Backoffice: 1 })
	})
})

describe('destinationOptions', () => {
	const translate = (_app, text, vars = {}) =>
		text.replace(/\{(\w+)\}/g, (_m, key) => vars[key] ?? '')

	it('asks for the named labels unescaped, so a name keeps its ampersand', () => {
		const calls = []
		const escaping = (_app, text, vars = {}, _count, options) => {
			calls.push(options)
			const value = (key) =>
				options?.escape === false
					? vars[key]
					: String(vars[key]).replace(/&/g, '&amp;')
			return text.replace(/\{(\w+)\}/g, (_m, key) => value(key))
		}

		const options = destinationOptions('R&D', {
			teamFolders: [{ id: 'a', name: 'Demos & test' }],
			translate: escaping,
		})

		expect(options.map((option) => option.label).slice(0, 2)).toEqual([
			'Existing: Demos & test',
			'New: R&D',
		])
	})

	it('offers every writable team folder, a new one named after the vault and not sharing', () => {
		const options = destinationOptions('Backoffice', {
			teamFolders: [{ id: 'a', name: 'Algemeen' }],
			translate,
		})

		expect(options.map((option) => option.label)).toEqual([
			'Existing: Algemeen',
			'New: Backoffice',
			'Do not share (stays in my vault)',
		])
		expect(options.map((option) => option.key)).toEqual([
			'existing:a',
			'new',
			'none',
		])
		expect(destinationKey(options[0].destination)).toBe('existing:a')
		expect(destinationKey({ kind: DESTINATION_NEW, name: 'Other name' })).toBe(
			'new',
		)
		expect(destinationKey(options[2].destination)).toBe('none')
	})
})
