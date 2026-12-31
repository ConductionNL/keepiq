<?php

/**
 * Unit tests for HandoverCheck.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCA\Keepiq\Service\Handover\HandoverCheck;
use OCA\Keepiq\Service\Handover\HandoverDraft;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The checks a handover draft passes before it is sealed.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverCheckTest extends TestCase {
	/**
	 * @var HandoverSettings&MockObject
	 */
	private $settings;

	/**
	 * @var HandoverPermission&MockObject
	 */
	private $permission;

	/**
	 * @var ClientDirectory&MockObject
	 */
	private $directory;

	/**
	 * Build the check with a permissive default world.
	 *
	 * @return HandoverCheck
	 */
	private function check(): HandoverCheck {
		$this->settings = $this->createMock(HandoverSettings::class);
		$this->settings->method('isEnabled')->willReturn(true);
		$this->permission = $this->createMock(HandoverPermission::class);
		$this->permission->method('canHandOver')->willReturn(true);
		$this->directory = $this->createMock(ClientDirectory::class);
		$this->directory->method('organisation')->willReturn(['id' => 'org-1', 'name' => 'Acme']);
		$this->directory->method('environment')->willReturn(['ref' => 'env-1']);
		$this->directory->method('administrators')->willReturn(['portal:a' => ['name' => 'Anna']]);
		return new HandoverCheck($this->settings, $this->permission, $this->directory);
	}//end check()

	/**
	 * Build a valid draft naming the given recipients.
	 *
	 * @param array<int, string> $recipients The recipient refs
	 *
	 * @return HandoverDraft
	 */
	private function draft(array $recipients = ['portal:a']): HandoverDraft {
		return new HandoverDraft(
			body: [
				'clientOrganisationId' => 'org-1',
				'environmentRef' => 'env-1',
				'recipients' => $recipients,
				'items' => [
					[
						'id' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab',
						'secretId' => 'secret-1',
						'label' => 'API key',
						'type' => 'api_key',
						'fieldLabels' => ['Key'],
						'ciphertext' => base64_encode(random_bytes(64)),
						'nonce' => base64_encode(random_bytes(12)),
						'key' => base64_encode(random_bytes(32)),
					],
				],
				'expiryHours' => 168,
				'confirmationRequired' => true,
				'rotationAllowed' => true,
				'note' => '',
			]
		);
	}//end draft()

	/**
	 * Assert that a closure is refused by the named check.
	 *
	 * @param callable $call The call that must throw
	 * @param string $check The expected check name
	 *
	 * @return void
	 */
	private function assertRefusedBy(callable $call, string $check): void {
		try {
			$call();
			$this->fail('Expected the ' . $check . ' check to refuse.');
		} catch (HandoverException $exception) {
			$this->assertSame($check, $exception->getCheck());
		}
	}//end assertRefusedBy()

	/**
	 * A good draft yields the client, environment and named recipients.
	 *
	 * @return void
	 */
	public function testAValidDraftPasses(): void {
		$result = $this->check()->check($this->draft(), 'alice');
		$this->assertSame('org-1', $result['client']['id']);
		$this->assertSame([['subjectRef' => 'portal:a', 'name' => 'Anna']], $result['recipients']);
	}//end testAValidDraftPasses()

	/**
	 * A switched-off feature refuses with 409.
	 *
	 * @return void
	 */
	public function testDisabledFeatureRefuses(): void {
		$check = new HandoverCheck(
			$this->createConfiguredMock(HandoverSettings::class, ['isEnabled' => false]),
			$this->createStub(HandoverPermission::class),
			$this->createStub(ClientDirectory::class)
		);
		$this->assertRefusedBy(fn () => $check->check($this->draft(), 'alice'), 'disabled');
	}//end testDisabledFeatureRefuses()

	/**
	 * A secret the staff member may not hand over is reported as not found.
	 *
	 * @return void
	 */
	public function testPermissionRefuses(): void {
		$check = new HandoverCheck(
			$this->createConfiguredMock(HandoverSettings::class, ['isEnabled' => true]),
			$this->createConfiguredMock(HandoverPermission::class, ['canHandOver' => false]),
			$this->createStub(ClientDirectory::class)
		);
		$this->assertRefusedBy(fn () => $check->check($this->draft(), 'alice'), 'permission');
	}//end testPermissionRefuses()

	/**
	 * An unknown client or environment is refused with 422.
	 *
	 * @return void
	 */
	public function testUnknownClientAndEnvironmentRefuse(): void {
		$noClient = new HandoverCheck(
			$this->createConfiguredMock(HandoverSettings::class, ['isEnabled' => true]),
			$this->createConfiguredMock(HandoverPermission::class, ['canHandOver' => true]),
			$this->createConfiguredMock(ClientDirectory::class, ['organisation' => null])
		);
		$this->assertRefusedBy(fn () => $noClient->check($this->draft(), 'alice'), 'client');

		$noEnvironment = new HandoverCheck(
			$this->createConfiguredMock(HandoverSettings::class, ['isEnabled' => true]),
			$this->createConfiguredMock(HandoverPermission::class, ['canHandOver' => true]),
			$this->createConfiguredMock(ClientDirectory::class, ['organisation' => ['id' => 'org-1'], 'environment' => null])
		);
		$this->assertRefusedBy(fn () => $noEnvironment->check($this->draft(), 'alice'), 'environment');
	}//end testUnknownClientAndEnvironmentRefuse()

	/**
	 * A recipient who is not a client administrator is refused.
	 *
	 * @return void
	 */
	public function testNonAdministratorRecipientRefuses(): void {
		$check = $this->check();
		$this->assertRefusedBy(fn () => $check->check($this->draft(['portal:other']), 'alice'), 'recipients');
	}//end testNonAdministratorRecipientRefuses()
}//end class
