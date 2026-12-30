<?php

/**
 * Keepiq - SecretRequestPolicy link-facing refusals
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
 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Service\SecretRequestPolicy;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

/**
 * An anonymous recipient of a fill link cannot tell what a Secret became: a refused type reads as an
 * unavailable link, and the reason of an open-but-refused link is hidden the same way.
 */
class SecretRequestPolicyLinkRefusalTest extends TestCase {

	/**
	 * A policy whose type mapper knows one type name, or none when the name is null.
	 *
	 * @param string|null $typeName The system type name the mapper finds, or null for a type that does not exist
	 *
	 * @return SecretRequestPolicy
	 */
	private function policy(?string $typeName): SecretRequestPolicy {
		$types = $this->createStub(SecretTypeMapper::class);
		if ($typeName === null) {
			$types->method('findById')->willThrowException(new DoesNotExistException('gone'));
		}

		if ($typeName !== null) {
			$type = new SecretType();
			$type->setId('type-1');
			$type->setName($typeName);
			$types->method('findById')->willReturn($type);
		}

		return new SecretRequestPolicy(
			mapper: $this->createStub(SecretRequestMapper::class),
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			typeMapper: $types
		);
	}//end policy()

	/**
	 * A type that cannot be requested refuses the link as unavailable, with the plain unavailable message and
	 * status, and keeps the real refusal as the previous exception.
	 *
	 * @return void
	 */
	public function testANotRequestableTypeRefusesTheLinkAsUnavailable(): void {
		foreach (SecretRequestPolicy::NOT_REQUESTABLE_TYPE_NAMES as $typeName) {
			try {
				$this->policy(typeName: $typeName)->requireRequestableByLink(typeId: 'type-1');
				$this->fail('The type "' . $typeName . '" must refuse the link.');
			} catch (InvalidArgumentException $error) {
				$this->assertSame('Request is no longer available', $error->getMessage(), $typeName);
				$this->assertSame(410, $error->getCode(), $typeName);
				$this->assertSame(403, $error->getPrevious()?->getCode(), $typeName);
			}
		}
	}//end testANotRequestableTypeRefusesTheLinkAsUnavailable()

	/**
	 * A requestable type, an unknown type and the default type leave the link open.
	 *
	 * @return void
	 */
	public function testAnyOtherTypeLeavesTheLinkOpen(): void {
		$this->policy(typeName: 'login')->requireRequestableByLink(typeId: 'type-1');
		$this->policy(typeName: null)->requireRequestableByLink(typeId: 'type-1');
		$this->policy(typeName: 'card')->requireRequestableByLink(typeId: null);
		$this->policy(typeName: 'card')->requireRequestableByLink(typeId: '');

		$this->addToAssertionCount(1);
	}//end testAnyOtherTypeLeavesTheLinkOpen()

	/**
	 * Only an unknown state refused with the unavailable status turns into `unavailable`; every other pair
	 * keeps its classified reason, so a request in an unknown state with another status stays unknown.
	 *
	 * @return void
	 */
	public function testOnlyAnUnknownStateRefusedAsUnavailableIsHidden(): void {
		$policy = $this->policy(typeName: null);

		$this->assertSame(
			SecretRequestPolicy::REASON_UNAVAILABLE,
			$policy->refusalOfLink(reason: SecretRequestPolicy::REASON_UNKNOWN, status: 410)
		);
		$this->assertSame(
			SecretRequestPolicy::REASON_UNKNOWN,
			$policy->refusalOfLink(reason: SecretRequestPolicy::REASON_UNKNOWN, status: 500)
		);
		$this->assertSame(
			SecretRequestPolicy::REASON_EXPIRED,
			$policy->refusalOfLink(reason: SecretRequestPolicy::REASON_EXPIRED, status: 410)
		);
		$this->assertSame(
			SecretRequestPolicy::REASON_FULFILLED,
			$policy->refusalOfLink(reason: SecretRequestPolicy::REASON_FULFILLED, status: 410)
		);
	}//end testOnlyAnUnknownStateRefusedAsUnavailableIsHidden()
}//end class
