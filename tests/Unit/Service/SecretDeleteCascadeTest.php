<?php

/**
 * Unit tests for SecretDeleteCascade: what a deleted secret takes with it.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\SecretUrlMapper;
use OCA\Keepiq\Service\PartnerShareRevoker;
use OCA\Keepiq\Service\SecretDeleteCascade;
use OCA\Keepiq\Service\SecretDeletion;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/federated-sharing/spec.md#scenario-deleting-the-secret-for-good-removes-bobs-copy
 */
class SecretDeleteCascadeTest extends TestCase {
	private SecretUrlMapper&MockObject $urls;
	private PartnerShareRevoker&MockObject $partnerShares;
	private SecretDeleteCascade $cascade;

	protected function setUp(): void {
		$this->urls = $this->createMock(SecretUrlMapper::class);
		$this->partnerShares = $this->createMock(PartnerShareRevoker::class);
		$this->cascade = new SecretDeleteCascade($this->urls, $this->partnerShares);
	}//end setUp()

	public function testEndPartnerSharesPassesTheSecretAndTheDeletionOn(): void {
		$deletion = (new \ReflectionClass(SecretDeletion::class))->newInstanceWithoutConstructor();
		$this->partnerShares->expects($this->once())
			->method('endForDeletedSecret')
			->with('secret-1', $this->identicalTo($deletion));
		$this->urls->expects($this->never())->method('deleteBySecret');

		$this->cascade->endPartnerShares('secret-1', $deletion);
	}//end testEndPartnerSharesPassesTheSecretAndTheDeletionOn()

	public function testDeleteUrlsRemovesOnlyThatSecretsAddresses(): void {
		$this->urls->expects($this->once())->method('deleteBySecret')->with('secret-2');
		$this->partnerShares->expects($this->never())->method('endForDeletedSecret');

		$this->cascade->deleteUrls('secret-2');
	}//end testDeleteUrlsRemovesOnlyThatSecretsAddresses()
}//end class
