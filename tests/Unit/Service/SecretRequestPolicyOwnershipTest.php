<?php

/**
 * Keepiq - SecretRequestPolicy ownership checks
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/secret-requests/spec.md#requirement-revoke-request
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Service\SecretRequestPolicy;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Only the creator may touch a request, only the owner may list a Secret's requests, and a Secret has at
 * most one pending request.
 */
class SecretRequestPolicyOwnershipTest extends TestCase {

	/**
	 * The request mapper.
	 *
	 * @var SecretRequestMapper&MockObject
	 */
	private SecretRequestMapper&Stub $requests;

	/**
	 * The Secret mapper.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&Stub $secrets;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->requests = $this->createStub(SecretRequestMapper::class);
		$this->secrets = $this->createStub(SecretMapper::class);
	}//end setUp()

	/**
	 * A policy over the mocks, with or without the Secret mapper.
	 *
	 * @param bool $withSecrets Whether the Secret mapper is wired
	 *
	 * @return SecretRequestPolicy
	 */
	private function policy(bool $withSecrets = true): SecretRequestPolicy {
		$secrets = null;
		if ($withSecrets === true) {
			$secrets = $this->secrets;
		}

		return new SecretRequestPolicy(
			mapper: $this->requests,
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			secretMapper: $secrets
		);
	}//end policy()

	/**
	 * A Secret with the given owner.
	 *
	 * @param string $ownerType The owner type
	 * @param string $ownerId   The owner id
	 *
	 * @return Secret
	 */
	private function secret(string $ownerType, string $ownerId): Secret {
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType($ownerType);
		$secret->setOwnerId($ownerId);

		return $secret;
	}//end secret()

	/**
	 * The creator gets the request; a stranger and a missing request are refused with their own message.
	 *
	 * @return void
	 */
	public function testOnlyTheCreatorMayTouchARequest(): void {
		$request = new SecretRequest();
		$request->setId('req-1');
		$request->setCreatedBy('alice');
		$this->requests->method('findById')->willReturnCallback(
			static fn (string $id): SecretRequest => ($id === 'req-1' ? $request : throw new DoesNotExistException('gone'))
		);

		$this->assertSame($request, $this->policy()->requireOwnRequest(requestId: 'req-1', userId: 'alice'));

		foreach ([['req-1', 'mallory', 'Not authorized for this request'], ['req-9', 'alice', 'Request not found']] as [$id, $user, $message]) {
			try {
				$this->policy()->requireOwnRequest(requestId: $id, userId: $user);
				$this->fail('The request "' . $id . '" for "' . $user . '" must be refused.');
			} catch (InvalidArgumentException $error) {
				$this->assertSame($message, $error->getMessage());
			}
		}
	}//end testOnlyTheCreatorMayTouchARequest()

	/**
	 * The owner may list a Secret's requests; a stranger, a group-owned Secret and a missing Secret are refused.
	 *
	 * @return void
	 */
	public function testOnlyTheOwnerMayListASecretsRequests(): void {
		$this->secrets->method('findById')->willReturnCallback(
			fn (string $id): Secret => match ($id) {
				'sec-1' => $this->secret(ownerType: 'user', ownerId: 'alice'),
				'sec-group' => $this->secret(ownerType: 'group', ownerId: 'alice'),
				default => throw new DoesNotExistException('gone'),
			}
		);
		$policy = $this->policy();

		$policy->requireListableSecret(secretId: 'sec-1', userId: 'alice');

		$refused = [
			['sec-1', 'mallory', 'Not authorized for this secret'],
			['sec-group', 'alice', 'Not authorized for this secret'],
			['sec-9', 'alice', 'Secret not found'],
		];
		foreach ($refused as [$id, $user, $message]) {
			try {
				$policy->requireListableSecret(secretId: $id, userId: $user);
				$this->fail('The Secret "' . $id . '" for "' . $user . '" must be refused.');
			} catch (InvalidArgumentException $error) {
				$this->assertSame($message, $error->getMessage(), $id . '/' . $user);
			}
		}
	}//end testOnlyTheOwnerMayListASecretsRequests()

	/**
	 * Without a Secret mapper the listing is refused, never skipped.
	 *
	 * @return void
	 */
	public function testListingFailsClosedWithoutTheSecretMapper(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Ownership lookup unavailable');

		$this->policy(withSecrets: false)->requireListableSecret(secretId: 'sec-1', userId: 'alice');
	}//end testListingFailsClosedWithoutTheSecretMapper()

	/**
	 * A pending request refuses a second one with 409; no pending request lets it through.
	 *
	 * @return void
	 */
	public function testASecretHasAtMostOnePendingRequest(): void {
		$this->requests->method('findPendingBySecretId')->willReturnCallback(
			static fn (string $id): SecretRequest => ($id === 'sec-busy' ? new SecretRequest() : throw new DoesNotExistException('none'))
		);
		$policy = $this->policy();

		$policy->requireNoPendingRequest(secretId: 'sec-free');

		try {
			$policy->requireNoPendingRequest(secretId: 'sec-busy');
			$this->fail('A second pending request must be refused.');
		} catch (InvalidArgumentException $error) {
			$this->assertSame('A pending request already exists for this secret', $error->getMessage());
			$this->assertSame(409, $error->getCode());
		}
	}//end testASecretHasAtMostOnePendingRequest()
}//end class
