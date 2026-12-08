<?php

/**
 * The names the repair steps report.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Repair;

use OCA\Keepiq\Repair\RemoveLegacyRegisterRows;
use OCA\Keepiq\Repair\ReownTransferredLinkShares;
use OCA\Keepiq\Repair\ReownTransferredPartnerShares;
use OCA\Keepiq\Repair\SeedDevelopmentApplications;
use OCA\Keepiq\Repair\SeedDevelopmentSecretDelegations;
use OCA\Keepiq\Repair\SeedDevelopmentSecrets;
use OCA\Keepiq\Repair\SeedDevelopmentShares;
use OCA\Keepiq\Repair\SeedSecretTypes;
use OCP\Migration\IRepairStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Each repair step reports the name `occ maintenance:repair` prints for it.
 * getName() reads no dependency, so the steps are built without their
 * constructors.
 *
 * @covers \OCA\Keepiq\Repair\RemoveLegacyRegisterRows
 * @covers \OCA\Keepiq\Repair\ReownTransferredLinkShares
 * @covers \OCA\Keepiq\Repair\ReownTransferredPartnerShares
 * @covers \OCA\Keepiq\Repair\SeedDevelopmentApplications
 * @covers \OCA\Keepiq\Repair\SeedDevelopmentSecretDelegations
 * @covers \OCA\Keepiq\Repair\SeedDevelopmentSecrets
 * @covers \OCA\Keepiq\Repair\SeedDevelopmentShares
 * @covers \OCA\Keepiq\Repair\SeedSecretTypes
 */
class RepairStepNamesTest extends TestCase {
	/**
	 * Every step with its expected name.
	 *
	 * @return array<string,array{class-string<IRepairStep>,string}>
	 */
	public static function steps(): array {
		return [
			'secret types'      => [SeedSecretTypes::class, 'Seed Keepiq system secret types'],
			'dev secrets'       => [SeedDevelopmentSecrets::class, 'Seed Keepiq development secrets (debug only)'],
			'dev delegations'   => [SeedDevelopmentSecretDelegations::class, 'Seed Keepiq development secret delegations (debug only)'],
			'dev applications'  => [SeedDevelopmentApplications::class, 'Seed Keepiq development applications (debug only)'],
			'reown shares'      => [ReownTransferredPartnerShares::class, 'Hand partner shares to the current owner of their secret'],
			'legacy register'   => [RemoveLegacyRegisterRows::class, 'Remove the empty register Keepiq used to create in OpenRegister'],
			'dev shares'        => [SeedDevelopmentShares::class, 'Seed Keepiq development user shares (debug only)'],
			'reown links'       => [ReownTransferredLinkShares::class, 'Hand a former owner\'s link shares to the current owner of their secret'],
		];
	}//end steps()

	/**
	 * The step reports its name.
	 *
	 * @param class-string<IRepairStep> $class The step
	 * @param string                    $name  The expected name
	 *
	 * @return void
	 */
	#[DataProvider('steps')]
	public function testGetName(string $class, string $name): void {
		$step = (new ReflectionClass($class))->newInstanceWithoutConstructor();

		$this->assertInstanceOf(expected: IRepairStep::class, actual: $step);
		$this->assertSame(expected: $name, actual: $step->getName());
	}//end testGetName()
}//end class
