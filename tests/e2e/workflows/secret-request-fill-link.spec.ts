import type { Page } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Asking someone for a credential, end to end: the requester opens "Ask for a
 * credential", names the credential and the fields, and gets a fill link; an
 * anonymous recipient (a browser context with no session) opens the link and
 * fills it in; the link then refuses a second submission. The list marks the
 * placeholder while the request is pending, the sidebar recovers the link and
 * revokes a pending request.
 */
import { expect, test } from '@playwright/test'
import {
	clickOverflowAction,
	gotoVaultRoute,
	unlockVault,
} from './_workflow-helpers.ts'

/** Native DOM click: the themed buttons swallow Playwright's synthetic click. */
async function nativeClick(locator: ReturnType<Page['locator']>): Promise<void> {
	await locator.first().waitFor({ state: 'attached', timeout: 15_000 })
	await locator.first().evaluate((el: HTMLElement) => el.click())
}

/** Open "Ask for a credential", name it, and create the request. Returns the fill URL. */
async function askForCredential(page: Page, name: string): Promise<string> {
	await clickOverflowAction(page, 'open-credential-request')
	const dialog = page.getByRole('dialog', { name: 'Ask someone for a credential' })
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByLabel('What are you asking for?').fill(name)
	const create = dialog.getByTestId('secret-request-create')
	await expect(create).toBeEnabled({ timeout: 15_000 })
	await nativeClick(create)
	const url = dialog.locator('#secret-request-fill-url')
	await expect(url).toBeVisible({ timeout: 20_000 })
	return url.inputValue()
}

test.describe('secret request: ask for a credential and fill it in', () => {
	test('a request is created, filled by an anonymous recipient, then closed to a second fill', async ({
		page,
		browser,
	}) => {
		// @e2e secret-requests::create-a-fresh-request-without-naming-an-existing-secret
		// @e2e secret-requests::fill-in-request
		// @e2e secret-requests::no-second-submission-after-fulfilment
		// @e2e secret-requests::a-placeholder-awaiting-its-first-fill
		// @e2e secrets::a-request-placeholder-may-be-created-without-a-value
		const name = `Supplier API key ${Date.now()}`
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		const fillUrl = await askForCredential(page, name)
		expect(fillUrl).toMatch(/\/share\/request\/[0-9a-f]{16,}/)

		// A placeholder awaiting its first fill is marked in the list.
		const row = page.locator('.secret-list-item', { hasText: name })
		await expect(row.getByTestId('secret-request-awaiting-fill')).toBeVisible({
			timeout: 20_000,
		})

		// The recipient has no session at all.
		const anon = await browser.newContext()
		const guest = await anon.newPage()
		await guest.goto(fillUrl)
		const form = guest.getByTestId('fill-form')
		await expect(form).toBeVisible({ timeout: 20_000 })
		await form.getByLabel('Password').fill('Correct-Horse-9!')
		await nativeClick(guest.getByTestId('fill-submit'))
		await expect(guest.getByTestId('fill-success')).toBeVisible({
			timeout: 20_000,
		})
		// The summary never shows the value back.
		await expect(guest.getByTestId('fill-summary')).not.toContainText(
			'Correct-Horse-9!',
		)

		// Write-once: the same link is closed to a second submission.
		await guest.goto(fillUrl)
		await expect(guest.getByTestId('fill-load-error')).toBeVisible({
			timeout: 20_000,
		})
		await expect(guest.getByTestId('fill-form')).toHaveCount(0)
		await anon.close()

		// The marking clears once the request is fulfilled.
		await page.reload()
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		const filled = page.locator('.secret-list-item', { hasText: name })
		await expect(filled).toBeVisible({ timeout: 20_000 })
		await expect(filled.getByTestId('secret-request-awaiting-fill')).toHaveCount(
			0,
		)
	})

	test('an empty field is not sent and the link stays fillable', async ({
		page,
		browser,
	}) => {
		// @e2e secret-requests::empty-field-submitted
		const name = `Empty field ${Date.now()}`
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		const fillUrl = await askForCredential(page, name)

		const anon = await browser.newContext()
		const guest = await anon.newPage()
		const writes: string[] = []
		guest.on('request', (r) => {
			if (r.method() !== 'GET') {
				writes.push(r.url())
			}
		})
		await guest.goto(fillUrl)
		await expect(guest.getByTestId('fill-form')).toBeVisible({ timeout: 20_000 })
		await nativeClick(guest.getByTestId('fill-submit'))
		// The browser refuses the empty required field: no request, no delivery.
		expect(
			await guest
				.getByLabel('Password')
				.evaluate((el: HTMLInputElement) => el.validity.valueMissing),
		).toBe(true)
		await expect(guest.getByTestId('fill-success')).toHaveCount(0)
		expect(writes, 'nothing is submitted for an empty field').toEqual([])

		// Still pending: a reload offers the form again.
		await guest.reload()
		await expect(guest.getByTestId('fill-form')).toBeVisible({ timeout: 20_000 })
		await anon.close()
	})

	test('the link is recovered from the request list and a pending request is revoked', async ({
		page,
		browser,
		context,
	}) => {
		// @e2e secret-requests::recovering-the-link-after-the-dialog-is-closed
		// @e2e secret-requests::the-full-token-is-still-never-rendered
		// @e2e secret-requests::revoke-pending-request-new-secret
		// @e2e secrets::revoking-the-request-removes-the-placeholder
		// @e2e secret-requests::the-indicator-clears-when-the-request-ends
		await context.grantPermissions(['clipboard-read', 'clipboard-write'])
		await page.setViewportSize({ width: 1800, height: 1000 })
		const name = `Revoke me ${Date.now()}`
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		const fillUrl = await askForCredential(page, name)
		await nativeClick(
			page
				.getByRole('dialog', { name: 'Ask someone for a credential' })
				.getByRole('button', { name: 'Done' }),
		)
		const row = page.locator('.secret-list-item', { hasText: name })
		await expect(row).toBeVisible({ timeout: 20_000 })
		await row.click()
		await nativeClick(page.getByTestId('secret-detail-more-info'))
		const list = page.getByTestId('secret-detail-request-list')
		await expect(list).toBeVisible({ timeout: 20_000 })
		const pending = list.getByTestId('secret-request-row-pending')
		await expect(pending).toHaveCount(1)

		// The row shows the token truncated, never the whole of it.
		const token = fillUrl.split('/').pop() as string
		await expect(pending).not.toContainText(token)

		// The link is recovered on request: the same URL reaches the clipboard.
		await nativeClick(
			pending.locator('[data-testid^="secret-request-row-copy-"]'),
		)
		await expect
			.poll(() => page.evaluate(() => navigator.clipboard.readText()), {
				timeout: 10_000,
			})
			.toBe(fillUrl)

		// A user revoking their own request goes straight through.
		await nativeClick(pending.getByTestId('secret-request-row-revoke'))
		await expect(list.getByTestId('secret-request-row-pending')).toHaveCount(0, {
			timeout: 15_000,
		})

		// The link is dead, and the unfilled placeholder is gone from the list.
		const anon = await browser.newContext()
		const guest = await anon.newPage()
		await guest.goto(fillUrl)
		await expect(guest.getByTestId('fill-load-error')).toBeVisible({
			timeout: 20_000,
		})
		await expect(guest.getByTestId('fill-form')).toHaveCount(0)
		await anon.close()

		await page.reload()
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		await expect(page.locator('.secret-list-item').first()).toBeVisible({
			timeout: 20_000,
		})
		await expect(
			page.locator('.secret-list-item', { hasText: name }),
		).toHaveCount(0)
	})

	test('a filled secret with a re-request outstanding is marked differently from a placeholder', async ({
		page,
	}) => {
		// @e2e secret-requests::a-filled-secret-with-a-re-request-outstanding
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		const filled = page.locator('.secret-list-item', { hasText: 'AWS Console' })
		await expect(filled).toBeVisible({ timeout: 20_000 })
		await expect(filled.getByTestId('secret-request-re-request')).toBeVisible()
		await expect(filled.getByTestId('secret-request-awaiting-fill')).toHaveCount(
			0,
		)
		await expect(filled).toContainText('New values requested')
	})

	test('a secret that holds a value is re-requested, kept while pending, and replaced on the fill', async ({
		page,
		browser,
	}) => {
		// @e2e secret-requests::re-request-for-credential-rotation
		// @e2e secret-requests::re-request-fulfilled
		// @e2e secret-requests::revoke-pending-re-request
		await page.setViewportSize({ width: 1800, height: 1000 })
		const name = `Rotate me ${Date.now()}`
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		const first = await askForCredential(page, name)
		await nativeClick(
			page
				.getByRole('dialog', { name: 'Ask someone for a credential' })
				.getByRole('button', { name: 'Done' }),
		)

		// The first fill gives the secret a value.
		const anon = await browser.newContext()
		const guest = await anon.newPage()
		await guest.goto(first)
		await guest
			.getByTestId('fill-form')
			.getByLabel('Password')
			.fill('First-Value-1!')
		await nativeClick(guest.getByTestId('fill-submit'))
		await expect(guest.getByTestId('fill-success')).toBeVisible({
			timeout: 20_000,
		})

		// Ask for new values on the filled secret: the dialog warns about the overwrite.
		await page.reload()
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		const row = page.locator('.secret-list-item', { hasText: name })
		await expect(row).toBeVisible({ timeout: 20_000 })
		await row.click()
		await nativeClick(page.getByTestId('secret-detail-more-info'))
		await nativeClick(page.getByTestId('secret-detail-request-create'))
		const dialog = page.getByRole('dialog', { name: 'Re-request secret values' })
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await expect(dialog).toContainText('Existing values will be overwritten')
		await nativeClick(dialog.getByTestId('secret-request-create'))
		const link = dialog.locator('#secret-request-fill-url')
		await expect(link).toBeVisible({ timeout: 20_000 })
		const second = await link.inputValue()
		expect(second).not.toBe(first)
		await nativeClick(dialog.getByRole('button', { name: 'Done' }))

		// Pending re-request: the secret keeps its value and is marked as re-requested.
		await expect(row.getByTestId('secret-request-re-request')).toBeVisible({
			timeout: 20_000,
		})
		await expect(row.getByTestId('secret-request-awaiting-fill')).toHaveCount(0)

		// The recipient fills it: the request is closed and the marking clears.
		await guest.goto(second)
		await guest
			.getByTestId('fill-form')
			.getByLabel('Password')
			.fill('Second-Value-2!')
		await nativeClick(guest.getByTestId('fill-submit'))
		await expect(guest.getByTestId('fill-success')).toBeVisible({
			timeout: 20_000,
		})
		await guest.goto(second)
		await expect(guest.getByTestId('fill-load-error')).toBeVisible({
			timeout: 20_000,
		})

		// A second re-request can be revoked, and the secret stays.
		await page.reload()
		await unlockVault(page)
		await gotoVaultRoute(page, 'secrets')
		await expect(row).toBeVisible({ timeout: 20_000 })
		await expect(row.getByTestId('secret-request-re-request')).toHaveCount(0)
		await row.click()
		// The second fill replaced the first value.
		await nativeClick(page.locator('.secret-detail button[aria-label="Show"]'))
		await expect(page.locator('.secret-detail input').first()).toHaveValue(
			'Second-Value-2!',
		)
		await nativeClick(page.getByTestId('secret-detail-more-info'))
		await nativeClick(page.getByTestId('secret-detail-request-create'))
		const again = page.getByRole('dialog', { name: 'Re-request secret values' })
		await nativeClick(again.getByTestId('secret-request-create'))
		const third = await again.locator('#secret-request-fill-url').inputValue()
		await nativeClick(again.getByRole('button', { name: 'Done' }))
		const list = page.getByTestId('secret-detail-request-list')
		await nativeClick(
			list
				.getByTestId('secret-request-row-pending')
				.getByTestId('secret-request-row-revoke'),
		)
		await expect(list.getByTestId('secret-request-row-pending')).toHaveCount(0, {
			timeout: 15_000,
		})
		await guest.goto(third)
		await expect(guest.getByTestId('fill-load-error')).toBeVisible({
			timeout: 20_000,
		})
		await anon.close()
		await expect(row).toBeVisible()
		await expect(row.getByTestId('secret-request-re-request')).toHaveCount(0)
		// Revoking the re-request left the secret's value alone.
		await expect(page.locator('.secret-detail input').first()).toHaveValue(
			'Second-Value-2!',
		)
	})
})
