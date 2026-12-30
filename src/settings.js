/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Keepiq admin-settings bootstrap.
 *
 * ⚠️ The mount is deliberately NOT inside the `loadTranslations` callback.
 * That scaffold pattern (inherited from nextcloud-app-template) renders a
 * BLANK admin panel whenever `/custom_apps/keepiq/l10n/<locale>.json` 404s —
 * which it does on installs whose Apache allowlist only passes JS/CSS.
 * Translation loading is fire-and-forget; the panel must mount regardless.
 */

import { registerTranslations } from '@conduction/nextcloud-vue'
import { loadState } from '@nextcloud/initial-state'
import {
	loadTranslations,
	translatePlural as n,
	translate as t,
} from '@nextcloud/l10n'
import { createApp, h } from 'vue'
import AdminRoot from './views/settings/AdminRoot.vue'
import pinia from './pinia.js'
import { whenLibraryTranslated } from './utils/whenLibraryTranslated.js'
import { mountAdminPage } from './views/settings/adminAreas.js'

// The shell's own strings (page title, version card) come from the library.
let libraryTranslationsReady = null
try {
	libraryTranslationsReady = registerTranslations({ appId: 'keepiq' })
} catch {
	// no-op — the library's strings then read English.
}

try {
	const result = loadTranslations('keepiq', () => {})
	if (result && typeof result.then === 'function') {
		result.then(
			() => {},
			() => {},
		)
	}
} catch {
	// no-op — English source strings are the fallback.
}

// One page for every admin area the viewer holds (admin-scoped-roles D3,
// hydra admin-settings-tabs row 16). Nextcloud renders the admin template
// once per area and provides `area-<key>` for each; the page mounts once, on
// the first held area's element, with a tab per held area. The areas come
// from initial state, never from the DOM (ADR-004).
whenLibraryTranslated(libraryTranslationsReady, () => {
	mountAdminPage({
		loadState,
		mount: (areas, selector) => {
			const app = createApp({ render: () => h(AdminRoot, { areas }) })
			app.mixin({ methods: { t, n } })
			app.use(pinia)
			app.mount(selector)
		},
	})
})
