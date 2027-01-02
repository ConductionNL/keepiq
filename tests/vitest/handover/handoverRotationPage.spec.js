/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2027 Conduction B.V.
 *
 * The rotation request page is manifest config: every function of the old
 * RotationRequestView is a declared header action over the same endpoint.
 *
 * @spec openspec/changes/declarative-pages-g2-handover-rotation/specs/declarative-pages/spec.md
 */
import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	fs.readFileSync(
		path.resolve(__dirname, '..', '..', '..', 'src', 'manifest.json'),
		'utf8',
	),
)
const page = manifest.pages.find((entry) => entry.id === 'HandoverRotation')
const action = (id) => page.config.headerActions.find((entry) => entry.id === id)
const REQUEST = '/apps/keepiq/api/handovers/rotation-requests/@objectId'

describe('the HandoverRotation page', () => {
	it('is a detail page over the rotation request endpoint, not a custom view', () => {
		expect(page.route).toBe('/handovers/rotation/:id')
		expect(page.type).toBe('detail')
		expect(page.component).toBeUndefined()
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe('/apps/keepiq/api/handovers/rotation-requests/{id}')
	})

	it('shows the approval steps as a step progress over the endpoint\'s steps', () => {
		const chip = page.config.headerFields.find((field) => field.format === 'steps')
		expect(chip.widgetProps).toMatchObject({ stepsSource: { field: 'steps' }, currentField: 'currentStep' })
	})

	it('posts the three approval steps to their own verbs', () => {
		expect(action('skip-steps')).toMatchObject({ type: 'api-call', url: `${REQUEST}/skip`, method: 'POST', confirm: true })
		expect(action('vault-step')).toMatchObject({ type: 'api-call', url: `${REQUEST}/vault`, method: 'POST' })
		expect(action('target-step')).toMatchObject({ type: 'api-call', url: `${REQUEST}/target`, method: 'POST' })
	})

	it('asks for the tested-value statement before the target step is done', () => {
		expect(action('target-step')).toMatchObject({
			confirm: true,
			confirmMessage: 'The old value no longer works and the new one was tested',
			confirmLabel: 'Mark step 2 as done',
		})
	})

	it('shows why the client asked and why a request was declined', () => {
		const keys = page.config.headerFields.map((field) => field.key)
		expect(keys).toEqual(expect.arrayContaining(['reference', 'urgency', 'reason', 'note', 'declineReason']))
	})

	it('declines only with a reason', () => {
		expect(action('decline')).toMatchObject({
			type: 'api-call',
			url: `${REQUEST}/decline`,
			confirm: true,
			reason: { field: 'reason', required: true },
		})
	})

	it('offers the target step only after the vault step', () => {
		const conditions = action('target-step').visibleWhen.all
		expect(conditions).toContainEqual({ field: 'vaultDone', op: 'eq', value: true })
		expect(conditions).toContainEqual({ field: 'targetDone', op: 'eq', value: false })
	})

	it('treats skipped steps as done: the step actions go away and the handover opens', () => {
		// After a skip the service answers vaultDone and targetDone true, with the step dates empty.
		for (const id of ['skip-steps', 'vault-step']) {
			expect(action(id).visibleWhen.all).toContainEqual({ field: 'vaultDone', op: 'eq', value: false })
		}
		expect(action('target-step').visibleWhen.all).toContainEqual({ field: 'targetDone', op: 'eq', value: false })
		expect(action('continue-handover').visibleWhen.all).toContainEqual({ field: 'targetDone', op: 'eq', value: true })
		expect(action('continue-handover').visibleWhen.all).toContainEqual({ field: 'state', op: 'in', value: ['open', 'in_progress'] })
		const dateConditions = page.config.headerActions
			.flatMap((entry) => entry.visibleWhen?.all ?? [])
			.filter((condition) => ['stepVaultAt', 'stepTargetAt'].includes(condition.field))
		expect(dateConditions).toEqual([])
	})

	it('shows the item\'s timeline from the record\'s timeline list', () => {
		const [timeline] = page.config.band
		expect(timeline.type).toBe('timeline')
		expect(timeline.content.lists).toEqual([{ field: 'timeline', dateField: 'at', labelField: 'text' }])
	})

	it('keeps open secret, continue to handover and back reachable', () => {
		expect(action('open-secret')).toMatchObject({ type: 'navigate', route: 'SecretList', params: { id: '{secret.id}' } })
		expect(action('continue-handover')).toMatchObject({
			type: 'navigate',
			route: 'HandoverNew',
			query: { rotationRequestId: '{id}' },
		})
		expect(action('back')).toMatchObject({ type: 'navigate', route: 'Handovers' })
	})
})
