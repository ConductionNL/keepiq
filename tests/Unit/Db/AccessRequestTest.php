<?php

/**
 * Unit tests for the AccessRequest entity.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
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
use OCA\Keepiq\Db\AccessRequest;
use PHPUnit\Framework\TestCase;

/**
 * An access request asks for a time-boxed window on a secret; approving it narrows the window.
 */
class AccessRequestTest extends TestCase {
	/**
	 * An approved request with a window and optional address ranges.
	 *
	 * @param string      $status The status.
	 * @param string|null $ranges The stored ranges (JSON text).
	 *
	 * @return AccessRequest
	 */
	private function request(string $status, ?string $ranges): AccessRequest {
		$request = new AccessRequest();
		$request->setId('req-1');
		$request->setStatus($status);
		$request->setApprovedStart(new DateTime('2026-12-01T09:00:00+00:00'));
		$request->setApprovedEnd(new DateTime('2026-12-01T17:00:00+00:00'));
		$request->setRanges($ranges);
		return $request;
	}//end request()

	/**
	 * A new request waits for a decision.
	 *
	 * @return void
	 */
	public function testANewRequestIsPending(): void {
		$this->assertSame(AccessRequest::STATUS_PENDING, (new AccessRequest())->getStatus());
	}//end testANewRequestIsPending()

	/**
	 * The stored ranges read back as a list of text values and nothing else.
	 *
	 * @return void
	 */
	public function testTheRangeListKeepsOnlyTextEntries(): void {
		$this->assertSame(['10.0.0.0/8', '::1'], $this->request('approved', '["10.0.0.0/8", 5, "::1", null]')->rangeList());
		$this->assertSame([], $this->request('approved', null)->rangeList());
		$this->assertSame([], $this->request('approved', 'not json')->rangeList());
	}//end testTheRangeListKeepsOnlyTextEntries()

	/**
	 * Only an approved request with both approved dates gives a window.
	 *
	 * @return void
	 */
	public function testOnlyAnApprovedRequestHasAWindow(): void {
		$this->assertNull($this->request(AccessRequest::STATUS_PENDING, null)->approvedWindow());
		$this->assertNull($this->request(AccessRequest::STATUS_DENIED, null)->approvedWindow());

		$noEnd = $this->request(AccessRequest::STATUS_APPROVED, null);
		$noEnd->setApprovedEnd(null);
		$this->assertNull($noEnd->approvedWindow());
	}//end testOnlyAnApprovedRequestHasAWindow()

	/**
	 * The window carries the approved dates and the address ranges, and allows what it covers.
	 *
	 * @return void
	 */
	public function testTheApprovedWindowCarriesDatesAndRanges(): void {
		$window = $this->request(AccessRequest::STATUS_APPROVED, '["10.0.0.0/8"]')->approvedWindow();

		$this->assertNotNull($window);
		$this->assertSame('2026-12-01T09:00:00+00:00', $window->startsAt->format('c'));
		$this->assertSame('2026-12-01T17:00:00+00:00', $window->endsAt->format('c'));
		$this->assertCount(1, $window->ranges);
		$this->assertTrue($window->allows(new DateTime('2026-12-01T12:00:00+00:00'), '10.1.2.3'));
		$this->assertFalse($window->allows(new DateTime('2026-12-01T12:00:00+00:00'), '192.168.1.1'));
		$this->assertFalse($window->allows(new DateTime('2026-12-01T18:00:00+00:00'), '10.1.2.3'));
	}//end testTheApprovedWindowCarriesDatesAndRanges()

	/**
	 * The JSON form shows the decision, the ranges as a list and the dates as text.
	 *
	 * @return void
	 */
	public function testItSerializesTheRequest(): void {
		$request = $this->request(AccessRequest::STATUS_APPROVED, '["10.0.0.0/8"]');
		$request->setSecretId('secret-1');
		$request->setOwnerId('alice');
		$request->setRequesterId('bob');
		$request->setReason('incident 42');
		$request->setRequestedStart(new DateTime('2026-12-01T08:00:00+00:00'));
		$request->setRequestedEnd(new DateTime('2026-12-01T18:00:00+00:00'));

		$data = $request->jsonSerialize();

		$this->assertSame('req-1', $data['id']);
		$this->assertSame('bob', $data['requesterId']);
		$this->assertSame('approved', $data['status']);
		$this->assertSame(['10.0.0.0/8'], $data['ranges']);
		$this->assertSame('2026-12-01T08:00:00+00:00', $data['requestedStart']);
		$this->assertSame('2026-12-01T17:00:00+00:00', $data['approvedEnd']);
		$this->assertNull($data['decidedAt']);
		$this->assertNull($data['createdAt']);
	}//end testItSerializesTheRequest()
}//end class
