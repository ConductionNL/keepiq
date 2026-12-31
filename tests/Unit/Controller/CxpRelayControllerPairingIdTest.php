<?php

/**
 * Unit tests for the pairing-id refusals of CxpRelayController.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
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

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\CxpRelayController;
use OCP\AppFramework\Http;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A malformed pairing id is refused with 400 before the cache is touched.
 */
#[CoversClass(CxpRelayController::class)]
#[AllowMockObjectsWithoutExpectations]
final class CxpRelayControllerPairingIdTest extends TestCase {
	/**
	 * A controller whose cache must never be read or written.
	 *
	 * @return CxpRelayController
	 */
	private function controller(): CxpRelayController {
		$cache = $this->createMock(ICache::class);
		$cache->expects($this->never())->method($this->anything());
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturnMap([['keepiq_cxp_relay', $cache]]);
		$session = $this->createMock(IUserSession::class);
		$session->expects($this->never())->method('getUser');

		return new CxpRelayController(
			request: $this->createStub(IRequest::class),
			cacheFactory: $factory,
			secureRandom: $this->createStub(ISecureRandom::class),
			userSession: $session,
		);
	}//end controller()

	/**
	 * Pairing ids a write refuses.
	 *
	 * @return array<string,array{string}>
	 */
	public static function badWriteIds(): array {
		return [
			'not alphanumeric' => ['abc-def'],
			'too long' => [str_repeat('a', 65)],
		];
	}//end badWriteIds()

	/**
	 * A write into a malformed pairing id is refused.
	 *
	 * @param string $pairingId The pairing id
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('badWriteIds')]
	public function testPutRefusesAMalformedPairingId(string $pairingId): void {
		$response = $this->controller()->put(pairingId: $pairingId, slot: 'response', payload: 'sealed');

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'invalid pairing id'], actual: $response->getData());
	}//end testPutRefusesAMalformedPairingId()

	/**
	 * A read with an unknown slot or a malformed pairing id is refused.
	 *
	 * @return void
	 */
	public function testGetRefusesAnInvalidRequest(): void {
		$controller = $this->controller();
		foreach ([['abc', 'other'], ['abc-def', 'request']] as [$pairingId, $slot]) {
			$response = $controller->get(pairingId: $pairingId, slot: $slot);
			$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
			$this->assertSame(expected: ['error' => 'invalid request'], actual: $response->getData());
		}
	}//end testGetRefusesAnInvalidRequest()
}//end class
