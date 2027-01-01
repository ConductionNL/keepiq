// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The public fill link of a secret request (`fillLink.js`): one absolute URL
 * on the anonymous shell, with the token as a path segment.
 *
 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-link-recovery
 */

import { afterEach, describe, expect, it, vi } from 'vitest'

const base = vi.hoisted(() => ({ root: '' }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => base.root + path }))

const { fillLinkFor } = await import('../../src/utils/fillLink.js')

afterEach(() => {
	base.root = ''
})

describe('fillLinkFor', () => {
	it('builds the absolute link on the anonymous shell with the token as a path', () => {
		expect(fillLinkFor('abc123')).toBe(
			`${window.location.origin}/apps/keepiq/public/share/request/abc123`,
		)
	})

	it('is never the retired hash form, the account-only path or the JSON endpoint', () => {
		const link = fillLinkFor('abc123')

		expect(link).not.toContain('#')
		expect(link).not.toContain('/api/v1/')
		expect(link).not.toContain('/apps/keepiq/share/request')
	})

	it('encodes a token that is not URL safe', () => {
		expect(fillLinkFor('a b/c?d')).toBe(
			`${window.location.origin}/apps/keepiq/public/share/request/a%20b%2Fc%3Fd`,
		)
	})

	it('keeps the instance sub folder once, not twice', () => {
		base.root = '/nextcloud'

		expect(fillLinkFor('t')).toBe(
			`${window.location.origin}/nextcloud/apps/keepiq/public/share/request/t`,
		)
	})

	it.each([[''], [null], [undefined]])(
		'gives an empty link without a token (%j)',
		(token) => {
			expect(fillLinkFor(token)).toBe('')
		},
	)
})
