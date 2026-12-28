/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The props the print sheet and its dialog share, and the props the export
 * dialogs share: what each one declares, its default, and that the one-time
 * code seed is never a printed field.
 *
 * @spec openspec/specs/secret-item-actions/spec.md#requirement-print-a-login-or-show-its-password-as-a-qr-code
 */

import { describe, expect, it } from 'vitest'
import secretPrintProps from '../../src/components/secretPrintProps.js'
import exportSourceProps from '../../src/mixins/exportSourceProps.js'

describe('secretPrintProps', () => {
	it('carries the name, address, username and password of a login, and nothing else', () => {
		expect(Object.keys(secretPrintProps)).toEqual([
			'name',
			'url',
			'login',
			'password',
		])
	})

	it('never carries the one-time code seed', () => {
		const names = Object.keys(secretPrintProps).join(' ').toLowerCase()

		expect(names).not.toMatch(/totp|otp|seed/)
	})

	it('needs the password, and leaves the other fields empty by default', () => {
		expect(secretPrintProps.password).toEqual({ type: String, required: true })
		for (const field of ['name', 'url', 'login']) {
			expect(secretPrintProps[field]).toEqual({ type: String, default: '' })
		}
	})
})

describe('exportSourceProps', () => {
	const { props } = exportSourceProps

	it('declares the open flag, the secrets, the skipped count and the folders', () => {
		expect(Object.keys(props)).toEqual(['open', 'secrets', 'skipped', 'folders'])
	})

	it('starts closed, with nothing decrypted, nothing skipped and no folders', () => {
		expect(props.open.default).toBe(false)
		expect(props.skipped.default).toBe(0)
		expect(props.secrets.default()).toEqual([])
		expect(props.folders.default()).toEqual([])
	})

	it('gives every dialog its own list, not a shared one', () => {
		expect(props.secrets.default()).not.toBe(props.secrets.default())
		expect(props.folders.default()).not.toBe(props.folders.default())
	})

	it('types the props as the dialogs read them', () => {
		expect(props.open.type).toBe(Boolean)
		expect(props.secrets.type).toBe(Array)
		expect(props.skipped.type).toBe(Number)
		expect(props.folders.type).toBe(Array)
	})
})
