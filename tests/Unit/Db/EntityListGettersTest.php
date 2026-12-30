<?php

/**
 * Unit tests for the JSON list getters of the handover and rotation entities.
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

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\RotationRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A stored list column that does not decode to a list reads back as an empty list.
 */
#[CoversClass(Handover::class)]
#[CoversClass(HandoverItem::class)]
#[CoversClass(RotationRequest::class)]
class EntityListGettersTest extends TestCase {

	/**
	 * Recipients that are not valid JSON read as no recipients, valid ones read back as stored.
	 *
	 * @return void
	 */
	public function testHandoverRecipientsListFallsBackToEmpty(): void {
		$handover = new Handover();
		$handover->setRecipients('not json');
		$this->assertSame(expected: [], actual: $handover->getRecipientsList());

		$handover->setRecipients('[{"subjectRef":"a","name":"A"}]');
		$this->assertSame(expected: [['subjectRef' => 'a', 'name' => 'A']], actual: $handover->getRecipientsList());
	}//end testHandoverRecipientsListFallsBackToEmpty()

	/**
	 * Field labels that are not valid JSON read as no labels, valid ones read back as stored.
	 *
	 * @return void
	 */
	public function testHandoverItemFieldLabelsListFallsBackToEmpty(): void {
		$item = new HandoverItem();
		$item->setFieldLabels('"just a string"');
		$this->assertSame(expected: [], actual: $item->getFieldLabelsList());

		$item->setFieldLabels('["url","user"]');
		$this->assertSame(expected: ['url', 'user'], actual: $item->getFieldLabelsList());
	}//end testHandoverItemFieldLabelsListFallsBackToEmpty()

	/**
	 * A notify list that is not valid JSON reads as nobody to notify, a valid one reads back as stored.
	 *
	 * @return void
	 */
	public function testRotationRequestNotifyListFallsBackToEmpty(): void {
		$request = new RotationRequest();
		$request->setNotify('{broken');
		$this->assertSame(expected: [], actual: $request->getNotifyList());

		$request->setNotify('["alice","bob"]');
		$this->assertSame(expected: ['alice', 'bob'], actual: $request->getNotifyList());
	}//end testRotationRequestNotifyListFallsBackToEmpty()
}//end class
