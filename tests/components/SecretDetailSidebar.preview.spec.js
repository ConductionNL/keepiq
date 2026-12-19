/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The detail sidebar's site preview is opt-in: with no preview service set
 * by an administrator it has no image source (so no request leaves the
 * instance), and with one it points at the service for the login's address.
 *
 * Options-object style: the computed is called directly, because a full
 * sidebar mount drags in decryption, shares and attachments.
 *
 * @spec openspec/specs/website-addresses/spec.md#requirement-site-icons-and-previews-are-opt-in-per-instance
 */

import { loadState } from '@nextcloud/initial-state'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SecretDetailSidebar from '../../src/components/SecretDetailSidebar.vue'

vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn() }))

const previewSrc = SecretDetailSidebar.computed.previewSrc

describe('SecretDetailSidebar — site preview', () => {
	beforeEach(() => {
		vi.mocked(loadState).mockReset()
	})

	it('has no image source while no administrator set a preview service', () => {
		vi.mocked(loadState).mockReturnValue('')

		expect(
			previewSrc.call({ secret: { url: 'https://example.com/login' } }),
		).toBeNull()
	})

	it("points at the administrator's preview service for the login's address", () => {
		vi.mocked(loadState).mockReturnValue('https://p.test/shot?u={url}')

		expect(
			previewSrc.call({ secret: { url: 'https://example.com/login' } }),
		).toBe('https://p.test/shot?u=https%3A%2F%2Fexample.com%2Flogin')
	})
})
