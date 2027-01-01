/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The personal activity page is a manifest index page over the audit feed
 * (keepiq#2977). Everything the old page showed stays reachable: the event
 * label, the object and the time, the empty text and the endpoint.
 *
 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { auditFormatters } from '../../src/utils/auditFormatters.js'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const manifest = JSON.parse(readFileSync(resolve(root, 'src/manifest.json'), 'utf8'))
const routes = readFileSync(resolve(root, 'appinfo/routes.php'), 'utf8')
const registry = readFileSync(resolve(root, 'src/registry.js'), 'utf8')
const page = manifest.pages.find((candidate) => candidate.id === 'PersonalActivity')

describe('the personal activity page', () => {
	it('is an index page on /my-activity, not a custom component', () => {
		expect(page.route).toBe('/my-activity')
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(registry).not.toMatch(/PersonalActivityView/)
	})

	it('reads its rows from the audit feed endpoint the route table serves', () => {
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig).toEqual({
			url: '/apps/keepiq/api/v1/audit/me',
			rowsPath: 'entries',
		})
		expect(routes).toContain("'url' => '/api/v1/audit/me'")
	})

	it('lists event, object and time read-only, with its empty text', () => {
		expect(page.config.columns.map((column) => column.key)).toEqual([
			'eventType',
			'objectName',
			'occurredAt',
		])
		expect(page.config.showAdd).toBe(false)
		expect(page.config.selectable).toBe(false)
		expect(page.config.emptyText).toBe('No activity recorded yet')
	})

	it('names a registered formatter for every column that uses one', () => {
		for (const column of page.config.columns) {
			expect(auditFormatters[column.formatter]).toBeTypeOf('function')
		}
	})
})

describe('auditFormatters', () => {
	it('shows an unknown event type as it is', () => {
		expect(auditFormatters.auditEvent('no.such.event')).toBe('no.such.event')
	})

	it('shows the object name, else the object id, else nothing', () => {
		expect(auditFormatters.auditObject('Wifi', { objectId: 'o1' })).toBe('Wifi')
		expect(auditFormatters.auditObject('', { objectId: 'o1' })).toBe('o1')
		expect(auditFormatters.auditObject(null, {})).toBe('')
	})

	it('shows the time as locale text, and nothing for none', () => {
		const iso = '2026-10-01T10:00:00+00:00'
		expect(auditFormatters.auditTime(iso)).toBe(new Date(iso).toLocaleString())
		expect(auditFormatters.auditTime(null)).toBe('')
	})
})
