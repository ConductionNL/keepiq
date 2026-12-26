<?php

/**
 * Keepiq Seed Development Secret Requests Repair Step
 *
 * Creates example SecretRequest rows for the dev user's secrets so the
 * frontend can render the request list/fill flow without a real recipient
 * generating tokens. Debug-only, idempotent.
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
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Seed example SecretRequest rows for the development vault.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Seeds couple the SecretRequest
 *  mapper, dev Secret + Suite lookup, IConfig, and the logger by design.
 *
 * @spec openspec/changes/implement-secret-requests/tasks.md#task-1.2
 */
class SeedDevelopmentSecretRequests implements IRepairStep {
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
	private const SEED_VERSION_KEY = 'dev_seed_secret_requests_version';

	/**
	 * The development requests: seed, index of the secret, status, whether it
	 * is a re-request, and the expiry relative to now.
	 *
	 * @var array<int,array{string,int,string,bool,string}>
	 */
	private const DEV_REQUESTS = [
		['dev_req_pending_01', 0, SecretRequest::STATUS_PENDING, false, '+7 days'],
		['dev_req_rerequest_01', 1, SecretRequest::STATUS_PENDING, true, '+3 days'],
		['dev_req_expired_01', 2, SecretRequest::STATUS_PENDING, false, '-1 day'],
	];

	/**
	 * Constructor.
	 *
	 * @param SecretRequestMapper $requestMapper The request mapper
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param EncryptionSuiteMapper $suiteMapper The suite mapper
	 * @param SeedVersionGate $seedGate The debug and once-per-version gate
	 * @param LoggerInterface $logger The logger
	 *
	 * @return void
	 */
	public function __construct(
		private SecretRequestMapper $requestMapper,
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
		return 'Seed Keepiq development secret requests (debug only)';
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
			->load(output: $output, seedName: 'secret-request seed');
		if ($vault === null) {
			return;
		}

		$seeded = $this->seedRequests(vault: $vault);

		$this->seedGate->markSeeded(key: self::SEED_VERSION_KEY, version: $appVersion);
		$output->info('Keepiq: seeded ' . $seeded . ' development secret requests');
		$this->logger->info('Keepiq dev seed: created ' . $seeded . ' secret requests');
	}//end run()

	/**
	 * Seed the pending, re-request and expired development secret requests.
	 *
	 * @param DevVault $vault The dev user's suite and secrets
	 *
	 * @return int Number of rows seeded
	 */
	private function seedRequests(DevVault $vault): int {
		$seeded = 0;
		// Pending new request (no Secret values yet), a re-request against an
		// existing secret, and an expired pending request that renders the
		// "expired" view on the public fill page; each needs its secret.
		foreach (self::DEV_REQUESTS as $row) {
			if (isset($vault->secrets[$row[1]]) === true) {
				$seeded += $this->seedRequest(vault: $vault, row: $row);
			}
		}

		return $seeded;
	}//end seedRequests()

	/**
	 * Produce a deterministic UUIDv5 from a seed string.
	 *
	 * @param string $seed The seed
	 *
	 * @return string
	 */
	private function deterministicId(string $seed): string {
		return Uuid::uuid5(Uuid::NAMESPACE_OID, 'keepiq:secret-request:' . $seed)->toString();
	}//end deterministicId()

	/**
	 * Insert one SecretRequest row.
	 *
	 * @param DevVault                              $vault The dev user's suite and secrets
	 * @param array{string,int,string,bool,string} $row   Seed, secret index, status, re-request, expiry offset (one of DEV_REQUESTS)
	 *
	 * @return int Number of rows seeded (0 or 1).
	 *
	 * @spec exclude idempotency fix — dev-only seed guard, no spec scenario
	 */
	private function seedRequest(DevVault $vault, array $row): int {
		[$seed, $index, $status, $isReRequest, $offset] = $row;
		$id = $this->deterministicId(seed: $seed);
		// Idempotency: the ID is a deterministic UUIDv5, so a pre-existing
		// row means this seed already ran — skip quietly instead of
		// hitting the primary-key constraint.
		try {
			$this->requestMapper->findById($id);
			$this->logger->debug('Keepiq dev seed: secret request ' . $id . ' already exists, skipping');
			return 0;
		} catch (DoesNotExistException) {
			// Not seeded yet — insert below.
		}

		$request = new SecretRequest();
		$request->setId($id);
		$request->setSecretId($vault->secrets[$index]->getId());
		$request->setToken(bin2hex(random_bytes(16)));
		$request->setStatus($status);
		$request->setEncryptionSuiteId($vault->suiteId);
		$request->setIsReRequest($isReRequest);
		$request->setCreatedBy(self::DEV_USER_ID);
		$requestedFields = json_encode(['key', 'login']);
		if ($requestedFields === false) {
			$requestedFields = '[]';
		}

		$request->setRequestedFields($requestedFields);
		$request->setCreatedAt(new DateTime());
		$request->setExpiresAt(new DateTime($offset));

		$this->requestMapper->insert($request);

		return 1;
	}//end seedRequest()
}//end class
