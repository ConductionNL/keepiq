<?php

/**
 * Keepiq Item Lookup
 *
 * Finds the one item a Keepiq link names, for one user, through Keepiq's own
 * ownership checks, and returns only its name and type: never a value, a
 * login, a URL, a note or an attachment. A hidden item and a missing item
 * both answer null, so a caller cannot tell them apart.
 *
 * @category Reference
 * @package  OCA\Keepiq\Reference
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Reference;

use InvalidArgumentException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\ApplicationService;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCA\Keepiq\Service\SecretService;
use OCP\IGroupManager;
use OCP\IL10N;

/**
 * Looks up the item behind a Keepiq link, one read per link.
 *
 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
 */
class KeepiqItemLookup {

	/**
	 * @param SecretService        $secrets      Keepiq's secret service (read-only use)
	 * @param FolderOwnershipGuard $folders      Keepiq's folder ownership check
	 * @param ApplicationService   $applications Keepiq's application service
	 * @param IGroupManager        $groups       Tells whether the user is an admin
	 * @param IL10N                $l10n         Translates the type labels
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function __construct(
		private SecretService $secrets,
		private FolderOwnershipGuard $folders,
		private ApplicationService $applications,
		private IGroupManager $groups,
		private IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The name and type label of the item, or null when the user may not open it.
	 *
	 * @param KeepiqLink $link   The parsed link; a bearer link always answers null
	 * @param string     $userId The viewer
	 *
	 * @return array{name: string, type: string}|null
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function find(KeepiqLink $link, string $userId): ?array {
		try {
			return match ($link->kind) {
				KeepiqLink::KIND_SECRET => $this->secret(id: $link->id, userId: $userId),
				KeepiqLink::KIND_FOLDER => $this->folder(id: $link->id, userId: $userId),
				KeepiqLink::KIND_APPLICATION => $this->application(id: $link->id, userId: $userId),
				default => null,
			};
		} catch (NotFoundException|ForbiddenException|InvalidArgumentException) {
			return null;
		}
	}//end find()

	/**
	 * @param string $id     The secret id
	 * @param string $userId The viewer
	 *
	 * @return array{name: string, type: string}
	 */
	private function secret(string $id, string $userId): array {
		$secret = $this->secrets->findReadable(id: $id, userId: $userId);
		return ['name' => $secret->getName(), 'type' => $this->l10n->t('Secret')];
	}//end secret()

	/**
	 * @param string $id     The folder id
	 * @param string $userId The viewer
	 *
	 * @return array{name: string, type: string}
	 */
	private function folder(string $id, string $userId): array {
		$folder = $this->folders->requireOwned(id: $id, userId: $userId);
		return ['name' => $folder->getName(), 'type' => $this->l10n->t('Folder')];
	}//end folder()

	/**
	 * @param string $id     The application id
	 * @param string $userId The viewer
	 *
	 * @return array{name: string, type: string}
	 */
	private function application(string $id, string $userId): array {
		$isAdmin = $this->groups->isAdmin($userId);
		$application = $this->applications->get(applicationId: $id, userId: $userId, isAdmin: $isAdmin);
		return ['name' => $application->getName(), 'type' => $this->l10n->t('Application')];
	}//end application()
}//end class
