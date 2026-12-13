<?php

/**
 * Unit tests that keep the declared portal actions, portaliq-contract.md §1
 * and appinfo/routes.php in step.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Portal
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

namespace OCA\Keepiq\Tests\Unit\Portal;

use OCA\Keepiq\Controller\PortalHandoverController;
use OCA\Keepiq\Portal\PortalContribution;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The contract table is the declaration, and every action is routed.
 */
class PortalContributionTest extends TestCase {
	/**
	 * Each contract row names an action, its endpoint and method as declared.
	 *
	 * @return void
	 */
	public function testTheDeclarationMatchesTheContract(): void {
		$contract = (string)file_get_contents(__DIR__ . '/../../../openspec/changes/portal-handover/portaliq-contract.md');
		foreach (PortalContribution::ACTIONS as $id => $action) {
			$this->assertMatchesRegularExpression(
				'#\| `' . preg_quote($id, '#') . '` \| `' . preg_quote($action['endpoint'], '#') . '` \| ' . $action['method'] . ' \| `clientOrganisation` \|#',
				$contract,
				$id . ' differs from portaliq-contract.md'
			);
		}
	}//end testTheDeclarationMatchesTheContract()

	/**
	 * Every declared endpoint is a public, CSRF-free route of the portal controller.
	 *
	 * @return void
	 */
	public function testEveryActionIsRouted(): void {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$byUrl  = [];
		foreach ($routes['routes'] as $route) {
			$byUrl[strtoupper((string)($route['verb'] ?? 'GET')) . ' /apps/keepiq' . $route['url']] = (string)$route['name'];
		}

		foreach (PortalContribution::ACTIONS as $id => $action) {
			$key = $action['method'] . ' ' . $action['endpoint'];
			$this->assertArrayHasKey($key, $byUrl, $id . ' has no route');
			[$controller, $method] = explode('#', $byUrl[$key]);
			$this->assertSame('portalHandover', $controller);
			$reflection = new ReflectionMethod(PortalHandoverController::class, $method);
			$this->assertNotSame([], $reflection->getAttributes(PublicPage::class));
			$this->assertNotSame([], $reflection->getAttributes(NoCSRFRequired::class));
		}
	}//end testEveryActionIsRouted()

	/**
	 * Only the reveal is sensitive, and the writes need substantial.
	 *
	 * @return void
	 */
	public function testOnlyTheRevealIsSensitive(): void {
		$sensitive = array_keys(array_filter(PortalContribution::ACTIONS, static fn (array $a): bool => $a['sensitive']));
		$this->assertSame(['revealCredential'], $sensitive);
		foreach (['revealCredential', 'confirmCredential', 'requestCredentialRotation'] as $id) {
			$this->assertSame('substantial', PortalContribution::ACTIONS[$id]['minTrust']);
		}
	}//end testOnlyTheRevealIsSensitive()
}//end class
