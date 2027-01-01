/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The incoming-shares page is manifest config (keepiq#2978): an endpoint index
 * with Accept, Decline and Open in vault as row actions, no custom view.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-bob-accepts-a-shared-login
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = manifest.pages.find((candidate) => candidate.id === 'IncomingShares')
const actions = Object.fromEntries(page.config.actions.map((action) => [action.id, action]))

describe('IncomingShares manifest page', () => {
	it('is an endpoint index, not a routed custom page', () => {
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(page.route).toBe('/incoming')
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe('/apps/keepiq/api/v1/federation/incoming')
	})

	it('lets the server decide which actions a row allows', () => {
		expect(page.config.rowActionField).toBe('actions')
	})

	it('accepts and declines through the share endpoints', () => {
		expect(actions.accept).toMatchObject({
			type: 'api-call',
			method: 'POST',
			url: '/apps/keepiq/api/v1/federation/incoming/{objectId}/accept',
		})
		expect(actions.decline).toMatchObject({
			type: 'api-call',
			method: 'POST',
			confirm: true,
			url: '/apps/keepiq/api/v1/federation/incoming/{objectId}/decline',
		})
	})

	it('opens the accepted copy through the local secret id', () => {
		expect(actions.open).toMatchObject({
			handler: 'navigate',
			route: 'SecretList',
			params: { id: '{secretId}' },
		})
	})
})
