/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The staff and admin endpoints of client credential handovers. Every call
 * answers the response body; errors keep axios' shape, whose
 * `response.data` is `{message, check}`.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * The URL of a handover endpoint.
 *
 * @param {string} path The path below /apps/keepiq/api/handovers.
 * @return {string}
 */
export function handoverUrl(path = '') {
	return generateUrl('/apps/keepiq/api/handovers' + path)
}

/**
 * The URL of a gate endpoint.
 *
 * @param {string} path The path below /apps/keepiq/api/admin/handover-gate.
 * @return {string}
 */
export function gateUrl(path = '') {
	return generateUrl('/apps/keepiq/api/admin/handover-gate' + path)
}

/**
 * The URL of a deposit folder endpoint.
 *
 * @param {string} path The path below /apps/keepiq/api/admin/handover-deposit-folders.
 * @return {string}
 */
export function depositFoldersUrl(path = '') {
	return generateUrl('/apps/keepiq/api/admin/handover-deposit-folders' + path)
}

const data = (response) => response.data

/**
 * The server's message of a failed call, or a fallback.
 *
 * @param {Error} error The axios error.
 * @param {string} fallback The text when the server said nothing.
 * @return {string}
 * @spec exclude Presentation helper: reads the server's message.
 */
export function errorMessage(error, fallback) {
	return error?.response?.data?.message || fallback
}

/**
 * The HTTP status of a failed call, or 0.
 *
 * @param {Error} error The axios error.
 * @return {number}
 * @spec exclude Presentation helper: reads the status.
 */
export function errorStatus(error) {
	return error?.response?.status ?? 0
}

export const handoverApi = {
	context: () => axios.get(handoverUrl('/context')).then(data),
	organisations: () => axios.get(handoverUrl('/organisations')).then(data),
	environments: (clientId) =>
		axios
			.get(
				handoverUrl(
					'/organisations/'
						+ encodeURIComponent(clientId)
						+ '/environments',
				),
			)
			.then(data),
	contacts: (clientId) =>
		axios
			.get(
				handoverUrl(
					'/organisations/' + encodeURIComponent(clientId) + '/contacts',
				),
			)
			.then(data),
	create: (body) => axios.post(handoverUrl(''), body).then(data),
	items: (params) => axios.get(handoverUrl('/items'), { params }).then(data),
	item: (itemId) =>
		axios.get(handoverUrl('/items/' + encodeURIComponent(itemId))).then(data),
	exportUrl: () => handoverUrl('/export'),
	revoke: (itemId, reason) =>
		axios
			.post(handoverUrl('/items/' + encodeURIComponent(itemId) + '/revoke'), {
				reason,
			})
			.then(data),
	remind: (itemId) =>
		axios
			.post(handoverUrl('/items/' + encodeURIComponent(itemId) + '/remind'))
			.then(data),
	rotationRequests: () => axios.get(handoverUrl('/rotation-requests')).then(data),
	rotationRequest: (requestId) =>
		axios
			.get(handoverUrl('/rotation-requests/' + encodeURIComponent(requestId)))
			.then(data),
	rotationStep: (requestId, step, body = {}) =>
		axios
			.post(
				handoverUrl(
					'/rotation-requests/'
						+ encodeURIComponent(requestId)
						+ '/'
						+ step,
				),
				body,
			)
			.then(data),
}

export const gateApi = {
	get: () => axios.get(gateUrl()).then(data),
	save: (body) => axios.put(gateUrl(), body).then(data),
	recordEvidence: (body) => axios.post(gateUrl('/evidence'), body).then(data),
	clearEvidence: (item) =>
		axios.delete(gateUrl('/evidence/' + encodeURIComponent(item))).then(data),
	recordAcceptance: (body) => axios.post(gateUrl('/acceptance'), body).then(data),
	enable: () => axios.post(gateUrl('/enable')).then(data),
	disable: () => axios.post(gateUrl('/disable')).then(data),
}

export const depositFoldersApi = {
	get: () => axios.get(depositFoldersUrl()).then(data),
	set: (clientId, folderId) =>
		axios
			.put(depositFoldersUrl('/' + encodeURIComponent(clientId)), { folderId })
			.then(data),
}
