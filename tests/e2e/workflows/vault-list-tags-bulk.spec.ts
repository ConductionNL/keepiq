/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow e2e for vault-list-organisation: removing a tag in bulk from the
 * selection strip of the secret list.
 *
 * Three secrets get a tag of their own (unique per run, so seed data and
 * earlier runs never collide), are selected on the list, and lose the tag
 * through the Tags dialog. The chips go, and so does the tag's entry in the
 * filter menu.
 */
import { expect, test } from '@playwright/test'
import { storeSecret, withStore } from './_vault-actions.ts'
import {
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
	openVault,
	unlockVault,
} from './_workflow-helpers.ts'

test.describe('vault list organisation', () => {
	test('a vault user removes a tag from three selected secrets', async ({
		page,
	}) => {
		// @e2e vault-list-organisation::a-vault-user-removes-a-tag-in-bulk
		test.setTimeout(120_000)
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await openVault(page)

		const stamp = Date.now()
		const tag = `finance-${stamp}`
		const names = [1, 2, 3].map((i) => `Tagged ${stamp} ${i}`)
		for (const name of names) {
			const id = await storeSecret(page, name, `value of ${name}`)
			await withStore(
				page,
				'secret',
				'async (store, data) => store.setTags(data.id, [data.tag])',
				{ id, tag },
			)
		}

		// Leave and come back so the list and the filter menu read the new tags.
		await gotoVaultRoute(page, 'password-health')
		await openVault(page)
		const rows = names.map((name) =>
			page.locator('.secret-list-item').filter({ hasText: name }).first(),
		)
		for (const row of rows) {
			await expect(row.getByTestId('secret-tags')).toContainText(tag, {
				timeout: 30_000,
			})
		}

		// The filter menu offers the tag before the removal.
		const filterMenu = page
			.getByRole('button', { name: 'Filter and sort' })
			.first()
		const tagOption = page.getByRole('menuitemradio', { name: new RegExp(tag) })
		await filterMenu.evaluate((el: HTMLElement) => el.click())
		await expect(tagOption).toBeVisible({ timeout: 10_000 })
		await filterMenu.evaluate((el: HTMLElement) => el.click())
		await expect(tagOption).toBeHidden({ timeout: 10_000 })

		for (const name of names) {
			const box = page.getByRole('checkbox', {
				name: `Select ${name}`,
				exact: true,
			})
			await box.evaluate((el: HTMLInputElement) => el.click())
			await expect(box).toBeChecked()
		}
		await page.getByTestId('bulk-open-tag').click()
		const dialog = page.getByTestId('bulk-tag-dialog')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await dialog.locator('input').first().fill(tag)
		await dialog.locator('input').first().press('Enter')
		await dialog.getByTestId('bulk-tag-remove').click()
		await expect(dialog).toHaveCount(0, { timeout: 60_000 })

		for (const row of rows) {
			await expect(row).toBeVisible()
			await expect(row).not.toContainText(tag, { timeout: 30_000 })
		}

		await filterMenu.evaluate((el: HTMLElement) => el.click())
		await expect(
			page.getByRole('menuitemcheckbox', { name: 'Favourites' }),
		).toBeVisible({ timeout: 10_000 })
		await expect(tagOption).toHaveCount(0)
		await expect(page.getByText(tag)).toHaveCount(0)
	})
})
