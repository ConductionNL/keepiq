<?php

/**
 * Unit tests for MigrationController.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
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

namespace OCA\Keepiq\Tests\Unit\Controller;

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Controller\MigrationController;
use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Exception\FieldsNotReencryptedException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\MigrationAbortRefusedException;
use OCA\Keepiq\Exception\MigrationIncompleteException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\EmergencyEnvelopeInvalidationService;
use OCA\Keepiq\Service\EncryptionSuiteService;
use OCA\Keepiq\Service\EnvelopeCarry;
use OCA\Keepiq\Service\MigrationRecordRef;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\MigrationWorkService;
use OCA\Keepiq\Service\ResealedFields;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for MigrationController.
 */
#[AllowMockObjectsWithoutExpectations]
class MigrationControllerTest extends TestCase {

	private MigrationController $controller;

	private MigrationService&MockObject $migrationService;

	private MigrationWorkService&MockObject $workService;

	private EncryptionSuiteService&Stub $suiteService;

	private EmergencyEnvelopeInvalidationService&MockObject $envelopeService;

	private IUserSession&Stub $userSession;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$request = $this->createStub(IRequest::class);
		$this->migrationService = $this->createMock(MigrationService::class);
		$this->workService = $this->createMock(MigrationWorkService::class);
		$this->suiteService = $this->createStub(EncryptionSuiteService::class);
		$this->envelopeService = $this->createMock(EmergencyEnvelopeInvalidationService::class);
		$this->userSession = $this->createStub(IUserSession::class);

		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('testuser');
		$this->userSession->method('getUser')->willReturn($user);

		// Named arguments: the constructor gained the work service between
		// migrationService and suiteService, and positional wiring would slot
		// a suite-service mock into the work-service parameter.
		$this->controller = new MigrationController(
			request: $request,
			migrationService: $this->migrationService,
			workService: $this->workService,
			suiteService: $this->suiteService,
			envelopeService: $this->envelopeService,
			userSession: $this->userSession,
		);
	}//end setUp()

	/**
	 * Test getStatus returns migration when in progress.
	 *
	 * @return void
	 */
	public function testGetStatusReturnsMigration(): void {
		$migration = new SuiteMigration();
		$migration->setId('migr-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('in_progress');

		$this->migrationService->method('getInProgressMigration')
			->willReturnMap([['user', 'testuser', $migration]]);

		$response = $this->controller->getStatus();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('migr-1', $response->getData()['id']);
		$this->assertSame('in_progress', $response->getData()['status']);
	}//end testGetStatusReturnsMigration()

	/**
	 * Test getStatus returns 'none' when no migration in progress.
	 *
	 * @return void
	 */
	public function testGetStatusReturnsNoneWhenNoMigration(): void {
		$this->migrationService->method('getInProgressMigration')
			->willThrowException(new DoesNotExistException('No migration'));

		$response = $this->controller->getStatus();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('none', $response->getData()['status']);
	}//end testGetStatusReturnsNoneWhenNoMigration()

	/**
	 * Build an EncryptionSuite owned by 'testuser' for ownership-check stubs.
	 *
	 * @return EncryptionSuite
	 */
	private function makeOwnedSuite(): EncryptionSuite {
		$suite = new EncryptionSuite();
		$suite->setOwnerType('user');
		$suite->setOwnerId('testuser');
		return $suite;
	}//end makeOwnedSuite()

	/**
	 * Build a SuiteMigration with the given id and old suite reference.
	 *
	 * @param string $id Migration id
	 * @param string $oldSuiteId Id of the old suite
	 *
	 * @return SuiteMigration
	 */
	private function makeMigration(
		string $id,
		string $oldSuiteId = 'suite-1',
		string $status = 'in_progress',
	): SuiteMigration {
		$migration = new SuiteMigration();
		$migration->setId($id);
		$migration->setOldSuiteId($oldSuiteId);
		$migration->setNewSuiteId('suite-2');
		$migration->setStatus($status);
		return $migration;
	}//end makeMigration()

	/**
	 * Stub an in-progress migration owned by 'testuser'.
	 *
	 * @param string $status The migration status
	 *
	 * @return void
	 */
	private function arrangeOwnMigration(string $status = 'in_progress'): void {
		$this->migrationService->method('getMigration')
			->willReturn($this->makeMigration('migr-1', status: $status));
		$this->suiteService->method('getSuite')->willReturn($this->makeOwnedSuite());
	}//end arrangeOwnMigration()

	/**
	 * Stub a migration whose old suite belongs to somebody else.
	 *
	 * The nil UUID stands in for the foreign owner so the fixture can never be
	 * mistaken for a real account.
	 *
	 * @return void
	 */
	private function arrangeForeignMigration(): void {
		$foreign = new EncryptionSuite();
		$foreign->setOwnerType('user');
		$foreign->setOwnerId('00000000-0000-0000-0000-000000000000');

		$this->migrationService->method('getMigration')->willReturn($this->makeMigration('migr-1'));
		$this->suiteService->method('getSuite')->willReturn($foreign);
	}//end arrangeForeignMigration()

	/**
	 * Test complete delegates and returns migration.
	 *
	 * @return void
	 */
	public function testCompleteReturnsMigration(): void {
		$pending = $this->makeMigration('migr-1');
		$this->migrationService->method('getMigration')
			->willReturnMap([['migr-1', $pending]]);

		$this->suiteService->method('getSuite')
			->willReturnMap([['suite-1', $this->makeOwnedSuite()]]);

		$completed = new SuiteMigration();
		$completed->setId('migr-1');
		$completed->setStatus('completed');

		// completeMigration returns the serialized migration plus the count of
		// version rows dropped for falling outside the re-encryption window.
		$this->migrationService->method('completeMigration')
			->willReturnMap([['migr-1', false, $completed->jsonSerialize() + ['droppedVersions' => 0]]]);

		$response = $this->controller->complete('migr-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('completed', $response->getData()['status']);
		$this->assertSame(0, $response->getData()['droppedVersions']);
	}//end testCompleteReturnsMigration()

	/**
	 * Test complete with errors.
	 *
	 * @return void
	 */
	public function testCompleteWithErrors(): void {
		$pending = $this->makeMigration('migr-1');
		$this->migrationService->method('getMigration')
			->willReturnMap([['migr-1', $pending]]);

		$this->suiteService->method('getSuite')
			->willReturnMap([['suite-1', $this->makeOwnedSuite()]]);

		$completed = new SuiteMigration();
		$completed->setId('migr-1');
		$completed->setStatus('completed_with_errors');

		$this->migrationService->method('completeMigration')
			->willReturnMap([['migr-1', true, $completed->jsonSerialize() + ['droppedVersions' => 3]]]);

		$response = $this->controller->complete('migr-1', true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('completed_with_errors', $response->getData()['status']);
	}//end testCompleteWithErrors()

	/**
	 * Abort delegates and returns the terminal result.
	 *
	 * @return void
	 */
	public function testAbortReturnsResult(): void {
		$this->arrangeOwnMigration();

		$aborted = new SuiteMigration();
		$aborted->setId('migr-1');
		$aborted->setStatus('aborted');
		// The acting user is threaded through for the audit record (keepiq#859).
		$this->migrationService->method('abortMigration')
			->willReturnMap([['migr-1', 'testuser', $aborted->jsonSerialize() + ['aborted' => true]]]);

		$response = $this->controller->abort('migr-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($response->getData()['aborted']);
		$this->assertSame('aborted', $response->getData()['status']);
	}//end testAbortReturnsResult()

	/**
	 * Abort after a record has moved is a 409 that reports the committed count
	 * and points at resuming, not a generic fault.
	 *
	 * @return void
	 */
	public function testAbortRefusedReturns409WithCommittedCount(): void {
		$this->arrangeOwnMigration();

		$this->migrationService->expects($this->once())->method('abortMigration')
			->willThrowException((new MigrationAbortRefusedException('records moved'))->withCommitted(2));

		$response = $this->controller->abort('migr-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('migration_abort_refused', $response->getData()['error']);
		$this->assertSame(2, $response->getData()['committed']);
	}//end testAbortRefusedReturns409WithCommittedCount()

	/**
	 * Abort refuses another user's migration and never reaches the service.
	 *
	 * @return void
	 */
	public function testAbortForbiddenForAnotherUsersMigration(): void {
		$this->arrangeForeignMigration();
		$this->migrationService->expects($this->never())->method('abortMigration');

		$response = $this->controller->abort('migr-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testAbortForbiddenForAnotherUsersMigration()

	/**
	 * A missing migration is 404 on complete, as on every sibling endpoint.
	 *
	 * It used to fall through to the generic arm and return 400, while getWork
	 * and all three re-encryption endpoints returned 404 for the same
	 * condition — so a client could not tell "no such migration" from
	 * "malformed request" on the one endpoint where that matters most.
	 *
	 * @return void
	 */
	public function testCompleteReturns404WhenTheMigrationIsMissing(): void {
		$this->migrationService->method('getMigration')
			->willThrowException(new DoesNotExistException('Migration not found'));

		$response = $this->controller->complete('nonexistent');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testCompleteReturns404WhenTheMigrationIsMissing()

	/**
	 * A 409 carries the authoritative acknowledgement number.
	 *
	 * The client must echo `requiredAcknowledgement` back rather than counting
	 * its own failure list: the two count different things (one entry per
	 * failed record per pass, versus distinct records currently failed), and
	 * because the server compared with a strict `===`, every acknowledgement
	 * derived from the client's list was refused — leaving the vault
	 * write-locked with no reachable way out.
	 *
	 * @return void
	 */
	public function testCompleteReturnsTheRequiredAcknowledgementOn409(): void {
		$this->arrangeOwnMigration();
		$this->migrationService->expects($this->once())->method('completeMigration')
			->willThrowException(
				(new MigrationIncompleteException(message: '3 record(s) could not be decrypted'))
					->withRequiredAcknowledgement(3)
			);

		$response = $this->controller->complete('migr-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('migration_incomplete', $response->getData()['error']);
		$this->assertSame(3, $response->getData()['requiredAcknowledgement']);
	}//end testCompleteReturnsTheRequiredAcknowledgementOn409()

	/**
	 * Test an incomplete migration is refused with a distinct 409.
	 *
	 * The client must be able to tell "work remains, resume it" apart from a
	 * generic fault, and must not treat it as rotation having finished.
	 *
	 * @return void
	 */
	public function testCompleteReturns409WhenMigrationIncomplete(): void {
		$this->arrangeOwnMigration();
		$this->migrationService->method('completeMigration')
			->willThrowException(new MigrationIncompleteException('3 record(s) still on the old key'));

		$response = $this->controller->complete('migr-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('migration_incomplete', $response->getData()['error']);
	}//end testCompleteReturns409WhenMigrationIncomplete()

	/**
	 * Test the work list is returned for the migration's owner.
	 *
	 * @return void
	 */
	public function testGetWorkReturnsOutstandingWork(): void {
		$this->arrangeOwnMigration();
		$this->workService->method('listWork')->willReturn(
			[
				'secrets' => ['records' => [['id' => 'secret-1', 'key' => 'CIPHERTEXT']], 'remaining' => 1],
				'totalRemaining' => 1,
			]
		);

		$response = $this->controller->getWork('migr-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['totalRemaining']);
	}//end testGetWorkReturnsOutstandingWork()

	/**
	 * Test the work list is refused for somebody else's migration.
	 *
	 * @return void
	 */
	public function testGetWorkRefusesForeignMigration(): void {
		$this->arrangeForeignMigration();
		$this->workService->expects($this->never())->method('listWork');

		$response = $this->controller->getWork('migr-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testGetWorkRefusesForeignMigration()

	/**
	 * Test each re-encryption endpoint refuses somebody else's migration.
	 *
	 * A migration id must not be a cross-user handle onto these write paths.
	 *
	 * @return void
	 */
	public function testReEncryptEndpointsRefuseForeignMigration(): void {
		$this->arrangeForeignMigration();

		$this->workService->expects($this->never())->method('commitResealedSecret');
		$this->workService->expects($this->never())->method('commitResealedVersion');
		$this->workService->expects($this->never())->method('commitAttachmentGrant');

		$responses = [
			$this->controller->reEncryptSecret('migr-1', 'secret-1', key: 'NEW'),
			$this->controller->reEncryptVersion('migr-1', 'version-1', key: 'NEW'),
			$this->controller->reEncryptAttachmentGrant('migr-1', 'grant-1', wrappedFileKey: 'NEW'),
		];

		foreach ($responses as $response) {
			$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		}
	}//end testReEncryptEndpointsRefuseForeignMigration()

	/**
	 * Test a per-object guard rejection is surfaced as 403.
	 *
	 * @return void
	 */
	public function testReEncryptSecretSurfacesGuardRejection(): void {
		$this->arrangeOwnMigration();
		$this->workService->method('commitResealedSecret')
			->willThrowException(new ForbiddenException('Secret is not bound to this migration\'s old suite'));

		$response = $this->controller->reEncryptSecret('migr-1', 'secret-1', key: 'NEW');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testReEncryptSecretSurfacesGuardRejection()

	/**
	 * Test a terminated migration accepts no further re-encryptions.
	 *
	 * @return void
	 */
	public function testReEncryptRefusedOnceMigrationIsTerminal(): void {
		$this->arrangeOwnMigration(status: 'completed');
		$this->workService->expects($this->never())->method('commitResealedSecret');

		$response = $this->controller->reEncryptSecret('migr-1', 'secret-1', key: 'NEW');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}//end testReEncryptRefusedOnceMigrationIsTerminal()

	/**
	 * Test a commit without ciphertext is refused rather than writing an empty
	 * value.
	 *
	 * @return void
	 */
	public function testReEncryptSecretRequiresCiphertext(): void {
		$this->arrangeOwnMigration();
		$this->workService->expects($this->never())->method('commitResealedSecret');

		$response = $this->controller->reEncryptSecret('migr-1', 'secret-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testReEncryptSecretRequiresCiphertext()

	/**
	 * Test a committed secret's response carries no value, only identifiers.
	 *
	 * @return void
	 */
	public function testReEncryptSecretResponseCarriesNoValue(): void {
		$this->arrangeOwnMigration();

		$secret = new Secret();
		$secret->setId('secret-1');
		$secret->setEncryptionSuiteId('suite-2');
		$secret->setKey('NEW-KEY-CIPHERTEXT');
		$secret->setPossiblyCompromisedAt(new DateTime());

		$this->workService->method('commitResealedSecret')->willReturn($secret);

		$response = $this->controller->reEncryptSecret('migr-1', 'secret-1', key: 'NEW-KEY-CIPHERTEXT');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		// Confirmation only: the id, where the row now points, and the flag.
		// No blob is echoed back, so there is nothing here that could ever be a
		// decrypted value.
		$this->assertSame(['id', 'encryptionSuiteId', 'possiblyCompromisedAt'], array_keys($data));
		$this->assertSame('suite-2', $data['encryptionSuiteId']);
		$this->assertNotNull($data['possiblyCompromisedAt']);
	}//end testReEncryptSecretResponseCarriesNoValue()

	/**
	 * Test a reported failure is recorded against the owning secret.
	 *
	 * @return void
	 */
	public function testReEncryptRecordsReportedFailure(): void {
		$this->arrangeOwnMigration();

		$this->workService->expects($this->once())
			->method('recordFailure')
			->with(
				$this->callback(static fn (MigrationRecordRef $record): bool => $record->ownerId === 'testuser' && $record->recordId === 'version-1'),
				'versions',
				'Re-encrypted key did not decrypt back to the original value'
			)
			->willReturn('secret-1');

		// A reported failure must not also commit anything.
		$this->workService->expects($this->never())->method('commitResealedVersion');

		$response = $this->controller->reEncryptVersion(
			'migr-1',
			'version-1',
			error: 'Re-encrypted key did not decrypt back to the original value'
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($response->getData()['recorded']);
		$this->assertSame('secret-1', $response->getData()['secretId']);
	}//end testReEncryptRecordsReportedFailure()

	/**
	 * Test a missing record is reported as 404 rather than 403.
	 *
	 * @return void
	 */
	public function testReEncryptGrantReportsMissingRecord(): void {
		$this->arrangeOwnMigration();
		$this->workService->method('commitAttachmentGrant')
			->willThrowException(new NotFoundException('Attachment grant not found'));

		$response = $this->controller->reEncryptAttachmentGrant(
			'migr-1',
			'grant-1',
			wrappedFileKey: 'NEW'
		);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testReEncryptGrantReportsMissingRecord()

	/**
	 * Test the TOTP and passkeys ciphertexts reach the secret and version commits.
	 *
	 * @return void
	 */
	public function testReEncryptPassesTotpAndPasskeysThrough(): void {
		$this->arrangeOwnMigration();

		$secret = new Secret();
		$secret->setId('secret-1');
		$secret->setEncryptionSuiteId('suite-2');

		$version = new SecretVersion();
		$version->setId('version-1');
		$version->setSecretId('secret-1');
		$version->setEncryptionSuiteId('suite-2');

		$this->workService->expects($this->once())
			->method('commitResealedSecret')
			->with(...$this->resealedCall('testuser', 'secret-1', 'NEW-KEY', null, null, 'NEW-TOTP', 'NEW-PASSKEYS'))
			->willReturn($secret);
		$this->workService->expects($this->once())
			->method('commitResealedVersion')
			->with(...$this->resealedCall('testuser', 'version-1', 'NEW-KEY', null, null, 'NEW-TOTP', 'NEW-PASSKEYS'))
			->willReturn($version);

		$secretResponse = $this->controller->reEncryptSecret(
			'migr-1',
			'secret-1',
			key: 'NEW-KEY',
			totp: 'NEW-TOTP',
			passkeys: 'NEW-PASSKEYS'
		);
		$versionResponse = $this->controller->reEncryptVersion(
			'migr-1',
			'version-1',
			key: 'NEW-KEY',
			totp: 'NEW-TOTP',
			passkeys: 'NEW-PASSKEYS'
		);

		$this->assertSame(Http::STATUS_OK, $secretResponse->getStatus());
		$this->assertSame(Http::STATUS_OK, $versionResponse->getStatus());
	}//end testReEncryptPassesTotpAndPasskeysThrough()

	/**
	 * Test an omitted stored field is surfaced as a coded 409 naming the fields.
	 *
	 * @return void
	 */
	public function testReEncryptMapsFieldsNotReencryptedTo409(): void {
		$this->arrangeOwnMigration();
		$this->workService->expects($this->once())->method('commitResealedVersion')->willThrowException(
			(new FieldsNotReencryptedException('Stored value fields were not re-encrypted: totp'))->withFields(['totp'])
		);

		$response = $this->controller->reEncryptVersion('migr-1', 'version-1', key: 'NEW');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('fields_not_reencrypted', $data['error']);
		$this->assertSame(['totp'], $data['fields']);
	}//end testReEncryptMapsFieldsNotReencryptedTo409()

	/**
	 * A re-point delegates to the envelope service with the migration's owner and
	 * suite ids resolved from the guarded migration, and echoes the result.
	 *
	 * @return void
	 */
	public function testReEnvelopeEmergencyContactSucceeds(): void {
		$this->arrangeOwnMigration();

		$repointed = new EmergencyContact();
		$repointed->setId('rel-1');
		$repointed->setGrantorSuiteId('suite-2');
		$repointed->setState(EmergencyContact::STATE_GRANTED);

		$this->envelopeService->expects($this->once())
			->method('reEnvelopeForRotation')
			->with(new EnvelopeCarry(ownerId: 'testuser', oldSuiteId: 'suite-1', newSuiteId: 'suite-2', contactId: 'rel-1', recoveryEnvelope: 'ENV', sealedSuiteId: 'grantee-suite'))
			->willReturn($repointed);

		$response = $this->controller->reEnvelopeEmergencyContact(
			'migr-1',
			'rel-1',
			recoveryEnvelope: 'ENV',
			granteeSuiteId: 'grantee-suite'
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('rel-1', $response->getData()['id']);
		$this->assertSame('suite-2', $response->getData()['grantorSuiteId']);
		$this->assertSame(EmergencyContact::STATE_GRANTED, $response->getData()['state']);
	}//end testReEnvelopeEmergencyContactSucceeds()

	/**
	 * A re-point missing the envelope or grantee suite is a 400 and never reaches
	 * the service.
	 *
	 * @return void
	 */
	public function testReEnvelopeEmergencyContactRequiresEnvelopeAndSuite(): void {
		$this->envelopeService->expects($this->never())->method('reEnvelopeForRotation');

		$response = $this->controller->reEnvelopeEmergencyContact('migr-1', 'rel-1', recoveryEnvelope: 'ENV');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testReEnvelopeEmergencyContactRequiresEnvelopeAndSuite()

	/**
	 * A re-point against a terminated migration is a 409 and never reaches the
	 * service — the completion sweep has already run.
	 *
	 * @return void
	 */
	public function testReEnvelopeEmergencyContactRefusesTerminatedMigration(): void {
		$this->arrangeOwnMigration(status: 'completed');
		$this->envelopeService->expects($this->never())->method('reEnvelopeForRotation');

		$response = $this->controller->reEnvelopeEmergencyContact(
			'migr-1',
			'rel-1',
			recoveryEnvelope: 'ENV',
			granteeSuiteId: 'grantee-suite'
		);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}//end testReEnvelopeEmergencyContactRefusesTerminatedMigration()

	/**
	 * A foreign contact surfaces as 403.
	 *
	 * @return void
	 */
	public function testReEnvelopeEmergencyContactMapsForbiddenTo403(): void {
		$this->arrangeOwnMigration();
		$this->envelopeService->method('reEnvelopeForRotation')
			->willThrowException(new ForbiddenException('Emergency contact does not belong to you'));

		$response = $this->controller->reEnvelopeEmergencyContact(
			'migr-1',
			'rel-1',
			recoveryEnvelope: 'ENV',
			granteeSuiteId: 'grantee-suite'
		);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testReEnvelopeEmergencyContactMapsForbiddenTo403()

	/**
	 * A missing contact surfaces as 404.
	 *
	 * @return void
	 */
	public function testReEnvelopeEmergencyContactMapsNotFoundTo404(): void {
		$this->arrangeOwnMigration();
		$this->envelopeService->method('reEnvelopeForRotation')
			->willThrowException(new NotFoundException('Emergency contact not found'));

		$response = $this->controller->reEnvelopeEmergencyContact(
			'migr-1',
			'rel-1',
			recoveryEnvelope: 'ENV',
			granteeSuiteId: 'grantee-suite'
		);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testReEnvelopeEmergencyContactMapsNotFoundTo404()

	/**
	 * A malformed or misaddressed envelope surfaces as 400.
	 *
	 * @return void
	 */
	public function testReEnvelopeEmergencyContactMapsInvalidArgumentTo400(): void {
		$this->arrangeOwnMigration();
		$this->envelopeService->method('reEnvelopeForRotation')
			->willThrowException(new InvalidArgumentException('Recovery envelope is not valid JSON'));

		$response = $this->controller->reEnvelopeEmergencyContact(
			'migr-1',
			'rel-1',
			recoveryEnvelope: 'ENV',
			granteeSuiteId: 'grantee-suite'
		);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testReEnvelopeEmergencyContactMapsInvalidArgumentTo400()

	/**
	 * Without a user every migration endpoint answers 401 and asks no service.
	 *
	 * @return void
	 */
	public function testWithoutAUserTheEndpointsAnswer401(): void {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$this->migrationService->expects($this->never())->method($this->anything());
		$controller = new MigrationController(
			request: $this->createStub(IRequest::class),
			migrationService: $this->migrationService,
			workService: $this->workService,
			suiteService: $this->suiteService,
			envelopeService: $this->envelopeService,
			userSession: $session,
		);

		$responses = [
			$controller->getStatus(),
			$controller->complete('migr-1'),
			$controller->abort('migr-1'),
			$controller->reEnvelopeEmergencyContact('migr-1', 'contact-1'),
		];

		foreach ($responses as $response) {
			$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
			$this->assertSame(['message' => 'Unauthorized'], $response->getData());
		}
	}//end testWithoutAUserTheEndpointsAnswer401()

	/**
	 * Completing another user's migration answers 403 and completes nothing.
	 *
	 * @return void
	 */
	public function testCompleteForbiddenForAnotherUsersMigration(): void {
		$this->arrangeForeignMigration();
		$this->migrationService->expects($this->never())->method('completeMigration');

		$response = $this->controller->complete('migr-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['message' => 'Forbidden: migration does not belong to you'], $response->getData());
	}//end testCompleteForbiddenForAnotherUsersMigration()

	/**
	 * Any other failure on complete answers 400.
	 *
	 * @return void
	 */
	public function testCompleteMapsAnyOtherFailureTo400(): void {
		$this->arrangeOwnMigration();
		$this->migrationService->method('completeMigration')->willThrowException(new RuntimeException('Bad acknowledgement'));

		$response = $this->controller->complete('migr-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testCompleteMapsAnyOtherFailureTo400()

	/**
	 * Aborting a missing migration answers 404; any other failure 400, with its message.
	 *
	 * @return void
	 */
	public function testAbortMapsMissingTo404AndOtherFailuresTo400(): void {
		$this->migrationService->method('getMigration')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('gone')),
			$this->makeMigration('migr-1')
		);
		$this->suiteService->method('getSuite')->willReturn($this->makeOwnedSuite());
		$this->migrationService->method('abortMigration')->willThrowException(new RuntimeException('Abort failed'));

		$missing = $this->controller->abort('migr-1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $missing->getStatus());
		$this->assertSame(['message' => 'Migration not found'], $missing->getData());

		$failed = $this->controller->abort('migr-1');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $failed->getStatus());
		$this->assertSame(['message' => 'Abort failed'], $failed->getData());
	}//end testAbortMapsMissingTo404AndOtherFailuresTo400()

	/**
	 * A work list the service refuses answers 404 or 403 by the refusal.
	 *
	 * @return void
	 */
	public function testGetWorkMapsTheServiceRefusals(): void {
		$this->arrangeOwnMigration();
		$this->workService->method('listWork')->willReturnOnConsecutiveCalls(
			$this->throwException(new NotFoundException(message: 'No such record')),
			$this->throwException(new ForbiddenException(message: 'Not yours'))
		);

		$missing = $this->controller->getWork('migr-1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $missing->getStatus());
		$this->assertSame(['message' => 'No such record'], $missing->getData());

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->getWork('migr-1')->getStatus());
	}//end testGetWorkMapsTheServiceRefusals()
	/**
	 * Matchers for a commitResealed* call: the record (migration, owner, id)
	 * and the re-encrypted fields.
	 *
	 * @param string      $ownerId          The acting user
	 * @param string      $recordId         The secret or version id
	 * @param string      $key              The key ciphertext
	 * @param string|null $login            The login ciphertext
	 * @param string|null $additionalFields The additional-fields ciphertext
	 * @param string|null $totp             The TOTP ciphertext
	 * @param string|null $passkeys         The passkeys ciphertext
	 *
	 * @return array{0: \PHPUnit\Framework\Constraint\Callback, 1: \PHPUnit\Framework\Constraint\Callback}
	 */
	private function resealedCall(
		string $ownerId,
		string $recordId,
		string $key,
		?string $login,
		?string $additionalFields,
		?string $totp,
		?string $passkeys,
	): array {
		return [
			$this->callback(
				fn (MigrationRecordRef $record): bool => $record->migration instanceof SuiteMigration
					&& $record->ownerId === $ownerId
					&& $record->recordId === $recordId
			),
			$this->callback(
				fn (ResealedFields $fields): bool => [$fields->key, $fields->login, $fields->additionalFields, $fields->totp, $fields->passkeys]
					=== [$key, $login, $additionalFields, $totp, $passkeys]
			),
		];
	}//end resealedCall()

}//end class
