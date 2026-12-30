<?php

/**
 * Unit tests for DelegatedSecretTransfer, which hands a departing user's delegated secrets to their delegates.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/gdpr-compliance/spec.md#requirement-shared-secret-semantics-on-account-deletion
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Service\DelegatedSecretTransfer;
use OCA\Keepiq\Service\DeletionReport;
use OCA\Keepiq\Service\SecretOwnerTransferService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests for DelegatedSecretTransfer.
 */
#[AllowMockObjectsWithoutExpectations]
class DelegatedSecretTransferTest extends TestCase {

	/**
	 * The delegation mapper.
	 *
	 * @var SecretDelegationMapper&MockObject
	 */
	private SecretDelegationMapper&MockObject $delegations;

	/**
	 * The owner transfer.
	 *
	 * @var SecretOwnerTransferService&MockObject
	 */
	private SecretOwnerTransferService&MockObject $ownerTransfer;

	/**
	 * The transfer under test.
	 *
	 * @var DelegatedSecretTransfer
	 */
	private DelegatedSecretTransfer $transfer;

	/**
	 * Set up the mocks and the transfer.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->delegations   = $this->createMock(type: SecretDelegationMapper::class);
		$this->ownerTransfer = $this->createMock(type: SecretOwnerTransferService::class);
		$this->transfer      = new DelegatedSecretTransfer(
			delegationMapper: $this->delegations,
			ownerTransfer: $this->ownerTransfer,
		);
	}//end setUp()

	/**
	 * Each owned delegated secret goes to its delegate, and the report counts it.
	 *
	 * @return void
	 */
	public function testOwnedDelegatedSecretsGoToTheirDelegates(): void {
		$this->delegations->method('findByOriginalOwner')->with('alice')->willReturn([
			$this->delegation(secretId: 's1', delegatedTo: 'bob'),
			$this->delegation(secretId: 's2', delegatedTo: 'carol'),
		]);

		$calls = [];
		$this->ownerTransfer->expects($this->exactly(count: 2))->method('transfer')->willReturnCallback(
			function (string $secretId, string $fromOwnerId, string $newOwnerId) use (&$calls): int {
				$calls[] = [$secretId, $fromOwnerId, $newOwnerId];

				return 1;
			}
		);
		$this->delegations->expects($this->once())->method('makePermanentByOriginalOwner')->with('alice');

		$report   = new DeletionReport();
		$handedTo = $this->transfer->transfer(
			userId: 'alice',
			ownedSecrets: [$this->secret(id: 's1'), $this->secret(id: 's2')],
			report: $report,
		);

		$this->assertSame(expected: ['s1' => 'bob', 's2' => 'carol'], actual: $handedTo);
		$this->assertSame(expected: [['s1', 'alice', 'bob'], ['s2', 'alice', 'carol']], actual: $calls);
		$this->assertSame(expected: 2, actual: $report->secretsTransferred);
	}//end testOwnedDelegatedSecretsGoToTheirDelegates()

	/**
	 * A delegation of a secret the user no longer owns is skipped.
	 *
	 * @return void
	 */
	public function testDelegationOfASecretNotOwnedIsSkipped(): void {
		$this->delegations->method('findByOriginalOwner')->willReturn([
			$this->delegation(secretId: 'gone', delegatedTo: 'bob'),
		]);
		$this->ownerTransfer->expects($this->never())->method('transfer');
		$this->delegations->expects($this->once())->method('makePermanentByOriginalOwner')->with('alice');

		$report   = new DeletionReport();
		$handedTo = $this->transfer->transfer(userId: 'alice', ownedSecrets: [$this->secret(id: 's1')], report: $report);

		$this->assertSame(expected: [], actual: $handedTo);
		$this->assertSame(expected: 0, actual: $report->secretsTransferred);
	}//end testDelegationOfASecretNotOwnedIsSkipped()

	/**
	 * A secret delegated twice ends with the last delegate as its owner.
	 *
	 * @return void
	 */
	public function testLastDelegationNamesTheOwner(): void {
		$this->delegations->method('findByOriginalOwner')->willReturn([
			$this->delegation(secretId: 's1', delegatedTo: 'bob'),
			$this->delegation(secretId: 's1', delegatedTo: 'carol'),
		]);
		$this->ownerTransfer->expects($this->exactly(count: 2))->method('transfer');

		$report   = new DeletionReport();
		$handedTo = $this->transfer->transfer(userId: 'alice', ownedSecrets: [$this->secret(id: 's1')], report: $report);

		$this->assertSame(expected: ['s1' => 'carol'], actual: $handedTo);
		$this->assertSame(expected: 2, actual: $report->secretsTransferred);
	}//end testLastDelegationNamesTheOwner()

	/**
	 * With no delegations the temporary ones are still made permanent and nothing is handed over.
	 *
	 * @return void
	 */
	public function testNoDelegationsStillMakesPermanent(): void {
		$this->delegations->method('findByOriginalOwner')->willReturn([]);
		$this->ownerTransfer->expects($this->never())->method('transfer');
		$this->delegations->expects($this->once())->method('makePermanentByOriginalOwner')->with('alice');

		$this->assertSame(
			expected: [],
			actual: $this->transfer->transfer(userId: 'alice', ownedSecrets: [], report: new DeletionReport()),
		);
	}//end testNoDelegationsStillMakesPermanent()

	/**
	 * A secret with the given id.
	 *
	 * @param string $id The secret id
	 *
	 * @return Secret
	 */
	private function secret(string $id): Secret {
		$secret = new Secret();
		$secret->setId($id);

		return $secret;
	}//end secret()

	/**
	 * A delegation of one secret to one delegate.
	 *
	 * @param string $secretId    The secret id
	 * @param string $delegatedTo The delegate
	 *
	 * @return SecretDelegation
	 */
	private function delegation(string $secretId, string $delegatedTo): SecretDelegation {
		$delegation = new SecretDelegation();
		$delegation->setSecretId($secretId);
		$delegation->setDelegatedTo($delegatedTo);

		return $delegation;
	}//end delegation()
}//end class
