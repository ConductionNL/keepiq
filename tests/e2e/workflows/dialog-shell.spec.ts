/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * keepiq's dialogs on the nextcloud-vue dialog shell (CnDialog): one form
 * dialog and one confirm dialog, both on the Applications pages. The shell
 * draws the title in its own header with the close button on that line,
 * labels the dialog by the title alone, and puts Cancel before the primary at
 * the end of the footer; the delete confirm opens on Cancel and its primary
 * carries the error fill.
 *
 * The application is registered through the form itself, with a stamp in its
 * name, and deleted through the confirm, so the spec leaves nothing behind.
 */

import type { Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	DEV_MASTER_PASSWORD,
	gotoVaultRoute,
	unlockVault,
} from './_workflow-helpers.ts'

const NAME = `Dialog shell app ${Date.now().toString(36)}`

/**
 * Assert the shell's header on an open dialog.
 *
 * @param dialog The dialog.
 * @param title  The title the dialog shows.
 * @return Resolves once checked.
 */
async function expectShell(dialog: Locator, title: string): Promise<void> {
	const heading = dialog.getByTestId('cn-dialog-title')
	await expect(heading).toHaveText(title)
	await expect(dialog).toHaveAccessibleName(title)
	await expect(dialog.getByTestId('cn-dialog-header')).toHaveCount(1)

	const close = dialog.locator('.cn-dialog-header__close')
	const titleBox = await heading.boundingBox()
	const closeBox = await close.boundingBox()
	expect(titleBox && closeBox).toBeTruthy()
	const titleMiddle = titleBox!.y + titleBox!.height / 2
	expect(closeBox!.y).toBeLessThan(titleMiddle)
	expect(closeBox!.y + closeBox!.height).toBeGreaterThan(titleMiddle)
	expect(closeBox!.x).toBeGreaterThan(titleBox!.x + titleBox!.width)
}

/**
 * The first and the last footer button, by label: Cancel and the primary.
 *
 * @param dialog The dialog.
 * @return Their labels.
 */
async function footerEnd(dialog: Locator): Promise<string[]> {
	const labels = await dialog.locator('.dialog__actions button').allInnerTexts()
	const shown = labels.map((label) => label.trim()).filter((label) => label !== '')
	return [shown[0], shown[shown.length - 1]]
}

/**
 * The open dialog with this title, waited for.
 *
 * @param page  The page.
 * @param title The dialog title.
 * @return The dialog.
 */
async function dialogNamed(page: Page, title: string): Promise<Locator> {
	const dialog = page.getByRole('dialog', { name: title, exact: true })
	await expect(dialog).toBeVisible({ timeout: 20_000 })
	return dialog
}

test.describe('dialog shell: a form dialog and a confirm dialog in keepiq', () => {
	test('the register form and the delete confirm on Applications are drawn by the shell', async ({
		page,
	}) => {
		test.setTimeout(120_000)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'applications')

		// Form dialog: register an application.
		await page
			.getByRole('button', { name: 'Register application' })
			.first()
			.click({ timeout: 30_000 })
		let dialog = await dialogNamed(page, 'Register application')
		await expectShell(dialog, 'Register application')
		expect(await footerEnd(dialog)).toEqual(['Cancel', 'Register'])
		await dialog.getByLabel('Name').first().fill(NAME)
		await dialog.getByTestId('application-register-submit').click()
		await expect(dialog).toBeHidden({ timeout: 20_000 })

		// Confirm dialog: open it and delete it. It opens on Cancel, the primary has the error fill.
		await page
			.getByText(NAME, { exact: true })
			.first()
			.click({ timeout: 20_000 })
		await page
			.getByRole('button', { name: 'Delete application' })
			.click({ timeout: 20_000 })
		dialog = await dialogNamed(page, 'Delete application')
		await expectShell(dialog, 'Delete application')
		expect(await footerEnd(dialog)).toEqual(['Cancel', 'Delete'])
		await expect(dialog.getByTestId('application-delete-cancel')).toBeFocused()
		const confirm = dialog.getByTestId('application-delete-confirm')
		await expect(confirm).toHaveClass(/button-vue--(error|danger)/)
		await confirm.click()
		await expect(dialog).toBeHidden({ timeout: 20_000 })
		await gotoVaultRoute(page, 'applications')
		await expect(page.getByText(NAME, { exact: true })).toHaveCount(0, {
			timeout: 20_000,
		})
	})
})
