// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2

import { describe, expect, it } from 'vitest'
import { generateSharePassphrase } from '../../src/generator/sharePassphrase.js'

const WORDS = ['appel', 'brug', 'kaars', 'duin', 'egel', 'fiets']

describe('generateSharePassphrase (keepiq-share-sender REQ-KSS-002)', () => {
	it('is four distinct words from the list and a two-digit number', () => {
		for (let run = 0; run < 50; run++) {
			const parts = generateSharePassphrase(WORDS).split(' ')
			expect(parts).toHaveLength(5)
			const [w1, w2, w3, w4, number] = parts
			for (const word of [w1, w2, w3, w4]) {
				expect(WORDS).toContain(word)
			}
			expect(new Set([w1, w2, w3, w4]).size).toBe(4)
			expect(number).toMatch(/^[1-9][0-9]$/)
		}
	})

	it('draws through the random source it is given, without repeats', () => {
		const picks = [0, 0, 0, 0, 42]
		const rand = (min, max) => {
			const value = picks.shift()
			expect(value).toBeGreaterThanOrEqual(min)
			expect(value).toBeLessThanOrEqual(max)
			return value
		}

		expect(generateSharePassphrase(WORDS, rand)).toBe('appel brug kaars duin 42')
	})

	it('ignores duplicates and empty entries, and refuses a list that is too short', () => {
		expect(() =>
			generateSharePassphrase(['appel', 'appel', 'brug', '', 'kaars']),
		).toThrow('too short')
		expect(() => generateSharePassphrase(null)).toThrow('too short')
		expect(
			generateSharePassphrase([
				'appel',
				'appel',
				'brug',
				'kaars',
				'duin',
			]).split(' '),
		).toHaveLength(5)
	})
})
