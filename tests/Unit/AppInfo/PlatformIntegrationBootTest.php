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
use OCA\Keepiq\Tests\Support\FunctionShadow;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\OCM\Events\OCMEndpointRequestEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Boot registers the OCM provider exactly where the server has the OCM endpoint API, and nothing below it.
 */
#[CoversClass(PlatformIntegrationRegistrar::class)]
#[CoversClass(FederationEventRegistrar::class)]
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
	 * Below Nextcloud 33 (no OCM endpoint event class) the federation registrar boots nothing, on any server.
	 *
	 * @return void
	 */
	public function testFederationBootsNothingWithoutOcm(): void {
		FunctionShadow::override(
			'class_exists',
			static fn (array $args, callable $real): bool => ltrim((string)$args[0], '\\') === OCMEndpointRequestEvent::class ? false : $real(...$args)
		);
		$context = $this->createMock(IBootContext::class);
		$context->expects($this->never())->method('injectFn');
		$context->expects($this->never())->method('getAppContainer');

		(new FederationEventRegistrar())->boot(context: $context);
	}//end testFederationBootsNothingWithoutOcm()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()
}//end class
