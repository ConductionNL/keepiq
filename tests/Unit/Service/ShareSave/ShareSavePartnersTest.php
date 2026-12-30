<?php

/**
 * Keepiq ShareSavePartners Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service\ShareSave
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-a-partner-share-the-owner-does-not-own-stops-the-save
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\ShareSave;

use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\ShareSave\ShareSavePartners;
use OCA\Keepiq\Service\ShareSave\ShareSavePath;
use OCA\Keepiq\Service\ShareSave\ShareSaveRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The partner shares a share-save reads, and the refusal when one is not the source owner's.
 */
#[CoversClass(ShareSavePartners::class)]
#[UsesClass(ShareSavePath::class)]
#[UsesClass(ShareSaveRefusal::class)]
#[UsesClass(FederatedShare::class)]
#[UsesClass(Secret::class)]
#[UsesTrait(StringPrimaryKey::class)]
class ShareSavePartnersTest extends TestCase {

	/**
	 * Partner share mapper mock.
	 *
	 * @var FederatedShareMapper&MockObject
	 */
	private FederatedShareMapper $mapper;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Create the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(FederatedShareMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A secret owned by the given user.
	 *
	 * @param string $ownerId The owner
	 *
	 * @return Secret
	 */
	private function secret(string $ownerId = 'alice'): Secret {
		$secret = new Secret();
		$secret->setId('secret-1');
		$secret->setOwnerId($ownerId);

		return $secret;
	}//end secret()

	/**
	 * A partner share.
	 *
	 * @param string $id The id
	 * @param string $status The status
	 * @param string $ownerId The owner
	 *
	 * @return FederatedShare
	 */
	private function share(string $id, string $status = FederatedShare::STATUS_ACTIVE, string $ownerId = 'alice'): FederatedShare {
		$share = new FederatedShare();
		$share->setId($id);
		$share->setStatus($status);
		$share->setOwnerId($ownerId);

		return $share;
	}//end share()

	/**
	 * Only the source's active partner shares are returned, keyed by id.
	 *
	 * @return void
	 */
	public function testActiveKeepsOnlyActiveSharesKeyedById(): void {
		$first = $this->share(id: 'fed-1');
		$second = $this->share(id: 'fed-3');
		$this->mapper->expects($this->once())
			->method('findBySourceSecret')
			->with('secret-1')
			->willReturn([$first, $this->share(id: 'fed-2', status: 'revoked'), $second]);

		$active = (new ShareSavePartners(federatedShares: $this->mapper))->active(source: $this->secret());

		$this->assertSame(expected: ['fed-1' => $first, 'fed-3' => $second], actual: $active);
	}//end testActiveKeepsOnlyActiveSharesKeyedById()

	/**
	 * The count of active shares on the copies comes from the mapper.
	 *
	 * @return void
	 */
	public function testCountActiveAsksTheMapperForTheGivenSecrets(): void {
		$this->mapper->expects($this->once())->method('countActiveBySourceSecrets')->with(['copy-1', 'copy-2'])->willReturn(5);

		$this->assertSame(expected: 5, actual: (new ShareSavePartners(federatedShares: $this->mapper))->countActive(sourceSecretIds: ['copy-1', 'copy-2']));
	}//end testCountActiveAsksTheMapperForTheGivenSecrets()

	/**
	 * Shares that are all the source owner's pass without a warning.
	 *
	 * @return void
	 */
	public function testSharesOfTheOwnerPass(): void {
		$this->logger->expects($this->never())->method('warning');
		$source = $this->secret();

		(new ShareSavePartners(federatedShares: $this->mapper, logger: $this->logger))->assertOwnedBySourceOwner(
			path: new ShareSavePath(row: $source, source: $source),
			federated: ['fed-1' => $this->share(id: 'fed-1'), 'fed-2' => $this->share(id: 'fed-2')]
		);

		$this->addToAssertionCount(1);
	}//end testSharesOfTheOwnerPass()

	/**
	 * A share left behind by an ownership transfer stops the save with a conflict and a warning naming it.
	 *
	 * @return void
	 */
	public function testAShareOfAnotherOwnerStopsTheSave(): void {
		$source = $this->secret(ownerId: 'bob');
		$this->logger->expects($this->once())
			->method('warning')
			->with(
				$this->stringContains('not its owner\'s'),
				['app' => 'keepiq', 'secretId' => 'secret-1', 'shareIds' => ['fed-old']]
			);

		try {
			(new ShareSavePartners(federatedShares: $this->mapper, logger: $this->logger))->assertOwnedBySourceOwner(
				path: new ShareSavePath(row: $source, source: $source),
				federated: ['fed-old' => $this->share(id: 'fed-old', ownerId: 'alice'), 'fed-new' => $this->share(id: 'fed-new', ownerId: 'bob')]
			);
			$this->fail(message: 'A foreign partner share was let through.');
		} catch (ShareSaveRefusal $refusal) {
			$this->assertSame(expected: 'partner_share_owner_mismatch', actual: $refusal->getError());
			$this->assertSame(expected: 409, actual: $refusal->getStatus());
		}
	}//end testAShareOfAnotherOwnerStopsTheSave()

	/**
	 * The owner that decides is the source as last read, not as the save started.
	 *
	 * @return void
	 */
	public function testTheCurrentOwnerDecides(): void {
		$source = $this->secret(ownerId: 'alice');

		$this->expectException(ShareSaveRefusal::class);

		(new ShareSavePartners(federatedShares: $this->mapper))->assertOwnedBySourceOwner(
			path: new ShareSavePath(row: $source, source: $source, current: $this->secret(ownerId: 'carol')),
			federated: ['fed-1' => $this->share(id: 'fed-1', ownerId: 'alice')]
		);
	}//end testTheCurrentOwnerDecides()
}//end class
