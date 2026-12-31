<?php

/**
 * BrokerMintMapper against a recording connection.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\BrokerMint;
use OCA\Keepiq\Db\BrokerMintMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * The mint record lookup by secret (none, or an ambiguous match, is null),
 * the delete by secret, and the entity's column types.
 */
#[CoversClass(BrokerMintMapper::class)]
#[CoversClass(BrokerMint::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class BrokerMintMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over the recording connection.
	 *
	 * @return BrokerMintMapper
	 */
	private function mapper(): BrokerMintMapper {
		return new BrokerMintMapper(db: $this->recordingConnection());
	}//end mapper()

	/**
	 * A secret's mint record hydrates with its typed columns.
	 *
	 * @return void
	 */
	public function testFindBySecretHydratesTheRecord(): void {
		$this->queueRows(rows: [[
			'id' => 'm1', 'secret_id' => 's1', 'organisation_id' => 'org1', 'consumer' => 'integriq',
			'created_at' => '2026-03-01 10:00:00',
		]]);

		$mint = $this->mapper()->findBySecret(secretId: 's1');

		$this->assertInstanceOf(expected: BrokerMint::class, actual: $mint);
		$this->assertSame(expected: 'm1', actual: $mint->getId());
		$this->assertSame(expected: 's1', actual: $mint->getSecretId());
		$this->assertSame(expected: 'org1', actual: $mint->getOrganisationId());
		$this->assertSame(expected: 'integriq', actual: $mint->getConsumer());
		$this->assertInstanceOf(expected: DateTime::class, actual: $mint->getCreatedAt());
		$this->assertSame(expected: ['select(*)', 'from(keepiq_broker_mints)', 'where(eq(secret_id, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 's1'], actual: $this->paramsOf(index: 0));
	}//end testFindBySecretHydratesTheRecord()

	/**
	 * No record, or more than one, is null.
	 *
	 * @return void
	 */
	public function testFindBySecretIsNullWhenAbsentOrAmbiguous(): void {
		$this->queueRows(rows: []);
		$this->queueRows(rows: [['id' => 'm1'], ['id' => 'm2']]);
		$mapper = $this->mapper();

		$this->assertNull(actual: $mapper->findBySecret(secretId: 'none'));
		$this->assertNull(actual: $mapper->findBySecret(secretId: 'twice'));
	}//end testFindBySecretIsNullWhenAbsentOrAmbiguous()

	/**
	 * Delete by secret returns the rows removed.
	 *
	 * @return void
	 */
	public function testDeleteBySecret(): void {
		$this->affected = [1];

		$this->assertSame(expected: 1, actual: $this->mapper()->deleteBySecret(secretId: 's1'));

		$this->assertSame(expected: ['delete(keepiq_broker_mints)', 'where(eq(secret_id, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 's1'], actual: $this->paramsOf(index: 0));
		$this->assertSame(expected: 'statement', actual: $this->ranOf(index: 0));
	}//end testDeleteBySecret()
}//end class
