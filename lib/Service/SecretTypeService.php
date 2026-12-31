<?php

/**
 * Keepiq Secret Type Service
 *
 * Business logic for SecretType lifecycle: listing available types,
 * resolving the default login type, creating user and global custom types,
 * renaming, and deleting with fallback-to-login reassignment.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Kernel\Contracts\SecretTypeServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Business logic for SecretType lifecycle.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Creating a type joins the mappers, the refusals and the NewSecretType it is given.
 */
class SecretTypeService implements SecretTypeServiceInterface {

	/**
	 * The kinds a field of a type can have (admin-18).
	 *
	 * @var list<string>
	 */
	public const FIELD_KINDS = ['text', 'hidden', 'url', 'email'];

	/**
	 * The most fields one type may carry.
	 *
	 * @var int
	 */
	public const MAX_FIELDS = 30;

	/**
	 * Labels a field may not take: its value is stored under the label in the
	 * additional-fields blob, and these names route to built-in columns.
	 *
	 * @var list<string>
	 */
	private const RESERVED_LABELS = ['key', 'login', 'url'];
	/**
	 * Constructor for SecretTypeService.
	 *
	 * @param SecretTypeMapper $mapper The secret type mapper
	 * @param SecretMapper $secretMapper The secret mapper (for reassignment)
	 * @param LoggerInterface $logger The logger interface
	 *
	 * @return void
	 */
	public function __construct(
		private SecretTypeMapper $mapper,
		private SecretMapper $secretMapper,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Get every SecretType available to a user (system + global + own user types).
	 *
	 * @param string $userId The Nextcloud user ID
	 *
	 * @return SecretType[]
	 */
	public function getAvailableTypes(string $userId): array {
		return $this->mapper->findAvailableForUser($userId);
	}//end getAvailableTypes()

	/**
	 * Get the system login type, used as the default and fallback type.
	 *
	 * @return SecretType
	 *
	 * @throws DoesNotExistException When the system types have not been seeded
	 */
	public function getSystemLoginType(): SecretType {
		return $this->mapper->findByName('login');
	}//end getSystemLoginType()

	/**
	 * Resolve and validate a type for assignment to a secret. Returns the
	 * default login type when no type ID is given.
	 *
	 * @param string|null $typeId The requested type ID (null = default)
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return string The resolved, validated type ID
	 *
	 * @throws InvalidArgumentException When the type does not exist or is not available
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
	 */
	public function resolveTypeForSecret(?string $typeId, string $userId): string {
		if (($typeId ?? '') === '') {
			return $this->getSystemLoginType()->getId();
		}

		$type = $this->requestedType(typeId: $typeId);
		if ($type->getScope() === 'user' && $type->getOwnerId() !== $userId) {
			throw new InvalidArgumentException('Secret type is not available to this user');
		}

		return $type->getId();
	}//end resolveTypeForSecret()

	/**
	 * The type asked for by its ID.
	 *
	 * @param string $typeId The requested type ID
	 *
	 * @return SecretType
	 *
	 * @throws InvalidArgumentException When no such type exists
	 */
	private function requestedType(string $typeId): SecretType {
		try {
			return $this->mapper->findById($typeId);
		} catch (DoesNotExistException) {
			throw new InvalidArgumentException('Unknown secret type');
		}
	}//end requestedType()

	/**
	 * Create a custom SecretType.
	 *
	 * @param NewSecretType $definition The name, label, scope and fields asked for
	 * @param string $userId The requesting Nextcloud user ID
	 * @param bool $isAdmin Whether the requester is an administrator
	 *
	 * @return SecretType
	 *
	 * @throws InvalidArgumentException When validation fails
	 * @throws ForbiddenException When a non-admin requests a global type
	 * @throws ConflictException When the name already exists
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
	 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
	 */
	public function createType(NewSecretType $definition, string $userId, bool $isAdmin): SecretType {
		$name = trim($definition->name);
		$label = $definition->label;
		$scope = $definition->scope;
		if ($name === '' || $label === '') {
			throw new InvalidArgumentException('Type name and label are required');
		}

		$this->assertScopeAllowed(scope: $scope, isAdmin: $isAdmin);
		$this->assertNameFree(name: $name);

		$ownerScopeId = null;
		if ($scope === 'user') {
			$ownerScopeId = $userId;
		}

		$type = new SecretType();
		$type->setId(Uuid::uuid4()->toString());
		$type->setName($name);
		$type->setLabel($label);
		$type->setScope($scope);
		$type->setOwnerId($ownerScopeId);
		$type->setFieldList($this->normaliseFields(fields: $definition->fields ?? []));
		$type->setCreatedAt(new DateTime());

		$this->mapper->insert($type);
		$this->logger->info("Keepiq: secret type '{$name}' ({$scope}) created by {$userId}");

		return $type;
	}//end createType()

	/**
	 * Refuse a scope other than user or global, and a global type for a non-admin.
	 *
	 * @param string $scope   The requested scope
	 * @param bool   $isAdmin Whether the requester is an administrator
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the scope is unknown
	 * @throws ForbiddenException When a non-admin requests a global type
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
	 */
	private function assertScopeAllowed(string $scope, bool $isAdmin): void {
		if (in_array($scope, ['user', 'global'], true) === false) {
			throw new InvalidArgumentException('Scope must be user or global');
		}

		if ($scope === 'global' && $isAdmin === false) {
			throw new ForbiddenException(message: 'Only administrators can create global types');
		}
	}//end assertScopeAllowed()

	/**
	 * Refuse a name another secret type already has.
	 *
	 * @param string $name The trimmed type name
	 *
	 * @return void
	 *
	 * @throws ConflictException When the name already exists
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
	 */
	private function assertNameFree(string $name): void {
		if ($this->mapper->countByName($name) > 0) {
			throw new ConflictException(message: 'A secret type with this name already exists');
		}
	}//end assertNameFree()

	/**
	 * Rename (relabel) a custom SecretType the requester is allowed to manage.
	 *
	 * @param string $id The type ID
	 * @param TypeEdit $edit The new label and the new field list, or null fields to keep it (admin-18)
	 * @param string $userId The requesting Nextcloud user ID
	 * @param bool $isAdmin Whether the requester is an administrator
	 *
	 * @return SecretType
	 *
	 * @throws NotFoundException When no type has this id
	 * @throws ForbiddenException When the type is a system type or not owned
	 * @throws InvalidArgumentException When the label or the field list is invalid
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
	 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
	 */
	public function updateType(string $id, TypeEdit $edit, string $userId, bool $isAdmin): SecretType {
		[$label, $fields] = [trim($edit->label), $edit->fields];
		if ($label === '') {
			throw new InvalidArgumentException('Label is required');
		}

		$type = $this->loadManageable(id: $id, userId: $userId, isAdmin: $isAdmin);

		$type->setLabel($label);
		if ($fields !== null) {
			$type->setFieldList($this->normaliseFields(fields: $fields));
		}

		$this->mapper->update($type);
		$this->logger->info("Keepiq: secret type {$id} relabelled by {$userId}");

		return $type;
	}//end updateType()

	/**
	 * Validate a field list and bring it into its stored shape.
	 *
	 * Keys are unique, labels are unique (values are stored under the label)
	 * and not a built-in member name, kinds are known, at most MAX_FIELDS.
	 *
	 * @param array<mixed> $fields The submitted fields
	 *
	 * @return list<array{key: string, label: string, kind: string, required: bool}>
	 *
	 * @throws InvalidArgumentException When the list is invalid
	 *
	 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
	 */
	private function normaliseFields(array $fields): array {
		if (count($fields) > self::MAX_FIELDS) {
			throw new InvalidArgumentException('A type can have at most '.self::MAX_FIELDS.' fields');
		}

		$out    = [];
		$seen   = [];
		foreach ($fields as $field) {
			$normalised = $this->normaliseField(field: $field);
			$keyId      = 'k:'.$normalised['key'];
			$labelId    = 'l:'.mb_strtolower($normalised['label']);
			if (isset($seen[$keyId]) === true || isset($seen[$labelId]) === true) {
				throw new InvalidArgumentException('Field keys and labels must be unique');
			}

			$seen[$keyId]   = true;
			$seen[$labelId] = true;
			$out[]          = $normalised;
		}

		return $out;
	}//end normaliseFields()

	/**
	 * Validate one field definition and bring it into its stored shape.
	 *
	 * @param mixed $field The submitted field
	 *
	 * @return array{key: string, label: string, kind: string, required: bool}
	 *
	 * @throws InvalidArgumentException When the field is invalid
	 *
	 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
	 */
	private function normaliseField(mixed $field): array {
		if (is_array($field) === false) {
			throw new InvalidArgumentException('Each field must be an object');
		}

		$shape   = $this->fieldShape(field: $field);
		$refusal = $this->fieldRefusal(field: $shape);
		if ($refusal !== null) {
			throw new InvalidArgumentException($refusal);
		}

		return $shape;
	}//end normaliseField()

	/**
	 * A submitted field in its stored shape: key and label trimmed, a missing
	 * or null value read as empty, and required only when it is true.
	 *
	 * @param array<mixed> $field The submitted field
	 *
	 * @return array{key: string, label: string, kind: string, required: bool}
	 */
	private function fieldShape(array $field): array {
		$field += ['key' => '', 'label' => '', 'kind' => '', 'required' => false];

		return [
			'key'      => trim((string) $field['key']),
			'label'    => trim((string) $field['label']),
			'kind'     => (string) $field['kind'],
			'required' => $field['required'] === true,
		];
	}//end fieldShape()

	/**
	 * Why a field definition is refused, or null when it is valid. The checks
	 * run in order: the key's form, the label's length, a label that names a
	 * built-in member, and the kind.
	 *
	 * @param array{key: string, label: string, kind: string, required: bool} $field The field in its stored shape
	 *
	 * @return string|null The refusal message.
	 *
	 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
	 */
	private function fieldRefusal(array $field): ?string {
		return match (true) {
			preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $field['key']) !== 1 => 'A field key must be lowercase letters, digits, dashes or underscores',
			$field['label'] === '' || mb_strlen($field['label']) > 128 => 'A field label is required and at most 128 characters',
			in_array(mb_strtolower($field['label']), self::RESERVED_LABELS, true) === true => "A field cannot be called '{$field['label']}'",
			in_array($field['kind'], self::FIELD_KINDS, true) === false => "Unknown field kind '{$field['kind']}'",
			default => null,
		};
	}//end fieldRefusal()

	/**
	 * Delete a custom SecretType, reassigning its secrets to the login type.
	 *
	 * @param string $id The type ID
	 * @param string $userId The requesting Nextcloud user ID
	 * @param bool $isAdmin Whether the requester is an administrator
	 *
	 * @return void
	 *
	 * @throws NotFoundException When no type has this id
	 * @throws ForbiddenException When the type is a system type or not owned
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
	 */
	public function deleteType(string $id, string $userId, bool $isAdmin): void {
		$type = $this->loadManageable(id: $id, userId: $userId, isAdmin: $isAdmin);

		$loginTypeId = $this->getSystemLoginType()->getId();
		$this->secretMapper->reassignType($id, $loginTypeId);

		$this->mapper->delete($type);
		$this->logger->info("Keepiq: secret type {$id} deleted by {$userId} (secrets reassigned to login)");
	}//end deleteType()

	/**
	 * Load a type and verify the requester is allowed to manage it. System
	 * types are never manageable; user types require ownership; global types
	 * require admin.
	 *
	 * @param string $id The type ID
	 * @param string $userId The requesting Nextcloud user ID
	 * @param bool $isAdmin Whether the requester is an administrator
	 *
	 * @return SecretType
	 *
	 * @throws NotFoundException When no type has this id
	 * @throws ForbiddenException When the requester may not manage the type
	 */
	private function loadManageable(string $id, string $userId, bool $isAdmin): SecretType {
		$type = $this->findType(id: $id);
		match ($type->getScope()) {
			'system' => throw new ForbiddenException(message: 'System secret types cannot be modified or deleted'),
			'user' => $this->assertOwnedBy(type: $type, userId: $userId),
			'global' => $this->assertAdmin(isAdmin: $isAdmin),
			default => null,
		};

		return $type;
	}//end loadManageable()

	/**
	 * Load a type by its id.
	 *
	 * @param string $id The type ID
	 *
	 * @return SecretType
	 *
	 * @throws NotFoundException When no type has this id
	 */
	private function findType(string $id): SecretType {
		try {
			return $this->mapper->findById($id);
		} catch (DoesNotExistException) {
			// An unknown id is a 404, not a refusal: the client can tell "gone" from "not yours".
			throw new NotFoundException(message: 'Secret type not found');
		}
	}//end findType()

	/**
	 * Refuse a user type that belongs to someone else.
	 *
	 * @param SecretType $type   The user type
	 * @param string     $userId The requesting Nextcloud user ID
	 *
	 * @return void
	 *
	 * @throws ForbiddenException When another user owns the type
	 */
	private function assertOwnedBy(SecretType $type, string $userId): void {
		if ($type->getOwnerId() !== $userId) {
			throw new ForbiddenException(message: 'This secret type belongs to another user');
		}
	}//end assertOwnedBy()

	/**
	 * Refuse a global type to a requester who is not an administrator.
	 *
	 * @param bool $isAdmin Whether the requester is an administrator
	 *
	 * @return void
	 *
	 * @throws ForbiddenException When the requester is not an administrator
	 */
	private function assertAdmin(bool $isAdmin): void {
		if ($isAdmin === false) {
			throw new ForbiddenException(message: 'Only administrators can manage global types');
		}
	}//end assertAdmin()
}//end class
