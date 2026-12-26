<?php

/**
 * Keepiq Seed Development Link Shares Repair Step
 *
 * Creates example LinkShare rows for the dev user's secrets so the
 * frontend can render the list / revoke UI without a real owner driving
 * the create flow. Debug-only, idempotent.
 *
 * The seeded rows carry placeholder encryptedSecretSnapshot + Argon2id
 * salt blobs — they will not unlock from the public access page (that
 * requires real Argon2id + AES-GCM round-trips against a known password)
 * but are sufficient to drive the owner-facing management UI: the
 * /api/v1/secrets/{secretId}/link-shares list response, the revoke
 * action, and the empty-state vs populated-state rendering.
 *
 * @category Repair
 * @package  OCA\Keepiq\Repair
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

namespace OCA\Keepiq\Repair;

use DateTime;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Seed example LinkShare rows for the development vault.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Seeds couple the LinkShare
 *  mapper, dev Secret + Suite lookup, IConfig, and the logger by design.
 *
 * @spec openspec/changes/implement-link-sharing/tasks.md#task-1.2
 */
class SeedDevelopmentLinkShares implements IRepairStep {
	/**
	 * The development user ID.
	 *
	 * @var string
	 */
	private const DEV_USER_ID = 'admin';

	/**
	 * App-config marker storing the app version this seed last ran for.
	 *
	 * The step is registered under <post-migration>, which Nextcloud
	 * executes on every `occ upgrade` / `occ maintenance:repair` — on a
	 * dev instance that is every boot. The marker gates the seed to one
	 * run per installed app version.
	 *
	 * @var string
	 */
	private const SEED_VERSION_KEY = 'dev_seed_link_shares_version';

	/**
	 * The development link shares: seed, index of the secret, usage limit,
	 * usage count, and the expiry relative to now.
	 *
	 * @var array<int,array{string,int,int,int,string}>
	 */
	private const DEV_LINK_SHARES = [
		['dev_link_single_01', 0, 1, 0, '+7 days'],
		['dev_link_multi_01', 1, 5, 1, '+30 days'],
		['dev_link_expired_01', 2, 1, 0, '-1 day'],
	];

	/**
	 * Constructor.
	 *
	 * @param LinkShareMapper $linkShareMapper The link share mapper
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param EncryptionSuiteMapper $suiteMapper The suite mapper
	 * @param SeedVersionGate $seedGate The debug and once-per-version gate
	 * @param LoggerInterface $logger The logger
	 *
	 * @return void
	 */
	public function __construct(
		private LinkShareMapper $linkShareMapper,
		private SecretMapper $secretMapper,
		private EncryptionSuiteMapper $suiteMapper,
		private SeedVersionGate $seedGate,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Repair step display name.
	 *
	 * @return string
	 */
	public function getName(): string {
		return 'Seed Keepiq development link shares (debug only)';
	}//end getName()

	/**
	 * Run the repair step.
	 *
	 * @param IOutput $output The output channel
	 *
	 * @return void
	 *
	 * @spec exclude idempotency fix — dev-only seed guard, no spec scenario
	 */
	public function run(IOutput $output): void {
		$appVersion = $this->seedGate->dueVersion(key: self::SEED_VERSION_KEY);
		if ($appVersion === null) {
			return;
		}

		$vault = (new DevVaultLoader(suiteMapper: $this->suiteMapper, secretMapper: $this->secretMapper))
			->load(output: $output, seedName: 'link-share seed');
		if ($vault === null) {
			return;
		}

		$seeded = $this->seedLinkShares(vault: $vault);

		$this->seedGate->markSeeded(key: self::SEED_VERSION_KEY, version: $appVersion);
		$output->info('Keepiq: seeded ' . $seeded . ' development link shares');
		$this->logger->info('Keepiq dev seed: created ' . $seeded . ' link shares');
	}//end run()

	/**
	 * Seed the single-use, multi-use and expired development link shares.
	 *
	 * @param DevVault $vault The dev user's suite and secrets
	 *
	 * @return int Number of rows seeded
	 */
	private function seedLinkShares(DevVault $vault): int {
		$seeded = 0;
		// A single-use link, a multi-use link with one access already
		// recorded, and an expired single-use link that renders the expired
		// badge; each needs its secret.
		foreach (self::DEV_LINK_SHARES as $row) {
			if (isset($vault->secrets[$row[1]]) === true) {
				$seeded += $this->seedLinkShare(vault: $vault, row: $row);
			}
		}

		return $seeded;
	}//end seedLinkShares()

	/**
	 * Produce a deterministic UUIDv5 from a seed string.
	 *
	 * @param string $seed The seed
	 *
	 * @return string
	 */
	private function deterministicId(string $seed): string {
		return Uuid::uuid5(Uuid::NAMESPACE_OID, 'keepiq:link-share:' . $seed)->toString();
	}//end deterministicId()

	/**
	 * Insert one LinkShare row with placeholder crypto blobs.
	 *
	 * The encryptedSecretSnapshot + Argon2id salt fields are populated
	 * with base64-encoded random bytes so the column NOT-NULL constraints
	 * hold and the management endpoint shape is stable; the public access
	 * page will reject the placeholder blob with a generic 404 (which is
	 * the documented brute-force-resistant failure path).
	 *
	 * @param DevVault                       $vault The dev user's suite and secrets
	 * @param array{string,int,int,int,string} $row  Seed, secret index, usage limit, usage count, expiry offset (one of DEV_LINK_SHARES)
	 *
	 * @return int Number of rows seeded (0 or 1).
	 *
	 * @spec exclude idempotency fix — dev-only seed guard, no spec scenario
	 */
	private function seedLinkShare(DevVault $vault, array $row): int {
		[$seed, $index, $usageLimit, $usageCount, $offset] = $row;
		$id = $this->deterministicId(seed: $seed);
		// Idempotency: the ID is a deterministic UUIDv5, so a pre-existing
		// row means this seed already ran — skip quietly instead of
		// hitting the primary-key constraint.
		try {
			$this->linkShareMapper->findById($id);
			$this->logger->debug('Keepiq dev seed: link share ' . $id . ' already exists, skipping');
			return 0;
		} catch (DoesNotExistException) {
			// Not seeded yet — insert below.
		}

		$linkShare = new LinkShare();
		$linkShare->setId($id);
		$linkShare->setSecretId($vault->secrets[$index]->getId());
		$linkShare->setToken(bin2hex(random_bytes(16)));
		$linkShare->setEncryptedSecretSnapshot(base64_encode(random_bytes(96)));
		$linkShare->setArgon2idSalt(base64_encode(random_bytes(16)));
		$linkShare->setEncryptionSuiteId($vault->suiteId);
		$linkShare->setUsageLimit($usageLimit);
		$linkShare->setUsageCount($usageCount);
		$linkShare->setFailedAttempts(0);
		$linkShare->setCreatedBy(self::DEV_USER_ID);
		$linkShare->setCreatedAt(new DateTime());
		$linkShare->setExpiresAt(new DateTime($offset));

		$this->linkShareMapper->insert($linkShare);

		return 1;
	}//end seedLinkShare()
}//end class
