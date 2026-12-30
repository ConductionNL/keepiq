<?php

/**
 * DashboardService: a stored value read back, the value refusals, setMany,
 * the empty-user refusal and deleting every setting of a user.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\DashboardSetting;
use OCA\Keepiq\Db\DashboardSettingMapper;
use OCA\Keepiq\Service\DashboardService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The edges of the dashboard settings store.
 *
 * @spec openspec/specs/user-settings/spec.md#requirement-default-view-preference-v1
 */
#[CoversClass(DashboardService::class)]
#[UsesClass(DashboardSetting::class)]
#[AllowMockObjectsWithoutExpectations]
class DashboardServiceEdgesTest extends TestCase {

	/**
	 * Alice's stored settings, by key, as JSON.
	 *
	 * @var array<string,string>
	 */
	private array $stored = [];

	/**
	 * The mapper double.
	 *
	 * @var DashboardSettingMapper&MockObject
	 */
	private DashboardSettingMapper&MockObject $mapper;

	/**
	 * The service under test.
	 *
	 * @var DashboardService
	 */
	private DashboardService $service;

	/**
	 * Set up a mapper over $this->stored.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(DashboardSettingMapper::class);
		$this->mapper->method('findByUserAndKey')->willReturnCallback(function (string $userId, string $key): DashboardSetting {
			if (isset($this->stored[$key]) === false) {
				throw new DoesNotExistException('none');
			}

			return self::row(key: $key, json: $this->stored[$key]);
		});
		$this->mapper->method('findByUser')->willReturnCallback(function (): array {
			$rows = [];
			foreach ($this->stored as $key => $json) {
				$rows[] = self::row(key: $key, json: $json);
			}

			return $rows;
		});
		$store = function (DashboardSetting $entity): DashboardSetting {
			$this->stored[$entity->getSettingKey()] = $entity->getSettingValue();
			return $entity;
		};
		$this->mapper->method('insert')->willReturnCallback($store);
		$this->mapper->method('update')->willReturnCallback($store);

		$this->service = new DashboardService(mapper: $this->mapper, logger: $this->createStub(LoggerInterface::class));
	}//end setUp()

	/**
	 * A stored row.
	 *
	 * @param string $key  The setting key
	 * @param string $json The stored JSON
	 *
	 * @return DashboardSetting
	 */
	private static function row(string $key, string $json): DashboardSetting {
		$row = new DashboardSetting();
		$row->setUserId('alice');
		$row->setSettingKey($key);
		$row->setSettingValue($json);
		return $row;
	}//end row()

	/**
	 * A stored value comes back decoded.
	 *
	 * @return void
	 */
	public function testAStoredValueIsReadBackDecoded(): void {
		$this->stored['layout'] = '{"columns":2}';

		$this->assertSame(['columns' => 2], $this->service->get(userId: 'alice', settingKey: 'layout'));
	}//end testAStoredValueIsReadBackDecoded()

	/**
	 * A value that cannot be JSON-encoded, or is longer than 4096 bytes encoded, is refused.
	 *
	 * @return void
	 */
	public function testValuesThatCannotBeStoredAreRefused(): void {
		foreach ([["\xB1\x31", 'Setting value is not JSON-encodable'], [str_repeat('a', 4095), 'Setting value exceeds maximum length']] as [$value, $message]) {
			try {
				$this->service->set(userId: 'alice', settingKey: 'default_view', value: $value);
				$this->fail('Expected a refusal: ' . $message);
			} catch (InvalidArgumentException $exception) {
				$this->assertSame($message, $exception->getMessage());
			}
		}

		$this->assertSame([], $this->stored);

		// 4094 characters plus the two quotes is exactly the maximum.
		$this->service->set(userId: 'alice', settingKey: 'default_view', value: str_repeat('a', 4094));
		$this->assertSame(4096, strlen($this->stored['default_view']));
	}//end testValuesThatCannotBeStoredAreRefused()

	/**
	 * setMany stores each setting and returns the whole map.
	 *
	 * @return void
	 */
	public function testSetManyStoresEachAndReturnsTheMap(): void {
		$this->stored['layout'] = '"grid"';

		$this->assertSame(
			['layout' => 'list', 'default_view' => 'recent'],
			$this->service->setMany(userId: 'alice', settings: ['layout' => 'list', 'default_view' => 'recent'])
		);
	}//end testSetManyStoresEachAndReturnsTheMap()

	/**
	 * An empty user id is refused before the mapper is asked.
	 *
	 * @return void
	 */
	public function testAnEmptyUserIsRefused(): void {
		$this->mapper->expects($this->never())->method('findByUser');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('userId is required');
		$this->service->listForUser(userId: '');
	}//end testAnEmptyUserIsRefused()

	/**
	 * Deleting every setting of a user goes to the mapper for that user.
	 *
	 * @return void
	 */
	public function testDeleteAllForUser(): void {
		$this->mapper->expects($this->once())->method('deleteByUser')->with('alice');

		$this->service->deleteAllForUser(userId: 'alice');
	}//end testDeleteAllForUser()
}//end class
