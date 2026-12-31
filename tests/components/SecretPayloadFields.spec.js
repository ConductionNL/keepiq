/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The value part of the create and edit secret dialogs: which fields a card
 * and an identity show and in what order, which of them are masked, the
 * non-blocking card hints, and the update event of a changed field.
 * Options-object style, like SecretDetailSidebar.clone.spec.js.
 *
 * @spec openspec/specs/card-identity-items/spec.md#requirement-payment-card-and-identity-system-types
 */

import { describe, expect, it, vi } from 'vitest'
import SecretPayloadFields from '../../src/components/SecretPayloadFields.vue'

const { computed, methods } = SecretPayloadFields

function component(props = {}) {
	const ctx = {
		isCard: false,
		card: {},
		identity: {},
		$emit: vi.fn(),
		...props,
	}
	for (const [name, fn] of Object.entries(methods)) {
		ctx[name] = fn.bind(ctx)
	}
	for (const name of Object.keys(computed)) {
		Object.defineProperty(ctx, name, {
			get: () => computed[name].call(ctx),
			configurable: true,
		})
	}
	return ctx
}

describe('SecretPayloadFields fields', () => {
	it('lists the card fields in form order, with their test ids and which are masked', () => {
		const fields = component({ isCard: true }).fields

		expect(fields.map((f) => f.key)).toEqual([
			'number',
			'expiry',
			'cvv',
			'pin',
			'cardholder',
		])
		expect(fields.map((f) => f.testid)).toEqual([
			'card-number',
			'card-expiry',
			'card-cvv',
			'card-pin',
			'card-cardholder',
		])
		expect(fields.filter((f) => f.secret).map((f) => f.key)).toEqual([
			'number',
			'cvv',
			'pin',
		])
	})

	it('lists the identity fields in form order, with kebab-case test ids', () => {
		const fields = component({ isCard: false }).fields

		expect(fields.map((f) => f.testid)).toEqual([
			'identity-first-name',
			'identity-last-name',
			'identity-address',
			'identity-phone',
			'identity-email',
			'identity-bsn',
		])
		expect(fields.filter((f) => f.secret).map((f) => f.key)).toEqual(['bsn'])
	})

	it('edits the card for a card and the identity for an identity', () => {
		const card = { number: '4111111111111111' }
		const identity = { firstName: 'Bram' }

		expect(component({ isCard: true, card, identity }).payload).toBe(card)
		expect(component({ isCard: false, card, identity }).payload).toBe(identity)
	})
})

describe('SecretPayloadFields setField', () => {
	it('emits the card with only the changed field replaced', () => {
		const card = { number: '4111111111111111', cvv: '123' }
		const ctx = component({ isCard: true, card })

		ctx.setField('cvv', '999')

		expect(ctx.$emit).toHaveBeenCalledWith('update:card', {
			number: '4111111111111111',
			cvv: '999',
		})
		expect(card.cvv).toBe('123')
	})

	it('emits the identity for an identity', () => {
		const identity = { firstName: 'Bram', lastName: 'Koster' }
		const ctx = component({ isCard: false, identity })

		ctx.setField('lastName', 'de Vries')

		expect(ctx.$emit).toHaveBeenCalledWith('update:identity', {
			firstName: 'Bram',
			lastName: 'de Vries',
		})
	})
})

describe('SecretPayloadFields hints', () => {
	it('gives no hints for an identity', () => {
		expect(component({ isCard: false }).hints).toEqual({})
	})

	it('gives no hint for a card number and code that fit', () => {
		const ctx = component({
			isCard: true,
			card: { number: '4111111111111111', cvv: '123' },
		})

		expect(ctx.hints).toEqual({ number: '', cvv: '' })
	})

	it('says a number that fails the checksum is not blocked from saving', () => {
		const ctx = component({
			isCard: true,
			card: { number: '4111111111111112', cvv: '123' },
		})

		expect(ctx.hints.number).toBe(
			'This number does not pass the card checksum. Double-check it (saving is not blocked).',
		)
	})

	it('names the brand and the digits when the security code has the wrong size', () => {
		const ctx = component({
			isCard: true,
			card: { number: '4111111111111111', cvv: '12345' },
		})

		expect(ctx.hints.cvv).toMatch(/digit/)
		expect(ctx.hints.cvv).toMatch(/Saving is not blocked\./)
		expect(ctx.hints.cvv).not.toContain('{')
	})
})

describe('SecretPayloadFields numberHintText', () => {
	it('names the brand when its numbers do not have this length', () => {
		const text = component().numberHintText({ code: 'length', brand: 'Visa' })

		expect(text).toBe(
			'Visa does not issue card numbers of this length. Saving is not blocked.',
		)
	})

	it('says card numbers have 12 to 19 digits when the brand is unknown', () => {
		const text = component().numberHintText({ code: 'lengthUnknown' })

		expect(text).toBe(
			'Card numbers have 12 to 19 digits. Saving is not blocked.',
		)
	})
})
