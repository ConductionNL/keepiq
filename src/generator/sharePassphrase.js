// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2

import { randomInt } from './generator.js'

/**
 * How many words a link share's passphrase has.
 */
export const SHARE_PASSPHRASE_WORDS = 4

/**
 * The distinct, non-empty strings of a word list.
 *
 * @param {unknown} words The word list as served; anything but an array counts as empty.
 * @return {string[]} The usable words, each once, in their first order.
 */
function distinctWords(words) {
	const list = Array.isArray(words) ? words : []
	return [
		...new Set(list.filter((word) => typeof word === 'string' && word !== '')),
	]
}

/**
 * The passphrase a staff member reads out to a client: four words from the
 * configured list (`GET /api/v1/link-share-defaults`, `passphraseWords`)
 * and a number from 10 to 99, joined by spaces so it is easy to say and
 * to type. Words are drawn uniformly and without repeats.
 *
 * @param {string[]} words The word list the server serves; at least four distinct words.
 * @param {(min: number, max: number) => number} [rand] Random-integer source (tests only).
 * @return {string} For example `appel brug kaars duin 42`.
 * @throws {Error} When the list holds fewer than four distinct words.
 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
 */
export function generateSharePassphrase(words, rand = randomInt) {
	const pool = distinctWords(words)
	if (pool.length < SHARE_PASSPHRASE_WORDS) {
		throw new Error('The passphrase word list is too short')
	}

	const chosen = []
	for (let i = 0; i < SHARE_PASSPHRASE_WORDS; i++) {
		const index = rand(0, pool.length - 1)
		chosen.push(pool[index])
		pool.splice(index, 1)
	}

	return [...chosen, String(rand(10, 99))].join(' ')
}
