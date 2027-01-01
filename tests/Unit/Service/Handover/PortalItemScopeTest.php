<?php

/**
 * Unit tests for PortalItemScope.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Scoping of portal item access to the named client and recipient.
 */
#[AllowMockObjectsWithoutExpectations]
class PortalItemScopeTest extends TestCase {
	/**
	 * @var HandoverItemMapper&MockObject
	 */
	private $items;

	/**
	 * @var HandoverMapper&MockObject
	 */
	private $handovers;

	/**
	 * Build the scope with an item i-1 on a handover of org-1 naming recipient "a".
	 *
	 * @return PortalItemScope
	 */
	private function scope(): PortalItemScope {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setHandoverId('h-1');
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setClientOrganisationId('org-1');
		$handover->setRecipients(json_encode([['subjectRef' => 'a'], 'junk']));

		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->items->method('findById')->willReturnCallback(
			fn (string $id): HandoverItem => $id === 'i-1' ? $item : throw new DoesNotExistException('x')
		);
		$this->handovers = $this->createMock(HandoverMapper::class);
		$this->handovers->method('findById')->willReturn($handover);
		return new PortalItemScope($this->items, $this->handovers);
	}//end scope()

	/**
	 * A named recipient of the right client finds the item.
	 *
	 * @return void
	 */
	public function testFindReturnsItemAndHandoverInScope(): void {
		[$item, $handover] = $this->scope()->find(new PortalSubject('a', 'org-1', 'high', 'A'), 'i-1');
		$this->assertSame('i-1', $item->getId());
		$this->assertSame('h-1', $handover->getId());
	}//end testFindReturnsItemAndHandoverInScope()

	/**
	 * Another client, or a recipient who is not named, gets the same not-found.
	 *
	 * @return void
	 */
	public function testFindRefusesOtherClientAndUnnamedRecipient(): void {
		$scope = $this->scope();
		foreach ([new PortalSubject('a', 'org-2', 'high', 'A'), new PortalSubject('b', 'org-1', 'high', 'B')] as $subject) {
			try {
				$scope->find($subject, 'i-1');
				$this->fail('Expected a scope refusal.');
			} catch (HandoverException $exception) {
				$this->assertSame('scope', $exception->getCheck());
			}
		}
	}//end testFindRefusesOtherClientAndUnnamedRecipient()

	/**
	 * An empty or unknown item id is a not-found.
	 *
	 * @return void
	 */
	public function testLoadRefusesEmptyAndUnknownIds(): void {
		$scope = $this->scope();
		foreach (['', 'nope'] as $id) {
			try {
				$scope->load($id);
				$this->fail('Expected a scope refusal.');
			} catch (HandoverException $exception) {
				$this->assertSame('scope', $exception->getCheck());
			}
		}
	}//end testLoadRefusesEmptyAndUnknownIds()

	/**
	 * The write helpers delegate to the item mapper.
	 *
	 * @return void
	 */
	public function testWritesDelegateToTheMapper(): void {
		$scope = $this->scope();
		$this->items->expects($this->once())->method('updateWhereStatus')->with('i-1', ['sent'], ['status' => 'seen'])->willReturn(1);
		$this->items->expects($this->once())->method('update');

		$this->assertSame(1, $scope->updateWhereStatus('i-1', ['sent'], ['status' => 'seen']));
		$scope->save(new HandoverItem());
	}//end testWritesDelegateToTheMapper()
}//end class
