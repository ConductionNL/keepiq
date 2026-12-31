/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The admin's CA card on the vault overview. The card is declared in
 * src/manifest.json: what it reads, when it shows, when it warns and where it
 * leads are manifest fields, so this spec reads the real page and checks them.
 * The ca_health block itself (admin only, its translated statusLabel) is
 * asserted by tests/Unit/Service/DashboardSummaryCaHealthTest.php.
 *
 * @spec openspec/specs/dashboard/spec.md#scenario-ca-healthy
 * @spec openspec/specs/dashboard/spec.md#scenario-ca-action-required
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	fs.readFileSync(
		path.resolve(__dirname, '..', '..', 'src', 'manifest.json'),
		'utf8',
	),
)
const dashboard = manifest.pages.find((page) => page.type === 'dashboard')
const card = dashboard.config.widgets.find((widget) => widget.id === 'kpi-ca-health')

describe('the CA card on the dashboard', () => {
	it('reads the summary and names the CA status with the intermediate expiry', () => {
		expect(card.type).toBe('stat')
		expect(card.content.endpointSource.url).toBe(
			'/apps/keepiq/api/dashboard/summary',
		)
		expect(card.content.display).toBe('countdown')
		expect(card.content.valueField).toBe('ca_health.intermediateExpiresAt')
		expect(card.content.caption).toBe('{ca_health.statusLabel}')
	})

	it('warns from the day the CA reports the intermediate as expiring soon', () => {
		// The CA says expiring_soon below 30 days left; the countdown warns at 29 or fewer, inclusive.
		expect(card.content.countdown).toEqual({ unit: 'days', warnAt: 29 })
	})

	it('links to the admin settings, where the CA is managed', () => {
		expect(card.content.link).toBe('/index.php/settings/admin/keepiq')
	})

	it('appears only when the summary carries a CA block, which it does for an admin only', () => {
		expect(card.visibleWhen).toEqual({
			endpoint: '/apps/keepiq/api/dashboard/summary',
			field: 'ca_health.status',
			op: 'notEmpty',
		})
		const placed = (dashboard.config.layout ?? []).some(
			(cell) => cell.widgetId === 'kpi-ca-health',
		)
		expect(placed).toBe(true)
	})
})
