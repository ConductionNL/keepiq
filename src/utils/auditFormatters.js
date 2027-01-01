/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

import { auditEventLabel } from './auditEventLabels.js'
import { auditTime } from './dateTime.js'

/**
 * Cell formatters for the manifest pages that list audit entries, by the id a
 * column names in `formatter`. Each is `(value, row) => string`: `auditEvent`
 * labels an event type, `auditObject` shows the object name else its id,
 * `auditTime` shows a timestamp as locale text.
 *
 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md
 */
export const auditFormatters = {
	auditEvent: (value) => auditEventLabel(value),
	auditObject: (value, row) => value || row?.objectId || '',
	auditTime: (value) => auditTime(value),
}
