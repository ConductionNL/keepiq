<?php

/**
 * Bindings of the Kernel contracts to their Service implementations
 *
 * @category  Service
 * @package   OCA\Keepiq\Service
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/keepiq
 *
 * @spec openspec/specs/app-shell/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Kernel\Contracts\AccountDeletionServiceInterface;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Kernel\Contracts\ExampleSetLoaderInterface;
use OCA\Keepiq\Kernel\Contracts\AdminSettingsServiceInterface;
use OCA\Keepiq\Kernel\Contracts\AdminSuiteRevocationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ApplicationRequestAdminServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ApplicationSecretRequestServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ApplicationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\AttachmentServiceInterface;
use OCA\Keepiq\Kernel\Contracts\AudiencePolicyInterface;
use OCA\Keepiq\Kernel\Contracts\AuditServiceInterface;
use OCA\Keepiq\Kernel\Contracts\CertificateAuthorityServiceInterface;
use OCA\Keepiq\Kernel\Contracts\CertificateLifecycleServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ComplianceReportServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ConnectionReporterInterface;
use OCA\Keepiq\Kernel\Contracts\DashboardServiceInterface;
use OCA\Keepiq\Kernel\Contracts\DashboardSummaryServiceInterface;
use OCA\Keepiq\Kernel\Contracts\DecryptServiceInterface;
use OCA\Keepiq\Kernel\Contracts\DelegationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\DeviceApprovalServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EmergencyAccessServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EmergencyEnvelopeInvalidationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EncryptionSuiteServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EncryptServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EphemeralSendServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ExtensionChallengeStoreInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedCertificateServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedCopyDeclineServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedDeclineReceiverInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedInboundServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedNotificationDeliveryInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedRemoteChangeServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedShareReceiverInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederationPartnerServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederationRootServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FolderServiceInterface;
use OCA\Keepiq\Kernel\Contracts\GdprServiceInterface;
use OCA\Keepiq\Kernel\Contracts\GroupShareServiceInterface;
use OCA\Keepiq\Kernel\Contracts\HoneyCredentialServiceInterface;
use OCA\Keepiq\Kernel\Contracts\HoneyTripwireServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ImportServiceInterface;
use OCA\Keepiq\Kernel\Contracts\JwtAuthServiceInterface;
use OCA\Keepiq\Kernel\Contracts\KeyGeneratorServiceInterface;
use OCA\Keepiq\Kernel\Contracts\LeaseServiceInterface;
use OCA\Keepiq\Kernel\Contracts\LinkShareServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MachineSecretEnvelopeServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MachineSecretResponseServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MemberOverviewServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MigrationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MigrationWorkServiceInterface;
use OCA\Keepiq\Kernel\Contracts\NotificationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\OfflineManifestServiceInterface;
use OCA\Keepiq\Kernel\Contracts\OrgOwnershipGuardInterface;
use OCA\Keepiq\Kernel\Contracts\PasskeyServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RecentlyUsedServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RecipientStatusServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RecoveryAuditInterface;
use OCA\Keepiq\Kernel\Contracts\RecoveryEnrolmentServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RecoveryKitServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RecoveryKeyServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RecoveryPolicyServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RecoveryRequestServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RotationFlagServiceInterface;
use OCA\Keepiq\Kernel\Contracts\RotationPolicyServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretOrganisationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretRequestServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretRequestSuiteLockServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretTrashServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretTypeServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretVersionServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ShareExpiryServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ShareQuarantineScannerInterface;
use OCA\Keepiq\Kernel\Contracts\ShareQuarantineServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ShareRequestServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ShareRestrictionInterface;
use OCA\Keepiq\Kernel\Contracts\ShareRestrictionResolverInterface;
use OCA\Keepiq\Kernel\Contracts\ShareRowJudgeInterface;
use OCA\Keepiq\Kernel\Contracts\ShareRowVerdictInterface;
use OCA\Keepiq\Kernel\Contracts\ShareSaveServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ShareSaveStagesInterface;
use OCA\Keepiq\Kernel\Contracts\ShareServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SiemServiceInterface;
use OCA\Keepiq\Kernel\Contracts\TeamFolderConfirmationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\TeamFolderContributionServiceInterface;
use OCA\Keepiq\Kernel\Contracts\TeamFolderServiceInterface;
use OCA\Keepiq\Kernel\Contracts\TwoFactorGateInterface;
use OCA\Keepiq\Kernel\Contracts\UseOnlyUseRecorderInterface;
use OCA\Keepiq\Kernel\Contracts\VaultKeyProofServiceInterface;
use OCA\Keepiq\Kernel\Contracts\VaultPolicyServiceInterface;
use OCA\Keepiq\Service\Connection\ConnectionReporter;
use OCA\Keepiq\Service\ShareSave\ShareSaveStages;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Nextcloud autowires concrete classes but not interfaces, so every contract
 * in OCA\Keepiq\Kernel\Contracts that a caller type-hints needs an alias to
 * the class that implements it. An alias resolves to the same shared instance
 * as the implementation itself.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/keepiq
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The binding table names every contract and its implementation.
 *
 * @spec openspec/specs/app-shell/spec.md
 */
final class ContractBindings {

	/**
	 * Every contract and the class that implements it.
	 *
	 * @var array<class-string, class-string>
	 */
	private const ALIASES = [
		AccountDeletionServiceInterface::class => AccountDeletionService::class,
		ExampleSetLoaderInterface::class => ExampleSetLoader::class,
		AdminAreaAuthorizerInterface::class => AdminAreaAuthorizer::class,
		AdminSettingsServiceInterface::class => AdminSettingsService::class,
		AdminSuiteRevocationServiceInterface::class => AdminSuiteRevocationService::class,
		ApplicationRequestAdminServiceInterface::class => ApplicationRequestAdminService::class,
		ApplicationSecretRequestServiceInterface::class => ApplicationSecretRequestService::class,
		ApplicationServiceInterface::class => ApplicationService::class,
		AttachmentServiceInterface::class => AttachmentService::class,
		AudiencePolicyInterface::class => AudiencePolicy::class,
		AuditServiceInterface::class => AuditService::class,
		CertificateAuthorityServiceInterface::class => CertificateAuthorityService::class,
		CertificateLifecycleServiceInterface::class => CertificateLifecycleService::class,
		ComplianceReportServiceInterface::class => ComplianceReportService::class,
		ConnectionReporterInterface::class => ConnectionReporter::class,
		DashboardServiceInterface::class => DashboardService::class,
		DashboardSummaryServiceInterface::class => DashboardSummaryService::class,
		DecryptServiceInterface::class => DecryptService::class,
		DelegationServiceInterface::class => DelegationService::class,
		DeviceApprovalServiceInterface::class => DeviceApprovalService::class,
		EmergencyAccessServiceInterface::class => EmergencyAccessService::class,
		EmergencyEnvelopeInvalidationServiceInterface::class => EmergencyEnvelopeInvalidationService::class,
		EncryptServiceInterface::class => EncryptService::class,
		EncryptionSuiteServiceInterface::class => EncryptionSuiteService::class,
		EphemeralSendServiceInterface::class => EphemeralSendService::class,
		ExtensionChallengeStoreInterface::class => ExtensionChallengeStore::class,
		FederatedCertificateServiceInterface::class => FederatedCertificateService::class,
		FederatedCopyDeclineServiceInterface::class => FederatedCopyDeclineService::class,
		FederatedDeclineReceiverInterface::class => FederatedDeclineReceiver::class,
		FederatedInboundServiceInterface::class => FederatedInboundService::class,
		FederatedNotificationDeliveryInterface::class => FederatedNotificationDelivery::class,
		FederatedRemoteChangeServiceInterface::class => FederatedRemoteChangeService::class,
		FederatedShareReceiverInterface::class => FederatedShareReceiver::class,
		FederatedShareServiceInterface::class => FederatedShareService::class,
		FederationPartnerServiceInterface::class => FederationPartnerService::class,
		FederationRootServiceInterface::class => FederationRootService::class,
		FolderServiceInterface::class => FolderService::class,
		GdprServiceInterface::class => GdprService::class,
		GroupShareServiceInterface::class => GroupShareService::class,
		HoneyCredentialServiceInterface::class => HoneyCredentialService::class,
		HoneyTripwireServiceInterface::class => HoneyTripwireService::class,
		ImportServiceInterface::class => ImportService::class,
		JwtAuthServiceInterface::class => JwtAuthService::class,
		KeyGeneratorServiceInterface::class => KeyGeneratorService::class,
		LeaseServiceInterface::class => LeaseService::class,
		LinkShareServiceInterface::class => LinkShareService::class,
		MachineSecretEnvelopeServiceInterface::class => MachineSecretEnvelopeService::class,
		MachineSecretResponseServiceInterface::class => MachineSecretResponseService::class,
		MemberOverviewServiceInterface::class => MemberOverviewService::class,
		MigrationServiceInterface::class => MigrationService::class,
		MigrationWorkServiceInterface::class => MigrationWorkService::class,
		NotificationServiceInterface::class => NotificationService::class,
		OfflineManifestServiceInterface::class => OfflineManifestService::class,
		OrgOwnershipGuardInterface::class => OrgOwnershipGuard::class,
		PasskeyServiceInterface::class => PasskeyService::class,
		RecentlyUsedServiceInterface::class => RecentlyUsedService::class,
		RecipientStatusServiceInterface::class => RecipientStatusService::class,
		RecoveryAuditInterface::class => RecoveryAudit::class,
		RecoveryEnrolmentServiceInterface::class => RecoveryEnrolmentService::class,
		RecoveryKitServiceInterface::class => RecoveryKitService::class,
		RecoveryKeyServiceInterface::class => RecoveryKeyService::class,
		RecoveryPolicyServiceInterface::class => RecoveryPolicyService::class,
		RecoveryRequestServiceInterface::class => RecoveryRequestService::class,
		RotationFlagServiceInterface::class => RotationFlagService::class,
		RotationPolicyServiceInterface::class => RotationPolicyService::class,
		SecretOrganisationServiceInterface::class => SecretOrganisationService::class,
		SecretRequestServiceInterface::class => SecretRequestService::class,
		SecretRequestSuiteLockServiceInterface::class => SecretRequestSuiteLockService::class,
		SecretServiceInterface::class => SecretService::class,
		SecretTrashServiceInterface::class => SecretTrashService::class,
		SecretTypeServiceInterface::class => SecretTypeService::class,
		SecretVersionServiceInterface::class => SecretVersionService::class,
		ShareExpiryServiceInterface::class => ShareExpiryService::class,
		ShareQuarantineScannerInterface::class => ShareQuarantineScanner::class,
		ShareQuarantineServiceInterface::class => ShareQuarantineService::class,
		ShareRequestServiceInterface::class => ShareRequestService::class,
		ShareRestrictionInterface::class => ShareRestriction::class,
		ShareRestrictionResolverInterface::class => ShareRestrictionResolver::class,
		ShareRowJudgeInterface::class => ShareRowJudge::class,
		ShareRowVerdictInterface::class => ShareRowVerdict::class,
		ShareSaveServiceInterface::class => ShareSaveService::class,
		ShareSaveStagesInterface::class => ShareSaveStages::class,
		ShareServiceInterface::class => ShareService::class,
		SiemServiceInterface::class => SiemService::class,
		TeamFolderConfirmationServiceInterface::class => TeamFolderConfirmationService::class,
		TeamFolderContributionServiceInterface::class => TeamFolderContributionService::class,
		TeamFolderServiceInterface::class => TeamFolderService::class,
		TwoFactorGateInterface::class => TwoFactorGate::class,
		UseOnlyUseRecorderInterface::class => UseOnlyUseRecorder::class,
		VaultKeyProofServiceInterface::class => VaultKeyProofService::class,
		VaultPolicyServiceInterface::class => VaultPolicyService::class,
	];

	/**
	 * Alias every contract to its implementation.
	 *
	 * @param IRegistrationContext $context Registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-shell/spec.md
	 */
	public function register(IRegistrationContext $context): void {
		foreach (self::ALIASES as $contract => $implementation) {
			$context->registerServiceAlias($contract, $implementation);
		}
	}//end register()
}//end class
