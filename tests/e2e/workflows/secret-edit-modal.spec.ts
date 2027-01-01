/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow e2e for secrets-write-ui: a write affordance opens its dialog
 * through the modal registry, and closing the dialog unmounts it.
 *
 * That the sidebar's Edit calls `cnOpenModal('secret-edit', ...)` is pinned by
 * tests/components/SecretDetailSidebar.more.spec.js; this spec drives the same
 * click in a browser and checks the dialog the registry mounts, and that Cancel
 * takes it out of the document again.
 */
import { expect, test } from '@playwright/test'
import { storeSecret } from './_vault-actions.ts'
import {
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
	openVault,
	unlockVault,
} from './_workflow-helpers.ts'

test.describe('secrets write UI', () => {
	test('Edit mounts the registry dialog and Cancel unmounts it', async ({
		page,
	}) => {
		// @e2e secrets-write-ui::modal-opened-via-registry-dispatcher
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await openVault(page)
		const name = `Modal ${Date.now()}`
		const id = await storeSecret(page, name, 'modal value')

		await gotoVaultRoute(page, `secrets/${id}`)
		const sidebar = page.locator('.secret-detail')
		await expect(sidebar.locator('.app-sidebar-header__mainname')).toContainText(
			name,
			{ timeout: 20_000 },
		)
		await expect(page.locator('.secret-form')).toHaveCount(0)

		await page
			.getByTestId('secret-detail-edit')
			.first()
			.evaluate((el: HTMLElement) => el.click())
		const form = page.locator('.secret-form')
		await expect(form).toBeVisible({ timeout: 10_000 })
		await expect(form.locator('input[type="text"]').first()).toHaveValue(name)

		const cancel = page
			.getByRole('button', { name: 'Cancel', exact: true })
			.last()
		await cancel.evaluate((el: HTMLElement) => el.click())
		await expect(page.locator('.secret-form')).toHaveCount(0, {
			timeout: 10_000,
		})
	})
})
