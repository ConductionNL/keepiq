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
 * The error code of a thrown error or an axios refusal.
 *
 * @param {unknown} error The error.
 * @return {string} The code, '' when there is none.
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
	if (code === 'stopped' || status === 409) {
		return PROBLEM.STOPPED
	}
	if (code === 'forbidden' || code === 'owners') {
		return PROBLEM.NOT_OWNER
	}
	if (code === 'not-available') {
		return PROBLEM.NO_INTEGRIQ
	}
	if (code === 'wrong-master-password') {
		return PROBLEM.WRONG_MASTER_PASSWORD
	}
	if (/not-configured|unconfigured|no-source|disabled/.test(code)) {
		return PROBLEM.NOT_LINKED
	}
	if (/expired|session|unauthori[sz]ed|passwork-401/i.test(code)) {
		return PROBLEM.SESSION_EXPIRED
	}
	return PROBLEM.OTHER
}

/**
 * Add one vault's run report to the running total.
 *
 * @param {object|null} total The total so far, null before the first vault.
 * @param {object} report One vault's report from the runner.
 * @param {string} vaultName The vault's name, kept with each failed item.
 * @return {object} The new total.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
 */
export function addReport(total, report, vaultName) {
	const base = total ?? {
		created: 0,
		updated: 0,
		unchanged: 0,
		trashed: 0,
		attachments: 0,
		failed: [],
	}
	const sum = { ...base, failed: base.failed.slice() }
	for (const key of [
		'created',
		'updated',
		'unchanged',
		'trashed',
		'attachments',
	]) {
		sum[key] += Number(report?.[key] ?? 0)
	}
	for (const row of report?.failed ?? []) {
		sum.failed.push({ ...row, vault: vaultName })
	}
	return sum
}
