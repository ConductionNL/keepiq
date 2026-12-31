/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Deep workflow e2e for secret import (secret-import §8).
 *
 * Drives the two UI-observable flows:
 *   - import a small generic CSV: unlock -> open wizard -> upload -> mapping
 *     preview -> folders -> duplicates (none) -> commit -> summary counts ->
 *     the imported secret is visible in the vault list.
 *   - import a synthetic Passwork JSON export picked as "Passwork (JSON
 *     export)": the secret lands under its vault folder.
 *   - re-import the same file: the duplicates step lists every row, skip-all is
 *     the default, the summary reports them skipped, and the vault count is
 *     unchanged.
 *
 * The server-only / API-contract scenarios (chunk-cap 413, partial-chunk
 * per-index failure, no-active-suite 412, plaintext-never-on-the-wire envelope
 * validation) carry an `@e2e exclude` directive on their spec scenarios per
 * gate-19 and are covered by PHPUnit (ImportControllerTest / ImportServiceTest)
 * and the import-store vitest (plaintext-never-in-request-body assertion).
 *
 * Environment assumptions match the other workflow specs: the keepiq app is
 * enabled and the admin owns one active EncryptionSuite seeded with the dev
 * master password.
 */
import { expect, test } from '@playwright/test'
import { withStore } from './_vault-actions.ts'
import { api } from './_vault-users.ts'
import {
	clickOverflowAction,
	DEV_MASTER_PASSWORD,
	gotoLockSettled,
	gotoVaultRoute,
	unlockVault,
} from './_workflow-helpers.ts'

const CSV =
	'name,url,username,password,folder\n'
	+ 'E2E Import Sample,https://e2e-import.test,e2euser,e2epass,E2E Imports\n'

test.describe('secret import', () => {
	test('imports a generic CSV and the secret appears in the vault', async ({
		page,
	}) => {
		// @e2e secret-import::csv-columns-adjusted-before-commit
		// @e2e secret-import::summary-after-a-mixed-import
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')

		// Import lives in the actions bar's "Actions" overflow. The helper
		// clicks the NcActionButton's INNER button — the
		// testid sits on the presentational <li>, whose click fires nothing.
		await clickOverflowAction(page, 'import-secrets')

		// Upload the CSV via the file input (read entirely client-side).
		await page.getByTestId('import-file').setInputFiles({
			name: 'sample.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from(CSV),
		})

		// Mapping preview -> folders -> duplicates -> commit. Scope the wizard
		// buttons to the modal so the toolbar "Import" button never matches.
		const wizard = page.locator('.modal-container')
		await expect(page.getByText(/rows? parsed/i)).toBeVisible({
			timeout: 20_000,
		})
		await wizard.getByRole('button', { name: /^Next$/ }).click() // mapping -> folders
		await wizard.getByRole('button', { name: /^Next$/ }).click() // folders -> duplicates
		await wizard.getByRole('button', { name: /^Import$/ }).click() // duplicates -> commit

		await expect(page.getByText(/Imported:\s*1/)).toBeVisible({
			timeout: 30_000,
		})
		// Several "Close" affordances exist (the modal X icon + footer button);
		// the modal X reliably dismisses the wizard.
		await wizard.getByRole('button', { name: 'Close' }).last().click()

		await expect(page.getByText('E2E Import Sample')).toBeVisible({
			timeout: 20_000,
		})
	})

	test('re-importing the same file flags duplicates and skip-all leaves the vault unchanged', async ({
		page,
	}) => {
		// @e2e secret-import::re-import-of-the-same-file
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')

		// Import lives in the actions bar's "Actions" overflow. The helper
		// clicks the NcActionButton's INNER button — the
		// testid sits on the presentational <li>, whose click fires nothing.
		await clickOverflowAction(page, 'import-secrets')
		await page.getByTestId('import-file').setInputFiles({
			name: 'sample.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from(CSV),
		})
		const wizard = page.locator('.modal-container')
		await expect(page.getByText(/rows? parsed/i)).toBeVisible({
			timeout: 20_000,
		})
		await wizard.getByRole('button', { name: /^Next$/ }).click()
		await wizard.getByRole('button', { name: /^Next$/ }).click()

		// Duplicates step: the previously-imported row is listed; skip is default.
		await expect(page.getByText(/match(es)? an existing secret/i)).toBeVisible({
			timeout: 20_000,
		})
		await wizard.getByRole('button', { name: /^Import$/ }).click()

		await expect(page.getByText(/Skipped duplicates:\s*1/)).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByText(/Imported:\s*0/)).toBeVisible()
	})

	test('imports a Passwork JSON export and the secret appears in its vault folder', async ({
		page,
	}) => {
		// @e2e secret-import::passwork-json-export-imported-through-the-wizard
		// A synthetic export in Passwork's flat shape; the name is unique per run
		// so a rerun against the same vault never lands on the duplicates step.
		const name = `E2E Passwork ${Date.now()}`
		const exportJson = JSON.stringify({
			vaults: [
				{
					id: 'v1',
					name: 'E2E Passwork vault',
					folders: [{ id: 'f1', name: 'Servers', parentId: null }],
				},
			],
			passwords: [
				{
					vaultName: 'E2E Passwork vault',
					path: [{ id: 'f1', name: 'Servers' }],
					folderId: 'f1',
					fields: {
						name,
						login: 'e2e-passwork',
						password: 'e2e-passwork-pass',
						url: 'https://e2e-passwork.test',
						note: 'Synthetic test data',
					},
				},
			],
		})

		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		await clickOverflowAction(page, 'import-secrets')

		const wizard = page.locator('.modal-container')
		await wizard.getByRole('combobox', { name: 'Source format' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: 'Passwork (JSON export)' })
			.first()
			.click()
		await page.getByTestId('import-file').setInputFiles({
			name: 'passwork-export.json',
			mimeType: 'application/json',
			buffer: Buffer.from(exportJson),
		})

		await expect(page.getByText(/rows? parsed/i)).toBeVisible({
			timeout: 20_000,
		})
		await wizard.getByRole('button', { name: /^Next$/ }).click() // mapping -> folders
		await wizard.getByRole('button', { name: /^Next$/ }).click() // folders -> duplicates
		await wizard.getByRole('button', { name: /^Import$/ }).click() // duplicates -> commit

		await expect(page.getByText(/Imported:\s*1/)).toBeVisible({
			timeout: 30_000,
		})
		await wizard.getByRole('button', { name: 'Close' }).last().click()

		await expect(page.getByText(name)).toBeVisible({ timeout: 20_000 })
	})

	test('keeps a Passwork vault named with a slash as one folder, creates an empty vault and masks a password field', async ({
		page,
	}) => {
		// @e2e secret-import::a-slash-in-a-vault-or-folder-name-stays-in-one-folder
		// @e2e secret-import::empty-vaults-and-folders-are-created
		// @e2e secret-import::a-password-custom-field-starts-masked
		// Synthetic export: a vault whose name holds a slash, an empty vault, and
		// one password with a password-type custom field and tags.
		const run = Date.now()
		const name = `E2E Passwork slash ${run}`
		const vault = `E2E Clients A/B ${run}`
		const emptyVault = `E2E Empty vault ${run}`
		const exportJson = JSON.stringify({
			vaults: [
				{ id: 'v1', name: vault, folders: [] },
				{ id: 'v2', name: emptyVault, folders: [] },
			],
			passwords: [
				{
					vaultId: 'v1',
					fields: {
						name,
						login: 'e2e-slash',
						password: 'e2e-slash-pass',
						custom: [
							{
								name: 'Root password',
								value: 'e2e-hidden-value',
								type: 'password',
							},
						],
					},
					tags: ['e2e-passwork-tag'],
				},
			],
		})

		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		await clickOverflowAction(page, 'import-secrets')

		const wizard = page.locator('.modal-container')
		await wizard.getByRole('combobox', { name: 'Source format' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: 'Passwork (JSON export)' })
			.first()
			.click()
		await page.getByTestId('import-file').setInputFiles({
			name: 'passwork-export.json',
			mimeType: 'application/json',
			buffer: Buffer.from(exportJson),
		})

		await expect(page.getByText(/rows? parsed/i)).toBeVisible({
			timeout: 20_000,
		})
		await wizard.getByRole('button', { name: /^Next$/ }).click()
		await wizard.getByRole('button', { name: /^Next$/ }).click()
		await wizard.getByRole('button', { name: /^Import$/ }).click()
		await expect(page.getByText(/Imported:\s*1/)).toBeVisible({
			timeout: 30_000,
		})
		await wizard.getByRole('button', { name: 'Close' }).last().click()

		// The folder tree holds the slashed vault as one folder and the empty vault.
		const folders = await page.evaluate(async () => {
			const oc = (window as any).OC
			const response = await fetch(
				oc.generateUrl('/apps/keepiq/api/v1/folders'),
				{ headers: { requesttoken: oc.requestToken } },
			)
			return response.json()
		})
		const names = (folders as Array<{ name: string }>).map((f) => f.name)
		// A folder name may not hold a slash; it stays one folder, with a dash.
		expect(names).toContain(vault.replace('/', '-'))
		expect(names).toContain(emptyVault)
		expect(names).not.toContain(`E2E Clients A`)

		// The item carries the tag, and its password field is masked.
		await expect(page.getByText(name)).toBeVisible({ timeout: 20_000 })
		await page.getByText(name).first().click()
		await expect(page.getByText('e2e-passwork-tag').first()).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.getByText('Root password').first()).toBeVisible()
		await expect(page.getByText('e2e-hidden-value')).toHaveCount(0)
	})

	/**
	 * Import a synthetic two-vault Passwork export through the wizard.
	 *
	 * @param page The page.
	 * @param vaults The two vault names.
	 * @param asTeamFolders Whether to leave the team-folder option on.
	 * @param checkRows Optional checks on the folders step before going on.
	 */
	async function importTwoVaults(
		page,
		vaults: string[],
		asTeamFolders: boolean,
		checkRows?: () => Promise<void>,
	) {
		const exportJson = JSON.stringify({
			vaults: vaults.map((name, i) => ({ id: `v${i}`, name, folders: [] })),
			passwords: vaults.map((vault, i) => ({
				vaultId: `v${i}`,
				fields: {
					name: `${vault} item`,
					login: 'e2e',
					password: 'e2e-pass',
				},
			})),
		})
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		await clickOverflowAction(page, 'import-secrets')

		const wizard = page.locator('.modal-container')
		await wizard.getByRole('combobox', { name: 'Source format' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: 'Passwork (JSON export)' })
			.first()
			.click()
		await page.getByTestId('import-file').setInputFiles({
			name: 'passwork-export.json',
			mimeType: 'application/json',
			buffer: Buffer.from(exportJson),
		})
		await expect(page.getByText(/rows? parsed/i)).toBeVisible({
			timeout: 20_000,
		})
		await wizard.getByRole('button', { name: /^Next$/ }).click()
		const option = page.getByTestId('import-vault-team-folders')
		const teamFolderChoice = wizard.getByRole('radio', {
			name: 'Import each Passwork vault as a team folder',
		})
		await expect(teamFolderChoice).toBeChecked()
		// A vault matched to an existing team folder shows that folder's members
		// read-only, so only the rows checked by the caller skip the picker.
		for (const vault of checkRows ? [] : vaults) {
			await expect(
				option.getByRole('combobox', { name: `Members of ${vault}` }),
			).toBeVisible()
		}
		if (checkRows) {
			await checkRows()
		}
		if (!asTeamFolders) {
			await wizard
				.getByRole('radio', {
					name: 'Keep the source folders in my own vault',
				})
				.check({ force: true })
			await expect(option.getByRole('combobox')).toHaveCount(0)
		}
		await wizard.getByRole('button', { name: /^Next$/ }).click()
		await wizard.getByRole('button', { name: /^Import$/ }).click()
		await expect(page.getByText(/Imported:\s*2/)).toBeVisible({
			timeout: 30_000,
		})
	}

	/**
	 * The names of the folders the user owns as team folders.
	 *
	 * @param page The page.
	 * @return The folder names.
	 */
	async function teamFolderNames(page): Promise<string[]> {
		return page.evaluate(async () => {
			const oc = (window as any).OC
			const get = async (path: string) =>
				(
					await fetch(oc.generateUrl(path), {
						headers: { requesttoken: oc.requestToken },
					})
				).json()
			const folders = await get('/apps/keepiq/api/v1/folders')
			const teams = await get('/apps/keepiq/api/v1/team-folders')
			const shared = new Set(
				(teams.owned ?? []).map((tf: { folderId: string }) =>
					String(tf.folderId),
				),
			)
			return folders
				.filter((f: { id: string }) => shared.has(String(f.id)))
				.map((f: { name: string }) => f.name)
		})
	}

	test('imports each Passwork vault as a team folder owned by the importer', async ({
		page,
	}) => {
		// @e2e secret-import::each-vault-becomes-a-team-folder-with-the-picked-members
		const run = Date.now()
		const vaults = [`E2E Ops ${run}`, `E2E Finance ${run}`]
		await importTwoVaults(page, vaults, true)
		await expect(page.getByText(/Team folders shared:\s*2/)).toBeVisible()
		await expect(page.getByTestId('import-team-folder-failures')).toHaveCount(0)

		const names = await teamFolderNames(page)
		expect(names).toEqual(expect.arrayContaining(vaults))
	})

	test('imports Passwork vaults as private folders with the option off', async ({
		page,
	}) => {
		// @e2e secret-import::the-option-off-imports-private-folders
		const run = Date.now()
		const vaults = [`E2E Private A ${run}`, `E2E Private B ${run}`]
		await importTwoVaults(page, vaults, false)
		await expect(page.getByText(/Team folders shared/)).toHaveCount(0)

		const names = await teamFolderNames(page)
		expect(names).not.toContain(vaults[0])
		expect(names).not.toContain(vaults[1])
	})

	test('moves a matched vault into its existing team folder and shares the other as a new one', async ({
		page,
	}) => {
		// @e2e secret-import::the-commit-follows-the-rows
		const run = Date.now()
		const existing = `E2E Existing ${run}`
		const fresh = `E2E New ${run}`

		// An existing team folder named like the first vault, owned by the importer.
		await gotoLockSettled(page)
		await unlockVault(page, DEV_MASTER_PASSWORD)
		await gotoVaultRoute(page, 'secrets')
		const folder = await api(page, 'POST', '/folders', { name: existing })
		expect(folder.status).toBe(201)
		await withStore(
			page,
			'teamFolder',
			'async (store, folderId) => store.shareFolder(folderId)',
			folder.body.id,
		)

		await importTwoVaults(page, [existing, fresh], true, async () => {
			await expect(
				page.getByTestId(`import-vault-row-${existing}`),
			).toContainText(`Existing: ${existing}`)
			await expect(
				page.getByTestId(`import-vault-row-${fresh}`),
			).toContainText(`New: ${fresh}`)
			await expect(
				page.getByTestId(`import-vault-existing-members-${existing}`),
			).toBeVisible()
			await expect(
				page.getByRole('combobox', { name: `Members of ${fresh}` }),
			).toBeVisible()
		})

		const placements = page.getByTestId('import-vault-placement')
		await expect(
			placements.filter({
				hasText: `${existing}: moved into the existing team folder ${existing}`,
			}),
		).toHaveCount(1)
		await expect(
			placements.filter({
				hasText: `${fresh}: shared as the new team folder ${fresh}`,
			}),
		).toHaveCount(1)
		await expect(page.getByTestId('import-team-folder-failures')).toHaveCount(0)

		// The matched vault's item now lives in the existing team folder, and the
		// other vault is a team folder of its own.
		const inFolder = await withStore<string[]>(
			page,
			'secret',
			'async (store, folderId) => (await store.fetchAllSecrets({ folderId })).map((s) => s.name)',
			folder.body.id,
		)
		expect(inFolder).toContain(`${existing} item`)
		expect(await teamFolderNames(page)).toEqual(
			expect.arrayContaining([existing, fresh]),
		)
	})
})
