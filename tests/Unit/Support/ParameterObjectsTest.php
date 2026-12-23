<?php

/**
 * Unit tests for the parameter objects of the service and controller layer.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Support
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

namespace OCA\Keepiq\Tests\Unit\Support;

use DateTime;
use OCA\Keepiq\Controller\OwnedMigration;
use OCA\Keepiq\Controller\RecordOutcome;
use OCA\Keepiq\Controller\ReEncryptedFields;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\ApplicationSecretRequest;
use OCA\Keepiq\Service\DirectShareMint;
use OCA\Keepiq\Service\DirectShareRow;
use OCA\Keepiq\Service\EnvelopeCarry;
use OCA\Keepiq\Service\FolderStep;
use OCA\Keepiq\Service\RequestTarget;
use OCA\Keepiq\Service\ShareRestriction;
use PHPUnit\Framework\TestCase;

/**
 * The parameter objects carry exactly what they were given, under the names their callers read.
 *
 * @covers \OCA\Keepiq\Controller\OwnedMigration
 * @covers \OCA\Keepiq\Controller\ReEncryptedFields
 * @covers \OCA\Keepiq\Controller\RecordOutcome
 * @covers \OCA\Keepiq\Service\ApplicationSecretRequest
 * @covers \OCA\Keepiq\Service\DirectShareMint
 * @covers \OCA\Keepiq\Service\EnvelopeCarry
 * @covers \OCA\Keepiq\Service\FolderStep
 * @covers \OCA\Keepiq\Service\RequestTarget
 * @uses   \OCA\Keepiq\Service\DirectShareRow
 * @uses   \OCA\Keepiq\Service\ShareRestriction
 * @uses   \OCA\Keepiq\Db\Secret
 * @uses   \OCA\Keepiq\Db\SuiteMigration
 */
class ParameterObjectsTest extends TestCase {
	/**
	 * The app identity constants are the app id and the two compatibility versions.
	 *
	 * @return void
	 */
	public function testAppIdentity(): void {
		$this->assertSame('keepiq', AppIdentity::APP_ID);
		$this->assertSame('1.0.0', AppIdentity::PRE_STABLE_COMPAT_REMOVED_IN);
		$this->assertSame('0.3.12', AppIdentity::TOTP_PASSKEYS_FIELDS_SINCE);
	}//end testAppIdentity()

	/**
	 * A migration outcome carries the owned migration, the store, the record and the error.
	 *
	 * @return void
	 */
	public function testMigrationObjects(): void {
		$migration = new SuiteMigration();
		$owned = new OwnedMigration($migration, 'alice');
		$outcome = new RecordOutcome($owned, 'secrets', 'rec-1', 'decrypt failed');
		$fields = new ReEncryptedFields('k', 'l', null, 't', 'p');

		$this->assertSame($migration, $owned->migration);
		$this->assertSame('alice', $owned->userId);
		$this->assertSame($owned, $outcome->owned);
		$this->assertSame(['secrets', 'rec-1', 'decrypt failed'], [$outcome->store, $outcome->recordId, $outcome->error]);
		$this->assertSame(['k', 'l', null, 't', 'p'], [$fields->key, $fields->login, $fields->additionalFields, $fields->totp, $fields->passkeys]);
	}//end testMigrationObjects()

	/**
	 * An application request has optional name, folder and expiry that default to null.
	 *
	 * @return void
	 */
	public function testApplicationSecretRequest(): void {
		$bare = new ApplicationSecretRequest('app-1', ['password']);
		$this->assertSame(['app-1', ['password'], null, null, null], [$bare->applicationId, $bare->requestedFields, $bare->name, $bare->folderId, $bare->expiresAt]);

		$expires = new DateTime('2027-01-01');
		$full = new ApplicationSecretRequest('app-1', ['password', 'login'], 'Mail', 'f-1', $expires);
		$this->assertSame(['Mail', 'f-1', $expires], [$full->name, $full->folderId, $full->expiresAt]);
	}//end testApplicationSecretRequest()

	/**
	 * The share and folder objects carry their fields.
	 *
	 * @return void
	 */
	public function testShareAndFolderObjects(): void {
		$row = new DirectShareRow('alice', 's-1', 'bob', 'ek', []);
		$source = new Secret();
		$restriction = new ShareRestriction(true);
		$mint = new DirectShareMint($row, $source, $restriction);
		$this->assertSame([$row, $source, $restriction], [$mint->share, $mint->source, $mint->restriction]);

		$carry = new EnvelopeCarry('alice', 'old', 'new', 'c-1', 'env', 'sealed');
		$this->assertSame(
			['alice', 'old', 'new', 'c-1', 'env', 'sealed'],
			[$carry->ownerId, $carry->oldSuiteId, $carry->newSuiteId, $carry->contactId, $carry->recoveryEnvelope, $carry->sealedSuiteId]
		);

		$step = new FolderStep('Ops', null, 'Ops');
		$this->assertSame(['Ops', null, 'Ops'], [$step->name, $step->parentId, $step->path]);

		$target = new RequestTarget('app-1', 's-1', 'suite-2');
		$this->assertSame(['app-1', 's-1', 'suite-2'], [$target->applicationId, $target->secretId, $target->encryptionSuiteId]);
	}//end testShareAndFolderObjects()
}//end class
