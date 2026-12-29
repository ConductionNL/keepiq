<?php

/**
 * Keepiq Dashboard CA Health
 *
 * The admin dashboard's CA card: the CA status, its words in the reader's
 * language, both expiries and the issued-certificate counts.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/dashboard/spec.md#requirement-ca-health-status-card-admin-v1
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Builds the CA card of the dashboard summary.
 *
 * @spec openspec/specs/dashboard/spec.md#requirement-ca-health-status-card-admin-v1
 */
class DashboardCaHealth {
	/**
	 * Constructor.
	 *
	 * @param CertificateAuthorityService $caService The CA service (certificate-lifecycle §5.1)
	 * @param LoggerInterface $logger Logs a CA that cannot report its status
	 * @param IL10N|null $l10n Translates the status label; English without it
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		private CertificateAuthorityService $caService,
		private LoggerInterface $logger,
		private ?IL10N $l10n = null,
	) {
	}//end __construct()

	/**
	 * The CA card: status and its label, root and intermediate expiry, issued counts.
	 * Fail-soft: a CA error yields null rather than breaking the whole summary.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/dashboard/spec.md#requirement-ca-health-status-card-admin-v1
	 */
	public function card(): ?array {
		try {
			return $this->fromStatus(status: $this->caService->getStatus());
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Keepiq: CA-health card unavailable: ' . $exception->getMessage(),
				['app' => 'keepiq']
			);

			return null;
		}
	}//end card()

	/**
	 * The card for one CA status as getStatus() returns it.
	 *
	 * @param array<string,mixed> $status The CA status.
	 *
	 * @return array<string,mixed>
	 */
	private function fromStatus(array $status): array {
		return [
			'status' => $status['status'],
			'statusLabel' => $this->label(status: (string)$status['status']),
			'rootExpiresAt' => $status['root']['expiresAt'] ?? null,
			'intermediateExpiresAt' => $status['intermediate']['expiresAt'] ?? null,
			'issued' => ($status['issued'] ?? null),
		];
	}//end fromStatus()

	/**
	 * The words the card shows for a CA status, translated when a translator is wired.
	 *
	 * @param string $status The CA status: healthy, expiring_soon, action_required or not_configured.
	 *
	 * @return string The label; an unknown status is shown as it is.
	 */
	private function label(string $status): string {
		// Literal t() calls, so the backend key scan finds each label.
		$l10n = $this->l10n;
		return match ($status) {
			'healthy' => ($l10n?->t('Healthy') ?? 'Healthy'),
			'expiring_soon' => ($l10n?->t('Expiring soon') ?? 'Expiring soon'),
			'action_required' => ($l10n?->t('Action required') ?? 'Action required'),
			'not_configured' => ($l10n?->t('Not configured') ?? 'Not configured'),
			default => $status,
		};
	}//end label()
}//end class
