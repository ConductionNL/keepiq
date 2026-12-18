/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A partner renews its Keepiq root (openspec/specs/federated-sharing/spec.md):
 * the partner's administrator renews it in the browser, the owner's save to a
 * user there stops until the new root is trusted here, and an administrator
 * here trusts it by accepting the announced renewal or by re-pinning by hand.
 *
 * Needs the same two-instance pair as federated-sharing.spec.ts (read its
 * header and the rate-limit note in federated-sharing-lifecycle.spec.ts):
 * PLAYWRIGHT_BASE_URL is Alice's Nextcloud, KEEPIQ_PARTNER_URL is Bob's.
 * Without KEEPIQ_PARTNER_URL the whole file is skipped.
 *
 * This file renews the PARTNER's root twice. The other federation files pin
 * whatever root the partner publishes when they start, so they are not
 * affected; anything else that pinned the partner's old root has to re-pin.
 */
import type { Page } from '@playwright/test'
import type { Side } from './_federation.ts'

import { expect, test } from '@playwright/test'
import {
	addPartner,
	ADMIN,
	cloudIdOf,
	HERE,
	login,
	openPartners,
	optInToReceive,
	ownFingerprint,
	PARTNER,
	partnerRow,
	partnerShareStatuses,
	removeAllPartners,
	saveEdit,
	sharedAndAccepted,
	typeNewPassword,
} from './_federation.ts'
import { readSecretValue } from './_vault-actions.ts'
import {
	adminApi,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
} from './_vault-users.ts'

/** Renew this instance's root through the CA section of its admin page. */
async function renewRoot(page: Page): Promise<void> {
	await openPartners(page)
	const before = (
		await page.getByTestId('federation-own-fingerprint').innerText()
	).trim()
	await page.getByTestId('ca-renew-root').click()
	const dialog = page.getByTestId('ca-renew-root-dialog')
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await expect(dialog.getByTestId('ca-renew-root-warning')).toBeVisible()
	await dialog.getByTestId('ca-renew-root-confirm').click()
	await expect(page.getByTestId('ca-renew-root-result')).toBeVisible({
		timeout: 60_000,
	})
	// Announced: the previous key signed it, so no hand re-pin is asked for.
	await expect(page.getByTestId('ca-renew-root-unannounced')).toHaveCount(0)
	// The admin page shows the new root as this instance's own.
	await expect(page.getByTestId('federation-own-fingerprint')).not.toHaveText(
		before,
		{ timeout: 30_000 },
	)
}

/** Press Save in the open edit dialog without waiting for it to close. */
async function pressSave(page: Page): Promise<void> {
	await page
		.getByRole('button', { name: 'Save', exact: true })
		.evaluate((el: HTMLElement) => el.click())
}

test.describe.configure({ mode: 'serial' })

test.describe('a partner renews its root', () => {
	test.skip(
		PARTNER === '' || HERE === '',
		'needs KEEPIQ_PARTNER_URL: a second Keepiq to federate with',
	)
	test.setTimeout(240_000)

	const alice = newVaultUser('fednalice')
	const bob = newVaultUser('fednbob')
	const stamp = Date.now().toString(36)
	let here: Side
	let there: Side
	let aliceSide: Side
	let bobSide: Side
	let bobCloudId = ''
	let sourceId = ''
	let copyId = ''

	test.beforeAll(async ({ browser }) => {
		// Two instances, two partner records and two vaults: a cold pair
		// needs more than one test's time for this.
		test.setTimeout(480_000)
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await createUsers(apiHere, [alice])
		await createUsers(apiThere, [bob])
		await apiHere.dispose()
		await apiThere.dispose()
		bobCloudId = cloudIdOf(bob.uid, PARTNER)

		// GIVEN: the two instances are each other's partner, and Alice's
		// secret is shared with Bob.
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
		;({ sourceId, copyId } = await sharedAndAccepted(
			aliceSide,
			bobSide,
			alice,
			bobCloudId,
			`Renewed partner ${stamp}`,
			'renew-Pa55word!',
		))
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

	test('the partner renews its root: a save to Bob stops, the renewal is offered here, and accepting it lets the save through', async () => {
		// @e2e federated-sharing::the-partner-renews-its-root
		// @e2e federated-sharing::bobs-partner-renewed-its-root
		// @e2e federated-sharing::an-administrator-accepts-a-verified-renewal
		await openPartners(here.page)
		const pinnedBefore = (
			await partnerRow(here.page, PARTNER).locator('code').first().innerText()
		).trim()
		await renewRoot(there.page)
		const renewed = await ownFingerprint(there.page)
		expect(renewed).not.toBe(pinnedBefore)

		// Alice saves a new password: nothing is saved, Bob's share stays
		// active, and she is told the partner's certificate no longer matches.
		await typeNewPassword(aliceSide.page, sourceId, 'renew-blocked-Pa55!')
		await pressSave(aliceSide.page)
		const error = aliceSide.page.getByTestId('secret-edit-error')
		await expect(error).toBeVisible({ timeout: 60_000 })
		await expect(error).toContainText(
			'no longer matches the one pinned here. This can mean they renewed it; an administrator here has to check it with them',
		)
		await expect(error).toContainText(bob.uid)
		await expect(aliceSide.page.locator('.secret-form')).toBeVisible()
		await aliceSide.page.keyboard.press('Escape')
		expect(await readSecretValue(aliceSide.page, sourceId)).toBe(
			'renew-Pa55word!',
		)
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual(['active'])

		// The announced renewal is offered here, signed by the pinned root.
		await expect
			.poll(
				async () => {
					await openPartners(here.page)
					return partnerRow(here.page, PARTNER)
						.getByTestId('federation-renewal')
						.count()
				},
				{ timeout: 90_000, intervals: [3_000] },
			)
			.toBe(1)
		const offer = partnerRow(here.page, PARTNER).getByTestId(
			'federation-renewal',
		)
		await expect(offer.getByTestId('federation-renewal-new')).toHaveText(renewed)
		await expect(offer.getByTestId('federation-renewal-pinned')).toHaveText(
			pinnedBefore,
		)
		await expect(offer.getByTestId('federation-renewal-deadline')).toBeVisible()
		await expect(offer.getByTestId('federation-renewal-trust')).toContainText(
			'Accepting replaces the root this server trusts',
		)

		// An administrator accepts it: the partner is pinned to the new root.
		await offer.getByTestId('federation-renewal-accept').click()
		await expect(
			partnerRow(here.page, PARTNER).getByTestId('federation-renewal'),
		).toHaveCount(0, { timeout: 60_000 })
		await openPartners(here.page)
		await expect(
			partnerRow(here.page, PARTNER).locator('code').first(),
		).toHaveText(renewed)
		await expect(
			partnerRow(here.page, PARTNER).getByTestId('federation-renewal'),
		).toHaveCount(0)

		// Alice's next save goes through with Bob's share updated.
		await typeNewPassword(aliceSide.page, sourceId, 'renew-accepted-Pa55!')
		await saveEdit(aliceSide.page)
		await expect
			.poll(async () => readSecretValue(bobSide.page, copyId), {
				timeout: 60_000,
			})
			.toBe('renew-accepted-Pa55!')
	})

	test('an administrator re-pins a renewed partner root by hand after comparing it', async () => {
		// @e2e federated-sharing::administrator-re-pins-a-renewed-partner-root
		await openPartners(here.page)
		const pinnedBefore = (
			await partnerRow(here.page, PARTNER).locator('code').first().innerText()
		).trim()
		await renewRoot(there.page)
		const renewed = await ownFingerprint(there.page)

		await openPartners(here.page)
		const row = partnerRow(here.page, PARTNER)
		await row.getByTestId('federation-repin').click()
		const preview = here.page.getByTestId('federation-repin-preview')
		await expect(preview).toBeVisible({ timeout: 30_000 })
		await expect(preview.getByTestId('federation-repin-pinned')).toHaveText(
			pinnedBefore,
		)
		await expect(preview.getByTestId('federation-repin-published')).toHaveText(
			renewed,
		)
		await expect(preview.getByTestId('federation-repin-warning')).toContainText(
			'This replaces the root this server trusts',
		)
		const confirm = preview.getByTestId('federation-repin-confirm')
		await expect(confirm).toBeDisabled()
		await preview
			.locator(
				'[data-testid="federation-repin-compared"] input, input[data-testid="federation-repin-compared"]',
			)
			.first()
			.evaluate((el: HTMLInputElement) => el.click())
		await expect(confirm).toBeEnabled()
		await confirm.click()
		await expect(preview).toHaveCount(0, { timeout: 60_000 })

		// Stored with the new fingerprint, both directions kept.
		await openPartners(here.page)
		await expect(
			partnerRow(here.page, PARTNER).locator('code').first(),
		).toHaveText(renewed)
		const switches = partnerRow(here.page, PARTNER).locator(
			'input[type="checkbox"]',
		)
		await expect(switches.nth(0)).toBeChecked()
		await expect(switches.nth(1)).toBeChecked()

		// The next save verifies Bob's certificate against the new root.
		await typeNewPassword(aliceSide.page, sourceId, 'repinned-Pa55!')
		await saveEdit(aliceSide.page)
		await expect
			.poll(async () => readSecretValue(bobSide.page, copyId), {
				timeout: 60_000,
			})
			.toBe('repinned-Pa55!')
	})
})
