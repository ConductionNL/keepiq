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
use OCA\Keepiq\Service\Handover\RotationRequestService;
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
	 * The rotation action offers exactly the reasons and urgencies its endpoint accepts.
	 *
	 * @return void
	 */
	public function testTheRotationActionOffersTheValuesTheServiceAccepts(): void {
		$providers = PortalContribution::ACTIONS['requestCredentialRotation']['optionsProviders'];

		$values = static fn (string $field): array => array_column($providers[$field]['options'], 'value');
		$this->assertSame(RotationRequestService::REASONS, $values('reason'));
		$this->assertSame(RotationRequestService::URGENCIES, $values('urgency'));
		foreach ($providers as $provider) {
			$this->assertSame('static', $provider['type']);
			foreach ($provider['options'] as $option) {
				$this->assertNotSame('', $option['label']);
			}
		}
	}//end testTheRotationActionOffersTheValuesTheServiceAccepts()

	/**
	 * The rotation action's item picker takes its options from the client's own handover rows.
	 *
	 * @return void
	 */
	public function testTheRotationItemPickerReadsTheClientsHandovers(): void {
		$from = PortalContribution::ACTIONS['requestCredentialRotation']['fieldConfigs']['itemId']['optionsFrom'];

		$this->assertSame('keepiq', $from['app']);
		$this->assertSame('credentialHandovers', $from['collection']);
		$this->assertSame('itemId', $from['value']);
		$this->assertSame('label', $from['label']);
	}//end testTheRotationItemPickerReadsTheClientsHandovers()

	/**
	 * A choice is declared only for a field the action takes.
	 *
	 * @return void
	 */
	public function testChoicesAreDeclaredOnlyForDeclaredFields(): void {
		foreach (PortalContribution::ACTIONS as $id => $action) {
			foreach (array_keys($action['optionsProviders'] ?? []) as $field) {
				$this->assertContains($field, $action['fields'], $id . ' offers choices for a field it does not take');
			}
		}
	}//end testChoicesAreDeclaredOnlyForDeclaredFields()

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
	 * Handover code writes to keepiq's own tables only: no OpenRegister object
	 * service, no portaliq table (integration-boundary delta).
	 *
	 * @return void
	 */
	public function testHandoverCodeStoresNothingOutsideKeepiq(): void {
		$root  = __DIR__ . '/../../../lib/';
		$files = array_merge(
			glob($root . 'Service/Handover/*.php'),
			glob($root . 'Portal/*.php'),
			[$root . 'Controller/PortalHandoverController.php', $root . 'Controller/HandoverController.php'],
			glob($root . 'Db/Handover*.php'),
			glob($root . 'Db/RotationRequest*.php')
		);
		$this->assertNotEmpty($files);
		foreach ($files as $file) {
			$source = (string)file_get_contents($file);
			$this->assertDoesNotMatchRegularExpression('/OCA\\\\OpenRegister|ObjectService|OCA\\\\Portaliq/', $source, basename($file) . ' reaches outside keepiq');
			$this->assertStringNotContainsString("'portaliq_", $source, basename($file) . ' names a portaliq table');
		}
	}//end testHandoverCodeStoresNothingOutsideKeepiq()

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

	/**
	 * The rotation form offers exactly the reasons and urgencies the service accepts.
	 *
	 * @return void
	 */
	public function testRotationFormOffersWhatTheServiceAccepts(): void {
		$providers = PortalContribution::ACTIONS['requestCredentialRotation']['optionsProviders'];
		$values    = static fn (string $field): array => array_column($providers[$field]['options'], 'value');
		$this->assertSame(RotationRequestService::REASONS, $values('reason'));
		$this->assertSame(RotationRequestService::URGENCIES, $values('urgency'));
		foreach ($providers as $field => $provider) {
			$this->assertSame('static', $provider['type']);
			$this->assertContains($field, PortalContribution::ACTIONS['requestCredentialRotation']['fields']);
		}
	}//end testRotationFormOffersWhatTheServiceAccepts()

	/**
	 * Both rotation forms tell the client, under the note, not to name a password or key.
	 *
	 * @return void
	 */
	public function testTheRotationNoteWarnsNotToNameASecret(): void {
		foreach (['requestCredentialRotation', 'rotateCredential'] as $id) {
			$help = PortalContribution::ACTIONS[$id]['fieldConfigs']['note']['help'] ?? '';
			$this->assertStringContainsString(needle: 'password or key', haystack: $help);
		}
	}//end testTheRotationNoteWarnsNotToNameASecret()

	/**
	 * The page-level rotation picks its value from the client's own handovers and is no row action.
	 *
	 * @return void
	 */
	public function testPageRotationPicksTheValueFromTheHandovers(): void {
		$page = PortalContribution::ACTIONS['rotateCredential'];
		$row  = PortalContribution::ACTIONS['requestCredentialRotation'];
		$this->assertArrayNotHasKey('rowField', $page);
		$this->assertSame($row['endpoint'], $page['endpoint']);
		$this->assertSame($row['fields'], $page['fields']);
		$this->assertSame($row['optionsProviders'], $page['optionsProviders']);
		$this->assertSame(
			['app' => 'keepiq', 'collection' => 'credentialHandovers', 'value' => 'itemId', 'label' => 'label'],
			$page['fieldConfigs']['itemId']['optionsFrom']
		);
		$this->assertTrue($page['fieldConfigs']['itemId']['required']);
	}//end testPageRotationPicksTheValueFromTheHandovers()
}//end class
