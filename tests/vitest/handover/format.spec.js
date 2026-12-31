/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The detail line of a handover list row says what its status needs said:
 * who revealed or confirmed it and when, that it was replaced, why it
 * expired, and why it was revoked.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
 */

import { describe, expect, it } from 'vitest'
import { day, rowDetail, when } from '../../../src/handover/format.js'

const AT = '2026-12-01T10:30:00Z'

describe('rowDetail', () => {
	it('says a sent row is not opened yet and a rotation request names the client', () => {
		expect(rowDetail({ status: 'sent' })).toBe('not opened yet')
		expect(rowDetail({ status: 'rotation_requested' })).toBe(
			'the client asked for a new one',
		)
	})

	it('names who revealed a shown row and when', () => {
		expect(
			rowDetail({ status: 'shown', revealedAt: AT, revealedByName: 'Sam' }),
		).toBe(`shown ${when(AT)} by Sam`)
		expect(rowDetail({ status: 'shown', revealedAt: AT })).toBe(
			`shown ${when(AT)} by `,
		)
	})

	it('names who confirmed a confirmed row, or says it was replaced', () => {
		expect(
			rowDetail({
				status: 'confirmed',
				confirmedAt: AT,
				confirmedByName: 'Noor',
			}),
		).toBe(`confirmed ${when(AT)} by Noor`)
		expect(
			rowDetail({
				status: 'confirmed',
				confirmedAt: AT,
				confirmedByName: 'Noor',
				replacedAt: AT,
			}),
		).toBe(`replaced on ${day(AT)}`)
	})

	it('says why an expired row expired', () => {
		expect(
			rowDetail({ status: 'expired', expireReason: 'key_unavailable' }),
		).toBe('the key could not be opened, send it again')
		expect(rowDetail({ status: 'expired' })).toBe('not opened in time')
	})

	it('gives the day and the reason of a revoked row', () => {
		expect(
			rowDetail({
				status: 'revoked',
				revokedAt: AT,
				revokeReason: 'left the project',
			}),
		).toBe(`revoked ${day(AT)}: left the project`)
		expect(rowDetail({ status: 'revoked', revokedAt: AT })).toBe(
			`revoked ${day(AT)}: `,
		)
	})

	it('gives nothing for a status it does not know', () => {
		expect(rowDetail({ status: 'unknown' })).toBe('')
	})
})
