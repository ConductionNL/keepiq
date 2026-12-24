import type { Browser, Locator, Page } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A link share end to end: the owner sends one from the item's "Share via
 * link with a client" dialog, the recipient (a browser context with no
 * session) opens it and unlocks it with the passphrase, and the owner's
 * status panel revokes it. The dialog mails the link, so the spec reads the
 * token from the owner's own link-share list instead of an inbox.
 */
import { expect, test } from '@playwright/test'
import { readSecretValue, storeSecret, withStore } from './_vault-actions.ts'
import { api } from './_vault-users.ts'
import { APP_BASE, gotoVaultRoute, unlockVault } from './_workflow-helpers.ts'

/** Native DOM click: the themed buttons swallow Playwright's synthetic click. */
async function nativeClick(locator: ReturnType<Page['locator']>): Promise<void> {
	await locator.first().waitFor({ state: 'attached', timeout: 15_000 })
	await locator.first().evaluate((el: HTMLElement) => el.click())
}

/** Store a note, open it in the sidebar and return its id. */
async function openNewSecret(
	page: Page,
	name: string,
	value: string,
): Promise<string> {
	await unlockVault(page)
	await gotoVaultRoute(page, 'secrets')
	const id = await storeSecret(page, name, value)
	await page.reload()
	await unlockVault(page)
	await gotoVaultRoute(page, 'secrets')
	await page.locator('.secret-list-item', { hasText: name }).first().click()
	await page
		.getByTestId('secret-detail-share-link')
		.waitFor({ state: 'attached', timeout: 20_000 })
	return id
}

/** Send a link share through the dialog; returns the passphrase shown. */
async function sendLink(
	page: Page,
	who: string,
	options: { note?: string; inspect?: (dialog: Locator) => Promise<void> } = {},
): Promise<string> {
	await nativeClick(page.getByTestId('secret-detail-share-link'))
	const dialog = page.getByRole('dialog', { name: 'Share via link with a client' })
	await expect(dialog).toBeVisible({ timeout: 20_000 })
	await dialog.getByLabel('Name').fill(who)
	await dialog.getByLabel('Email').fill('klant@example.com')
	await dialog.getByText(`I call ${who} and read it out`).click()
	if (options.note) {
		await dialog.getByLabel('Note', { exact: true }).fill(options.note)
	}
	await expect(dialog.locator('[data-test=passphrase]').first()).toHaveText(
		/\S{3,}/,
	)
	await nativeClick(dialog.getByRole('button', { name: 'Send the link' }))
	await expect(dialog.getByText('The link is on its way.')).toBeVisible({
		timeout: 20_000,
	})
	// Once sent, the call-now note is where the passphrase is shown.
	const passphrase = (
		await dialog.locator('[data-test=call-now] strong').innerText()
	).trim()
	expect(passphrase.length).toBeGreaterThan(8)
	await options.inspect?.(dialog)
	await nativeClick(dialog.getByRole('button', { name: 'Cancel' }))
	return passphrase
}

/** The token of the secret's only link share, read from the owner's list. */
async function linkToken(page: Page, secretId: string): Promise<string> {
	const res = await api(page, 'GET', `/secrets/${secretId}/link-shares`)
	expect(res.status).toBe(200)
	const shares = Array.isArray(res.body)
		? res.body
		: (res.body.shares ?? res.body.data ?? [])
	expect(shares.length, 'one link share').toBe(1)
	expect(shares[0].token).toBeTruthy()
	return shares[0].token
}

/** Open the public link in a context with no session at all. */
async function openAnonymously(browser: Browser, page: Page, token: string) {
	const origin = new URL(page.url()).origin
	const context = await browser.newContext()
	const guest = await context.newPage()
	await guest.goto(`${origin}${APP_BASE}/public/share/link/${token}`)
	return { context, guest }
}

test.describe('link share: sender to recipient', () => {
	test('the recipient opens the link once with the passphrase and the used-up link is gone', async ({
		page,
		browser,
	}) => {
		// @e2e link-sharing::valid-access
		// @e2e link-sharing::wrong-password
		// @e2e link-sharing::usage-limit-reached
		const value = `link-value-${Date.now()}`
		const id = await openNewSecret(page, `Link valid ${Date.now()}`, value)
		const passphrase = await sendLink(page, 'Jan Klant')
		const token = await linkToken(page, id)

		const { context, guest } = await openAnonymously(browser, page, token)
		const password = guest.getByTestId('link-share-password')
		await expect(password).toBeVisible({ timeout: 25_000 })

		// A wrong passphrase shows an error and no secret data.
		await password.fill('not the passphrase')
		await nativeClick(guest.getByTestId('link-share-submit'))
		await expect(guest.getByTestId('link-share-unlock-error')).toBeVisible({
			timeout: 20_000,
		})
		await expect(guest.getByTestId('link-share-snapshot')).toHaveCount(0)
		await expect(guest.locator('body')).not.toContainText(value)

		// The right one reveals the snapshot.
		await password.fill(passphrase)
		await nativeClick(guest.getByTestId('link-share-submit'))
		await expect(guest.getByTestId('link-share-snapshot')).toBeVisible({
			timeout: 25_000,
		})
		await guest.getByTestId('link-share-toggle-key').click()
		await expect(guest.getByTestId('link-share-snapshot')).toContainText(value)
		await context.close()

		// The link worked once: a second visitor finds it gone.
		const second = await openAnonymously(browser, page, token)
		await expect(second.guest.getByTestId('link-share-load-error')).toBeVisible({
			timeout: 25_000,
		})
		await expect(second.guest.getByTestId('link-share-password')).toHaveCount(0)
		await second.context.close()
	})

	test('a changed secret does not change what the link serves', async ({
		page,
		browser,
	}) => {
		// @e2e link-sharing::updated-secret-does-not-change-the-snapshot
		const original = `original-${Date.now()}`
		const id = await openNewSecret(page, `Link stale ${Date.now()}`, original)
		const passphrase = await sendLink(page, 'Piet Klant')
		const token = await linkToken(page, id)
		const changed = `changed-${Date.now()}`
		await withStore(
			page,
			'secret',
			`async (store, data) => { await store.updateSecret(data.id, { key: data.value }) }`,
			{ id, value: changed },
		)
		// The owner's own copy did change, so the link below really is a snapshot.
		expect(await readSecretValue(page, id)).toBe(changed)

		const { context, guest } = await openAnonymously(browser, page, token)
		await guest.getByTestId('link-share-password').fill(passphrase)
		await nativeClick(guest.getByTestId('link-share-submit'))
		await expect(guest.getByTestId('link-share-snapshot')).toBeVisible({
			timeout: 25_000,
		})
		await guest.getByTestId('link-share-toggle-key').click()
		await expect(guest.getByTestId('link-share-snapshot')).toContainText(
			original,
		)
		await expect(guest.getByTestId('link-share-snapshot')).not.toContainText(
			changed,
		)
		await context.close()
	})

	test('the recipient sees who sent what, confirms the saved value and the link is then gone', async ({
		page,
		browser,
	}) => {
		// @e2e link-sharing::the-recipient-sees-the-share-before-typing
		// @e2e link-sharing::the-recipient-reveals-copies-and-confirms
		// @e2e link-sharing::a-dead-link-is-one-generic-page
		// @e2e link-sharing::the-recipient-confirms-a-one-use-link
		const value = `confirm-value-${Date.now()}`
		const label = `Link confirm ${Date.now()}`
		const note = `Use it for the test environment ${Date.now()}`
		const id = await openNewSecret(page, label, value)
		const passphrase = await sendLink(page, 'Els Klant', { note })
		const token = await linkToken(page, id)

		const { context, guest } = await openAnonymously(browser, page, token)
		// Before the passphrase: who sent what, and no value anywhere.
		const about = guest.getByTestId('link-share-about')
		await expect(about).toBeVisible({ timeout: 25_000 })
		await expect(guest.getByTestId('link-share-about-label')).toContainText(
			label,
		)
		await expect(guest.getByTestId('link-share-about-sender')).not.toBeEmpty()
		await expect(guest.getByTestId('link-share-about-for')).toContainText(
			'Els Klant',
		)
		await expect(guest.getByTestId('link-share-about-note')).toContainText(note)
		await expect(guest.getByTestId('link-share-about-ready')).not.toBeEmpty()
		// Board CnKqLinkOpen: until when the link works sits in the form card's
		// footer, inside the form.
		await expect(
			guest
				.getByTestId('link-share-form')
				.getByTestId('link-share-form-footer')
				.getByTestId('link-share-about-expires'),
		).not.toBeEmpty()
		await expect(guest.locator('body')).not.toContainText(value)

		// The page sends its one /confirm from "I have saved it" (REQ-KSR-004).
		const confirms: string[] = []
		guest.on('request', (request) => {
			if (
				request.method() === 'POST'
				&& /\/confirm(\?|$)/.test(request.url())
			) {
				confirms.push(request.url())
			}
		})
		await guest.getByTestId('link-share-password').fill(passphrase)
		await nativeClick(guest.getByTestId('link-share-submit'))
		await expect(guest.getByTestId('secret-reveal')).toBeVisible({
			timeout: 25_000,
		})
		await expect(guest.getByTestId('secret-reveal-timer')).toBeVisible()

		// "I have saved it" waits for the checkbox.
		const saved = guest.getByTestId('link-share-saved')
		await expect(saved).toBeDisabled()
		await guest.getByTestId('secret-reveal-confirm-box').check()
		await expect(saved).toBeEnabled()
		expect(confirms).toHaveLength(0)
		// On this one-use link the serve burnt the share; the confirm still
		// reaches it (REQ-KSR-006).
		const confirmed = guest.waitForResponse(
			(response) =>
				response.request().method() === 'POST'
				&& /\/confirm(\?|$)/.test(response.url()),
		)
		await nativeClick(saved)
		expect((await confirmed).status()).toBe(200)
		await expect(guest.getByTestId('link-share-done')).toBeVisible({
			timeout: 20_000,
		})
		await expect(guest.getByTestId('link-share-done-shown')).not.toBeEmpty()
		await expect(guest.getByTestId('link-share-done-confirmed')).not.toBeEmpty()
		await expect(guest.getByTestId('secret-reveal')).toHaveCount(0)
		await expect(guest.locator('body')).not.toContainText(value)
		expect(confirms).toHaveLength(1)
		await context.close()

		// A used link and a link that never existed show the same gone page.
		const pages: string[] = []
		for (const t of [token, `${token.slice(0, -4)}zzzz`]) {
			const gone = await openAnonymously(browser, page, t)
			const error = gone.guest.getByTestId('link-share-load-error')
			await expect(error).toBeVisible({ timeout: 25_000 })
			await expect(
				gone.guest.getByTestId('link-share-gone-reasons'),
			).toBeVisible()
			await expect(gone.guest.getByTestId('link-share-password')).toHaveCount(
				0,
			)
			pages.push((await error.innerText()).trim())
			await gone.context.close()
		}
		expect(pages[1]).toBe(pages[0])
	})

	test('the owner revokes a link and it stops working', async ({
		page,
		browser,
	}) => {
		// @e2e link-sharing::owner-revokes-a-link-before-the-limit
		// @e2e link-sharing::revoking-a-share
		const id = await openNewSecret(
			page,
			`Link revoke ${Date.now()}`,
			'revoke-value',
		)
		await sendLink(page, 'Klaas Klant')
		const token = await linkToken(page, id)

		const panel = page.getByTestId('secret-detail-link-share-status')
		await expect(panel.getByTestId('link-share-status-card')).toHaveCount(1, {
			timeout: 20_000,
		})
		await nativeClick(panel.getByTestId('link-share-revoke'))
		// The card stays, now marked as withdrawn.
		await expect(panel.getByTestId('link-share-status-state')).toHaveText(
			'Revoked',
			{ timeout: 20_000 },
		)
		await expect(panel.getByTestId('link-share-status-message')).toHaveText(
			'Revoked',
		)

		const { context, guest } = await openAnonymously(browser, page, token)
		await expect(guest.getByTestId('link-share-load-error')).toBeVisible({
			timeout: 25_000,
		})
		await expect(guest.getByTestId('link-share-password')).toHaveCount(0)
		await context.close()
	})

	test('the sent dialog and the status panel show what happened to a link', async ({
		page,
	}) => {
		// @e2e link-sharing::the-sent-dialog-shows-what-the-link-carries
		// @e2e link-sharing::recording-that-the-passphrase-was-read-out
		// @e2e link-sharing::the-owner-creates-a-link-share
		const value = `never-in-the-panel-${Date.now()}`
		const note = `Bring the contract ${Date.now()}`
		await openNewSecret(page, `Link status ${Date.now()}`, value)
		const passphrase = await sendLink(page, 'Fatima Klant', {
			note,
			inspect: async (dialog) => {
				// The field names come from the sender's own plaintext, never a value.
				const shows = dialog.locator('.share-link-dialog__shows')
				await expect(shows).toContainText('Fields')
				await expect(shows).toContainText('Password')
				await expect(shows).toContainText(note)
				await expect(shows).not.toContainText(value)
			},
		})
		const panel = page.getByTestId('secret-detail-link-share-status')
		const card = panel.getByTestId('link-share-status-card')
		await expect(card).toHaveCount(1, { timeout: 20_000 })
		await expect(card).toContainText('Fatima Klant')
		await expect(card.getByTestId('link-share-step-verstuurd')).toHaveClass(
			/--done/,
		)

		// Recording the phone call adds a log entry (before the recipient opens it).
		const before = await card.getByTestId('link-share-log-entry').count()
		await nativeClick(card.getByTestId('link-share-read-out'))
		await expect(card.getByTestId('link-share-log-entry')).toHaveCount(
			before + 1,
			{ timeout: 20_000 },
		)

		// No passphrase and no value anywhere in the panel.
		const text = await page
			.getByTestId('secret-detail-link-share-status')
			.textContent()
		expect(text).not.toContain(passphrase)
		expect(text).not.toContain(value)
	})
})
