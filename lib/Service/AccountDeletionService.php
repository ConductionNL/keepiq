<?php

/**
 * Keepiq AccountDeletionService
 *
 * Orchestrates the GDPR Art. 17 (right-to-erasure) cascade that removes all of
 * a user's Keepiq data, with defined semantics for shared and delegated
 * secrets (secret-export-gdpr D4). One implementation serves both triggers:
 * the in-app re-auth flow and the automatic UserDeletedEvent listener.
 *
 * The cascade is ordered and every step is idempotent and keyed by userId, so
 * an interrupted run can be safely re-executed. The AccountDataDeletedEvent is
 * dispatched ONLY on a completed run, carrying counts and the trigger — never
 * any secret material.
 *
 * Shared-secret semantics:
 *  - Delegated secrets transfer ownership to the delegate (delegation made
 *    permanent, owner reassigned). The user's link shares on them are deleted
 *    with the rest of the user's link shares, not handed to the delegate.
 *    Links the user made that an earlier transfer handed to someone else stay
 *    with their holder; their maker is recorded as a deleted account.
 *    The delegate's own copy stays linked when its share row is trusted and nothing limits the copy.
 *  - Recipient copies of secrets the user shared are detached: the link is
 *    severed and the copy is tombstoned with a non-personal reason. No personal
 *    data of the deleted user is ever written to a recipient's copy.
 *  - Received share copies in the deleted user's vault are hard-deleted; the
 *    original owners' secrets are untouched.
 *  - Partner shares of the user's own secrets are revoked, and the retry job tells each partner to delete its copy.
 *    Those of delegated secrets go with the secret to the delegate.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Db\DashboardSettingMapper;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Event\AccountDataDeletedEvent;
use OCA\Keepiq\Kernel\Contracts\AccountDeletionServiceInterface;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Runs the ordered, idempotent account-deletion cascade.
 *
 * The share-shaped steps live in AccountShareCleanupService, the key-material
 * step in AccountSuiteCleanupService and the per-secret child data (attachments,
 * grants, version history) in SecretChildDataCleaner, run with the partner shares
 * of those secrets by OwnedSecretCleanup; this class owns the ORDER
 * of the cascade, the report and the completion event.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The cascade necessarily
 *   touches every entity that references a user; one orchestrator that sequences
 *   the steps is clearer than scattering the ordering itself.
 */
class AccountDeletionService implements AccountDeletionServiceInterface {
	/**
	 * The non-personal tombstone reason written to detached recipient copies.
	 *
	 * @var string
	 */
	public const TOMBSTONE_REASON = AccountShareCleanupService::TOMBSTONE_REASON;

	/**
	 * Constructor for AccountDeletionService.
	 *
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param FolderMapper $folderMapper The folder mapper
	 * @param LinkShareMapper $linkShareMapper The link-share mapper
	 * @param SecretRequestMapper $requestMapper The secret-request mapper
	 * @param DashboardSettingMapper $settingMapper The settings mapper
	 * @param IEventDispatcher $dispatcher The event dispatcher
	 * @param AccountShareCleanupService $shareCleanup The share-cascade steps
	 * @param AccountSuiteCleanupService $suiteCleanup The suite-cascade step
	 * @param OwnedSecretCleanup $ownSecretCleanup The partner-share and attachment/version cascade of the user's own secrets
	 * @param AccountTeamFolderCleanup $teamFolderCleanup The team folders the user owned and the user's memberships
	 *
	 * @return void
	 */
	public function __construct(
		private SecretMapper $secretMapper,
		private FolderMapper $folderMapper,
		private LinkShareMapper $linkShareMapper,
		private SecretRequestMapper $requestMapper,
		private DashboardSettingMapper $settingMapper,
		private IEventDispatcher $dispatcher,
		private AccountShareCleanupService $shareCleanup,
		private AccountSuiteCleanupService $suiteCleanup,
		private OwnedSecretCleanup $ownSecretCleanup,
		private AccountTeamFolderCleanup $teamFolderCleanup,
	) {
	}//end __construct()

	/**
	 * Delete all Keepiq data for a user, running the ordered cascade and
	 * dispatching AccountDataDeletedEvent on completion.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param string $trigger The trigger ('in-app' | 'user-deleted')
	 *
	 * @return DeletionReport The per-entity counts
	 *
	 * @spec openspec/specs/gdpr-compliance/spec.md
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-deleting-the-secret-for-good-removes-bobs-copy
	 */
	public function deleteAllFor(string $userId, string $trigger = 'user-deleted'): DeletionReport {
		$report = new DeletionReport();

		$this->removeShares(userId: $userId, report: $report);
		$this->removeOwnData(userId: $userId, report: $report);
		$this->removeKeysAndSettings(userId: $userId, report: $report);

		// Emit the completion event (counts only, never secret material).
		$this->dispatcher->dispatchTyped(
			new AccountDataDeletedEvent(userId: $userId, trigger: $trigger, report: $report)
		);

		return $report;
	}//end deleteAllFor()

	/**
	 * The user's link shares, delegated transfers, granted shares, received shares and share-save stages.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param DeletionReport $report The report the counts go to
	 *
	 * @return void
	 */
	private function removeShares(string $userId, DeletionReport $report): void {
		// Snapshot the user's own secrets once; reused across the share steps.
		$ownedSecrets = $this->secretMapper->findAllByOwner(ownerType: 'user', ownerId: $userId);

		$this->removeLinkShares(userId: $userId, report: $report);

		$handedTo = $this->shareCleanup->transferDelegatedSecrets(userId: $userId, ownedSecrets: $ownedSecrets, report: $report);
		$this->shareCleanup->detachGrantedShares(userId: $userId, ownedSecrets: $ownedSecrets, report: $report, handedTo: $handedTo);
		$this->shareCleanup->removeReceivedShares(userId: $userId, report: $report);
		$this->shareCleanup->removeShareSaveStages(userId: $userId);
	}//end removeShares()

	/**
	 * The link shares go before the delegated transfer, which would otherwise hand the ones on a delegated secret
	 * to the delegate.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param DeletionReport $report The report the counts go to
	 *
	 * @return void
	 */
	private function removeLinkShares(string $userId, DeletionReport $report): void {
		// The delete returns void, so count first for the report.
		$report->linkSharesDeleted = count($this->linkShareMapper->findByCreatedBy(userId: $userId));
		$this->linkShareMapper->deleteByUserId(userId: $userId);
		// Links the user made that a transfer handed to someone else stay
		// with that holder, with a deleted-account marker as their maker.
		$report->linkMakersForgotten = $this->linkShareMapper->forgetOriginalCreator(userId: $userId);
	}//end removeLinkShares()

	/**
	 * The user's requests, attachments, own secrets and folders.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param DeletionReport $report The report the counts go to
	 *
	 * @return void
	 */
	private function removeOwnData(string $userId, DeletionReport $report): void {
		$report->requestsDeleted = $this->requestMapper->deleteByCreatedBy(userId: $userId);

		// Attachments cascade (encrypted-attachments §3.2): remove every
		// attachment of the user's remaining own secrets and every grant
		// any of their rows hold as a copy — idempotent, before the rows
		// themselves go. Their partner shares end first: after the delegated
		// secrets went to their delegates, as the shares are found through the secrets.
		$this->ownSecretCleanup->purgeForOwnerUser(userId: $userId);

		// Own secrets + folders.
		$this->teamFolderCleanup->removeFor(userId: $userId);
		$report->secretsDeleted = $this->secretMapper->deleteByOwnerUser(ownerId: $userId);
		$report->foldersDeleted = $this->folderMapper->deleteByOwnerUser(ownerId: $userId);
	}//end removeOwnData()

	/**
	 * The user's suites, escrowed key material and settings.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param DeletionReport $report The report the counts go to
	 *
	 * @return void
	 */
	private function removeKeysAndSettings(string $userId, DeletionReport $report): void {
		// Suites (cert + encrypted private key) and their migration records.
		$this->suiteCleanup->removeSuites(userId: $userId, report: $report);

		// Key material escrowed outside the suites: emergency envelopes (both
		// sides) and passkey unlock envelopes.
		$this->suiteCleanup->removeEscrowedKeys(userId: $userId, report: $report);

		// Settings / preferences.
		$this->settingMapper->deleteByUser(userId: $userId);
		$report->settingsDeleted = true;
	}//end removeKeysAndSettings()
}//end class
