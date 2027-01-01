<?php

/**
 * Unit tests for PendingAdditionalFields: the queue of encrypted field sets a request carries.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\PendingAdditionalFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The column keeps plain ciphertexts for old entries and objects for entries with schemas.
 */
#[CoversClass(PendingAdditionalFields::class)]
class PendingAdditionalFieldsTest extends TestCase {

	/**
	 * A missing, empty or garbled column is an empty queue that stores as null.
	 *
	 * @return void
	 */
	public function testEmptyAndGarbledColumnsAreEmpty(): void {
		foreach ([null, '', 'not json', '"a string"', '{}'] as $column) {
			$fields = new PendingAdditionalFields($column);

			$this->assertTrue($fields->isEmpty(), (string)$column);
			$this->assertNull($fields->toColumn());
			$this->assertSame([], $fields->ciphertexts());
		}
	}//end testEmptyAndGarbledColumnsAreEmpty()

	/**
	 * Old entries are plain ciphertext strings; they read back without schemas and store back as strings.
	 *
	 * @return void
	 */
	public function testLegacyStringEntriesRoundTrip(): void {
		$fields = new PendingAdditionalFields('["cipher-a","cipher-b"]');

		$this->assertSame(['cipher-a', 'cipher-b'], $fields->ciphertexts());
		$this->assertEquals([(object)[], (object)[]], $fields->schemas());
		$this->assertSame('["cipher-a","cipher-b"]', $fields->toColumn());
	}//end testLegacyStringEntriesRoundTrip()

	/**
	 * An entry with schemas stores as an object, one without stays a string.
	 *
	 * @return void
	 */
	public function testEntriesWithSchemasStoreAsObjects(): void {
		$fields = (new PendingAdditionalFields(null))
			->with('cipher-a', [])
			->with('cipher-b', ['username' => 'text']);

		$this->assertSame('["cipher-a",{"fields":"cipher-b","schemas":{"username":"text"}}]', $fields->toColumn());
		$this->assertSame(['cipher-a', 'cipher-b'], $fields->ciphertexts());
		$this->assertSame('text', $fields->schemas()[1]->username);
	}//end testEntriesWithSchemasStoreAsObjects()

	/**
	 * Entries that are neither a string nor an object with a string `fields` are dropped.
	 *
	 * @return void
	 */
	public function testMalformedEntriesAreDropped(): void {
		$fields = new PendingAdditionalFields('[{"fields":5},{"nofields":"x"},7,{"fields":"ok","schemas":{"a":"b"}},"plain"]');

		$this->assertSame(['ok', 'plain'], $fields->ciphertexts());
	}//end testMalformedEntriesAreDropped()

	/**
	 * Adding returns a new queue and leaves the original untouched.
	 *
	 * @return void
	 */
	public function testWithIsImmutable(): void {
		$original = new PendingAdditionalFields('["one"]');
		$added    = $original->with('two', []);

		$this->assertSame(['one'], $original->ciphertexts());
		$this->assertSame(['one', 'two'], $added->ciphertexts());
		$this->assertFalse($added->isEmpty());
	}//end testWithIsImmutable()

	/**
	 * Dropping the oldest entries keeps the newest, and dropping all of them empties the queue.
	 *
	 * @return void
	 */
	public function testWithoutOldestDropsFromTheFront(): void {
		$fields = new PendingAdditionalFields('["one","two","three"]');

		$this->assertSame(['two', 'three'], $fields->withoutOldest(1)->ciphertexts());
		$this->assertSame(['one', 'two', 'three'], $fields->ciphertexts());
		$this->assertTrue($fields->withoutOldest(3)->isEmpty());
		$this->assertNull($fields->withoutOldest(5)->toColumn());
	}//end testWithoutOldestDropsFromTheFront()
}//end class
