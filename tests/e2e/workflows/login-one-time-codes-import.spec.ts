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
 * @param expected How many secrets the summary reports imported, and the
 *   reasons the summary's rejected list must show.
 */
async function importFile(
	page: Page,
	format: string,
	file: { name: string; mimeType: string; buffer: Buffer },
	expected: { imported: number; rejected?: RegExp[] } = { imported: 1 },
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
	await expect(
		page.getByText(new RegExp(`Imported:\\s*${expected.imported}\\b`)),
	).toBeVisible({ timeout: 30_000 })
	const reasons = expected.rejected ?? []
	await expect(
		page.getByText(new RegExp(`Rejected:\\s*${reasons.length}\\b`)),
	).toBeVisible()
	for (const reason of reasons) {
		await expect(
			page.locator('.import-wizard__preview td', { hasText: reason }),
		).toBeVisible()
	}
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
): Promise<{
	totp: string | null
	key: string | null
	passkeys: unknown
	fields: Record<string, unknown>
	count: number
}> {
	return withStore(
		page,
		'secret',
		`async (store, name) => {
			await store.fetchSecrets?.()
			const list = (store.secrets || []).filter((s) => s.name === name)
			if (list.length === 0) throw new Error('no secret named ' + name)
			const s = await store.fetchSecret(list[0].id)
			return { totp: s.totp ?? null, key: s.key ?? null, passkeys: s.passkeys ?? null, fields: s.additionalFields ?? {}, count: list.length }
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

const BASIC_AUTH = {
	type: 'basic-auth',
	urls: ['https://bank.example'],
	username: { value: 'alice' },
	password: { value: 'pw-e2e' },
}

/**
 * A CXF document with one item holding the credentials.
 *
 * @param title The item's title.
 * @param credentials The item's credentials.
 * @return The file payload.
 */
function cxfFile(title: string, credentials: Array<Record<string, unknown>>) {
	const doc = {
		version: { major: 1, minor: 0 },
		accounts: [
			{
				id: 'acc-1',
				userName: 'alice',
				items: [{ id: 'it-1', title, credentials }],
			},
		],
	}
	return {
		name: 'export.cxf',
		mimeType: 'application/json',
		buffer: Buffer.from(JSON.stringify(doc)),
	}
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
					login: {
						username: 'gabe',
						password: 'pw-e2e',
						uris: [{ uri: 'https://steam.example' }],
						totp: `steam://${SEED}`,
					},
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
	test('a KeePass seed with a 60-second period becomes an otpauth URI', async ({
		page,
	}) => {
		const name = `__e2e_keepass60_${RUN}`
		await importFile(
			page,
			'KeePass 2',
			keepassFile(name, {
				'TimeOtp-Secret-Base32': SEED,
				'TimeOtp-Period': '60',
			}),
		)
		const login = await readLogin(page, name)
		expect(login.totp).toMatch(/^otpauth:\/\/totp\//)
		expect(login.totp).toContain(`secret=${SEED}`)
		expect(login.totp).toContain('period=60')
		expect(JSON.stringify(login.fields)).not.toContain('TimeOtp-')
	})

	// @e2e login-one-time-codes::a-keepassxc-entry-with-a-code
	test('a KeePassXC otp string goes on the login, not among its fields', async ({
		page,
	}) => {
		const name = `__e2e_keepassxc_${RUN}`
		const uri = `otpauth://totp/Example:jan?secret=${SEED}&amp;issuer=Example`
		await importFile(page, 'KeePass 2', keepassFile(name, { otp: uri }))
		const login = await readLogin(page, name)
		expect(login.totp).toContain(`secret=${SEED}`)
		expect(JSON.stringify(login.fields)).not.toContain('otpauth')
	})

	// @e2e login-one-time-codes::a-cxf-totp-with-an-unknown-algorithm
	test('a CXF TOTP with an unknown algorithm is rejected with a reason and the login imports', async ({
		page,
	}) => {
		const name = `__e2e_cxf_algo_${RUN}`
		await importFile(
			page,
			'FIDO',
			cxfFile(name, [
				BASIC_AUTH,
				{ type: 'totp', secret: SEED, algorithm: 'md5' },
			]),
			{ imported: 1, rejected: [/Unsupported TOTP algorithm/] },
		)
		const login = await readLogin(page, name)
		expect(login.totp || null, 'the login has no code').toBeNull()
	})

	// @e2e login-one-time-codes::a-cxf-item-with-only-a-totp
	test('a CXF item with only a TOTP becomes a login with an empty password and the seed', async ({
		page,
	}) => {
		const name = `__e2e_cxf_only_${RUN}`
		await importFile(
			page,
			'FIDO',
			cxfFile(name, [{ type: 'totp', secret: SEED }]),
		)
		const login = await readLogin(page, name)
		expect(login.totp).toContain(SEED)
		expect(login.key).toBe('')
	})

	// @e2e login-one-time-codes::a-cxf-note-carrying-a-code
	test('a CXF note with a code is one note that holds the seed', async ({
		page,
	}) => {
		const name = `__e2e_cxf_note_${RUN}`
		await importFile(
			page,
			'FIDO',
			cxfFile(name, [
				{ type: 'note', content: 'recovery steps' },
				{ type: 'totp', secret: SEED },
			]),
		)
		const note = await readLogin(page, name)
		expect(note.count).toBe(1)
		expect(note.totp).toContain(SEED)
	})

	// @e2e login-one-time-codes::a-cxf-item-with-two-different-totps
	test('a CXF item with two different TOTPs keeps the first and rejects the second', async ({
		page,
	}) => {
		const name = `__e2e_cxf_two_${RUN}`
		await importFile(
			page,
			'FIDO',
			cxfFile(name, [
				BASIC_AUTH,
				{ type: 'totp', secret: SEED },
				{ type: 'totp', secret: 'GEZDGNBVGY3TQOJQ' },
			]),
			{ imported: 1, rejected: [/second, different one-time code/] },
		)
		const login = await readLogin(page, name)
		expect(login.totp).toContain(SEED)
		expect(login.totp).not.toContain('GEZDGNBVGY3TQOJQ')
	})

	// @e2e login-one-time-codes::a-cxf-passkey-without-an-rp-id
	test('a CXF passkey without an RP id is rejected with a reason and the login imports', async ({
		page,
	}) => {
		const name = `__e2e_cxf_rp_${RUN}`
		await importFile(
			page,
			'FIDO',
			cxfFile(name, [
				BASIC_AUTH,
				{ type: 'passkey', credentialId: 'Y3JlZC0x', key: 'S0VZ' },
			]),
			{ imported: 1, rejected: [/Incomplete CXF passkey/] },
		)
		const login = await readLogin(page, name)
		expect(login.passkeys || null, 'the login has no passkey').toBeNull()
	})
})
