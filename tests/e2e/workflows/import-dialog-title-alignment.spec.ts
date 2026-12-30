/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The import wizard's title starts on the same left edge as the step's content.
 *
 * @spec openspec/specs/secret-import/spec.md
 */
import { expect, test } from '@playwright/test'
import {
	clickOverflowAction,
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
	unlockVault,
} from './_workflow-helpers.ts'

test.describe('import dialog title alignment', () => {
	test('the title lines up with the pick step content', async ({ page }) => {
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		await clickOverflowAction(page, 'import-secrets')

		const title = page.locator('.dialog .cn-dialog-header__title')
		await expect(title).toHaveText('Import secrets')
		const content = page.locator('.dialog .import-wizard__pick').first()
		await expect(content).toBeVisible()

		const titleBox = await title.boundingBox()
		const contentBox = await content.boundingBox()
		expect(titleBox).not.toBeNull()
		expect(contentBox).not.toBeNull()
		// The content box starts on the title's left edge (within a rounding pixel).
		expect(Math.abs(titleBox!.x - contentBox!.x)).toBeLessThanOrEqual(1)
	})
})
