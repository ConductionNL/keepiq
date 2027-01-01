<?php

/**
 * Unit tests for the partner repoint lookups and the unserved link share lookup.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Orphaned federation rows are found by the partners that still exist, and moved to another partner.
 */
#[CoversClass(FederatedInboundMapper::class)]
#[CoversClass(FederatedShareMapper::class)]
#[CoversClass(LinkShareMapper::class)]
#[UsesClass(FederatedInbound::class)]
#[UsesClass(FederatedShare::class)]
#[UsesClass(LinkShare::class)]
#[AllowMockObjectsWithoutExpectations]
class PartnerAndUnservedLookupsQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * Inbound rows without a known partner are all rows when there are no partners, else those outside the list.
	 *
	 * @return void
	 */
	public function testInboundWithoutPartner(): void {
		$mapper = new FederatedInboundMapper($this->recordingConnection());
		$this->queueRows([['id' => 'f-1']]);
		$this->queueRows([['id' => 'f-2']]);

		$this->assertSame('f-1', $mapper->findWithoutPartner([])[0]->getId());
		$this->assertSame('f-2', $mapper->findWithoutPartner(['p-1', 'p-2'])[0]->getId());
		$this->assertNotContains('where(notIn(partner_id, :p0))', $this->opsOf(0));
		$this->assertContains('where(notIn(partner_id, :p0))', $this->opsOf(1));
		$this->assertSame(['p-1', 'p-2'], $this->paramsOf(1)[':p0']);
	}//end testInboundWithoutPartner()

	/**
	 * A partner repoint changes only the row that still points at the old partner.
	 *
	 * @return void
	 */
	public function testInboundRepointPartner(): void {
		$mapper = new FederatedInboundMapper($this->recordingConnection());
		$this->affected = [1];

		$this->assertSame(1, $mapper->repointPartner(FederatedInbound::fromRow(['id' => 'f-1', 'partner_id' => 'old']), 'new'));
		$this->assertContains('update(keepiq_federated_inbound)', $this->opsOf(0));
		$this->assertSame(['new', 'f-1', 'old'], array_values($this->paramsOf(0)));
		$this->assertSame('statement', $this->ranOf(0));
	}//end testInboundRepointPartner()

	/**
	 * The same two lookups exist on the outbound shares.
	 *
	 * @return void
	 */
	public function testOutboundWithoutPartnerAndRepoint(): void {
		$mapper = new FederatedShareMapper($this->recordingConnection());
		$this->queueRows([['id' => 's-1']]);
		$this->queueRows([['id' => 's-2']]);
		$this->affected = [0];

		$this->assertSame('s-1', $mapper->findWithoutPartner([])[0]->getId());
		$this->assertSame('s-2', $mapper->findWithoutPartner(['p-1'])[0]->getId());
		$this->assertContains('where(notIn(partner_id, :p0))', $this->opsOf(1));
		$this->assertSame(0, $mapper->repointPartner(FederatedShare::fromRow(['id' => 's-1', 'partner_id' => 'old']), 'new'));
		$this->assertContains('update(keepiq_federated_shares)', $this->opsOf(2));
	}//end testOutboundWithoutPartnerAndRepoint()

	/**
	 * Unserved link shares are old, unused, addressed and not yet expired, oldest first and capped.
	 *
	 * @return void
	 */
	public function testFindUnservedCreatedBefore(): void {
		$mapper = new LinkShareMapper($this->recordingConnection());
		$this->queueRows([['id' => 'l-1']]);
		$before = new DateTime('2026-12-01 10:00:00');
		$now = new DateTime('2026-12-17 10:00:00');

		$this->assertSame('l-1', $mapper->findUnservedCreatedBefore($before, $now, 50)[0]->getId());

		$ops = $this->opsOf(0);
		$this->assertContains('orderBy(created_at, ASC)', $ops);
		$this->assertContains('setMaxResults(50)', $ops);
		$this->assertContains('andWhere(isNotNull(recipient_email))', $ops);
		$this->assertSame($before, $this->paramsOf(0)[':p0']);
		$this->assertSame(0, $this->paramsOf(0)[':p1']);
		$this->assertSame($now, $this->paramsOf(0)[':p2']);
	}//end testFindUnservedCreatedBefore()
}//end class
