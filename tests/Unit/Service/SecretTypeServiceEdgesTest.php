<?php

/**
 * SecretTypeService: availability of a type, field validation and the
 * refusals of managing a type that does not exist or is not yours.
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
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\NewSecretType;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\TypeEdit;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The edges of SecretTypeService the scenario tests leave out.
 *
 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
 */
#[CoversClass(SecretTypeService::class)]
#[UsesClass(SecretType::class)]
#[UsesClass(NewSecretType::class)]
#[UsesClass(TypeEdit::class)]
#[AllowMockObjectsWithoutExpectations]
class SecretTypeServiceEdgesTest extends TestCase {

	/**
	 * The type mapper double.
	 *
	 * @var SecretTypeMapper&MockObject
	 */
	private SecretTypeMapper&MockObject $mapper;

	/**
	 * The types on record, by id.
	 *
	 * @var array<string,SecretType>
	 */
	private array $types = [];

	/**
	 * The service under test.
	 *
	 * @var SecretTypeService
	 */
	private SecretTypeService $service;

	/**
	 * Set up the service over $this->types.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(SecretTypeMapper::class);
		$this->mapper->method('countByName')->willReturn(0);
		$this->mapper->method('findById')->willReturnCallback(
			fn (string $id): SecretType => $this->types[$id] ?? throw new DoesNotExistException('none')
		);
		$this->service = new SecretTypeService(
			mapper: $this->mapper,
			secretMapper: $this->createStub(SecretMapper::class),
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end setUp()

	/**
	 * Store a type.
	 *
	 * @param string      $id      The id
	 * @param string      $scope   system, global or user
	 * @param string|null $ownerId The owner of a user type
	 *
	 * @return SecretType
	 */
	private function type(string $id, string $scope, ?string $ownerId = null): SecretType {
		$type = new SecretType();
		$type->setId($id);
		$type->setName($id);
		$type->setLabel('Label ' . $id);
		$type->setScope($scope);
		$type->setOwnerId($ownerId);
		$this->types[$id] = $type;
		return $type;
	}//end type()

	/**
	 * The available types are the mapper's for the user.
	 *
	 * @return void
	 */
	public function testAvailableTypesComeFromTheMapper(): void {
		$rows = [$this->type(id: 'login', scope: 'system')];
		$this->mapper->expects($this->once())->method('findAvailableForUser')->with('alice')->willReturn($rows);

		$this->assertSame($rows, $this->service->getAvailableTypes(userId: 'alice'));
	}//end testAvailableTypesComeFromTheMapper()

	/**
	 * A user type resolves for its owner, not for anyone else; a global type resolves for everyone.
	 *
	 * @return void
	 */
	public function testAUserTypeResolvesOnlyForItsOwner(): void {
		$this->type(id: 'mine', scope: 'user', ownerId: 'alice');
		$this->type(id: 'shared', scope: 'global');

		$this->assertSame('mine', $this->service->resolveTypeForSecret(typeId: 'mine', userId: 'alice'));
		$this->assertSame('shared', $this->service->resolveTypeForSecret(typeId: 'shared', userId: 'bob'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Secret type is not available to this user');
		$this->service->resolveTypeForSecret(typeId: 'mine', userId: 'bob');
	}//end testAUserTypeResolvesOnlyForItsOwner()

	/**
	 * An update with a blank label is refused before the type is looked up.
	 *
	 * @return void
	 */
	public function testAnUpdateNeedsALabel(): void {
		$this->mapper->expects($this->never())->method('findById');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Label is required');
		$this->service->updateType(id: 'mine', edit: new TypeEdit(label: '   '), userId: 'alice', isAdmin: false);
	}//end testAnUpdateNeedsALabel()

	/**
	 * Field lists that are refused, with the message for each.
	 *
	 * @return array<string,array{0:array<int,mixed>,1:string}>
	 */
	public static function badFields(): array {
		return [
			'a field that is not an object' => [['host'], 'Each field must be an object'],
			'an uppercase key' => [[['key' => 'Host', 'label' => 'Host', 'kind' => 'text']], 'A field key must be lowercase letters, digits, dashes or underscores'],
			'a key starting with a dash' => [[['key' => '-host', 'label' => 'Host', 'kind' => 'text']], 'A field key must be lowercase letters, digits, dashes or underscores'],
			'a blank label' => [[['key' => 'host', 'label' => '  ', 'kind' => 'text']], 'A field label is required and at most 128 characters'],
			'a label of 129 characters' => [[['key' => 'host', 'label' => str_repeat('a', 129), 'kind' => 'text']], 'A field label is required and at most 128 characters'],
		];
	}//end badFields()

	/**
	 * Each malformed field list is refused and nothing is stored.
	 *
	 * @param array<int,mixed> $fields  The field list
	 * @param string           $message The expected refusal
	 *
	 * @return void
	 */
	#[DataProvider('badFields')]
	public function testMalformedFieldsAreRefused(array $fields, string $message): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);
		$this->service->createType(definition: new NewSecretType(name: 'server', label: 'Server', scope: 'user', fields: $fields), userId: 'alice', isAdmin: false);
	}//end testMalformedFieldsAreRefused()

	/**
	 * A label of exactly 128 characters is accepted.
	 *
	 * @return void
	 */
	public function testALabelOf128CharactersIsAccepted(): void {
		$label = str_repeat('a', 128);
		$type = $this->service->createType(
			definition: new NewSecretType(name: 'server', label: 'Server', scope: 'user', fields: [['key' => 'h', 'label' => $label, 'kind' => 'text']]),
			userId: 'alice',
			isAdmin: false,
		);

		$this->assertSame($label, $type->getFieldList()[0]['label']);
	}//end testALabelOf128CharactersIsAccepted()

	/**
	 * Managing an unknown type is not found; a global type as a non-admin is forbidden; an admin may.
	 *
	 * @return void
	 */
	public function testManagingIsRefusedForUnknownAndForNonAdminsOnGlobalTypes(): void {
		$this->type(id: 'shared', scope: 'global');

		foreach ([['nope', true, NotFoundException::class, 'Secret type not found'], ['shared', false, ForbiddenException::class, 'Only administrators can manage global types']] as [$id, $isAdmin, $class, $message]) {
			try {
				$this->service->updateType(id: $id, edit: new TypeEdit(label: 'New'), userId: 'alice', isAdmin: $isAdmin);
				$this->fail('Expected a refusal for ' . $id);
			} catch (ForbiddenException|NotFoundException $exception) {
				$this->assertInstanceOf($class, $exception);
				$this->assertSame($message, $exception->getMessage());
			}
		}

		$this->mapper->method('update')->willReturnArgument(0);
		$this->assertSame('New', $this->service->updateType(id: 'shared', edit: new TypeEdit(label: 'New'), userId: 'alice', isAdmin: true)->getLabel());
	}//end testManagingIsRefusedForUnknownAndForNonAdminsOnGlobalTypes()
}//end class
