/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Which problem a failed Passwork sync step is, for the sync dialog
 * (passwork-sync 4.2). The proxy, the Passwork client and the crypto layer
 * each throw an error with a `code`; the dialog shows one message per kind.
 */

/**
 * The kinds the dialog tells apart.
 *
 * @type {Readonly<Record<string, string>>}
 */
export const PROBLEM = Object.freeze({
	STOPPED: 'stopped',
	NOT_OWNER: 'not-owner',
	NO_INTEGRIQ: 'no-integriq',
	NOT_LINKED: 'not-linked',
	WRONG_MASTER_PASSWORD: 'wrong-master-password',
	SESSION_EXPIRED: 'session-expired',
	OTHER: 'other',
})

/**
 * The first rule whose test matches names the problem; OTHER when none does.
 *
 * @type {Array<{problem: string, test: function(string, ?number): boolean}>}
 */
const RULES = [
	{
		problem: PROBLEM.STOPPED,
		test: (code, status) => code === 'stopped' || status === 409,
	},
	{
		problem: PROBLEM.NOT_OWNER,
		test: (code) => code === 'forbidden' || code === 'owners',
	},
	{ problem: PROBLEM.NO_INTEGRIQ, test: (code) => code === 'not-available' },
	{
		problem: PROBLEM.WRONG_MASTER_PASSWORD,
		test: (code) => code === 'wrong-master-password',
	},
	{
		problem: PROBLEM.NOT_LINKED,
		test: (code) => /not-configured|unconfigured|no-source|disabled/.test(code),
	},
	{
		problem: PROBLEM.SESSION_EXPIRED,
		test: (code) => /expired|session|unauthori[sz]ed|passwork-401/i.test(code),
	},
]

/**
 * The error code of a thrown error or an axios refusal.
 *
 * @param {unknown} error The error.
 * @return {string} The code, '' when there is none.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
 */
function codeOf(error) {
	const code = error?.code ?? error?.response?.data?.code ?? ''
	return typeof code === 'string' ? code : ''
}

/**
 * Classify a failed step.
 *
 * @param {unknown} error What the step threw.
 * @return {string} One of {@link PROBLEM}.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
 */
export function syncProblem(error) {
	const code = codeOf(error)
	const status = error?.status ?? error?.response?.status ?? null
	return RULES.find((rule) => rule.test(code, status))?.problem ?? PROBLEM.OTHER
}

/**
 * The dialog's message for each problem. `t` is passed in so the strings stay
 * literal `t('keepiq', ...)` calls that the l10n tooling finds.
 *
 * @type {Record<string, function(Function): string>}
 */
export const PROBLEM_MESSAGES = {
	[PROBLEM.STOPPED]: (t) =>
		t(
			'keepiq',
			'An administrator stopped the sync from Passwork. The synced secrets stay in their team folder.',
		),
	[PROBLEM.NOT_OWNER]: (t) =>
		t(
			'keepiq',
			'Only a sync owner can sync Passwork. Ask an administrator to add you.',
		),
	[PROBLEM.NO_INTEGRIQ]: (t) =>
		t(
			'keepiq',
			'Integriq is not available, so Keepiq cannot reach Passwork. As a fallback, import a Passwork JSON export with Import.',
		),
	[PROBLEM.NOT_LINKED]: (t) =>
		t(
			'keepiq',
			'Passwork is not linked yet. Link your Passwork server and its API token to the passwork connection in Integriq. Without API access, import a Passwork JSON export with Import.',
		),
	[PROBLEM.WRONG_MASTER_PASSWORD]: (t) =>
		t(
			'keepiq',
			'The master password does not open Passwork. Check the secret you picked. Nothing was read or written.',
		),
	[PROBLEM.SESSION_EXPIRED]: (t) =>
		t(
			'keepiq',
			'The Passwork session expired and could not be renewed. Renew the API token in Integriq, then run the sync again: it resumes where it stopped.',
		),
	[PROBLEM.OTHER]: (t) =>
		t(
			'keepiq',
			'Passwork could not be read. Run the sync again: it resumes where it stopped.',
		),
}

/**
 * The counts a run report carries.
 *
 * @type {string[]}
 */
export const REPORT_COUNTS = [
	'created',
	'updated',
	'unchanged',
	'trashed',
	'attachments',
]

/**
 * Add one vault's run report to the running total.
 *
 * @param {object|null} total The total so far, null before the first vault.
 * @param {{report: object, vault: string}} run One vault's report and the vault's name, kept with each failed item.
 * @return {object} The new total.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
 */
export function addReport(total, { report, vault }) {
	const sum = { failed: [...(total?.failed ?? [])] }
	for (const key of REPORT_COUNTS) {
		sum[key] = Number(total?.[key] ?? 0) + Number(report?.[key] ?? 0)
	}
	for (const row of report?.failed ?? []) {
		sum.failed.push({ ...row, vault })
	}
	return sum
}
