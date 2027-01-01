<?php

/**
 * Keepiq HandoverAuditReconcileJob
 *
 * Every night: compare each handover item's recorded state changes with
 * its audit entries and tell the administrators which items lack an entry
 * (handover-hardening REQ-HHD-006).
 *
 * @category BackgroundJob
 * @package  OCA\Keepiq\BackgroundJob
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\BackgroundJob;

use DateTime;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverReconciler;
use OCA\Keepiq\Service\Handover\NoticeObject;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Nightly audit reconciliation of handover items.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
 */
class HandoverAuditReconcileJob extends TimedJob {
	/**
	 * The most item ids named in one notification.
	 */
	public const MAX_IDS = 20;

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory       $time       The time factory
	 * @param HandoverReconciler $reconciler The reconciliation
	 * @param HandoverNotices    $notices    Staff notices
	 * @param IGroupManager      $groups     The admin group
	 * @param LoggerInterface    $logger     The logger
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverReconciler $reconciler,
		private HandoverNotices $notices,
		private IGroupManager $groups,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 86400);
		$this->setTimeSensitivity(sensitivity: IJob::TIME_INSENSITIVE);
	}//end __construct()

	/**
	 * Reconcile and alert the administrators when an entry is missing.
	 *
	 * @param mixed $argument Unused
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $argument is mandated by TimedJob::run().
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
	 */
	protected function run($argument): void {
		try {
			$missing = $this->reconciler->missing(now: new DateTime());
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: handover audit reconciliation failed', ['app' => 'keepiq', 'exception' => $exception]);
			return;
		}

		if ($missing === []) {
			return;
		}

		$ids = array_keys($missing);
		$this->logger->warning(
			'Keepiq: handover audit reconciliation found ' . count($ids) . ' item(s) without an audit entry',
			['app' => 'keepiq', 'itemIds' => array_slice($ids, 0, self::MAX_IDS)]
		);
		$params = ['count' => count($ids), 'itemIds' => implode(', ', array_slice($ids, 0, self::MAX_IDS))];
		foreach ($this->groups->get('admin')?->getUsers() ?? [] as $admin) {
			$this->notices->staff(
				uid: $admin->getUID(),
				subject: 'handover_audit_gap',
				params: $params,
				object: new NoticeObject(id: date('Y-m-d'), type: 'handover_audit')
			);
		}
	}//end run()
}//end class
