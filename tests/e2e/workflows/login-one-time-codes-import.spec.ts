/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Workflow: importing a login's one-time code
 * (openspec/specs/login-one-time-codes/spec.md, the import requirements).
 *
 * Each test drives the import wizard with a small export file, then reads the
 * imported login back through the secret store, which decrypts it in the
 * browser: the seed on `totp`, and what stayed an additional field.
 */
import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { withStore } from './_vault-actions.ts'
import {
	clickOverflowAction,
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
	unlockVault,
} from './_workflow-helpers.ts'

const SEED = 'JBSWY3DPEHPK3PXP'
const RUN = Date.now().toString(36)

/**
 * Import one file through the wizard in the given format and close it.
 *
 * @param page A page of the app.
 * @param format The label of the source format in the picker.
 * @param file The file to upload.
 */
async function importFile(
	page: Page,
	format: string,
	file: { name: string; mimeType: string; buffer: Buffer },
): Promise<void> {
	await gotoLockSettled(page)
	await unlockVault(page, DEV_MASTER_PASSWORD)
	await gotoVaultRoute(page, 'secrets')
	await clickOverflowAction(page, 'import-secrets')

	const wizard = page.locator('.modal-container')
	await wizard.getByLabel('Source format').click()
	await page.getByRole('option', { name: new RegExp(format) }).click()
	await page.getByTestId('import-file').setInputFiles(file)
	await expect(page.getByText(/rows? parsed/i)).toBeVisible({ timeout: 20_000 })
	await wizard.getByRole('button', { name: /^Next$/ }).click()
	await wizard.getByRole('button', { name: /^Next$/ }).click()
	await wizard.getByRole('button', { name: /^Import$/ }).click()
	await expect(page.getByText(/Imported:\s*1/)).toBeVisible({ timeout: 30_000 })
	await page.keyboard.press('Escape')
}

/**
 * The decrypted login with the name, read through the store.
 *
 * @param page An unlocked page.
 * @param name The login's name.
 * @return Its seed and additional fields.
 */
async function readLogin(
	page: Page,
	name: string,
): Promise<{ totp: string | null; fields: Record<string, unknown>; count: number }> {
	return withStore(
		page,
		'secret',
		`async (store, name) => {
			await store.fetchSecrets?.()
			const list = (store.secrets || []).filter((s) => s.name === name)
			if (list.length === 0) throw new Error('no secret named ' + name)
			const s = await store.fetchSecret(list[0].id)
			return { totp: s.totp ?? null, fields: s.additionalFields ?? {}, count: list.length }
		}`,
		name,
	)
}

/**
 * A KeePass 2.x XML export with one entry holding the given strings.
 *
 * @param title The entry's title.
 * @param strings The entry's extra strings.
 * @return The file payload.
 */
function keepassFile(title: string, strings: Record<string, string>) {
	const extra = Object.entries(strings)
		.map(([k, v]) => `<String><Key>${k}</Key><Value>${v}</Value></String>`)
		.join('')
	const xml = `<?xml version="1.0" encoding="utf-8"?>
<KeePassFile><Meta/><Root><Group><Name>Database</Name><Entry>
<String><Key>Title</Key><Value>${title}</Value></String>
<String><Key>UserName</Key><Value>jan</Value></String>
<String><Key>Password</Key><Value>pw-e2e</Value></String>
<String><Key>URL</Key><Value>https://example.com</Value></String>
${extra}
</Entry></Group></Root></KeePassFile>`
	return { name: 'keepass.xml', mimeType: 'text/xml', buffer: Buffer.from(xml) }
}

test.describe('login one-time code import', () => {
	// @e2e login-one-time-codes::a-steam-code-in-a-bitwarden-login
	test('a Steam code stays an additional field named totp', async ({ page }) => {
		const name = `__e2e_steam_${RUN}`
		const json = {
			encrypted: false,
			folders: [],
			items: [
				{
					type: 1,
					name,
					login: { username: 'gabe', password: 'pw-e2e', uris: [{ uri: 'https://steam.example' }], totp: `steam://${SEED}` },
				},
			],
		}
		await importFile(page, 'Bitwarden', {
			name: 'bitwarden.json',
			mimeType: 'application/json',
			buffer: Buffer.from(JSON.stringify(json)),
		})
		const login = await readLogin(page, name)
		expect(login.totp || null, 'no seed on totp').toBeNull()
		expect(JSON.stringify(login.fields)).toContain(`steam://${SEED}`)
	})

	// @e2e login-one-time-codes::a-keepass-seed-with-a-60-second-period
	test('a KeePass seed with a 60-second period becomes an otpauth URI', async ({ page }) => {
		const name = `__e2e_keepass60_${RUN}`
		await importFile(
			page,
			'KeePass 2',
			keepassFile(name, { 'TimeOtp-Secret-Base32': SEED, 'TimeOtp-Period': '60' }),
		)
		const login = await readLogin(page, name)
		expect(login.totp).toMatch(/^otpauth:\/\/totp\//)
		expect(login.totp).toContain(`secret=${SEED}`)
		expect(login.totp).toContain('period=60')
		expect(JSON.stringify(login.fields)).not.toContain('TimeOtp-')
	})

	// @e2e login-one-time-codes::a-keepassxc-entry-with-a-code
	test('a KeePassXC otp string goes on the login, not among its fields', async ({ page }) => {
		const name = `__e2e_keepassxc_${RUN}`
		const uri = `otpauth://totp/Example:jan?secret=${SEED}&amp;issuer=Example`
		await importFile(page, 'KeePass 2', keepassFile(name, { otp: uri }))
		const login = await readLogin(page, name)
		expect(login.totp).toContain(`secret=${SEED}`)
		expect(JSON.stringify(login.fields)).not.toContain('otpauth')
	})
})
