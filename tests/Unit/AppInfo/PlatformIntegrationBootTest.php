<?php

/**
 * Unit tests for the boot-time wiring of the platform integrations.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\AppInfo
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

namespace OCA\Keepiq\Tests\Unit\AppInfo;

use OCA\Keepiq\AppInfo\PlatformIntegrationRegistrar;
use OCA\Keepiq\Listener\FederationEventRegistrar;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\OCM\Events\OCMEndpointRequestEvent;
use PHPUnit\Framework\TestCase;

/**
 * Boot registers the OCM provider exactly where the server has the OCM endpoint API, and nothing below it.
 *
 * @covers \OCA\Keepiq\AppInfo\PlatformIntegrationRegistrar
 * @covers \OCA\Keepiq\Listener\FederationEventRegistrar
 */
class PlatformIntegrationBootTest extends TestCase {

	/**
	 * Platform boot hands the context to the federation registrar: one provider injection on a server with OCM, none
	 * without.
	 *
	 * @return void
	 */
	public function testBootWiresTheFederationProviderOnlyWithOcm(): void {
		$context = $this->createMock(IBootContext::class);
		$expected = (class_exists(OCMEndpointRequestEvent::class) === true) ? 1 : 0;
		$context->expects($this->exactly($expected))->method('injectFn');

		(new PlatformIntegrationRegistrar())->boot(context: $context);
	}//end testBootWiresTheFederationProviderOnlyWithOcm()

	/**
	 * Below Nextcloud 33 the federation registrar boots nothing.
	 *
	 * @return void
	 */
	public function testFederationBootsNothingWithoutOcm(): void {
		if (class_exists(OCMEndpointRequestEvent::class) === true) {
			$this->markTestSkipped('This server has the OCM endpoint API; FederatedShareReceiveTest covers the boot.');
		}

		$context = $this->createMock(IBootContext::class);
		$context->expects($this->never())->method('injectFn');
		$context->expects($this->never())->method('getAppContainer');

		(new FederationEventRegistrar())->boot(context: $context);
	}//end testFederationBootsNothingWithoutOcm()
}//end class
