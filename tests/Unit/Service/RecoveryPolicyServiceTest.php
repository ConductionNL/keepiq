<?php

/**
 * Unit tests for how RecoveryPolicyService reads damaged settings.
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

use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\RecoveryOfficerMapper;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\RecoveryPolicyService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * A stored policy or officer list that is not valid reads as the safe default.
 *
 * @covers \OCA\Keepiq\Service\RecoveryPolicyService
 */
class RecoveryPolicyServiceTest extends TestCase {

	/**
	 * The service over an app config that answers the given value for the given key.
	 *
	 * @param string $key   The config key
	 * @param string $value The stored value
	 *
	 * @return RecoveryPolicyService
	 */
	private function service(string $key, string $value): RecoveryPolicyService {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('getValueString')->with('keepiq', $key)->willReturn($value);

		return new RecoveryPolicyService(
			appConfig: $config,
			suiteMapper: $this->createMock(EncryptionSuiteMapper::class),
			officerMapper: $this->createMock(RecoveryOfficerMapper::class),
			notifications: $this->createMock(NotificationService::class),
		);
	}//end service()

	/**
	 * An unknown stored policy reads as off; a known one as itself.
	 *
	 * @return void
	 */
	public function testAnUnknownPolicyReadsAsOff(): void {
		$this->assertSame('off', $this->service(key: RecoveryPolicyService::POLICY_KEY, value: 'mandatory')->policy());
		$this->assertSame('required', $this->service(key: RecoveryPolicyService::POLICY_KEY, value: 'required')->policy());
	}//end testAnUnknownPolicyReadsAsOff()

	/**
	 * An officer list that is not a JSON array names no officers.
	 *
	 * @return void
	 */
	public function testAnOfficerListThatIsNotAnArrayNamesNobody(): void {
		$this->assertSame([], $this->service(key: RecoveryPolicyService::OFFICERS_KEY, value: '"alice"')->officers());
		$this->assertSame([], $this->service(key: RecoveryPolicyService::OFFICERS_KEY, value: '{broken')->officers());
	}//end testAnOfficerListThatIsNotAnArrayNamesNobody()
}//end class
