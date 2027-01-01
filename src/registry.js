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
 * ZERO custom `kind:"widget"` entries (hydra ADR-049, Decision 5) —
 * the dashboard's banners, KPI tiles, and placeholder panels are
 * built-in manifest widgets (`banner`, `stat`, `text`) configured in
 * src/manifest.json against the summary / migration-status endpoints.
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
const ApplicationLeasesPanel = lazyComponent(
	() => import('./components/application/ApplicationLeasesPanel.vue'),
	'ApplicationLeasesPanel',
)
const ApplicationRequestsSection = lazyComponent(
	() => import('./components/application/ApplicationRequestsSection.vue'),
	'ApplicationRequestsSection',
)
const ApplicationSecretsSection = lazyComponent(
	() => import('./components/application/ApplicationSecretsSection.vue'),
	'ApplicationSecretsSection',
)
const ApplicationSuiteCard = lazyComponent(
	() => import('./components/application/ApplicationSuiteCard.vue'),
	'ApplicationSuiteCard',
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
	// Body sections of the ApplicationDetail manifest page (keepiq#2978).
	ApplicationLeasesPanel: { kind: 'widget', component: ApplicationLeasesPanel },
	ApplicationRequestsSection: {
		kind: 'widget',
		component: ApplicationRequestsSection,
	},
	ApplicationSecretsSection: {
		kind: 'widget',
		component: ApplicationSecretsSection,
	},
	ApplicationSuiteCard: { kind: 'widget', component: ApplicationSuiteCard },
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
}
