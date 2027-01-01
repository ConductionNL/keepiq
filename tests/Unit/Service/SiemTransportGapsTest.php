<?php

/**
 * SiemTransport: a syslog frame the socket does not take whole is a
 * delivery failure, not a silent success.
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Exception\SiemDeliveryException;
use OCA\Keepiq\Service\SiemTransport;
use OCP\Http\Client\IClientService;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use OCA\Keepiq\Service\Siem\PayloadFormats;

#[CoversClass(SiemTransport::class)]
#[UsesClass(PayloadFormats::class)]
#[UsesClass(SiemDeliveryException::class)]
class SiemTransportGapsTest extends TestCase {

	/**
	 * A socket that takes no bytes fails the delivery.
	 *
	 * @return void
	 */
	public function testAFrameTheSocketDoesNotTakeFailsTheDelivery(): void {
		$transport = new SiemTransport(
			crypto: $this->createStub(ICrypto::class),
			clientService: $this->createStub(IClientService::class),
		);
		$socket = fopen('php://memory', 'r');
		$write = new ReflectionMethod(SiemTransport::class, 'writeSyslogFrame');

		try {
			$this->expectException(exception: SiemDeliveryException::class);
			$this->expectExceptionMessage(message: 'syslog write failed');
			$write->invoke($transport, $socket, '{"event":"x"}');
		} finally {
			fclose($socket);
		}
	}//end testAFrameTheSocketDoesNotTakeFailsTheDelivery()
}//end class
