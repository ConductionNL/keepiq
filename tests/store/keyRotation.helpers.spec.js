/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The plain helpers of the key rotation: what is carried to the contacts, what
 * a resumed migration is given, what each completion hands the server, the two
 * refusals (a session on the wrong suite, a migration that cannot be resumed)
 * and the two suite reads.
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
 */

import axios from '@nextcloud/axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
	assertResumable,
	assertSessionOnSuite,
	carriedContacts,
	migrationSuites,
	resumeCompletion,
	resumedMigration,
	rotationCompletion,
} from '../../src/store/modules/keyRotation.js'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => `/index.php${path}` }))

afterEach(() => {
	vi.clearAllMocks()
})

const ROTATION = {
	started: {
		migration: { id: 'm1', oldSuiteId: 's-old' },
		newSuite: { id: 's-new' },
		oldEncryptedPrivateKey: 'old-key',
	},
	privateKeyPem: 'PEM',
	encryptedPrivateKey: 'enc-new',
	newPassword: 'new-pw',
	oldPassword: 'old-pw',
	carryContactIds: ['c1', 'c2'],
}

const RESUME = {
	migrationId: 'm1',
	oldPassword: 'old-pw',
	oldSuite: { privateKey: 'old-enc' },
	newSuite: { certificate: 'CERT', publicKey: 'PUB' },
}

describe('key rotation helpers', () => {
	it('carries the new key material and the contacts to bring along', () => {
		expect(carriedContacts(ROTATION)).toEqual({
			migrationId: 'm1',
			oldSuiteId: 's-old',
			newPrivateKeyPem: 'PEM',
			newSuiteId: 's-new',
			newEncryptedPrivateKey: 'enc-new',
			newPassword: 'new-pw',
			carryContactIds: ['c1', 'c2'],
		})
	})

	it('carries an unknown new suite as undefined rather than failing', () => {
		const rotation = {
			...ROTATION,
			started: { ...ROTATION.started, newSuite: undefined },
		}

		expect(carriedContacts(rotation).newSuiteId).toBeUndefined()
	})

	it('completes a rotation against the old suite with the old key and password', () => {
		expect(rotationCompletion(ROTATION)).toEqual({
			suiteId: 's-old',
			encryptedPrivateKey: 'old-key',
			masterPassword: 'old-pw',
			migrationId: 'm1',
		})
	})

	it("completes a resumed migration against the migration's old suite", () => {
		expect(resumeCompletion(RESUME, { oldSuiteId: 's-old' })).toEqual({
			suiteId: 's-old',
			encryptedPrivateKey: 'old-enc',
			masterPassword: 'old-pw',
			migrationId: 'm1',
		})
	})

	it('resumes with the new certificate, or the public key when there is none', () => {
		const session = { cryptoKey: 'KEY' }

		expect(resumedMigration(RESUME, session)).toEqual({
			migrationId: 'm1',
			oldEncryptedPrivateKey: 'old-enc',
			oldPassword: 'old-pw',
			newPublicKeyPem: 'CERT',
			newPrivateKey: 'KEY',
		})
		const noCertificate = { ...RESUME, newSuite: { publicKey: 'PUB' } }
		expect(resumedMigration(noCertificate, session).newPublicKeyPem).toBe('PUB')
	})

	it('refuses a session unlocked against another suite', () => {
		expect(() =>
			assertSessionOnSuite({ suiteId: 's-old' }, { id: 's-new' }),
		).toThrow('Lock and unlock the vault')
		expect(() =>
			assertSessionOnSuite({ suiteId: 's-new' }, { id: 's-new' }),
		).not.toThrow()
	})

	it('refuses to resume without a migration or without an unlocked vault', () => {
		expect(() => assertResumable(null, { cryptoKey: 'KEY' })).toThrow(
			'There is no migration to resume',
		)
		expect(() => assertResumable({ id: 'm1' }, { cryptoKey: null })).toThrow(
			'Unlock the vault before resuming',
		)
		expect(() =>
			assertResumable({ id: 'm1' }, { cryptoKey: 'KEY' }),
		).not.toThrow()
	})

	it('reads the old and the new suite of a migration', async () => {
		axios.get.mockImplementation(async (url) => ({ data: { url } }))

		const suites = await migrationSuites({ oldSuiteId: 'a', newSuiteId: 'b' })

		expect(suites.oldSuite.url).toBe('/index.php/apps/keepiq/api/v1/suites/a')
		expect(suites.newSuite.url).toBe('/index.php/apps/keepiq/api/v1/suites/b')
	})
})
