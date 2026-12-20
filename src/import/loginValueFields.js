/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * A one-time code and passkeys found next to a login in an import file go on
 * that login's own `totp` and `passkeys` fields (keepiq#1327), in the
 * plaintext shape the secret holds them: the seed as an entered key is
 * stored (authenticatorKey.js), the passkeys as a JSON array of canonical
 * credentials (loginPasskeys.js). A row without either has no such
 * property, so the commit sends nothing for it.
 *
 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-import-and-export-keep-a-logins-code-and-passkeys-on-it
 */

import { passkeyEntries } from '../passkey/loginPasskeys.js'
import {
	authenticatorKeyError,
	normaliseAuthenticatorKey,
} from '../totp/authenticatorKey.js'
import { SCHEMA_MEMBER } from '../utils/fieldSchema.js'

/** Why a second seed for the same login is not imported. */
export const SECOND_TOTP_REASON =
	'A second, different one-time code; only the first is imported'

/** Why a second passkey with a known credential id is not imported. */
export const SECOND_PASSKEY_REASON =
	'A second, different passkey with the same credential id and RP id; only the first is imported'

/**
 * Put a seed on a row's `totp` field when it is an authenticator key the code
 * generator reads (an `otpauth://totp/` link or a base32 secret), normalised
 * as the create dialog stores an entered key. The first seed wins.
 *
 * @param {object} row The normalized row (mutated).
 * @param {string|null|undefined} seed The seed from the source.
 * @return {string|null} null when the seed is on the row (or there is none);
 *   otherwise why not: it is not an authenticator key, or the row already
 *   holds a different one.
 */
export function attachTotp(row, seed) {
	if (String(seed ?? '').trim() === '') {
		return null
	}
	const error = authenticatorKeyError(seed)
	if (error !== '') {
		return error
	}
	return placeTotp(row, normaliseAuthenticatorKey(seed))
}

/**
 * Put a normalised key on a row that holds none yet.
 *
 * @param {object} row The normalized row (mutated).
 * @param {string} key The normalised authenticator key.
 * @return {string|null} null when the key is on the row; why not when the row holds a different one.
 */
function placeTotp(row, key) {
	if (typeof row.totp !== 'string' || row.totp === '') {
		row.totp = key
		return null
	}
	return row.totp === key ? null : SECOND_TOTP_REASON
}

/**
 * Keep a source value that did not go on a value field as an additional
 * field of the row, so nothing is lost.
 *
 * @param {object} row The normalized row (mutated).
 * @param {string} key The additional field's name.
 * @param {string} value Its value.
 * @return {object} The row.
 */
export function keepAsAdditionalField(row, key, value) {
	const fields =
		row.additionalFields && typeof row.additionalFields === 'object'
			? row.additionalFields
			: {}
	row.additionalFields = { ...fields, [key]: value }
	return row
}

/**
 * Add canonical passkey credentials to a row's `passkeys` field. A credential
 * whose credential id, RP id and private key match one already there is the
 * same passkey and is folded in; one with the same credential id and RP id
 * but another private key is not added.
 *
 * @param {object} row The normalized row (mutated).
 * @param {Array<object>} credentials Canonical credentials (passkey.js).
 * @return {Array<object>} The credentials not added because they clash.
 */
export function attachPasskeys(row, credentials) {
	const list = passkeyEntries(row.passkeys ?? '').map(
		({ credential }) => credential,
	)
	const clashes = credentials.filter((credential) => !addPasskey(list, credential))
	if (list.length > 0) {
		row.passkeys = JSON.stringify(list)
	}
	return clashes
}

/**
 * Add a credential to the list unless one with its credential id and RP id
 * is there: the same private key folds into it, another one clashes.
 *
 * @param {Array<object>} list The row's credentials (mutated).
 * @param {object} credential The credential to add.
 * @return {boolean} False when the credential clashes with one already there.
 */
function addPasskey(list, credential) {
	const known = list.find(
		(entry) =>
			entry.credentialId === credential.credentialId
			&& entry.rpId === credential.rpId,
	)
	if (!known) {
		list.push(credential)
		return true
	}
	return known.privateKey === credential.privateKey
}

/**
 * Keep a source value as an additional field that starts masked: the field's
 * `@schema` entry gets Keepiq's `hidden` switch, so the detail view shows it
 * behind reveal and copy like a password (keepiq-passwork-import-fixes D1).
 *
 * @param {object} row The normalized row (mutated).
 * @param {{name: string, value: string}} field The field name and value.
 * @return {object} The same row.
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-any-custom-field-can-be-hidden
 */
export function keepAsHiddenField(row, { name, value }) {
	keepAsAdditionalField(row, name, value)
	const schemas = row.additionalFields[SCHEMA_MEMBER]
	row.additionalFields[SCHEMA_MEMBER] = {
		...(schemas && typeof schemas === 'object' ? schemas : {}),
		[name]: { type: 'string', hidden: true },
	}
	return row
}
