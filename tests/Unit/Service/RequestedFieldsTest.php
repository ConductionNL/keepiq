<?php

/**
 * Keepiq RequestedFields Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/secret-requests/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\FieldSchemaShape;
use OCA\Keepiq\Service\RequestedFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The field names a secret request asks for, which can never name the schema member.
 */
#[CoversClass(RequestedFields::class)]
#[UsesClass(FieldSchemaShape::class)]
class RequestedFieldsTest extends TestCase {

	/**
	 * The names and schemas it was given are what it holds.
	 *
	 * @return void
	 */
	public function testItHoldsTheRequestedNamesAndTheirSchemas(): void {
		$schemas = ['api_key' => ['type' => 'string']];

		$fields = new RequestedFields(names: ['username', 'api_key'], schemas: $schemas);

		$this->assertSame(expected: ['username', 'api_key'], actual: $fields->names);
		$this->assertSame(expected: $schemas, actual: $fields->schemas);
	}//end testItHoldsTheRequestedNamesAndTheirSchemas()

	/**
	 * Without schemas the schemas are empty.
	 *
	 * @return void
	 */
	public function testSchemasDefaultToNone(): void {
		$fields = new RequestedFields(names: ['username']);

		$this->assertSame(expected: [], actual: $fields->schemas);
	}//end testSchemasDefaultToNone()

	/**
	 * No names is a valid request.
	 *
	 * @return void
	 */
	public function testAnEmptyRequestIsAllowed(): void {
		$fields = new RequestedFields(names: []);

		$this->assertSame(expected: [], actual: $fields->names);
	}//end testAnEmptyRequestIsAllowed()

	/**
	 * The member that holds the field schemas cannot be asked for as a field, and the refusal is a 400.
	 *
	 * @return void
	 */
	public function testTheSchemaMemberCannotBeRequested(): void {
		try {
			new RequestedFields(names: ['username', FieldSchemaShape::SCHEMA_MEMBER]);
			$this->fail(message: 'The schema member was accepted as a requested field.');
		} catch (InvalidArgumentException $e) {
			$this->assertSame(expected: 400, actual: $e->getCode());
			$this->assertSame(expected: FieldSchemaShape::SCHEMA_MEMBER . ' holds the field schemas and cannot be requested', actual: $e->getMessage());
		}
	}//end testTheSchemaMemberCannotBeRequested()

	/**
	 * A name that only resembles the schema member is an ordinary field.
	 *
	 * @return void
	 */
	public function testANameThatLooksLikeTheSchemaMemberIsAllowed(): void {
		$fields = new RequestedFields(names: ['schema', '@schemas']);

		$this->assertSame(expected: ['schema', '@schemas'], actual: $fields->names);
	}//end testANameThatLooksLikeTheSchemaMemberIsAllowed()
}//end class
