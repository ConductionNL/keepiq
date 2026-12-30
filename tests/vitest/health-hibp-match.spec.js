/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The local half of the breach check: the hash, the suffix match and the check with an
 * injected range fetcher, including every way a failure reads as "unavailable".
 *
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-opt-in-breach-checking-via-k-anonymity
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { checkValueWith, matchSuffix, sha1Hex } from '../../src/health/hibpMatch.js'

// SHA-1 of "password" is 5BAA6 1E4C9B93F3F0682250B6CF8331B7EE68FD8.
const PREFIX = '5BAA6'
const SUFFIX = '1E4C9B93F3F0682250B6CF8331B7EE68FD8'

afterEach(() => {
	vi.unstubAllGlobals()
})

describe('hibpMatch: sha1Hex', () => {
	it('gives the 40-character uppercase hex digest', async () => {
		const hash = await sha1Hex('password')

		expect(hash).toBe(PREFIX + SUFFIX)
		expect(hash).toMatch(/^[0-9A-F]{40}$/)
	})

	it('hashes the UTF-8 bytes of a non-ASCII value', async () => {
		expect(await sha1Hex('')).toBe('DA39A3EE5E6B4B0D3255BFEF95601890AFD80709')
		expect(await sha1Hex('é')).not.toBe(await sha1Hex('e'))
	})
})

describe('hibpMatch: matchSuffix', () => {
	it('reads the count of the matching line, for either line ending', () => {
		expect(matchSuffix(`AAA:1\r\n${SUFFIX}:42\r\nBBB:3`, SUFFIX)).toBe(42)
		expect(matchSuffix(`AAA:1\n${SUFFIX}:7`, SUFFIX)).toBe(7)
	})

	it('matches the suffix whatever its case, on either side', () => {
		expect(matchSuffix(`${SUFFIX.toLowerCase()}:5`, SUFFIX)).toBe(5)
		expect(matchSuffix(`${SUFFIX}:5`, SUFFIX.toLowerCase())).toBe(5)
	})

	it('skips a line without a colon and keeps looking', () => {
		expect(matchSuffix(`garbage\n${SUFFIX}:9`, SUFFIX)).toBe(9)
	})

	it('reads a matching line whose count is not a number as 0', () => {
		expect(matchSuffix(`${SUFFIX}:many`, SUFFIX)).toBe(0)
	})

	it('does not match a different suffix or one that only starts the same', () => {
		expect(matchSuffix(`${SUFFIX}0:4`, SUFFIX)).toBe(0)
		expect(matchSuffix('AAA:1', SUFFIX)).toBe(0)
	})

	it('reads an empty or non-text body as 0', () => {
		expect(matchSuffix('', SUFFIX)).toBe(0)
		expect(matchSuffix(null, SUFFIX)).toBe(0)
		expect(matchSuffix({}, SUFFIX)).toBe(0)
	})
})

describe('hibpMatch: checkValueWith', () => {
	it('hands the fetcher only the five-character prefix', async () => {
		const fetchRange = vi.fn().mockResolvedValue(`${SUFFIX}:10`)

		const result = await checkValueWith('password', fetchRange)

		expect(fetchRange).toHaveBeenCalledTimes(1)
		expect(fetchRange).toHaveBeenCalledWith(PREFIX)
		expect(result).toEqual({ status: 'breached', count: 10 })
	})

	it('reports clean with a zero count when the suffix is not in the range', async () => {
		const result = await checkValueWith('password', async () => 'AAA:1')

		expect(result).toEqual({ status: 'clean', count: 0 })
	})

	it('reads a suffix listed with a zero count as clean', async () => {
		const result = await checkValueWith('password', async () => `${SUFFIX}:0`)

		expect(result).toEqual({ status: 'clean', count: 0 })
	})

	it('reads a fetcher that fails as unavailable, never as breached or clean', async () => {
		const result = await checkValueWith('password', async () => {
			throw new Error('offline')
		})

		expect(result).toEqual({ status: 'unavailable', count: 0 })
	})

	it('reads a fetcher that answers with something other than text as unavailable', async () => {
		expect(await checkValueWith('password', async () => null)).toEqual({
			status: 'unavailable',
			count: 0,
		})
		expect(
			await checkValueWith('password', async () => ({ data: 'x' })),
		).toEqual({ status: 'unavailable', count: 0 })
	})

	it('reads a failing hash as unavailable and never calls the fetcher', async () => {
		vi.stubGlobal('crypto', {
			subtle: { digest: vi.fn().mockRejectedValue(new Error('no crypto')) },
		})
		const fetchRange = vi.fn()

		const result = await checkValueWith('password', fetchRange)

		expect(result).toEqual({ status: 'unavailable', count: 0 })
		expect(fetchRange).not.toHaveBeenCalled()
	})
})
