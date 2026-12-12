/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The life of a federated share after it is made, driven in the browser on
 * both sides (openspec/specs/federated-sharing/spec.md): the recipient
 * declines, files, deletes and restores his copy; the owner's partner share
 * follows; an administrator turns outbound sharing off and removes the
 * partner; the owner resumes a suspended share and deletes the secret for
 * good.
 *
 * Needs the same two-instance pair as federated-sharing.spec.ts (read its
 * header): PLAYWRIGHT_BASE_URL is Alice's Nextcloud, KEEPIQ_PARTNER_URL is
 * Bob's. Without KEEPIQ_PARTNER_URL the whole file is skipped.
 *
 *   PLAYWRIGHT_BASE_URL=http://localhost:8080 \
 *   KEEPIQ_PARTNER_URL=http://localhost:8081 \
 *   npx playwright test --config tests/e2e/playwright.config.ts \
 *     tests/e2e/workflows/federated-sharing-lifecycle.spec.ts
 *
 * This file makes seven partner shares, more than Nextcloud's OCM endpoint
 * lets one address post in an hour; on a test pair turn the brute-force
 * protection off on the partner (`occ config:system:set
 * ratelimit.protection.enabled --value=false --type=boolean`) or empty its
 * `oc_ratelimit_entries` between runs, or a share ends in "The other
 * organisation did not answer".
 *
 * Serial: the partner pair, Alice and Bob are set up once; every scenario
 * makes its own secret, so one failing does not take the others with it.
 */
import type { BrowserContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	addPartner,
	ADMIN,
	cloudIdOf,
	HERE,
	incomingRow,
	login,
	openDetail,
	openEdit,
	openList,
	openPartners,
	openShareDialog,
	optInToReceive,
	PARTNER,
	partnerRow,
	partnerShareRow,
	removeAllPartners,
	rowsNamed,
	saveEdit,
	shareWithPartnerUser,
	storeLogin,
} from './_federation.ts'
import { readSecretValue } from './_vault-actions.ts'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
} from './_vault-users.ts'
import { gotoVaultRoute } from './_workflow-helpers.ts'

type Side = { context: BrowserContext; page: Page }

const DECLINED = /Declined: they removed their copy/
const SUSPENDED = /Stopped: their organisation could not be reached/

/** Change the password of an owner's secret through the edit dialog. */
async function typeNewPassword(
	page: Page,
	id: string,
	value: string,
): Promise<void> {
	await openEdit(page, id)
	await page
		.locator('.secret-form input[type="password"]')
		.first()
		.fill(value, { force: true })
}

/** Delete a secret from its detail sidebar (it goes to the trash). */
async function deleteFromDetail(page: Page, id: string): Promise<void> {
	await openDetail(page, id)
	await page.getByTestId('secret-detail-more').locator('button').first().click()
	await page.getByTestId('secret-detail-delete').locator('button').click()
	const dialog = page.getByTestId('secret-delete-dialog')
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByTestId('secret-delete-confirm').click()
	await expect(dialog).toHaveCount(0, { timeout: 30_000 })
}

/**
 * Run Restore or Delete for good on one row of the trash, through the
 * selection strip and its confirmation dialog. Leaves the dialog open on its
 * result so the caller can read what it says.
 */
async function runOnTrashed(
	page: Page,
	name: string,
	action: 'restore' | 'purge',
): Promise<void> {
	await gotoVaultRoute(page, 'password-health')
	await gotoVaultRoute(page, 'trash')
	const row = page.locator('.secret-list-item').filter({ hasText: name }).first()
	await expect(row).toBeVisible({ timeout: 30_000 })
	const box = page.getByRole('checkbox', { name: `Select ${name}`, exact: true })
	await box.evaluate((el: HTMLInputElement) => el.click())
	await expect(box).toBeChecked()
	await page.getByTestId(`bulk-open-${action}`).click()
	const dialog = page.getByTestId('bulk-state-dialog')
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await dialog.getByTestId('bulk-state-run').click()
	await expect(dialog.getByTestId('bulk-state-run')).toHaveCount(0, {
		timeout: 60_000,
	})
}

/** Close the bulk dialog left open by runOnTrashed. */
async function closeBulkDialog(page: Page): Promise<void> {
	await page.getByTestId('bulk-state-close').click()
	await expect(page.getByTestId('bulk-state-dialog')).toHaveCount(0, {
		timeout: 15_000,
	})
}

/** Turn a partner's outbound switch on the open admin page on or off. */
async function setOutbound(page: Page, base: string, on: boolean): Promise<void> {
	await openPartners(page)
	const box = partnerRow(page, base).locator('input[type="checkbox"]').nth(0)
	if ((await box.isChecked()) !== on) {
		const saved = page.waitForResponse(
			(r) =>
				r.url().includes('/federation/partners/')
				&& r.request().method() !== 'GET',
		)
		await box.evaluate((el: HTMLInputElement) => el.click())
		expect((await saved).status()).toBeLessThan(300)
	}
	await openPartners(page)
	await expect(
		partnerRow(page, base).locator('input[type="checkbox"]').nth(0),
	).toBeChecked({ checked: on })
}

test.describe.configure({ mode: 'serial' })

test.describe('the life of a federated share', () => {
	test.skip(
		PARTNER === '' || HERE === '',
		'needs KEEPIQ_PARTNER_URL: a second Keepiq to federate with',
	)
	test.setTimeout(240_000)

	const alice = newVaultUser('fedlalice')
	const bob = newVaultUser('fedlbob')
	const stamp = Date.now().toString(36)
	let here: Side
	let there: Side
	let aliceSide: Side
	let bobSide: Side
	let bobCloudId = ''

	/** Alice stores a login and shares it with Bob; Bob accepts. Returns both ids. */
	async function sharedAndAccepted(
		name: string,
		value: string,
	): Promise<{ sourceId: string; copyId: string }> {
		const sourceId = await storeLogin(aliceSide.page, name, value)
		await shareWithPartnerUser(
			aliceSide.page,
			name,
			bobCloudId,
			alice.masterPassword,
		)
		const row = await incomingRow(bobSide.page, name)
		await row.getByTestId('incoming-share-accept').click()
		await expect(row.getByTestId('incoming-share-open')).toBeVisible({
			timeout: 60_000,
		})
		await expect
			.poll(async () => (await rowsNamed(bobSide.page, name)).length, {
				timeout: 30_000,
			})
			.toBe(1)
		const copyId = (await rowsNamed(bobSide.page, name))[0].id
		expect(await readSecretValue(bobSide.page, copyId)).toBe(value)
		return { sourceId, copyId }
	}

	test.beforeAll(async ({ browser }) => {
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await createUsers(apiHere, [alice])
		await createUsers(apiThere, [bob])
		await apiHere.dispose()
		await apiThere.dispose()
		bobCloudId = cloudIdOf(bob.uid, PARTNER)

		// GIVEN: the two instances are each other's partner.
		here = await login(browser, HERE, ADMIN)
		there = await login(browser, PARTNER, ADMIN)
		await openPartners(here.page)
		await removeAllPartners(here.page)
		await openPartners(there.page)
		await removeAllPartners(there.page)
		await addPartner(here.page, PARTNER)
		await addPartner(there.page, HERE)

		aliceSide = await login(browser, HERE, alice)
		await setUpVault(aliceSide.page, alice)
		bobSide = await login(browser, PARTNER, bob)
		await setUpVault(bobSide.page, bob)
		await optInToReceive(bobSide.page, bob)
	})

	test.afterAll(async () => {
		for (const side of [here, there]) {
			if (side) {
				await openPartners(side.page).catch(() => undefined)
				await removeAllPartners(side.page).catch(() => undefined)
			}
		}
		for (const side of [here, there, aliceSide, bobSide]) {
			await side?.context.close().catch(() => undefined)
		}
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await deleteUsers(apiHere, [alice])
		await deleteUsers(apiThere, [bob])
		await apiHere.dispose()
		await apiThere.dispose()
	})

	test('Bob declines a pending share and Alice sees it declined at once', async () => {
		// @e2e federated-sharing::bob-declines-a-pending-share
		const name = `Declined portal ${stamp}`
		await storeLogin(aliceSide.page, name, 'decline-Pa55word!')
		await shareWithPartnerUser(
			aliceSide.page,
			name,
			bobCloudId,
			alice.masterPassword,
		)
		await expect(partnerShareRow(aliceSide.page, bob.uid)).toContainText(
			/Shared/,
		)

		const row = await incomingRow(bobSide.page, name)
		await expect(row.getByTestId('incoming-share-status')).toHaveText(
			/Waiting for your answer/,
		)
		await row.getByTestId('incoming-share-decline').click()
		await expect(row.getByTestId('incoming-share-status')).toHaveText(
			/Declined/,
			{ timeout: 30_000 },
		)
		await expect(row.getByTestId('incoming-share-accept')).toHaveCount(0)
		// Nothing landed in Bob's vault.
		expect(await rowsNamed(bobSide.page, name)).toHaveLength(0)

		// Alice's share shows as declined as soon as she looks.
		await openShareDialog(aliceSide.page, name)
		const mine = partnerShareRow(aliceSide.page, bob.uid)
		await expect(mine.getByTestId('federated-share-state')).toHaveText(
			DECLINED,
			{ timeout: 30_000 },
		)
	})

	test('Bob files his read-only copy in a folder of his own', async () => {
		// @e2e federated-sharing::bob-files-his-copy-in-a-folder
		const name = `Filed portal ${stamp}`
		const { copyId } = await sharedAndAccepted(name, 'filed-Pa55word!')
		const folder = await api(bobSide.page, 'POST', '/folders', {
			name: `Partners ${stamp}`,
		})
		expect(folder.status, JSON.stringify(folder.body)).toBeLessThan(300)
		const folderId = String(folder.body.id ?? folder.body.folderId)

		await openDetail(bobSide.page, copyId)
		await expect(
			bobSide.page.getByTestId('secret-detail-federated'),
		).toBeVisible()
		await bobSide.page
			.getByTestId('secret-detail-more')
			.locator('button')
			.first()
			.click()
		await bobSide.page
			.getByTestId('secret-detail-move')
			.locator('button')
			.click()
		const dialog = bobSide.page.getByTestId('move-dialog')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await dialog.getByTestId('destination-select').locator('input').click()
		await bobSide.page
			.locator('.vs__dropdown-option')
			.filter({ hasText: `Partners ${stamp}` })
			.first()
			.click()
		await dialog.getByTestId('move-dialog-save').click()
		await expect(dialog).toHaveCount(0, { timeout: 30_000 })

		// The folder is stored; the value, name and read-only sharing are not touched.
		await expect
			.poll(
				async () =>
					String(
						(await api(bobSide.page, 'GET', `/secrets/${copyId}`)).body
							?.folderId,
					),
				{ timeout: 30_000 },
			)
			.toBe(folderId)
		expect(await readSecretValue(bobSide.page, copyId)).toBe('filed-Pa55word!')
		await openDetail(bobSide.page, copyId)
		await expect(bobSide.page.locator('.secret-detail').first()).toContainText(
			name,
		)
		await expect(
			bobSide.page.getByTestId('secret-detail-federated'),
		).toBeVisible()
		await expect(bobSide.page.getByTestId('secret-detail-edit')).toHaveCount(0)
		await expect(bobSide.page.getByTestId('secret-detail-share')).toHaveCount(0)
	})

	test('Bob deletes his copy, Alice sees it declined, and he restores it', async () => {
		// @e2e federated-sharing::bob-deletes-his-copy
		// @e2e federated-sharing::bob-restores-his-copy
		const name = `Trashed portal ${stamp}`
		const { sourceId, copyId } = await sharedAndAccepted(name, 'trash-Pa55word!')

		// Bob moves his copy to the trash.
		await deleteFromDetail(bobSide.page, copyId)
		await openShareDialog(aliceSide.page, name)
		await expect(
			partnerShareRow(aliceSide.page, bob.uid).getByTestId(
				'federated-share-state',
			),
		).toHaveText(DECLINED, { timeout: 30_000 })
		await aliceSide.page.keyboard.press('Escape')

		// Alice's later change is not sent to Bob.
		await typeNewPassword(aliceSide.page, sourceId, 'while-declined-Pa55!')
		await saveEdit(aliceSide.page)
		expect(await readSecretValue(bobSide.page, copyId)).toBe('trash-Pa55word!')

		// Bob restores it from the trash: the share is live again.
		await runOnTrashed(bobSide.page, name, 'restore')
		await expect(
			bobSide.page.getByTestId('bulk-state-federated-ended'),
		).toHaveCount(0)
		await closeBulkDialog(bobSide.page)
		await openShareDialog(aliceSide.page, name)
		await expect(
			partnerShareRow(aliceSide.page, bob.uid).getByTestId(
				'federated-share-state',
			),
		).toHaveText(/^\s*Shared\s*$/, { timeout: 30_000 })
		await aliceSide.page.keyboard.press('Escape')
		// His copy holds the value the share last received ...
		expect(await readSecretValue(bobSide.page, copyId)).toBe('trash-Pa55word!')
		await openList(bobSide.page)
		await expect(
			bobSide.page.locator('.secret-list-item').filter({ hasText: name }),
		).toHaveCount(1)

		// ... and Alice's next save reaches it.
		await typeNewPassword(aliceSide.page, sourceId, 'after-restore-Pa55!')
		await saveEdit(aliceSide.page)
		await expect
			.poll(async () => readSecretValue(bobSide.page, copyId), {
				timeout: 60_000,
			})
			.toBe('after-restore-Pa55!')
	})

	test('a copy restored after the owner revoked the share stays read-only and says the share ended', async () => {
		// @e2e federated-sharing::the-owner-revoked-the-share-meanwhile
		const name = `Ended portal ${stamp}`
		const { copyId } = await sharedAndAccepted(name, 'ended-Pa55word!')
		await deleteFromDetail(bobSide.page, copyId)

		// Alice revokes the (now declined) share afterwards.
		await openShareDialog(aliceSide.page, name)
		const mine = partnerShareRow(aliceSide.page, bob.uid)
		await expect(mine.getByTestId('federated-share-state')).toHaveText(
			DECLINED,
			{
				timeout: 30_000,
			},
		)
		await mine.getByTestId('federated-share-revoke').click()
		await expect(mine).toHaveCount(0, { timeout: 30_000 })
		await aliceSide.page.keyboard.press('Escape')

		await runOnTrashed(bobSide.page, name, 'restore')
		await expect(
			bobSide.page.getByTestId('bulk-state-federated-ended'),
		).toContainText(
			'A restored copy came from a share that has ended. It stays read-only.',
		)
		await closeBulkDialog(bobSide.page)
		// Back, read-only, with the value it had.
		expect(await readSecretValue(bobSide.page, copyId)).toBe('ended-Pa55word!')
		await openDetail(bobSide.page, copyId)
		await expect(bobSide.page.getByTestId('secret-detail-edit')).toHaveCount(0)
		await expect(bobSide.page.getByTestId('secret-detail-share')).toHaveCount(0)
		// Alice's share stays revoked: it is not listed as live again.
		await openShareDialog(aliceSide.page, name)
		await expect(partnerShareRow(aliceSide.page, bob.uid)).toHaveCount(0)
	})

	test('with outbound sharing to the partner off, the save stops and names it; on again, it reaches Bob', async () => {
		// @e2e federated-sharing::sharing-to-bobs-partner-is-turned-off
		const name = `Outbound portal ${stamp}`
		const { sourceId, copyId } = await sharedAndAccepted(
			name,
			'outbound-Pa55word!',
		)

		await setOutbound(here.page, PARTNER, false)
		await typeNewPassword(aliceSide.page, sourceId, 'outbound-off-Pa55!')
		await aliceSide.page
			.getByRole('button', { name: 'Save', exact: true })
			.evaluate((el: HTMLElement) => el.click())
		const error = aliceSide.page.getByTestId('secret-edit-error')
		await expect(error).toBeVisible({ timeout: 60_000 })
		await expect(error).toContainText(/turned off/i)
		// Nothing saved: the dialog stays open, Alice's value and Bob's copy are the old ones.
		await expect(aliceSide.page.locator('.secret-form')).toBeVisible()
		await aliceSide.page.keyboard.press('Escape')
		expect(await readSecretValue(aliceSide.page, sourceId)).toBe(
			'outbound-Pa55word!',
		)
		expect(await readSecretValue(bobSide.page, copyId)).toBe(
			'outbound-Pa55word!',
		)
		// Bob's share stays active (the share dialog hides partner sharing
		// while no partner is outbound, so this is read from the server).
		const shares = await api(
			aliceSide.page,
			'GET',
			`/secrets/${sourceId}/federated-shares`,
		)
		expect(
			(shares.body as Array<{ recipientCloudId: string; status: string }>)
				.filter((r) => r.recipientCloudId.includes(bob.uid))
				.map((r) => r.status),
		).toEqual(['active'])

		await setOutbound(here.page, PARTNER, true)
		await openShareDialog(aliceSide.page, name)
		await expect(
			partnerShareRow(aliceSide.page, bob.uid).getByTestId(
				'federated-share-state',
			),
		).toHaveText(/^\s*Shared\s*$/)
		await aliceSide.page.keyboard.press('Escape')
		await typeNewPassword(aliceSide.page, sourceId, 'outbound-on-Pa55!')
		await saveEdit(aliceSide.page)
		await expect
			.poll(async () => readSecretValue(bobSide.page, copyId), {
				timeout: 60_000,
			})
			.toBe('outbound-on-Pa55!')
	})

	test('a removed partner suspends the share on the next save, and only the suspended share offers Resume', async () => {
		// @e2e federated-sharing::a-removed-partner-suspends-the-share
		// @e2e federated-sharing::only-a-suspended-share-resumes
		const name = `Suspended portal ${stamp}`
		const { sourceId, copyId } = await sharedAndAccepted(
			name,
			'suspend-Pa55word!',
		)

		// An active share offers no Resume.
		await openShareDialog(aliceSide.page, name)
		const mine = partnerShareRow(aliceSide.page, bob.uid)
		await expect(mine.getByTestId('federated-share-state')).toHaveText(
			/^\s*Shared\s*$/,
		)
		await expect(mine.getByTestId('federated-share-resume')).toHaveCount(0)
		const shareId = (await mine.getAttribute('data-testid'))?.replace(
			'federated-share-row-',
			'',
		)
		await aliceSide.page.keyboard.press('Escape')
		// ... and a resume request for it is answered "share not found".
		const early = await api(
			aliceSide.page,
			'POST',
			`/federated-shares/${shareId}/resume`,
			{},
		)
		expect(early.status).toBe(404)

		// The administrator removes the partner; Alice saves a new password.
		await openPartners(here.page)
		await partnerRow(here.page, PARTNER).getByTestId('federation-remove').click()
		await expect(partnerRow(here.page, PARTNER)).toHaveCount(0, {
			timeout: 30_000,
		})
		await typeNewPassword(aliceSide.page, sourceId, 'partner-gone-Pa55!')
		await saveEdit(aliceSide.page)
		// The save went through; Bob's copy did not get the new value.
		expect(await readSecretValue(aliceSide.page, sourceId)).toBe(
			'partner-gone-Pa55!',
		)
		expect(await readSecretValue(bobSide.page, copyId)).toBe('suspend-Pa55word!')
		// Alice's lookup of Bob answers not_a_partner with 403 ...
		const lookup = await api(
			aliceSide.page,
			'POST',
			'/federation/recipient-certificate',
			{
				cloudId: bobCloudId,
			},
		)
		expect(lookup.status).toBe(403)
		expect(JSON.stringify(lookup.body)).toContain('not_a_partner')
		// ... and Bob's share is suspended (read from the server: with no
		// partner left the share dialog shows no partner sharing at all).
		const after = await api(
			aliceSide.page,
			'GET',
			`/secrets/${sourceId}/federated-shares`,
		)
		expect(
			(after.body as Array<{ recipientCloudId: string; status: string }>)
				.filter((r) => r.recipientCloudId.includes(bob.uid))
				.map((r) => r.status),
		).toEqual(['suspended'])

		// Bob's organisation is a partner again: the share shows as stopped,
		// and only now is Resume offered.
		await addPartner(here.page, PARTNER)
		await openShareDialog(aliceSide.page, name)
		await expect(mine.getByTestId('federated-share-state')).toHaveText(
			SUSPENDED,
			{
				timeout: 30_000,
			},
		)
		await expect(mine.getByTestId('federated-share-resume')).toBeVisible()
		await aliceSide.page.keyboard.press('Escape')
	})

	test("Alice saves without Bob's organisation, his share stops, and Resume brings him the current value", async () => {
		// @e2e federated-sharing::alice-resumes-bobs-share-once-his-server-is-back
		const name = `Resumed portal ${stamp}`
		const { sourceId, copyId } = await sharedAndAccepted(
			name,
			'resume-Pa55word!',
		)

		// Bob's organisation can't take the save; Alice saves without it.
		await setOutbound(here.page, PARTNER, false)
		await typeNewPassword(aliceSide.page, sourceId, 'saved-without-Pa55!')
		await aliceSide.page
			.getByRole('button', { name: 'Save', exact: true })
			.evaluate((el: HTMLElement) => el.click())
		const without = aliceSide.page.getByTestId('save-without-unreachable')
		await expect(without).toBeVisible({ timeout: 60_000 })
		await without.click()
		await expect(aliceSide.page.locator('.secret-form')).toHaveCount(0, {
			timeout: 60_000,
		})
		expect(await readSecretValue(aliceSide.page, sourceId)).toBe(
			'saved-without-Pa55!',
		)
		expect(await readSecretValue(bobSide.page, copyId)).toBe('resume-Pa55word!')

		// It can be reached again: the share is stopped, with Resume.
		await setOutbound(here.page, PARTNER, true)
		await openShareDialog(aliceSide.page, name)
		const mine = partnerShareRow(aliceSide.page, bob.uid)
		await expect(mine.getByTestId('federated-share-state')).toHaveText(
			SUSPENDED,
			{
				timeout: 30_000,
			},
		)
		await mine.getByTestId('federated-share-resume').click()
		await expect(mine.getByTestId('federated-share-state')).toHaveText(
			/^\s*Shared\s*$/,
			{ timeout: 60_000 },
		)
		await expect(mine.getByTestId('federated-share-resume')).toHaveCount(0)
		await expect(
			aliceSide.page.getByTestId('federated-share-error'),
		).toHaveCount(0)
		// Bob's server was told and pulled the current value.
		await expect
			.poll(async () => readSecretValue(bobSide.page, copyId), {
				timeout: 60_000,
			})
			.toBe('saved-without-Pa55!')
	})

	test("deleting the secret for good removes Bob's copy", async () => {
		// @e2e federated-sharing::deleting-the-secret-for-good-removes-bobs-copy
		const name = `Purged portal ${stamp}`
		const { sourceId } = await sharedAndAccepted(name, 'purge-Pa55word!')

		await deleteFromDetail(aliceSide.page, sourceId)
		await runOnTrashed(aliceSide.page, name, 'purge')
		await closeBulkDialog(aliceSide.page)

		await expect
			.poll(async () => (await rowsNamed(bobSide.page, name)).length, {
				timeout: 90_000,
			})
			.toBe(0)
		await openList(bobSide.page)
		await expect(
			bobSide.page.locator('.secret-list-item').filter({ hasText: name }),
		).toHaveCount(0)
	})
})
