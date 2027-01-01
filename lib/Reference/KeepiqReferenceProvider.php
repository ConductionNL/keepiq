<?php

/**
 * Keepiq Reference Provider
 *
 * Gives Keepiq links pasted in Talk, Text or Deck a card: the item's name and
 * type for a viewer who may open it, and the fleet's "No access" card
 * (rich object type conduction-no-access) for everyone else and for every
 * bearer link. A bearer link (one-time send, link share, share request) is
 * matched so that Nextcloud's OpenGraph fallback never fetches it, and it is
 * never read. Keepiq keeps its data in its own tables (ADR-006) and does not
 * depend on OpenRegister.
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

use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * The reference provider for Keepiq links.
 *
 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
 */
class KeepiqReferenceProvider implements IReferenceProvider {

	public const RICH_OBJECT_TYPE = 'keepiq-item';
	public const NO_ACCESS_TYPE = 'conduction-no-access';

	/**
	 * @param KeepiqLinkParser $parser       Reads the pasted URL
	 * @param KeepiqItemLookup $lookup       Finds the item for the viewer
	 * @param IUserSession     $userSession  The viewer
	 * @param IURLGenerator    $urlGenerator Builds the icon URL
	 * @param IL10N            $l10n         Translates "No access"
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function __construct(
		private KeepiqLinkParser $parser,
		private KeepiqItemLookup $lookup,
		private IUserSession $userSession,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Whether the URL is a Keepiq item or bearer link.
	 *
	 * @param string $referenceText The pasted URL
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function matchReference(string $referenceText): bool {
		return $this->parser->parse(url: $referenceText) !== null;
	}//end matchReference()

	/**
	 * The card for the link: name and type, or "No access".
	 *
	 * @param string $referenceText The pasted URL
	 *
	 * @return IReference|null
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function resolveReference(string $referenceText): ?IReference {
		$link = $this->parser->parse(url: $referenceText);
		if ($link === null) {
			return null;
		}

		$item = $this->itemFor(link: $link);
		if ($item === null) {
			return $this->noAccess(url: $referenceText);
		}

		return $this->card(url: $referenceText, item: $item);
	}//end resolveReference()

	/**
	 * One cache prefix per item, shared by every URL of it.
	 *
	 * @param string $referenceId The pasted URL
	 *
	 * @return string
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function getCachePrefix(string $referenceId): string {
		$link = $this->parser->parse(url: $referenceId);
		return $link?->cachePrefix() ?? '';
	}//end getCachePrefix()

	/**
	 * The viewer's user id: a card is never shared between users.
	 *
	 * @param string $referenceId The pasted URL
	 *
	 * @return string|null
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Signature fixed by IReferenceProvider.
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function getCacheKey(string $referenceId): ?string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}//end getCacheKey()

	/**
	 * The item for the signed-in viewer, or null for a bearer link or no viewer.
	 *
	 * @param KeepiqLink $link The parsed link
	 *
	 * @return array{name: string, type: string}|null
	 */
	private function itemFor(KeepiqLink $link): ?array {
		$user = $this->userSession->getUser();
		if ($user === null || $link->isBearer() === true) {
			return null;
		}

		return $this->lookup->find(link: $link, userId: $user->getUID());
	}//end itemFor()

	/**
	 * A card with the item's name and type only.
	 *
	 * @param string                             $url  The pasted URL
	 * @param array{name: string, type: string} $item The item
	 *
	 * @return IReference
	 */
	private function card(string $url, array $item): IReference {
		$icon = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('keepiq', 'app-dark.svg'));
		$reference = new Reference($url);
		$reference->setUrl($url);
		$reference->setTitle($item['name']);
		$reference->setDescription($item['type']);
		$reference->setImageUrl($icon);
		$reference->setRichObject(
			self::RICH_OBJECT_TYPE,
			['app' => 'keepiq', 'title' => $item['name'], 'description' => $item['type'], 'url' => $url, 'icon_url' => $icon]
		);
		return $reference;
	}//end card()

	/**
	 * The fleet's "No access" card, the same for a hidden and a missing item.
	 *
	 * @param string $url The pasted URL
	 *
	 * @return IReference
	 */
	private function noAccess(string $url): IReference {
		$reference = new Reference($url);
		$reference->setUrl($url);
		$reference->setTitle($this->l10n->t('No access'));
		$reference->setRichObject(self::NO_ACCESS_TYPE, ['app' => 'keepiq']);
		return $reference;
	}//end noAccess()
}//end class
