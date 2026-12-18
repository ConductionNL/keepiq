/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The counted bulk and import strings read in the right word form: a count of
 * one takes the singular ('Delete 1 secret', '1 geheim verwijderen'), any
 * other count the plural. Before, these went through t() with one plural
 * text, so one selected secret read 'Delete 1 secrets'.
 *
 * The forms are picked the way the browser picks them: the locale's gettext
 * rule from scripts/l10n-plural-rules.js on the `_<singular>_::_<plural>_`
 * entry of l10n/<locale>.json.
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import rules from '../../scripts/l10n-plural-rules.js'

function catalogue(locale) {
	return JSON.parse(
		readFileSync(resolve(__dirname, `../../l10n/${locale}.json`), 'utf8'),
	)
}

/**
 * The text the browser shows for a count.
 *
 * @param {string} locale The locale.
 * @param {string} singular The English singular.
 * @param {string} plural The English plural.
 * @param {number} count The count.
 * @return {string} The chosen form with {count} filled in.
 */
function shown(locale, singular, plural, count) {
	const doc = catalogue(locale)
	const rule = doc.pluralForm || rules.pluralFormFor(locale)

	const index = Number(
		new Function(
			'n',
			`var plural; ${rule.replace(/nplurals=\d+;/, '')} return plural`,
		)(count),
	)
	const forms = doc.translations[rules.pluralKey(singular, plural)]
	return forms[index].replace('{count}', String(count))
}

const DELETE = ['Delete {count} secret', 'Delete {count} secrets']
const ROWS = [
	'{count} row matches an existing secret.',
	'{count} rows match an existing secret.',
]
const ATTEMPTS = [
	'Wrong password. {count} attempt left before the message is destroyed.',
	'Wrong password. {count} attempts left before the message is destroyed.',
]

describe('count nouns take their word form', () => {
	it.each([
		['en', DELETE, 1, 'Delete 1 secret'],
		['en', DELETE, 3, 'Delete 3 secrets'],
		['nl', DELETE, 1, '1 geheim verwijderen'],
		['nl', DELETE, 3, '3 geheimen verwijderen'],
		['de', DELETE, 1, '1 Geheimnis löschen'],
		['fr', DELETE, 1, 'Supprimer 1 secret'],
		['es', DELETE, 2, 'Eliminar 2 secretos'],
		['it', DELETE, 1, 'Elimina 1 segreto'],
		['en', ROWS, 1, '1 row matches an existing secret.'],
		['nl', ROWS, 1, '1 rij komt overeen met een bestaand geheim.'],
		[
			'en',
			ATTEMPTS,
			1,
			'Wrong password. 1 attempt left before the message is destroyed.',
		],
		[
			'en',
			ATTEMPTS,
			2,
			'Wrong password. 2 attempts left before the message is destroyed.',
		],
		[
			'nl',
			ATTEMPTS,
			2,
			'Verkeerd wachtwoord: nog 2 pogingen voordat het bericht wordt vernietigd.',
		],
	])('%s %j at %i reads %s', (locale, [singular, plural], count, expected) => {
		expect(shown(locale, singular, plural, count)).toBe(expected)
	})

	it('drops the old single-form keys from the English source', () => {
		const en = catalogue('en').translations
		expect(en['Delete {count} secrets']).toBeUndefined()
		expect(
			en[
				'Wrong password — {count} attempt(s) left before the message is destroyed.'
			],
		).toBeUndefined()
	})
})
