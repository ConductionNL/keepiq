/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The sheet a login prints as: it is teleported to the end of the body, shows
 * the name and password always, the address and username only when there is
 * one, and carries the keep-it-safe note and nothing else.
 *
 * @spec openspec/specs/secret-item-actions/spec.md#requirement-print-a-login-or-show-its-password-as-a-qr-code
 */

import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import SecretPrintSheet from '../../src/components/SecretPrintSheet.vue'

let wrapper

function sheet(props) {
	wrapper = mount(SecretPrintSheet, { props })
	return document.body.querySelector('[data-testid="secret-print-sheet"]')
}

function field(testid) {
	return document.body.querySelector(`[data-testid="${testid}"]`)
}

afterEach(() => {
	wrapper?.unmount()
	wrapper = undefined
})

describe('SecretPrintSheet', () => {
	it('puts the sheet in the print-only container at the end of the body', () => {
		const root = sheet({ name: 'Guest Wi-Fi', password: 'gast-wifi-2026!' })

		expect(root).not.toBeNull()
		expect(root.classList.contains('keepiq-print-root')).toBe(true)
		expect(root.parentElement).toBe(document.body)
	})

	it('prints the name, address, username and password of a login', () => {
		sheet({
			name: 'Guest Wi-Fi',
			url: 'https://router.example',
			login: 'guest',
			password: 'gast-wifi-2026!',
		})

		expect(field('secret-print-name').textContent.trim()).toBe('Guest Wi-Fi')
		expect(field('secret-print-url').textContent.trim()).toBe(
			'https://router.example',
		)
		expect(field('secret-print-login').textContent.trim()).toBe('guest')
		expect(field('secret-print-password').textContent.trim()).toBe(
			'gast-wifi-2026!',
		)
	})

	it('leaves out the address and the username when the login has none', () => {
		sheet({ name: 'Safe code', password: '4711' })

		expect(field('secret-print-url')).toBeNull()
		expect(field('secret-print-login')).toBeNull()
		expect(field('secret-print-password').textContent.trim()).toBe('4711')
		expect(document.body.textContent).not.toContain('Address')
		expect(document.body.textContent).not.toContain('Username')
	})

	it('closes with the note to keep the sheet safe and destroy it', () => {
		const root = sheet({ name: 'Guest Wi-Fi', password: 'gast-wifi-2026!' })

		expect(
			root.querySelector('.secret-print-sheet__note').textContent.trim(),
		).toBe(
			'Printed from Keepiq. Keep this sheet somewhere safe and destroy it when it is no longer needed.',
		)
	})
})
