/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for src/handover/vaultItems.js: which vault secrets a handover
 * may carry, their default handover type and which of their fields staff may
 * include.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
 */

import { describe, expect, it } from 'vitest'
import {
	defaultType,
	eligibleTypes,
	fieldsOf,
	keyLabel,
	VAULT_TYPE_CHOICES,
} from '../../src/handover/vaultItems.js'

describe('eligibleTypes', () => {
	it('offers only the vault types that map onto a handover type, by type id', () => {
		const types = [
			{ id: 't1', name: 'api_key' },
			{ id: 't2', name: 'ssh_key' },
			{ id: 't3', name: 'login' },
			{ id: 't4', name: 'note' },
			{ id: 't5', name: 'client_secret' },
			{ id: 't6', name: 'password' },
		]

		expect(eligibleTypes(types)).toEqual({
			t1: ['api_key', 'client_secret'],
			t3: ['login', 'password', 'environment-login'],
			t5: ['client_secret'],
			t6: ['password'],
		})
	})

	it('answers nothing for no types, and skips a missing entry', () => {
		expect(eligibleTypes(undefined)).toEqual({})
		expect(eligibleTypes([])).toEqual({})
		expect(eligibleTypes([null, { id: 'x', name: 'certificate' }])).toEqual({})
	})

	it('hands out the mapping from VAULT_TYPE_CHOICES', () => {
		expect(Object.keys(VAULT_TYPE_CHOICES).sort()).toEqual([
			'api_key',
			'client_secret',
			'login',
			'password',
		])
	})
})

describe('defaultType', () => {
	it('sends a login without a user name as a password', () => {
		expect(
			defaultType(['login', 'password', 'environment-login'], { key: 'k' }),
		).toBe('password')
	})

	it('keeps a login with a user name as a login', () => {
		expect(
			defaultType(['login', 'password', 'environment-login'], {
				login: 'ada',
				key: 'k',
			}),
		).toBe('login')
	})

	it('takes the first choice for every other type', () => {
		expect(defaultType(['api_key', 'client_secret'], {})).toBe('api_key')
		expect(defaultType(['client_secret'], undefined)).toBe('client_secret')
	})
})

describe('keyLabel', () => {
	it('names the main value by the handover type', () => {
		expect(keyLabel('api_key')).toBe('API key')
		expect(keyLabel('client_secret')).toBe('Client secret')
		expect(keyLabel('password')).toBe('Password')
		expect(keyLabel('login')).toBe('Password')
	})
})

describe('fieldsOf', () => {
	it('lists the user name, the secret key and the URL, included by default', () => {
		const fields = fieldsOf(
			{ login: 'ada', key: 'hunter2', url: 'https://example.org' },
			'login',
		)

		expect(fields).toEqual([
			{
				name: 'login',
				label: 'User name',
				value: 'ada',
				secret: false,
				include: true,
			},
			{
				name: 'key',
				label: 'Password',
				value: 'hunter2',
				secret: true,
				include: true,
			},
			{
				name: 'url',
				label: 'URL',
				value: 'https://example.org',
				secret: false,
				include: true,
			},
		])
	})

	it('leaves the user name out when the secret goes as a password', () => {
		const names = fieldsOf({ login: 'ada', key: 'hunter2' }, 'password').map(
			(f) => f.name,
		)

		expect(names).toEqual(['key'])
	})

	it('labels the key by the handover type', () => {
		expect(fieldsOf({ key: 'abc' }, 'api_key')[0].label).toBe('API key')
		expect(fieldsOf({ key: 'abc' }, 'client_secret')[0].label).toBe(
			'Client secret',
		)
	})

	it('offers every filled additional field as a secret that is not included by default', () => {
		const fields = fieldsOf(
			{ key: 'k', additionalFields: { pin: '1234', empty: '' } },
			'login',
		)

		expect(fields.find((f) => f.name === 'extra:pin')).toEqual({
			name: 'extra:pin',
			label: 'pin',
			value: '1234',
			secret: true,
			include: false,
		})
		expect(fields.find((f) => f.name === 'extra:empty')).toBeUndefined()
	})

	it('answers an empty list for no secret', () => {
		expect(fieldsOf(undefined, 'login')).toEqual([])
		expect(fieldsOf({}, 'password')).toEqual([])
	})
})
