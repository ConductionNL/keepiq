/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Which vault secrets a handover may carry, and which of their fields. The
 * vault's own types map onto the four V1 handover types (REQ-PHO-012): an
 * API key can go as an API key or a client secret, a login as a login or a
 * password; a custom type named `client_secret` or `password` maps on itself.
 * Every other vault type (SSH key, certificate, note, ...) is never offered.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
 */

import { translate as t } from '@nextcloud/l10n'
import { objectToMembers } from '../utils/additionalFields.js'

/** Vault type name => the handover types it may go as; the first is the default. */
export const VAULT_TYPE_CHOICES = {
	api_key: ['api_key', 'client_secret'],
	client_secret: ['client_secret'],
	login: ['login', 'password', 'environment-login'],
	password: ['password'],
}

/**
 * The vault types a handover may draw from, by type id.
 *
 * @param {Array<{id: string, name: string}>} types The vault's secret types.
 * @return {Record<string, string[]>} type id => handover type choices
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
 */
export function eligibleTypes(types) {
	const out = {}
	for (const type of types || []) {
		const choices = VAULT_TYPE_CHOICES[type?.name]
		if (choices) {
			out[type.id] = choices
		}
	}
	return out
}

/**
 * The default handover type of a decrypted secret: a login without a user
 * name goes as a password.
 *
 * @param {string[]} choices The handover types the vault type allows.
 * @param {object} secret The decrypted secret.
 * @return {string}
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
 */
export function defaultType(choices, secret) {
	if (
		choices.includes('login')
		&& !secret?.login
		&& choices.includes('password')
	) {
		return 'password'
	}
	return choices[0]
}

/**
 * The label of the main value for a handover type.
 *
 * @param {string} type The handover type.
 * @return {string}
 * @spec exclude Presentation-only: the client-facing field label.
 */
export function keyLabel(type) {
	switch (type) {
		case 'api_key':
			return t('keepiq', 'API key')
		case 'client_secret':
			return t('keepiq', 'Client secret')
		default:
			return t('keepiq', 'Password')
	}
}

/**
 * The fields of a decrypted secret that staff may include, each with whether
 * it is included by default and whether it is secret (looked for in the note).
 *
 * @param {object} secret The decrypted secret (key, login, url, additionalFields).
 * @param {string} type The handover type.
 * @return {Array<{name: string, label: string, value: string, secret: boolean, include: boolean}>}
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
export function fieldsOf(secret, type) {
	const fields = []
	if (secret?.login && type !== 'password') {
		fields.push({
			name: 'login',
			label: t('keepiq', 'User name'),
			value: String(secret.login),
			secret: false,
			include: true,
		})
	}
	if (secret?.key) {
		fields.push({
			name: 'key',
			label: keyLabel(type),
			value: String(secret.key),
			secret: true,
			include: true,
		})
	}
	if (secret?.url) {
		fields.push({
			name: 'url',
			label: t('keepiq', 'URL'),
			value: String(secret.url),
			secret: false,
			include: true,
		})
	}
	for (const member of objectToMembers(secret?.additionalFields)) {
		if (member.value !== '') {
			fields.push({
				name: 'extra:' + member.name,
				label: member.name,
				value: member.value,
				secret: true,
				include: false,
			})
		}
	}
	return fields
}
