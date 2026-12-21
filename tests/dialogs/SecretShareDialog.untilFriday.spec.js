/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The link share dialog end to end for one owner: a password-protected link
 * with a usage limit of 5 and an end date. The POST carries both, the link
 * and its password are shown, and the owner's list of link shares shows the
 * end date of the new share.
 *
 * @spec openspec/specs/link-sharing/spec.md#scenario-an-owner-shares-a-login-until-friday
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SecretShareDialog from '../../src/dialogs/SecretShareDialog.vue'
import { useSecretStore } from '../../src/store/modules/secret.js'

const stubs = {
	NcDialog: {
		props: ['name', 'open', 'size'],
		template: '<div><slot /><slot name="actions" /></div>',
	},
	NcButton: {
		props: ['disabled'],
		template:
			'<button :disabled="disabled" @click="$emit(\'click\', $event)"><slot name="icon" /><slot /></button>',
	},
	NcSelect: {
		props: ['options', 'reduce', 'inputLabel', 'clearable', 'modelValue'],
		template: '<div class="nc-select-stub" />',
	},
	NcNoteCard: { template: '<div><slot /></div>' },
	NcLoadingIcon: { template: '<span />' },
	ShareVariant: true,
	AccountPlus: true,
	Delete: true,
	CopyButton: {
		props: ['value', 'label'],
		template: '<button class="copy-stub">{{ value }}</button>',
	},
}

// The shared setup's t() leaves placeholders; the dialog's own t() here
// fills them, so the rendered count and end date are visible.
const Dialog = {
	...SecretShareDialog,
	methods: {
		...SecretShareDialog.methods,
		t: (_app, key, vars) =>
			Object.entries(vars || {}).reduce(
				(text, [name, value]) => text.replace(`{${name}}`, value),
				key,
			),
	},
}

// A Friday far enough ahead to pass the dialog's minimum date.
const FRIDAY = '2031-05-16'

describe('SecretShareDialog: an owner shares a login until Friday', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('sends the limit of 5 and the end date, shows the link and password, and lists the end date', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [] })
		useSecretStore().fetchSecret = vi.fn().mockResolvedValue({
			id: 'portal',
			name: 'Supplier portal',
			login: 'buyer',
			key: 'pw',
		})
		const endOfFriday = new Date(`${FRIDAY}T23:59:59`).toISOString()
		const post = vi.spyOn(axios, 'post').mockResolvedValue({
			data: {
				id: 'ls-1',
				token: 'tok-1',
				linkUrl: '/share/link/tok-1',
				usageLimit: 5,
				usageCount: 0,
				expiresAt: endOfFriday,
			},
		})

		const wrapper = mount(Dialog, {
			props: { secretId: 'portal' },
			global: { stubs },
		})
		await flushPromises()
		wrapper.vm.usageLimit = 5
		await wrapper.find('[data-testid="link-share-expiry"]').setValue(FRIDAY)
		await wrapper.vm.createLink()
		await flushPromises()

		const body = post.mock.calls[0][1]
		expect(body.usageLimit).toBe(5)
		expect(body.expiresAt).toBe(endOfFriday)
		expect(body.argon2idSalt).toBeTruthy()

		const credentials = wrapper.find('.share-dialog__credentials').text()
		expect(credentials).toContain('/share/link/tok-1')
		expect(wrapper.vm.createdPassword).toHaveLength(20)
		expect(credentials).toContain(wrapper.vm.createdPassword)
		expect(JSON.stringify(body)).not.toContain(wrapper.vm.createdPassword)

		const row = wrapper.find('.share-dialog__share-row').text()
		expect(row).toContain('Used 0 of 5')
		expect(row).toContain(
			`Expires ${new Date(endOfFriday).toLocaleDateString()}`,
		)
	})
})
