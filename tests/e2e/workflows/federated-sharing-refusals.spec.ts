/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the owner's browser refuses around a federated share
 * (openspec/specs/federated-sharing/spec.md): a lookup answer that does not
 * verify, a device clock that makes the partner's certificate invalid, an
 * error from the owner's own server (or a proxy in front of it), a resume
 * whose certificate no longer verifies, and a decline that ends a suspended
 * share.
 *
 * Needs the same two-instance pair as federated-sharing.spec.ts (read its
 * header and the rate-limit note in federated-sharing-lifecycle.spec.ts):
 * PLAYWRIGHT_BASE_URL is Alice's Nextcloud, KEEPIQ_PARTNER_URL is Bob's.
 * Without KEEPIQ_PARTNER_URL the whole file is skipped.
 *
 * Answers that a real partner would not give (another root, another
 * account) and failures of Alice's own server are made by rewriting the
 * answer of Alice's server on its way to her browser with page.route: what is
 * under test is what the browser does with them.
 */
import type { Page, Route } from '@playwright/test'
import type { Side } from './_federation.ts'

import { expect, test } from '@playwright/test'
import { X509Certificate } from 'node:crypto'
import { readFileSync } from 'node:fs'
import * as path from 'path'
import {
	addPartner,
	ADMIN,
	closeBulkDialog,
	cloudIdOf,
	DECLINED,
	deleteFromDetail,
	HERE,
	login,
	openPartners,
	openShareDialog,
	optInToReceive,
	PARTNER,
	partnerShareRow,
	partnerShareStatuses,
	removeAllPartners,
	runOnTrashed,
	saveEdit,
	setOutbound,
	sharedAndAccepted,
	storeLogin,
	SUSPENDED,
	typeNewPassword,
} from './_federation.ts'
import { readSecretValue } from './_vault-actions.ts'
import {
	adminApi,
	api,
	createUsers,
	deleteUsers,
	newVaultUser,
	setUpVault,
	unlockAs,
} from './_vault-users.ts'

const SINGLE_LOOKUP = '**/api/v1/federation/recipient-certificate'
const BATCH_LOOKUP = '**/api/v1/federation/recipient-certificates'
const NOT_VERIFIED = 'The certificate could not be verified. Nothing was shared.'
const OTHER_ROOT = 'AB'.repeat(32)
/** Partner A's chain from tests/fixtures/generate-federation-chain.sh, with leaves for cloud ids no real partner user has. */
const CHAIN: Record<string, string> = JSON.parse(
	readFileSync(
		path.resolve(__dirname, '..', '..', 'fixtures', 'federation-chain.json'),
		'utf8',
	),
)

/** Press Save in the open edit dialog without waiting for it to close. */
async function pressSave(page: Page): Promise<void> {
	await page
		.getByRole('button', { name: 'Save', exact: true })
		.evaluate((el: HTMLElement) => el.click())
}

/** Answer a lookup with Alice's server's real answer, rewritten. */
function rewritten(edit: (body: Record<string, any>) => void) {
	return async (route: Route) => {
		const response = await route.fetch()
		const body = await response.json()
		edit(body)
		await route.fulfill({ response, json: body })
	}
}

/** Answer a lookup with a fixture leaf and its chain, for the cloud id asked. */
function answeredWith(leaf: string) {
	return (route: Route) =>
		route.fulfill({
			json: {
				cloudId: route.request().postDataJSON().cloudId,
				certificate: CHAIN[leaf],
				chain: [CHAIN.intermediateA, CHAIN.rootA],
				partnerRootFingerprint: CHAIN.rootAFingerprint,
				valueFields: [],
			},
		})
}

test.describe.configure({ mode: 'serial' })

test.describe('what the browser refuses around a federated share', () => {
	test.skip(
		PARTNER === '' || HERE === '',
		'needs KEEPIQ_PARTNER_URL: a second Keepiq to federate with',
	)
	test.setTimeout(240_000)

	const alice = newVaultUser('fedralice')
	const bob = newVaultUser('fedrbob')
	const carol = newVaultUser('fedrcarol')
	const stamp = Date.now().toString(36)
	let here: Side
	let there: Side
	let aliceSide: Side
	let bobSide: Side
	let bobCloudId = ''
	let carolCloudId = ''

	function shareAndAccept(name: string, value: string) {
		return sharedAndAccepted(aliceSide, bobSide, alice, bobCloudId, name, value)
	}

	/** The share form, open on a secret, with Bob's account typed and checked. */
	async function checkBob(name: string) {
		await openShareDialog(aliceSide.page, name)
		return checkAccount(bobCloudId)
	}

	/** Make Bob's share suspended: save without his organisation while outbound is off. */
	async function suspendBob(sourceId: string, value: string): Promise<void> {
		await setOutbound(here.page, PARTNER, false)
		await typeNewPassword(aliceSide.page, sourceId, value)
		await pressSave(aliceSide.page)
		const without = aliceSide.page.getByTestId('save-without-unreachable')
		await expect(without).toBeVisible({ timeout: 60_000 })
		await without.click()
		await expect(aliceSide.page.locator('.secret-form')).toHaveCount(0, {
			timeout: 60_000,
		})
		await setOutbound(here.page, PARTNER, true)
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual(['suspended'])
	}

	/** The open share form, with an account typed and checked. */
	async function checkAccount(cloudId: string) {
		const form = aliceSide.page.getByTestId('federated-share-form')
		await form
			.getByLabel('Their account at the other organisation')
			.fill(cloudId)
		await form.getByTestId('federated-share-check').click()
		return form
	}

	/** Record every share-making POST of Alice's page. */
	function sharePosts(): string[] {
		const posted: string[] = []
		aliceSide.page.on('request', (r) => {
			if (
				r.method() === 'POST'
				&& /federated-shares|share-save/.test(r.url())
			) {
				posted.push(r.url())
			}
		})
		return posted
	}

	test.beforeAll(async ({ browser }) => {
		// Two instances, two partner records and two or three vaults: a cold
		// pair needs more than one test's time for this.
		test.setTimeout(480_000)
		const apiHere = await adminApi(HERE)
		const apiThere = await adminApi(PARTNER)
		await createUsers(apiHere, [alice])
		await createUsers(apiThere, [bob, carol])
		await apiHere.dispose()
		await apiThere.dispose()
		bobCloudId = cloudIdOf(bob.uid, PARTNER)
		carolCloudId = cloudIdOf(carol.uid, PARTNER)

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
		const carolSide = await login(browser, PARTNER, carol)
		await setUpVault(carolSide.page, carol)
		await optInToReceive(carolSide.page, carol)
		await carolSide.context.close()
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
		await deleteUsers(apiThere, [bob, carol])
		await apiHere.dispose()
		await apiThere.dispose()
	})

	test('a lookup answer chained to another root is refused before anything is encrypted', async () => {
		// @e2e federated-sharing::a-certificate-from-another-root-is-refused
		const name = `Other root ${stamp}`
		const sourceId = await storeLogin(aliceSide.page, name, 'root-Pa55word!')
		const posted = sharePosts()
		await aliceSide.page.route(
			SINGLE_LOOKUP,
			rewritten((body) => {
				body.partnerRootFingerprint = OTHER_ROOT
			}),
		)
		try {
			const form = await checkBob(name)
			await expect(form.getByTestId('federated-share-error')).toHaveText(
				NOT_VERIFIED,
				{ timeout: 30_000 },
			)
			await expect(form.getByTestId('federated-share-verified')).toHaveCount(0)
			await expect(form.getByTestId('federated-share-submit')).toHaveCount(0)
		} finally {
			await aliceSide.page.unroute(SINGLE_LOOKUP)
		}
		expect(posted).toEqual([])
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual([])
		await aliceSide.page.keyboard.press('Escape')
	})

	test('a lookup answer for another account than the one asked for is refused', async () => {
		// @e2e federated-sharing::an-answer-for-another-account-is-refused
		const name = `Other account ${stamp}`
		const sourceId = await storeLogin(aliceSide.page, name, 'account-Pa55word!')
		// The partner answers with Carol's certificate when Alice asks for Bob.
		await aliceSide.page.route(SINGLE_LOOKUP, async (route) => {
			const asked = route.request().postDataJSON()
			const response = await route.fetch({
				postData: JSON.stringify({ ...asked, cloudId: carolCloudId }),
			})
			await route.fulfill({ response })
		})
		try {
			const form = await checkBob(name)
			await expect(form.getByTestId('federated-share-error')).toBeVisible({
				timeout: 30_000,
			})
			await expect(form.getByTestId('federated-share-verified')).toHaveCount(0)
			await expect(form.getByTestId('federated-share-submit')).toHaveCount(0)
		} finally {
			await aliceSide.page.unroute(SINGLE_LOOKUP)
		}
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual([])
		await aliceSide.page.keyboard.press('Escape')
	})

	test('a cloud id with an email-style user and an uppercase host names the user its certificate names', async () => {
		// @e2e federated-sharing::a-cloud-id-names-the-same-user-everywhere
		const name = `Email user ${stamp}`
		await storeLogin(aliceSide.page, name, 'email-Pa55word!')
		const posted = sharePosts()
		await aliceSide.page.route(SINGLE_LOOKUP, answeredWith('aliceEmail'))
		try {
			await openShareDialog(aliceSide.page, name)
			const form = await checkAccount(
				'alice@example.com@Cloud.Partner.example',
			)
			await expect(form.getByTestId('federated-share-fingerprint')).toHaveText(
				new X509Certificate(CHAIN.aliceEmail).fingerprint256,
				{ timeout: 30_000 },
			)
			await expect(form.getByTestId('federated-share-error')).toHaveCount(0)
		} finally {
			await aliceSide.page.unroute(SINGLE_LOOKUP)
		}
		await aliceSide.page.keyboard.press('Escape')
		expect(posted).toEqual([])
	})

	test("a cloud id whose remote holds an @ is refused, though the partner answers with Bob's certificate", async () => {
		// @e2e federated-sharing::a-cloud-id-whose-remote-holds-an-is-refused
		const name = `At in remote ${stamp}`
		await storeLogin(aliceSide.page, name, 'atremote-Pa55word!')
		const posted = sharePosts()
		await aliceSide.page.route(SINGLE_LOOKUP, answeredWith('bob'))
		try {
			await openShareDialog(aliceSide.page, name)
			const form = await checkAccount('bob@hostB:443@cloud.partner.example')
			await expect(form.getByTestId('federated-share-error')).toHaveText(
				NOT_VERIFIED,
				{ timeout: 30_000 },
			)
			await expect(form.getByTestId('federated-share-verified')).toHaveCount(0)
			await expect(form.getByTestId('federated-share-submit')).toHaveCount(0)
		} finally {
			await aliceSide.page.unroute(SINGLE_LOOKUP)
		}
		await aliceSide.page.keyboard.press('Escape')
		expect(posted).toEqual([])
	})

	test("a cloud id's path keeps its case: /NC verifies, /nc does not", async () => {
		// @e2e federated-sharing::the-path-of-a-cloud-id-keeps-its-case
		const name = `Path case ${stamp}`
		await storeLogin(aliceSide.page, name, 'path-Pa55word!')
		const posted = sharePosts()
		await aliceSide.page.route(SINGLE_LOOKUP, answeredWith('bobPath'))
		try {
			await openShareDialog(aliceSide.page, name)
			// The same answer verifies for the path it names.
			let form = await checkAccount('bob@cloud.partner.example/NC')
			await expect(form.getByTestId('federated-share-verified')).toBeVisible({
				timeout: 30_000,
			})
			form = await checkAccount('bob@cloud.partner.example/nc')
			await expect(form.getByTestId('federated-share-error')).toHaveText(
				NOT_VERIFIED,
				{ timeout: 30_000 },
			)
			await expect(form.getByTestId('federated-share-verified')).toHaveCount(0)
			await expect(form.getByTestId('federated-share-submit')).toHaveCount(0)
		} finally {
			await aliceSide.page.unroute(SINGLE_LOOKUP)
		}
		await aliceSide.page.keyboard.press('Escape')
		expect(posted).toEqual([])
	})

	test('with the device clock a year ahead the save stops and asks to check the date, without offering to save without Bob', async ({
		browser,
	}) => {
		// @e2e federated-sharing::alices-clock-is-wrong
		const name = `Clock ${stamp}`
		const { sourceId, copyId } = await shareAndAccept(name, 'clock-Pa55word!')

		// Alice on a device whose clock is a year ahead.
		const ahead = await login(browser, HERE, alice)
		try {
			await ahead.page.clock.install({
				time: new Date(Date.now() + 366 * 24 * 3600 * 1000),
			})
			await ahead.page.reload({ waitUntil: 'domcontentloaded' })
			await unlockAs(ahead.page, alice)
			await typeNewPassword(ahead.page, sourceId, 'clock-ahead-Pa55!')
			await pressSave(ahead.page)
			const error = ahead.page.getByTestId('secret-edit-error')
			await expect(error).toContainText("check this device's date and time", {
				timeout: 60_000,
			})
			await expect(
				ahead.page.getByTestId('save-without-unreachable'),
			).toHaveCount(0)
			await expect(ahead.page.locator('.secret-form')).toBeVisible()
		} finally {
			await ahead.context.close()
		}
		// Nothing saved, Bob's share still active.
		expect(await readSecretValue(aliceSide.page, sourceId)).toBe(
			'clock-Pa55word!',
		)
		expect(await readSecretValue(bobSide.page, copyId)).toBe('clock-Pa55word!')
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual(['active'])
	})

	for (const [title, message] of [
		[
			"an error from Alice's own server fails the save without suspending Bob",
			'internal_error',
		],
		[
			'a gone reason with a 500 from a proxy is a local error too',
			'not_a_partner',
		],
	] as const) {
		test(title, async () => {
			// @e2e federated-sharing::a-local-error-never-suspends-a-partner
			// @e2e federated-sharing::a-gone-reason-with-another-status-is-a-local-error
			const name = `Local error ${message} ${stamp}`
			const { sourceId, copyId } = await shareAndAccept(
				name,
				'local-Pa55word!',
			)
			await aliceSide.page.route(BATCH_LOOKUP, (route) =>
				route.fulfill({ status: 500, json: { message } }),
			)
			try {
				await typeNewPassword(aliceSide.page, sourceId, 'local-error-Pa55!')
				await pressSave(aliceSide.page)
				const error = aliceSide.page.getByTestId('secret-edit-error')
				await expect(error).toBeVisible({ timeout: 60_000 })
				// An ordinary error: no partner named, nothing offered to suspend.
				await expect(
					aliceSide.page.getByTestId('save-without-unreachable'),
				).toHaveCount(0)
				await expect(error).not.toContainText('save without them')
				await expect(aliceSide.page.locator('.secret-form')).toBeVisible()
			} finally {
				await aliceSide.page.unroute(BATCH_LOOKUP)
			}
			await aliceSide.page.keyboard.press('Escape')
			expect(await readSecretValue(aliceSide.page, sourceId)).toBe(
				'local-Pa55word!',
			)
			expect(await readSecretValue(bobSide.page, copyId)).toBe(
				'local-Pa55word!',
			)
			expect(
				await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
			).toEqual(['active'])
		})
	}

	test('a resume whose certificate no longer verifies sends nothing and says why', async () => {
		// @e2e federated-sharing::a-certificate-that-no-longer-verifies-resumes-nothing
		const name = `No resume ${stamp}`
		const { sourceId, copyId } = await shareAndAccept(name, 'noresume-Pa55word!')
		await suspendBob(sourceId, 'noresume-new-Pa55!')

		const resumes: string[] = []
		aliceSide.page.on('request', (r) => {
			if (r.url().includes('/resume')) {
				resumes.push(r.url())
			}
		})
		await aliceSide.page.route(
			SINGLE_LOOKUP,
			rewritten((body) => {
				body.partnerRootFingerprint = OTHER_ROOT
			}),
		)
		try {
			await openShareDialog(aliceSide.page, name)
			const mine = partnerShareRow(aliceSide.page, bob.uid)
			await expect(mine.getByTestId('federated-share-state')).toHaveText(
				SUSPENDED,
				{
					timeout: 30_000,
				},
			)
			await mine.getByTestId('federated-share-resume').click()
			await expect(
				aliceSide.page
					.getByTestId('federated-share-form')
					.getByTestId('federated-share-error'),
			).toHaveText(NOT_VERIFIED, { timeout: 30_000 })
			await expect(mine.getByTestId('federated-share-state')).toHaveText(
				SUSPENDED,
			)
		} finally {
			await aliceSide.page.unroute(SINGLE_LOOKUP)
		}
		expect(resumes).toEqual([])
		await aliceSide.page.keyboard.press('Escape')
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual(['suspended'])
		expect(await readSecretValue(bobSide.page, copyId)).toBe(
			'noresume-Pa55word!',
		)
	})

	test('a decline while suspended ends the share for good', async () => {
		// @e2e federated-sharing::a-decline-while-suspended-ends-the-share
		const name = `Declined suspended ${stamp}`
		const { sourceId, copyId } = await shareAndAccept(name, 'dws-Pa55word!')
		await suspendBob(sourceId, 'dws-new-Pa55!')

		// Bob's server declines: he deletes his copy.
		await deleteFromDetail(bobSide.page, copyId)
		await openShareDialog(aliceSide.page, name)
		const mine = partnerShareRow(aliceSide.page, bob.uid)
		await expect(mine.getByTestId('federated-share-state')).toHaveText(
			DECLINED,
			{
				timeout: 30_000,
			},
		)
		// Alice cannot resume it.
		await expect(mine.getByTestId('federated-share-resume')).toHaveCount(0)
		await aliceSide.page.keyboard.press('Escape')
		const shareId = (
			(
				await api(
					aliceSide.page,
					'GET',
					`/secrets/${sourceId}/federated-shares`,
				)
			).body as Array<{ id: string; recipientCloudId: string }>
		).find((r) => r.recipientCloudId.includes(bob.uid))?.id
		expect(
			(
				await api(
					aliceSide.page,
					'POST',
					`/federated-shares/${shareId}/resume`,
					{},
				)
			).status,
		).toBe(404)

		// A later accept from Bob's server (he restores the copy) finds no share.
		await runOnTrashed(bobSide.page, name, 'restore')
		await expect(
			bobSide.page.getByTestId('bulk-state-federated-ended'),
		).toBeVisible()
		await closeBulkDialog(bobSide.page)
		expect(
			await partnerShareStatuses(aliceSide.page, sourceId, bob.uid),
		).toEqual(['declined'])
		// Alice's next save does not reach Bob.
		await typeNewPassword(aliceSide.page, sourceId, 'dws-after-Pa55!')
		await saveEdit(aliceSide.page)
		expect(await readSecretValue(bobSide.page, copyId)).toBe('dws-Pa55word!')
	})
})
