/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Which secrets may go to a partner organisation, driven in the share form
 * (openspec/specs/federated-sharing/spec.md): the owner's own secret goes,
 * a copy someone received from its owner does not, and nothing goes to a
 * partner whose outbound sharing an administrator turned off.
 *
 * Needs the same two-instance pair as federated-sharing.spec.ts (read its
 * header and the rate-limit note in federated-sharing-lifecycle.spec.ts):
 * PLAYWRIGHT_BASE_URL is Alice's Nextcloud, KEEPIQ_PARTNER_URL is Bob's.
 * Without KEEPIQ_PARTNER_URL the whole file is skipped.
 */
import type { Locator, Page } from '@playwright/test'
import type { Side } from './_federation.ts'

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
	PARTNER,
	partnerShareRow,
	partnerShareStatuses,
	removeAllPartners,
	setOutbound,
	sharedAndAccepted,
	storeLogin,
} from './_federation.ts'
import { readSecretValue, withStore } from './_vault-actions.ts'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	unlockAs,
} from './_vault-users.ts'

const OUTBOUND_OFF = 'An administrator turned off sharing with that organisation.'
const NOT_SHAREABLE
	= 'This secret was shared with you, so it cannot be shared with a partner organisation. Nothing was shared.'

/**
 * Share a secret with a user on the same instance through the app's share
 * store, as user-sharing.spec.ts does; returns the recipient's copy id.
 */
async function shareLocally(
	page: Page,
	sourceId: string,
	targetUserId: string,
	masterPassword: string,
): Promise<string> {
	const certificate = await api(
		page,
		'GET',
		`/shares/recipient-certificate?userId=${encodeURIComponent(targetUserId)}`,
	)
	expect(certificate.status).toBe(200)
	const item = await withStore<{ status: string; recipientSecretId: string }>(
		page,
		'share',
		`async (store, data) => {
			const secrets = document.querySelector('#keepiq-app').__vue_app__.config.globalProperties.$pinia._s.get('secret')
			const plain = await secrets.fetchSecret(data.sourceId)
			const blob = await store.encryptForRecipient(
				{ key: plain.key ?? '', login: plain.login ?? '', additionalFields: '' },
				data.certificate,
			)
			const { items } = await store.registerBatch([{
				sourceSecretId: data.sourceId,
				targetUserId: data.targetUserId,
				encryptedKey: blob.key ?? '',
				encryptedLogin: blob.login ?? null,
				encryptedAdditionalFields: null,
			}], { masterPassword: data.masterPassword })
			return items[0]
		}`,
		{
			sourceId,
			certificate: certificate.body.certificate,
			targetUserId,
			masterPassword,
		},
	)
	expect(item.status).toBe('created')
	return item.recipientSecretId
}

/**
 * Type a partner account into the open share form, check it and, when the
 * check passes, press Share (confirming the master password when asked).
 * Returns the form; the caller reads what it says.
 */
async function tryToShare(
	page: Page,
	cloudId: string,
	masterPassword: string,
): Promise<Locator> {
	const form = page.getByTestId('federated-share-form')
	await expect(form).toBeVisible({ timeout: 20_000 })
	await form.getByLabel('Their account at the other organisation').fill(cloudId)
	await form.getByTestId('federated-share-check').click()
	const verified = form.getByTestId('federated-share-verified')
	const error = form.getByTestId('federated-share-error')
	await expect(verified.or(error)).toBeVisible({ timeout: 30_000 })
	if (await verified.isVisible()) {
		await form.getByTestId('federated-share-submit').click()
		const prompt = page.getByTestId('key-proof-prompt')
		const done = form.getByTestId('federated-share-done')
		await expect(prompt.or(done).or(error)).toBeVisible({ timeout: 30_000 })
		if (await prompt.isVisible()) {
			await prompt.getByLabel('Your master password').fill(masterPassword)
			await page.getByTestId('key-proof-prompt-confirm').click()
		}
		await expect(done.or(error)).toBeVisible({ timeout: 60_000 })
	}
	return form
}

test.describe.configure({ mode: 'serial' })

test.describe('which secrets may go to a partner organisation', () => {
	test.skip(
		PARTNER === '' || HERE === '',
		'needs KEEPIQ_PARTNER_URL: a second Keepiq to federate with',
	)
	test.setTimeout(240_000)

	const alice = newVaultUser('fedsalice')
	const dave = newVaultUser('fedsdave')
	const bob = newVaultUser('fedsbob')
	const stamp = Date.now().toString(36)
	let here: Side
	let there: Side
	let aliceSide: Side
	let daveSide: Side
	let bobSide: Side
	let bobCloudId = ''

	test.beforeAll(async ({ browser }) => {
		test.setTimeout(480_000)
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await createUsers(apiHere, [alice, dave])
		await createUsers(apiThere, [bob])
		await apiHere.dispose()
		await apiThere.dispose()
		bobCloudId = cloudIdOf(bob.uid, PARTNER)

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
		daveSide = await login(browser, HERE, dave)
		await setUpVault(daveSide.page, dave)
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
		for (const side of [here, there, aliceSide, daveSide, bobSide]) {
			await side?.context.close().catch(() => undefined)
		}
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await deleteUsers(apiHere, [alice, dave])
		await deleteUsers(apiThere, [bob])
		await apiHere.dispose()
		await apiThere.dispose()
	})

	test("the owner's own secret is shared with a partner user as before", async () => {
		// @e2e federated-sharing::the-owners-original-is-still-shared
		const name = `Own original ${stamp}`
		const { sourceId, copyId } = await sharedAndAccepted(
			aliceSide,
			bobSide,
			alice,
			bobCloudId,
			name,
			'original-Pa55word!',
		)
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual(['active'])
		expect(await readSecretValue(bobSide.page, copyId)).toBe(
			'original-Pa55word!',
		)
		// Alice's share dialog lists Bob's share.
		await openShareDialog(aliceSide.page, name)
		await expect(partnerShareRow(aliceSide.page, bob.uid)).toHaveCount(1, {
			timeout: 30_000,
		})
		await aliceSide.page.keyboard.press('Escape')
	})

	test('a copy Dave received from Alice cannot be sent to a partner user', async () => {
		// @e2e federated-sharing::bob-may-not-send-his-copy-to-a-partner
		const name = `Received copy ${stamp}`
		const sourceId = await storeLogin(aliceSide.page, name, 'copy-Pa55word!')
		const copyId = await shareLocally(
			aliceSide.page,
			sourceId,
			dave.uid,
			alice.masterPassword,
		)
		expect(await readSecretValue(daveSide.page, copyId)).toBe('copy-Pa55word!')

		await daveSide.page.reload({ waitUntil: 'domcontentloaded' })
		await unlockAs(daveSide.page, dave)
		await openShareDialog(daveSide.page, name)
		const form = await tryToShare(daveSide.page, bobCloudId, dave.masterPassword)
		await expect(form.getByTestId('federated-share-error')).toHaveText(
			NOT_SHAREABLE,
			{ timeout: 30_000 },
		)
		await expect(form.getByTestId('federated-share-done')).toHaveCount(0)
		await daveSide.page.keyboard.press('Escape')

		// No partner share exists on the copy or on Alice's source.
		const onCopy = await api(daveSide.page, 'GET', `/secrets/${copyId}/federated-shares`)
		expect(
			((onCopy.body ?? []) as Array<unknown>).length,
		).toBe(0)
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual([])
	})

	test('with outbound sharing to the partner off, the share form says so and nothing is shared', async () => {
		// @e2e federated-sharing::a-new-share-to-a-partner-with-outbound-off
		const name = `Outbound off ${stamp}`
		const sourceId = await storeLogin(aliceSide.page, name, 'outbound-Pa55word!')
		await setOutbound(here.page, PARTNER, false)
		try {
			await openShareDialog(aliceSide.page, name)
			const form = await tryToShare(
				aliceSide.page,
				bobCloudId,
				alice.masterPassword,
			)
			await expect(form.getByTestId('federated-share-error')).toHaveText(
				OUTBOUND_OFF,
				{ timeout: 30_000 },
			)
			await expect(form.getByTestId('federated-share-done')).toHaveCount(0)
			await aliceSide.page.keyboard.press('Escape')
		} finally {
			await setOutbound(here.page, PARTNER, true)
		}
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual([])
	})
})
