/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The naming and shape rules for a Secret's additional fields
 * (`src/utils/additionalFields.js`).
 *
 * These are shared by three call sites — the secret create dialog, the secret edit
 * dialog, and the request dialog that asks somebody ELSE to fill a member in — so
 * they are tested once, here, rather than three times through three components.
 *
 * @spec openspec/specs/secrets-write-ui/spec.md#requirement-create-a-secret-from-the-ui
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import {
	memberNameError,
	membersToObject,
	objectToMembers,
	RESERVED_MEMBER_NAMES,
} from '../../src/utils/additionalFields.js'
import { fieldValueOf } from '../../src/utils/fieldSchema.js'

describe('additional-field naming rules', () => {
	it('refuses every reserved name, with a reason', () => {
		// `key`, `login` and `url` address the Secret's own columns. A member with
		// one of those names is not a second field with the same label — it is a
		// value that gets misrouted or shadowed, so the user would store something
		// other than what they typed.
		for (const reserved of RESERVED_MEMBER_NAMES) {
			const error = memberNameError(reserved, [])
			expect(error).not.toBe('')
			expect(error.length).toBeGreaterThan(0)
		}
	})

	it('refuses a reserved name whatever its casing', () => {
		// `Key` reaches the same column as `key`, so accepting it would produce
		// exactly the misrouting the rule exists to prevent.
		expect(memberNameError('Key', [])).not.toBe('')
		expect(memberNameError('URL', [])).not.toBe('')
		expect(memberNameError('  Login  ', [])).not.toBe('')
	})

	it('refuses a duplicate, ignoring surrounding whitespace', () => {
		expect(memberNameError('client-id', ['client-id'])).not.toBe('')
		expect(memberNameError('  client-id  ', ['client-id'])).not.toBe('')
	})

	it('refuses a blank name', () => {
		expect(memberNameError('', [])).not.toBe('')
		expect(memberNameError('   ', [])).not.toBe('')
		expect(memberNameError(undefined, [])).not.toBe('')
	})

	it('accepts a name that is neither reserved nor taken', () => {
		expect(memberNameError('client-id', ['tenant'])).toBe('')
		// A name merely CONTAINING a reserved word is fine: only the whole name
		// addresses a column.
		expect(memberNameError('api-key', [])).toBe('')
		expect(memberNameError('login-hint', [])).toBe('')
	})
})

describe('additional-field shape conversion', () => {
	it('turns members into the object the store encrypts', () => {
		expect(
			membersToObject([
				{ name: 'client-id', value: 'abc' },
				{ name: 'tenant', value: 'acme' },
			]),
		).toEqual({ 'client-id': 'abc', tenant: 'acme' })
	})

	it('yields an EMPTY object for no members, never null', () => {
		// Load bearing: `{}` means "this secret has no additional fields", while
		// null means "nothing was sent", which the store reads as "leave the stored
		// blob alone" — the opposite of what removing the last member means.
		expect(membersToObject([])).toEqual({})
		expect(membersToObject()).toEqual({})
	})

	it('drops members whose name was left blank', () => {
		expect(
			membersToObject([
				{ name: '', value: 'orphan' },
				{ name: 'kept', value: '1' },
			]),
		).toEqual({ kept: '1' })
	})

	it('round-trips a decrypted blob back into an editable list', () => {
		const blob = { 'client-id': 'abc', tenant: 'acme' }
		expect(membersToObject(objectToMembers(blob))).toEqual(blob)
	})

	it('treats an unparseable blob as no members rather than guessing', () => {
		// The store hands over a string when the ciphertext did not contain JSON.
		// Inventing members from it would let an edit write a blob that silently
		// omits whatever was actually in there.
		expect(objectToMembers('not json')).toEqual([])
		expect(objectToMembers(null)).toEqual([])
		expect(objectToMembers(undefined)).toEqual([])
	})

	it('stringifies non-string member values', () => {
		expect(objectToMembers({ port: 8080, on: true })).toEqual([
			{ name: 'port', value: '8080', schema: { type: 'string' } },
			{ name: 'on', value: 'true', schema: { type: 'string' } },
		])
	})
})

/**
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-custom-fields-carry-a-schema
 */
describe('fields from a 0.3.14 test build', () => {
	const legacy = {
		'Recovery code': { value: 'abc-123', kind: 'hidden' },
		Active: { value: 'true', kind: 'boolean' },
		tenant: 'acme',
	}

	it('reads a `{ value, kind }` field as its value with the schema of its kind', () => {
		expect(objectToMembers(legacy)).toEqual([
			{
				name: 'Recovery code',
				value: 'abc-123',
				schema: { type: 'string', hidden: true },
			},
			{ name: 'Active', value: 'true', schema: { type: 'boolean' } },
			{ name: 'tenant', value: 'acme', schema: { type: 'string' } },
		])
	})

	it('saves it back under `@schema`', () => {
		expect(membersToObject(objectToMembers(legacy))).toEqual({
			'Recovery code': 'abc-123',
			Active: 'true',
			tenant: 'acme',
			'@schema': {
				'Recovery code': { type: 'string', hidden: true },
				Active: { type: 'boolean' },
			},
		})
	})

	it('lets a stored schema win over the kind', () => {
		const blob = {
			PIN: { value: '1234', kind: 'hidden' },
			'@schema': {
				PIN: { type: 'string', pattern: '^[0-9]{4}$', hidden: true },
			},
		}
		expect(objectToMembers(blob)[0].schema).toEqual({
			type: 'string',
			pattern: '^[0-9]{4}$',
			hidden: true,
		})
	})

	it('reads the text of either shape', () => {
		expect(fieldValueOf({ value: 'x', kind: 'linked' })).toBe('x')
		expect(fieldValueOf('y')).toBe('y')
		expect(fieldValueOf(undefined)).toBe('')
	})
})

/**
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-custom-fields-carry-a-schema
 */
describe('a custom field with limits', () => {
	const port = {
		name: 'Port',
		value: '5432',
		schema: { type: 'integer', minimum: 1, maximum: 65535 },
	}

	it('stores the value as text and its limits under `@schema`', () => {
		expect(membersToObject([port])).toEqual({
			Port: '5432',
			'@schema': {
				Port: { type: 'integer', minimum: 1, maximum: 65535 },
			},
		})
	})

	it('lists only the field when the blob is read back, never `@schema`', () => {
		const members = objectToMembers(membersToObject([port]))

		expect(members.map((member) => member.name)).toEqual(['Port'])
		expect(members[0].schema).toEqual(port.schema)
	})

	it('reads a blob saved without `@schema` as plain text fields', () => {
		expect(objectToMembers({ tenant: 'acme', region: 'eu' })).toEqual([
			{ name: 'tenant', value: 'acme', schema: { type: 'string' } },
			{ name: 'region', value: 'eu', schema: { type: 'string' } },
		])
	})
})

// vault-custom-fields 'An application reads a typed secret': the blob an
// application decrypts has the shape docs/additional-fields.md shows.
describe('the `@schema` entry the application documentation shows', () => {
	const doc = readFileSync(
		resolve(__dirname, '../../docs/additional-fields.md'),
		'utf8',
	)
	const section = doc.slice(doc.indexOf('## The `@schema` entry'))
	const example = JSON.parse(section.match(/```json\n([\s\S]*?)\n```/)[1])

	it('is exactly what the web app writes for those fields', () => {
		const members = objectToMembers(example)

		expect(members.map((member) => member.name)).toEqual([
			'Replicas',
			'Service account',
		])
		expect(membersToObject(members)).toEqual(example)
	})

	it('leaves the fields once an application skips `@schema`', () => {
		const fields = Object.keys(example).filter((name) => name !== '@schema')

		expect(fields).toEqual(['Replicas', 'Service account'])
		expect(Object.keys(example['@schema'])).toEqual(fields)
	})
})
