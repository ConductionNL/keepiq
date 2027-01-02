/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * Cell formatters for the Applications page, by the id a column names in
 * `formatter`. `applicationStatus` writes an application's status as the label
 * the badge shows; an unknown status is shown as it is.
 *
 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md
 */
export const applicationFormatters = {
	applicationStatus: (value) => {
		switch (value) {
		case 'active':
			return t('keepiq', 'Active')
		case 'pending':
			return t('keepiq', 'Pending approval')
		case 'rejected':
			return t('keepiq', 'Rejected')
		default:
			return value || ''
		}
	},
}
