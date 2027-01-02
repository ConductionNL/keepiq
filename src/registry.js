/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * V2 component registry for keepiq (hydra ADR-036).
 *
 * Recognised kinds: page, widget, modal, form-field, cell-renderer.
 *
 * Page resolution path at runtime:
 *   - `pages[].type === 'custom'` → CnPageRenderer resolves
 *     `page.component` against `customComponents` (derived from the
 *     `kind:"page"` entries of this registry in src/main.js).
 *   - Dashboard `widgets[]` entries whose `widgetKey` is not built-in
 *     are looked up against this registry via `CnWidgetGrid` (the
 *     `kind:"widget"` entries below).
 *
 * The dashboard has ZERO custom `kind:"widget"` entries (hydra ADR-049,
 * Decision 5): its banners, KPI tiles, and placeholder panels are built-in
 * manifest widgets (`banner`, `stat`, `text`) configured in
 * src/manifest.json against the summary / migration-status endpoints.
 * The four `application-*` widgets are the cards of the application detail
 * page (keepiq#3273), which replace the hand-written ApplicationDetail page.
 *
 * Notable entries:
 *   - LockScreen (page) — master-password setup + unlock flow.
 *     `type:"custom"` because the lock owns its own full-page layout
 *     (no app nav / header / sidebar) and the existing lock-redirect
 *     watcher in App.vue must short-circuit normal navigation. No lib
 *     primitive matches yet.
 *
 * @type {Record<string, { kind: string, component: object, defaultSize?: object, minSize?: object, maxSize?: object, allowedSlots?: string[], propsSchema?: object }>}
 */

import { lazyComponent } from '@conduction/nextcloud-vue'
import SecretRequestList from './components/secretRequest/SecretRequestList.vue'
import GroupShareForm from './components/share/GroupShareForm.vue'
import ShareList from './components/share/ShareList.vue'
import ApplicationRegisterDialog from './dialogs/ApplicationRegisterDialog.vue'
import FolderCreateDialog from './dialogs/FolderCreateDialog.vue'
import MoveDialog from './dialogs/MoveDialog.vue'
import SecretEditDialog from './dialogs/SecretEditDialog.vue'
import LockScreen from './views/LockScreen.vue'
import SecretList from './views/SecretList.vue'
import ApplicationCertificateWidget from './widgets/application/ApplicationCertificateWidget.vue'
import ApplicationLeasesWidget from './widgets/application/ApplicationLeasesWidget.vue'
import ApplicationRequestsWidget from './widgets/application/ApplicationRequestsWidget.vue'
import ApplicationSecretsWidget from './widgets/application/ApplicationSecretsWidget.vue'

// Views, dialogs and modals load when first shown, not with the entry bundle
// (the pipelinq#4543 lever). Eager: the landing list, the lock screen, the
// components another eagerly loaded component imports as well, and the edit
// dialog, because an offline edit (offline-edit-queue) cannot fetch a chunk
// the service worker never precached.
const SecretRequestForm = lazyComponent(
	() => import('./components/secretRequest/SecretRequestForm.vue'),
	'SecretRequestForm',
)
const ShareDialog = lazyComponent(
	() => import('./components/share/ShareDialog.vue'),
	'ShareDialog',
)
const SecretCreateDialog = lazyComponent(
	() => import('./dialogs/SecretCreateDialog.vue'),
	'SecretCreateDialog',
)
const SecretDeleteConfirmDialog = lazyComponent(
	() => import('./dialogs/SecretDeleteConfirmDialog.vue'),
	'SecretDeleteConfirmDialog',
)
const SecretShareDialog = lazyComponent(
	() => import('./dialogs/SecretShareDialog.vue'),
	'SecretShareDialog',
)
const ShareLinkDialog = lazyComponent(
	() => import('./dialogs/ShareLinkDialog.vue'),
	'ShareLinkDialog',
)
const SecretPrintModal = lazyComponent(
	() => import('./modals/SecretPrintModal.vue'),
	'SecretPrintModal',
)
const SecretQrModal = lazyComponent(
	() => import('./modals/SecretQrModal.vue'),
	'SecretQrModal',
)
const ApplicationDetail = lazyComponent(
	() => import('./views/ApplicationDetail.vue'),
	'ApplicationDetail',
)
const ApplicationRegisterView = lazyComponent(
	() => import('./views/ApplicationRegisterView.vue'),
	'ApplicationRegisterView',
)
const CertificateInventoryView = lazyComponent(
	() => import('./views/CertificateInventoryView.vue'),
	'CertificateInventoryView',
)
const EmergencyAccessView = lazyComponent(
	() => import('./views/EmergencyAccessView.vue'),
	'EmergencyAccessView',
)
const EphemeralSendAccess = lazyComponent(
	() => import('./views/EphemeralSendAccess.vue'),
	'EphemeralSendAccess',
)
const FlowDetailSidebar = lazyComponent(
	() => import('./views/flows/FlowDetailSidebar.vue'),
	'FlowDetailSidebar',
)
const HandoverFormView = lazyComponent(
	() => import('./views/handover/HandoverFormView.vue'),
	'HandoverFormView',
)
const HandoversView = lazyComponent(
	() => import('./views/handover/HandoversView.vue'),
	'HandoversView',
)
const RotationRequestView = lazyComponent(
	() => import('./views/handover/RotationRequestView.vue'),
	'RotationRequestView',
)
const HealthReportView = lazyComponent(
	() => import('./views/HealthReportView.vue'),
	'HealthReportView',
)
const IncomingSharesView = lazyComponent(
	() => import('./views/IncomingSharesView.vue'),
	'IncomingSharesView',
)
const LinkShareAccess = lazyComponent(
	() => import('./views/LinkShareAccess.vue'),
	'LinkShareAccess',
)
const SecretRequestFill = lazyComponent(
	() => import('./views/SecretRequestFill.vue'),
	'SecretRequestFill',
)
const ShareApprovalView = lazyComponent(
	() => import('./views/ShareApprovalView.vue'),
	'ShareApprovalView',
)

export default {
	// --- Flows (ADR-110 Decision 4). Only the SIDEBAR is an app component;
	//     the list and the canvas are the shared `flows` / `flow-detail`
	//     manifest page types. CnFlowSidebar has to mount in the NC app
	//     sidebar for the canvas to keep full width. ---
	FlowDetailSidebar: { kind: 'page', component: FlowDetailSidebar },

	LockScreen: { kind: 'page', component: LockScreen },
	SecretList: { kind: 'page', component: SecretList },
	SecretRequestFill: { kind: 'page', component: SecretRequestFill },
	LinkShareAccess: { kind: 'page', component: LinkShareAccess },
	EphemeralSendAccess: { kind: 'page', component: EphemeralSendAccess },
	ApplicationRegisterView: { kind: 'page', component: ApplicationRegisterView },
	ApplicationDetail: { kind: 'page', component: ApplicationDetail },
	IncomingSharesView: { kind: 'page', component: IncomingSharesView },
	ShareApprovalView: { kind: 'page', component: ShareApprovalView },
	HealthReportView: { kind: 'page', component: HealthReportView },
	EmergencyAccessView: { kind: 'page', component: EmergencyAccessView },
	CertificateInventoryView: { kind: 'page', component: CertificateInventoryView },
	// Client credential handovers (portal-handover, ADR-008).
	HandoversView: { kind: 'page', component: HandoversView },
	HandoverFormView: { kind: 'page', component: HandoverFormView },
	RotationRequestView: { kind: 'page', component: RotationRequestView },
	'secret-create': {
		kind: 'modal',
		component: SecretCreateDialog,
		propsSchema: {},
	},
	'secret-edit': { kind: 'modal', component: SecretEditDialog, propsSchema: {} },
	'folder-create': {
		kind: 'modal',
		component: FolderCreateDialog,
		propsSchema: {},
	},
	'secret-delete': {
		kind: 'modal',
		component: SecretDeleteConfirmDialog,
		propsSchema: {},
	},
	'secret-move': { kind: 'modal', component: MoveDialog, propsSchema: {} },
	// vault-item-clone-preview-and-print D3: both behind a master password check.
	'secret-print': { kind: 'modal', component: SecretPrintModal, propsSchema: {} },
	'secret-qr': { kind: 'modal', component: SecretQrModal, propsSchema: {} },
	'secret-share': { kind: 'modal', component: SecretShareDialog, propsSchema: {} },
	'share-link': { kind: 'modal', component: ShareLinkDialog, propsSchema: {} },
	'application-register': {
		kind: 'modal',
		component: ApplicationRegisterDialog,
		propsSchema: {},
	},
	'share-dialog': { kind: 'modal', component: ShareDialog, propsSchema: {} },
	'share-list': { kind: 'form-field', component: ShareList, propsSchema: {} },
	'group-share-form': {
		kind: 'modal',
		component: GroupShareForm,
		propsSchema: {},
	},
	'secret-request-form': {
		kind: 'modal',
		component: SecretRequestForm,
		propsSchema: {},
	},
	'secret-request-list': {
		kind: 'form-field',
		component: SecretRequestList,
		propsSchema: {},
	},

	// --- Application detail page cards (keepiq#3273). They replace the custom
	//     ApplicationDetail page, one custom page for four small widgets, so the
	//     page itself can become a declared type:detail entry. ---
	// @custom-widget-ratchet exclude replaces the custom ApplicationDetail page, whose cards read endpoints a built-in widget cannot
	'application-certificate': {
		kind: 'widget',
		component: ApplicationCertificateWidget,
		_note: 'The certificate comes from its own endpoint (/applications/{id}/certificate), not from the record, so no built-in facts or stats widget can show it.',
	},
	// @custom-widget-ratchet exclude replaces the custom ApplicationDetail page, whose cards read endpoints a built-in widget cannot
	'application-secrets': {
		kind: 'widget',
		component: ApplicationSecretsWidget,
		_note: 'Writing a secret encrypts it in the browser against the application certificate, which no built-in table action can do.',
	},
	// @custom-widget-ratchet exclude replaces the custom ApplicationDetail page, whose cards read endpoints a built-in widget cannot
	'application-leases': {
		kind: 'widget',
		component: ApplicationLeasesWidget,
		_note: 'The leases list carries the lease policy form of the application, a write surface no built-in widget offers.',
	},
	// @custom-widget-ratchet exclude replaces the custom ApplicationDetail page, whose cards read endpoints a built-in widget cannot
	'application-requests': {
		kind: 'widget',
		component: ApplicationRequestsWidget,
		_note: 'The outstanding requests list revokes a pending link per row and is shown only to a holder of the Applications admin area.',
	},
}
