/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Who is told about a partner's announced root renewal, and when the telling
 * goes away again (openspec/specs/federated-sharing/spec.md): every member of
 * the `admin` group and every user delegated Keepiq's general admin settings
 * gets one Nextcloud notification, read in their own notification bell, and
 * an administrator accepting the renewal removes it for all of them.
 *
 * Needs the same two-instance pair as federated-sharing.spec.ts (read its
 * header): PLAYWRIGHT_BASE_URL is the instance that is told,
 * KEEPIQ_PARTNER_URL the partner that renews. Without KEEPIQ_PARTNER_URL the
 * whole file is skipped. The partner sends its notice from a background
 * job; a certificate lookup answer from it carries the same announcement, so
 * the test makes one instead of waiting for cron. It renews the partner's root once, like
 * federated-sharing-renewal.spec.ts.
 */
import type { Browser, Page } from '@playwright/test'
import type { Side } from './_federation.ts'
import type { VaultUser } from './_vault-users.ts'

import { expect, test } from '@playwright/test'
import {
	addPartner,
	ADMIN,
	cloudIdOf,
	HERE,
	login,
	openPartners,
	openShareDialog,
	optInToReceive,
	ownFingerprint,
	PARTNER,
	partnerRow,
	removeAllPartners,
	storeLogin,
} from './_federation.ts'
import {
	adminApi,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
} from './_vault-users.ts'

const GENERAL_ADMIN_SETTINGS = 'OCA\\Keepiq\\Settings\\AdminSettings'
const SUBJECT = 'A partner renewed its root certificate'

/**
 * Open the Nextcloud notification bell and return the renewal entries in it.
 *
 * @param page A signed-in page
 */
async function renewalNotifications(page: Page) {
	await page.goto('/index.php/apps/dashboard/', { waitUntil: 'domcontentloaded' })
	const bell = page.locator('#notifications button, .notifications-button').first()
	await expect(bell).toBeVisible({ timeout: 30_000 })
	await bell.click()
	const panel = page
		.locator('.notification-container, #notifications .popover, [role="dialog"]')
		.first()
	await expect(panel).toBeVisible({ timeout: 15_000 })
	return page.locator('.notification').filter({ hasText: SUBJECT })
}

test.describe.configure({ mode: 'serial' })

test.describe('who is told about a partner root renewal', () => {
	test.skip(
		PARTNER === '' || HERE === '',
		'needs KEEPIQ_PARTNER_URL: a second Keepiq to federate with',
	)
	test.setTimeout(240_000)

	const stamp = Date.now().toString(36)
	const group = `keepiq-delegated-${stamp}`
	const alice: VaultUser = newVaultUser('fedtalice')
	const bob: VaultUser = newVaultUser('fedtbob')
	const dana: VaultUser = newVaultUser('fedtdana')
	const erik: VaultUser = newVaultUser('fedterik')
	let here: Side
	let there: Side
	let danaSide: Side
	let erikSide: Side
	let aliceSide: Side

	test.beforeAll(async ({ browser }: { browser: Browser }) => {
		test.setTimeout(480_000)
		// GIVEN: Dana is only in a group delegated Keepiq's general admin
		// settings; Erik is in that group and in `admin`.
		const api = await adminApi(HERE)
		await createUsers(api, [dana, erik, alice])
		expect(
			(
				await api.post('/ocs/v2.php/cloud/groups?format=json', {
					form: { groupid: group },
				})
			).status(),
		).toBeLessThan(300)
		for (const [uid, gid] of [
			[dana.uid, group],
			[erik.uid, group],
			[erik.uid, 'admin'],
		]) {
			const joined = await api.post(
				`/ocs/v2.php/cloud/users/${uid}/groups?format=json`,
				{
					form: { groupid: gid },
				},
			)
			expect(joined.status(), `${uid} joins ${gid}`).toBe(200)
		}
		const delegated = await api.post(
			'/index.php/apps/settings/settings/authorizedgroups/saveSettings',
			{ data: { newGroups: [{ gid: group }], class: GENERAL_ADMIN_SETTINGS } },
		)
		expect(delegated.status(), 'Nextcloud stores the delegation').toBe(200)
		await api.dispose()

		here = await login(browser, HERE, ADMIN)
		there = await login(browser, PARTNER, ADMIN)
		await openPartners(here.page)
		await removeAllPartners(here.page)
		await openPartners(there.page)
		await removeAllPartners(there.page)
		await addPartner(here.page, PARTNER)
		await addPartner(there.page, HERE)
		const apiThere = await adminApi(PARTNER)
		await createUsers(apiThere, [bob])
		await apiThere.dispose()
		const bobSide = await login(browser, PARTNER, bob)
		await setUpVault(bobSide.page, bob)
		await optInToReceive(bobSide.page, bob)
		await bobSide.context.close()
		aliceSide = await login(browser, HERE, alice)
		await setUpVault(aliceSide.page, alice)
		danaSide = await login(browser, HERE, dana)
		erikSide = await login(browser, HERE, erik)
	})

	test.afterAll(async () => {
		for (const side of [here, there]) {
			if (side) {
				await openPartners(side.page).catch(() => undefined)
				await removeAllPartners(side.page).catch(() => undefined)
			}
		}
		for (const side of [here, there, danaSide, erikSide, aliceSide]) {
			await side?.context.close().catch(() => undefined)
		}
		const api = await adminApi(HERE)
		await api
			.post(
				'/index.php/apps/settings/settings/authorizedgroups/saveSettings',
				{
					data: { newGroups: [], class: GENERAL_ADMIN_SETTINGS },
				},
			)
			.catch(() => undefined)
		await deleteUsers(api, [dana, erik, alice])
		const apiThere = await adminApi(PARTNER)
		await deleteUsers(apiThere, [bob])
		await apiThere.dispose()
		await api
			.delete(`/ocs/v2.php/cloud/groups/${group}?format=json`)
			.catch(() => undefined)
		await api.dispose()
	})

	test('a renewal offer tells each administrator and delegated administrator once, and accepting it removes every notification', async () => {
		// @e2e federated-sharing::a-delegated-administrator-is-told
		// @e2e federated-sharing::the-notifications-go-when-the-offer-goes
		// The partner renews its root through its CA section.
		await openPartners(there.page)
		await there.page.getByTestId('ca-renew-root').click()
		await there.page.getByTestId('ca-renew-root-confirm').click()
		await expect(there.page.getByTestId('ca-renew-root-result')).toBeVisible({
			timeout: 60_000,
		})
		const renewed = await ownFingerprint(there.page)

		// The partner's notice goes out from its background job; the next
		// lookup answer from it carries the announcement too. Alice checks
		// Bob's account there.
		await storeLogin(
			aliceSide.page,
			`Renewal notice ${stamp}`,
			'notice-Pa55word!',
		)
		await openShareDialog(aliceSide.page, `Renewal notice ${stamp}`)
		const form = aliceSide.page.getByTestId('federated-share-form')
		await form
			.getByLabel('Their account at the other organisation')
			.fill(cloudIdOf(bob.uid, PARTNER))
		await form.getByTestId('federated-share-check').click()
		await expect(
			form
				.getByTestId('federated-share-verified')
				.or(form.getByTestId('federated-share-error')),
		).toBeVisible({ timeout: 30_000 })

		// The renewal is offered here.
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
		await expect(
			partnerRow(here.page, PARTNER).getByTestId('federation-renewal-new'),
		).toHaveText(renewed)

		// Dana (delegated only), Erik (delegated and admin) and the admin each
		// see exactly one notification to accept it.
		for (const side of [danaSide, erikSide, here]) {
			await expect(await renewalNotifications(side.page)).toHaveCount(1, {
				timeout: 30_000,
			})
		}

		// An administrator accepts it: every one of those notifications goes.
		await openPartners(here.page)
		await partnerRow(here.page, PARTNER)
			.getByTestId('federation-renewal')
			.getByTestId('federation-renewal-accept')
			.click()
		await expect(
			partnerRow(here.page, PARTNER).getByTestId('federation-renewal'),
		).toHaveCount(0, { timeout: 60_000 })
		for (const side of [danaSide, erikSide, here]) {
			await expect(await renewalNotifications(side.page)).toHaveCount(0, {
				timeout: 30_000,
			})
		}
	})
})
