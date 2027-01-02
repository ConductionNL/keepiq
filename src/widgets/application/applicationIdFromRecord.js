/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The one input every application detail card shares: the record id the
 * detail page binds as `objectId`, handed on as the string id the existing
 * panels expect (empty until the route resolves).
 *
 * @spec openspec/changes/declarative-pages-g2-application-detail/tasks.md
 */
export default {
	props: {
		/**
		 * The application's id, bound by the detail page from the route.
		 */
		objectId: {
			type: [String, Number],
			default: '',
		},
	},

	computed: {
		/**
		 * @spec exclude Trivial getter: the id as the string the panels expect.
		 */
		applicationId() {
			return this.objectId ? String(this.objectId) : ''
		},
	},
}
