/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The share dialog lists a secret's link shares and revokes one: the
 * delete goes to that share only, and its row leaves the list while the
 * other share stays.
 *
 * @spec openspec/specs/secrets-write-ui/spec.md#scenario-revoke-a-link-share
 */

import axios from '@nextcloud/axios'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SecretShareDialog from '../../src/dialogs/SecretShareDialog.vue'

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => fallback,
}))

const flush = () => new Promise((resolve) => setTimeout(resolve, 20))

const SHARES = [
	{ id: 'l1', usageCount: 1, usageLimit: 3, expiresAt: null },
	{ id: 'l2', usageCount: 0, usageLimit: 1, expiresAt: null },
]

const stubs = {
	NcButton: {
		emits: ['click'],
		template:
			'<button v-bind="$attrs" @click="$emit(\'click\')"><slot /></button>',
	},
	NcTextField: { template: '<input />' },
	NcNoteCard: { template: '<div v-bind="$attrs"><slot /></div>' },
	NcDialog: { template: '<div><slot /><slot name="actions" /></div>' },
	NcSelect: { template: '<div />' },
	NcLoadingIcon: { template: '<span />' },
	FederatedShareForm: { template: '<div />' },
}

/**
 * Mount the dialog for a secret that has the two link shares.
 *
 * @return {Promise<object>}
 */
async function dialog() {
	vi.spyOn(axios, 'get').mockImplementation(async (url) => ({
		data: url.includes('/link-shares')
			? SHARES.map((share) => ({ ...share }))
			: url.includes('/federation/status')
				? { outbound: false }
				: [],
	}))
	const wrapper = mount(SecretShareDialog, {
		props: { secretId: 'src' },
		global: { stubs },
	})
	await flush()
	return wrapper
}

/**
 * The revoke buttons, one per listed link share.
 *
 * @param {object} wrapper The mounted dialog.
 * @return {Array<object>}
 */
function revokeButtons(wrapper) {
	return wrapper.findAll('.share-dialog__share-row button[aria-label="Revoke"]')
}

describe('SecretShareDialog revokes a link share', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('deletes the share and drops its row, keeping the other one', async () => {
		const del = vi
			.spyOn(axios, 'delete')
			.mockResolvedValue({ data: { status: 'deleted' } })
		const wrapper = await dialog()
		expect(revokeButtons(wrapper)).toHaveLength(2)

		await revokeButtons(wrapper)[0].trigger('click')
		await flush()

		expect(del).toHaveBeenCalledTimes(1)
		expect(del.mock.calls[0][0]).toContain('/api/v1/link-shares/l1')
		expect(revokeButtons(wrapper)).toHaveLength(1)
		// The row left is the other share: revoking it deletes l2.
		await revokeButtons(wrapper)[0].trigger('click')
		await flush()
		expect(del.mock.calls[1][0]).toContain('/api/v1/link-shares/l2')
		expect(revokeButtons(wrapper)).toHaveLength(0)
	})

	it('keeps the row and says why when the delete fails', async () => {
		vi.spyOn(axios, 'delete').mockRejectedValue({
			response: { data: { message: 'Not allowed' } },
		})
		const wrapper = await dialog()

		await revokeButtons(wrapper)[0].trigger('click')
		await flush()

		expect(revokeButtons(wrapper)).toHaveLength(2)
		expect(wrapper.text()).toContain('Not allowed')
	})
})
