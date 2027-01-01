<?php

/**
 * Unit tests for who may manage an application's vault.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://github.com/ConductionNL/keepiq
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Service\ApplicationManagerGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * An administrator of the applications area, or the user who registered the application, may manage it; nobody else.
 *
 * @covers \OCA\Keepiq\Service\ApplicationManagerGuard
 */
#[CoversClass(ApplicationManagerGuard::class)]
#[UsesClass(Application::class)]
class ApplicationManagerGuardTest extends TestCase {

	/**
	 * A guard over an area authorizer answering `$holds` and an application registered by `$registeredBy`.
	 *
	 * @param bool        $holds        Whether the user holds the applications area.
	 * @param string|null $registeredBy Who registered the application, null when it does not exist.
	 *
	 * @return ApplicationManagerGuard
	 */
	private function guard(bool $holds, ?string $registeredBy): ApplicationManagerGuard {
		$areas = $this->createStub(AdminAreaAuthorizerInterface::class);
		$areas->method('holds')->willReturn($holds);
		$mapper = $this->createStub(ApplicationMapper::class);
		if ($registeredBy === null) {
			$mapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		} else {
			$application = new Application();
			$application->setRegisteredBy($registeredBy);
			$mapper->method('findById')->willReturn($application);
		}

		return new ApplicationManagerGuard($mapper, $areas);
	}//end guard()

	/**
	 * Holding the applications area is enough, even for an application that does not exist.
	 *
	 * @return void
	 */
	public function testAnAreaAdministratorMayManage(): void {
		$this->assertTrue($this->guard(holds: true, registeredBy: null)->authorizesManager('app-1', 'admin'));
		$this->assertTrue($this->guard(holds: true, registeredBy: 'someone-else')->authorizesManager('app-1', 'admin'));
	}//end testAnAreaAdministratorMayManage()

	/**
	 * The user who registered the application may manage it.
	 *
	 * @return void
	 */
	public function testTheRegistrantMayManage(): void {
		$this->assertTrue($this->guard(holds: false, registeredBy: 'alice')->authorizesManager('app-1', 'alice'));
	}//end testTheRegistrantMayManage()

	/**
	 * Any other user, and anyone for an unknown application, may not.
	 *
	 * @return void
	 */
	public function testEveryoneElseMayNot(): void {
		$this->assertFalse($this->guard(holds: false, registeredBy: 'alice')->authorizesManager('app-1', 'bob'));
		$this->assertFalse($this->guard(holds: false, registeredBy: null)->authorizesManager('app-1', 'alice'));
	}//end testEveryoneElseMayNot()
}//end class
