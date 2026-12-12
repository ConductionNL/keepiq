<?php

/**
 * Keepiq - Handover test fixture: a fake ICrypto, handover rows and a portal subject.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Support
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

namespace OCA\Keepiq\Tests\Support;

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Portal\PortalSubject;
use OCP\Security\ICrypto;
use RuntimeException;
use SensitiveParameter;

/**
 * Builders shared by the handover tests.
 */
final class HandoverFixture {
	public const CLIENT = '0b7e1f42-5c9d-4e8a-a3b6-71d2c4f9e805';
	public const OTHER_CLIENT = '9a1d3e77-2b4c-4f6a-8e90-c5d7b1a3f264';
	public const FATIMA = 'subject-fatima';
	public const JORIS = 'subject-joris';
	public const BRAM = 'subject-bram';

	/**
	 * An ICrypto that really encrypts under an "instance secret", and throws
	 * when the secret changed, like Nextcloud's.
	 *
	 * @param string $instanceSecret The instance secret
	 *
	 * @return ICrypto
	 */
	public static function crypto(string $instanceSecret = 'instance-secret-one'): ICrypto {
		return new class($instanceSecret) implements ICrypto {
			/**
			 * @param string $secret The instance secret
			 */
			public function __construct(private string $secret) {
			}

			public function calculateHMAC(string $message, #[SensitiveParameter] string $password = ''): string {
				return hash_hmac('sha256', $message, $this->secret . $password, true);
			}

			public function encrypt(string $plaintext, #[SensitiveParameter] string $password = ''): string {
				$iv = random_bytes(12);
				$tag = '';
				$ct = (string)openssl_encrypt($plaintext, 'aes-256-gcm', hash('sha256', $this->secret, true), OPENSSL_RAW_DATA, $iv, $tag);
				return base64_encode($iv . $tag . $ct) . '|3';
			}

			public function decrypt(string $authenticatedCiphertext, #[SensitiveParameter] string $password = ''): string {
				$raw = (string)base64_decode(explode('|', $authenticatedCiphertext)[0], true);
				$plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', $this->secret, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
				if ($plain === false) {
					throw new RuntimeException('HMAC does not match.');
				}

				return $plain;
			}
		};
	}

	/**
	 * Seal a payload the way the staff browser does.
	 *
	 * @param string                        $itemId The item id
	 * @param string                        $client The client id
	 * @param array<int, array<string,string>> $fields The fields
	 *
	 * @return array{key: string, nonce: string, ciphertext: string}
	 */
	public static function seal(string $itemId, string $client, array $fields): array {
		$key = random_bytes(32);
		$nonce = random_bytes(12);
		$tag = '';
		$ct = (string)openssl_encrypt(
			(string)json_encode(['fields' => $fields]),
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			'keepiq-handover-v1|' . $itemId . '|' . $client
		);

		return ['key' => base64_encode($key), 'nonce' => base64_encode($nonce), 'ciphertext' => base64_encode($ct . $tag)];
	}

	/**
	 * A handover to Gemeente Zuiddrecht for Fatima and Joris.
	 *
	 * @param array<string, mixed> $overrides Field overrides
	 *
	 * @return Handover
	 */
	public static function handover(array $overrides = []): Handover {
		$handover = new Handover();
		$handover->setId($overrides['id'] ?? 'handover-1');
		$handover->setClientOrganisationId($overrides['client'] ?? self::CLIENT);
		$handover->setClientOrganisationName('Gemeente Zuiddrecht');
		$handover->setEnvironmentRef('zuiddrecht.conduction.cloud');
		$handover->setEnvironmentLabel('zuiddrecht.conduction.cloud');
		$handover->setRecipients((string)json_encode([
			['subjectRef' => self::FATIMA, 'name' => 'Fatima el Idrissi'],
			['subjectRef' => self::JORIS, 'name' => 'Joris Smit'],
		]));
		$handover->setNote('De API-sleutel is voor de koppeling met het zaaksysteem.');
		$handover->setExpiresAt(new DateTime('+7 days'));
		$handover->setConfirmationRequired($overrides['confirmationRequired'] ?? true);
		$handover->setRotationAllowed($overrides['rotationAllowed'] ?? true);
		$handover->setCreatedBy('noor');
		$handover->setCreatedByName('Noor de Vries');
		$handover->setCreatedAt(new DateTime('-1 hour'));

		return $handover;
	}

	/**
	 * A sent item of that handover.
	 *
	 * @param array<string, mixed> $overrides Field overrides
	 *
	 * @return HandoverItem
	 */
	public static function item(array $overrides = []): HandoverItem {
		$item = new HandoverItem();
		$item->setId($overrides['id'] ?? '6f1c2a54-8a3e-4d2b-9c71-2f0b8d6e4a10');
		$item->setHandoverId($overrides['handoverId'] ?? 'handover-1');
		$item->setSecretId('secret-openregister');
		$item->setSecretVersion(3);
		$item->setLabel('API-sleutel OpenRegister');
		$item->setType('api_key');
		$item->setFieldLabels('["API-sleutel","Basis-URL"]');
		$item->setStatus($overrides['status'] ?? 'sent');
		$item->setExpiresAt($overrides['expiresAt'] ?? new DateTime('+7 days'));
		$item->setCreatedAt(new DateTime('-1 hour'));
		if (isset($overrides['revealedBy']) === true) {
			$item->setRevealedBy($overrides['revealedBy']);
			$item->setRevealedByName('Fatima el Idrissi');
			$item->setRevealedAt(new DateTime('-10 minutes'));
		}

		return $item;
	}

	/**
	 * A verified portal subject acting for Zuiddrecht.
	 *
	 * @param string $subjectRef The subject
	 * @param string $client     The client claim
	 *
	 * @return PortalSubject
	 */
	public static function subject(string $subjectRef = self::FATIMA, string $client = self::CLIENT): PortalSubject {
		return new PortalSubject(subjectRef: $subjectRef, clientOrganisationId: $client, trust: 'substantial', name: 'Fatima el Idrissi');
	}
}
