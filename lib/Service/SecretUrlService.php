<?php

/**
 * Keepiq Secret Url Service
 *
 * The extra website addresses of a login (vault-website-addresses D1): up to
 * twenty, in plain text like the main address, so search and the
 * extension's match read them without the master password.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretUrlMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Exception\ForbiddenException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Checks, stores and attaches a login's extra addresses.
 *
 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
 */
class SecretUrlService {
	/**
	 * The most extra addresses one login carries.
	 */
	public const MAX_URLS = 20;

	/**
	 * The longest address stored.
	 */
	public const MAX_LENGTH = 512;

	/**
	 * Constructor.
	 *
	 * @param SecretUrlMapper    $mapper       The addresses table
	 * @param ShareRowJudge|null $rowJudge     Judged share rows: the recipient copies a list follows to
	 * @param SecretMapper|null  $secretMapper The secrets, to read a recipient copy before writing its list
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private SecretUrlMapper $mapper,
		private ?ShareRowJudge $rowJudge = null,
		private ?SecretMapper $secretMapper = null,
	) {
	}//end __construct()

	/**
	 * The list as stored: trimmed, without empty entries or repeats (ignoring
	 * case), in the order given. Refuses more than twenty addresses, an
	 * entry that is not text and an address longer than 512 characters.
	 *
	 * @param mixed $urls The `additionalUrls` of a request
	 *
	 * @return list<string>
	 *
	 * @throws InvalidArgumentException When the list cannot be stored
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	public function normalise(mixed $urls): array {
		if ($urls === null || $urls === '') {
			return [];
		}

		if (is_array($urls) === false) {
			throw new InvalidArgumentException('additionalUrls must be a list of addresses');
		}

		$list = $this->distinctEntries(urls: $urls);

		if (count($list) > self::MAX_URLS) {
			throw new InvalidArgumentException('A login carries at most ' . self::MAX_URLS . ' extra addresses');
		}

		return $list;
	}//end normalise()

	/**
	 * The entries trimmed, without empty ones or repeats (ignoring case), in the order given.
	 *
	 * @param array<mixed> $urls The entries of the list
	 *
	 * @return list<string>
	 *
	 * @throws InvalidArgumentException When an entry is not text or too long
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function distinctEntries(array $urls): array {
		$list = [];
		foreach ($urls as $url) {
			$url = $this->entry(url: $url);
			$key = strtolower($url);
			if ($url !== '' && isset($list[$key]) === false) {
				$list[$key] = $url;
			}
		}

		return array_values($list);
	}//end distinctEntries()

	/**
	 * One entry of the list, trimmed.
	 *
	 * @param mixed $url The entry
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the entry is not text or too long
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function entry(mixed $url): string {
		if (is_string($url) === false) {
			throw new InvalidArgumentException('additionalUrls must be a list of addresses');
		}

		$url = trim($url);
		if (mb_strlen($url) > self::MAX_LENGTH) {
			throw new InvalidArgumentException('An extra address may be at most ' . self::MAX_LENGTH . ' characters long');
		}

		return $url;
	}//end entry()

	/**
	 * Replace the extra addresses of the caller's own login, and of every
	 * recipient copy of it (vault-website-addresses D2). A received copy's
	 * list follows its owner, so its holder does not change it.
	 *
	 * @param Secret       $secret The login, as just saved
	 * @param string       $userId The caller
	 * @param list<string> $urls   The normalised list
	 *
	 * @return list<string> The list now stored
	 *
	 * @throws ForbiddenException When the login is not the caller's own, or is a received copy
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	public function replace(Secret $secret, string $userId, array $urls): array {
		if ($secret->getOwnerType() !== 'user' || $secret->getOwnerId() !== $userId) {
			throw new ForbiddenException(message: 'Only the owner of a login changes its addresses');
		}

		if ($this->rowJudge !== null && $this->rowJudge->forCopy(copy: $secret)->countsAsCopy() === true) {
			throw new ForbiddenException(message: 'The addresses of a shared login are changed by its owner');
		}

		$this->mapper->replaceForSecret(secretId: $secret->getId(), ownerId: $userId, urls: $urls);
		$this->replaceOnCopies(source: $secret, urls: $urls);

		return $urls;
	}//end replace()

	/**
	 * Give a new recipient copy the extra addresses of its source.
	 *
	 * @param Secret $source The owner's source secret
	 * @param Secret $copy   The recipient's copy, as just inserted
	 *
	 * @return list<string> The list the copy now carries
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	public function copyOnto(Secret $source, Secret $copy): array {
		$urls = ($this->mapper->findUrlsBySecretIds(secretIds: [$source->getId()])[$source->getId()] ?? []);
		if ($urls !== []) {
			$this->mapper->replaceForSecret(secretId: $copy->getId(), ownerId: $copy->getOwnerId(), urls: $urls);
		}

		return $urls;
	}//end copyOnto()

	/**
	 * Write the owner's list onto every recipient copy whose share row the
	 * pending scan does not hold back and whose target holds the copy.
	 *
	 * @param Secret       $source The owner's login
	 * @param list<string> $urls   The owner's new list
	 *
	 * @return void
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function replaceOnCopies(Secret $source, array $urls): void {
		if ($this->rowJudge === null || $this->secretMapper === null) {
			return;
		}

		foreach ($this->rowJudge->rowsOfSource(sourceId: $source->getId())->notHeldBack() as $row) {
			$copy = $this->copyHeldBy(row: $row, source: $source);
			if ($copy !== null) {
				$this->mapper->replaceForSecret(secretId: $copy->getId(), ownerId: $copy->getOwnerId(), urls: $urls);
			}
		}
	}//end replaceOnCopies()

	/**
	 * The recipient copy a share row points at, null when it is gone, is the source itself or its target does
	 * not hold it.
	 *
	 * @param ShareTarget $row    The share row
	 * @param Secret      $source The owner's login
	 *
	 * @return Secret|null
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function copyHeldBy(ShareTarget $row, Secret $source): ?Secret {
		$copy = $this->copyOf(row: $row);
		if ($copy === null || $copy->getId() === $source->getId() || $row->isHeldByTarget(copy: $copy) === false) {
			return null;
		}

		return $copy;
	}//end copyHeldBy()

	/**
	 * The recipient copy a share row points at, null when it is gone or no secret mapper is wired.
	 *
	 * @param ShareTarget $row The share row
	 *
	 * @return Secret|null
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function copyOf(ShareTarget $row): ?Secret {
		try {
			return $this->secretMapper?->findById((string)$row->getSecretId());
		} catch (DoesNotExistException) {
			return null;
		}
	}//end copyOf()

	/**
	 * Serialised secrets with their `additionalUrls`, an empty list for one
	 * without extra addresses.
	 *
	 * @param list<array<string,mixed>> $items The serialised secrets, each with an `id`
	 *
	 * @return list<array<string,mixed>>
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	public function withUrls(array $items): array {
		$ids = array_values(array_filter(array_map(static fn (array $item): string => (string)($item['id'] ?? ''), $items)));
		$urls = [];
		if ($ids !== []) {
			$urls = $this->mapper->findUrlsBySecretIds(secretIds: $ids);
		}

		foreach ($items as $index => $item) {
			$items[$index]['additionalUrls'] = ($urls[(string)($item['id'] ?? '')] ?? []);
		}

		return $items;
	}//end withUrls()
}//end class
