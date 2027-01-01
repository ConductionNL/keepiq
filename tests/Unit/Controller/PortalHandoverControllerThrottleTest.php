<?php

/**
 * Every public portal handover endpoint carries an anonymous volume ceiling.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\PortalHandoverController;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Guards ADR-082 on the portal handover controller.
 */
class PortalHandoverControllerThrottleTest extends TestCase
{
	/**
	 * Each public method has an AnonRateLimit with a positive limit.
	 *
	 * @return void
	 */
	public function testEveryPublicEndpointHasAnAnonymousRateLimit(): void {
		foreach (['index', 'reveal', 'log', 'confirm', 'rotation'] as $method) {
			$attributes = (new ReflectionMethod(PortalHandoverController::class, $method))->getAttributes(AnonRateLimit::class);
			$this->assertCount(1, $attributes, $method.' must declare #[AnonRateLimit]');
			$arguments = $attributes[0]->getArguments();
			$this->assertGreaterThan(0, $arguments['limit'], $method);
			$this->assertSame(60, $arguments['period'], $method);
		}
	}//end testEveryPublicEndpointHasAnAnonymousRateLimit()
}//end class
