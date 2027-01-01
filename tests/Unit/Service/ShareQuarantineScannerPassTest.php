<?php

/**
 * Unit tests for the share quarantine pass (GHSA-m5p9-6pw7-pf3g) on a scripted
 * query builder, so the pass, its signals, its audit and its report run
 * without a database. ShareQuarantineScannerTest covers the SQL itself
 * against a real database.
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

use Closure;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Service\AuditService;
use OCA\Keepiq\Service\ShareQuarantineScanner;
use OCA\Keepiq\Service\StoredDateTime;
use OCA\Keepiq\Service\SiemService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use OCA\Keepiq\Service\ShareQuarantineCandidateReader;

/**
 * The pass, the on-the-spot judgement and the quarantine audit.
 */
#[CoversClass(ShareQuarantineScanner::class)]
#[UsesClass(ShareQuarantineCandidateReader::class)]
#[UsesClass(StoredDateTime::class)]
#[UsesClass(ShareTarget::class)]
#[UsesClass(AuditEvent::class)]
#[UsesClass(AuditEventFactory::class)]
#[UsesClass(ConflictException::class)]
#[UsesClass(ShareScanPendingException::class)]
#[AllowMockObjectsWithoutExpectations]
final class ShareQuarantineScannerPassTest extends TestCase {

	/**
	 * @var array<string,string>
	 */
	private array $config = [];

	/**
	 * Every query the scanner ran, as [kind, named parameter values].
	 *
	 * @var list<array{0:string,1:list<mixed>}>
	 */
	private array $queries = [];

	/**
	 * @var list<string>
	 */
	private array $warnings = [];

	/**
	 * @var list<string>
	 */
	private array $errors = [];

	/**
	 * @var list<string>
	 */
	private array $infos = [];

	/**
	 * Answers each query: fn (string $kind, list<mixed> $params): list<array>|int.
	 *
	 * @var Closure
	 */
	private Closure $answer;

	/**
	 * @var IDBConnection&MockObject
	 */
	private $db;

	/**
	 * @var AuditService&MockObject
	 */
	private $audit;

	/**
	 * @var SiemService&MockObject
	 */
	private $siem;

	/**
	 * Set up an in-memory app config, a recording logger and a scripted database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->answer = fn (string $kind, array $params): array|int => ($kind === 'quarantine' ? 1 : []);
		$this->db = $this->createMock(IDBConnection::class);
		$this->db->method('getQueryBuilder')->willReturnCallback(fn (): IQueryBuilder => $this->queryBuilder());
		$this->audit = $this->createMock(AuditService::class);
		$this->siem = $this->createMock(SiemService::class);
	}//end setUp()

	/**
	 * The scanner under test.
	 *
	 * @param int $pageSize Candidate rows per query
	 *
	 * @return ShareQuarantineScanner
	 */
	private function scanner(int $pageSize = ShareQuarantineScanner::PAGE_SIZE): ShareQuarantineScanner {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string|\Stringable $message): void {
			$this->warnings[] = (string)$message;
		});
		$logger->method('error')->willReturnCallback(function (string|\Stringable $message): void {
			$this->errors[] = (string)$message;
		});
		$logger->method('info')->willReturnCallback(function (string|\Stringable $message): void {
			$this->infos[] = (string)$message;
		});

		return new ShareQuarantineScanner(
			db: $this->db,
			appConfig: $appConfig,
			logger: $logger,
			auditService: $this->audit,
			siem: $this->siem,
			pageSize: $pageSize,
		);
	}//end scanner()

	/**
	 * A query builder that records what it is asked and answers through $this->answer.
	 *
	 * @return IQueryBuilder
	 */
	private function queryBuilder(): IQueryBuilder {
		$state = new stdClass();
		$state->from = null;
		$state->alias = null;
		$state->update = false;
		$state->notNull = [];
		$state->params = [];

		$expr = $this->createStub(IExpressionBuilder::class);
		foreach (['eq', 'gt', 'lt', 'lte'] as $method) {
			$expr->method($method)->willReturnCallback(fn ($x, $y): string => $x.' '.$method.' '.$y);
		}

		$expr->method('isNull')->willReturnCallback(fn ($x): string => $x.' IS NULL');
		$expr->method('isNotNull')->willReturnCallback(function ($x) use ($state): string {
			$state->notNull[] = $x;
			return $x.' IS NOT NULL';
		});

		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'selectAlias', 'innerJoin', 'leftJoin', 'where', 'andWhere', 'orderBy', 'setMaxResults', 'set'] as $method) {
			$qb->method($method)->willReturnSelf();
		}

		$qb->method('expr')->willReturn($expr);
		$qb->method('from')->willReturnCallback(function ($table, $alias = null) use ($qb, $state) {
			$state->from = $table;
			$state->alias = $alias;
			return $qb;
		});
		$qb->method('update')->willReturnCallback(function ($table) use ($qb, $state) {
			$state->update = true;
			$state->from = $table;
			return $qb;
		});
		$qb->method('createNamedParameter')->willReturnCallback(function ($value) use ($state): string {
			$state->params[] = $value;
			return ':p'.count($state->params);
		});

		$kind = function () use ($state): string {
			if ($state->update === true) {
				return 'quarantine';
			}

			if ($state->from === 'keepiq_audit_log') {
				return 'sharedAudit';
			}

			if ($state->alias === 'st') {
				return 'candidate';
			}

			return (in_array('quarantined_at', $state->notNull, true) === true) ? 'isQuarantined' : 'sharedSource';
		};

		$qb->method('executeQuery')->willReturnCallback(function () use ($kind, $state): IResult {
			$this->queries[] = [$kind(), $state->params];
			$rows = ($this->answer)($kind(), $state->params);
			$result = $this->createMock(IResult::class);
			$result->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);
			return $result;
		});
		$qb->method('executeStatement')->willReturnCallback(function () use ($kind, $state): int {
			$this->queries[] = [$kind(), $state->params];
			return ($this->answer)($kind(), $state->params);
		});

		return $qb;
	}//end queryBuilder()

	/**
	 * A candidate row as the database returns it.
	 *
	 * @param string               $id     The row id
	 * @param array<string,mixed> $fields  Overrides
	 *
	 * @return array<string,mixed>
	 */
	private function candidate(string $id, array $fields = []): array {
		return array_merge(
			[
				'id' => $id,
				'source_secret_id' => 'src-'.$id,
				'target_user_id' => 'bob',
				'secret_id' => 'copy-'.$id,
				'created_by' => 'alice',
				'row_created_at' => '2026-09-01T10:00:10+00:00',
				'copy_created_at' => '2026-09-01T10:00:08+00:00',
				'created_entry_id' => null,
				'copy_use_only' => 0,
				'copy_access_expires_at' => '',
			],
			$fields
		);
	}//end candidate()

	/**
	 * The query kinds the scanner ran, in order.
	 *
	 * @return list<string>
	 */
	private function kinds(): array {
		return array_map(fn (array $query): string => $query[0], $this->queries);
	}//end kinds()

	/**
	 * Each signal quarantines with its own reason; a row no signal catches, an
	 * unreadable date and a row already quarantined elsewhere do not.
	 *
	 * @return void
	 */
	public function testAPassQuarantinesEachSignalAndRecordsCompletion(): void {
		$rows = [
			$this->candidate('a'),
			$this->candidate('b', ['created_entry_id' => 99, 'copy_use_only' => 1]),
			$this->candidate('c', ['copy_created_at' => '2026-09-01T09:00:10+00:00', 'copy_access_expires_at' => '2027-01-01T00:00:00+00:00']),
			$this->candidate('d'),
			$this->candidate('e', ['row_created_at' => 'not a date']),
			$this->candidate('f', ['created_entry_id' => 5]),
		];
		$updated = [];
		$this->answer = function (string $kind, array $params) use ($rows, &$updated): array|int {
			return match ($kind) {
				'candidate' => $rows,
				'sharedSource' => ($params[0] === 'copy-a' ? [['id' => 'x']] : []),
				'sharedAudit' => [],
				'quarantine' => ($updated[] = $params[2]) === 'f' ? 0 : 1,
				default => [],
			};
		};
		$events = [];
		$this->audit->method('record')->willReturnCallback(function (AuditEvent $event) use (&$events) {
			$events[] = $event;
			return $this->createStub(\OCA\Keepiq\Db\AuditEntry::class);
		});
		$this->siem->method('buildPayload')->willReturn(['p' => 1]);
		$this->siem->expects($this->exactly(3))->method('enqueue')->with(['p' => 1]);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->exactly(3))->method('warning');

		$this->assertTrue($this->scanner()->run($output));

		$this->assertSame(['a', 'b', 'c', 'f'], $updated);
		$this->assertSame(ShareQuarantineScanner::INITIAL_GENERATION, $this->config[ShareQuarantineScanner::COMPLETED_KEY]);
		$this->assertSame(['GHSA-m5p9-6pw7-pf3g: the share quarantine scan completed and quarantined 3 row(s)'], $this->infos);
		$this->assertCount(3, $this->warnings);
		$this->assertStringContainsString('row a ('.ShareQuarantineScanner::REASON_COPY_SHARED_BEFORE_ROW.'; the copy predates it by 2s)', $this->warnings[0]);
		$this->assertStringContainsString('(source src-a, target bob, secret_id copy-a, created by alice)', $this->warnings[0]);
		$this->assertStringEndsWith('created by alice)', $this->warnings[0]);
		$this->assertStringContainsString(ShareQuarantineScanner::REASON_COPY_CREATED_AS_SECRET, $this->warnings[1]);
		$this->assertStringEndsWith('; the copy is use-only', $this->warnings[1]);
		$this->assertStringContainsString(ShareQuarantineScanner::REASON_COPY_PREDATES_ROW, $this->warnings[2]);
		$this->assertStringContainsString('predates it by 3600s', $this->warnings[2]);
		$this->assertStringEndsWith('; the copy has its access end at 2027-01-01T00:00:00+00:00', $this->warnings[2]);

		$this->assertCount(3, $events);
		$this->assertSame(AuditEventTypes::SHARE_QUARANTINED, $events[1]->getEventType());
		$this->assertSame('share', $events[1]->getObjectType());
		$this->assertSame('b', $events[1]->getObjectId());
		$this->assertSame(
			[
				'sourceSecretId' => 'src-b',
				'recipientId' => 'bob',
				'copyId' => 'copy-b',
				'reason' => ShareQuarantineScanner::REASON_COPY_CREATED_AS_SECRET,
				'copyUseOnly' => true,
				'copyAccessEndsAt' => null,
			],
			$events[1]->getMetadata()
		);
		$this->assertSame('2027-01-01T00:00:00+00:00', $events[2]->getMetadata()['copyAccessEndsAt']);
		$this->assertFalse($events[2]->getMetadata()['copyUseOnly']);
	}//end testAPassQuarantinesEachSignalAndRecordsCompletion()

	/**
	 * A copy granted through register-batch before the row is caught by the audit log.
	 *
	 * @return void
	 */
	public function testAShareGrantedEntryBeforeTheRowQuarantines(): void {
		$this->answer = fn (string $kind, array $params): array|int => match ($kind) {
			'candidate' => [$this->candidate('a')],
			'sharedAudit' => ($params === ['secret', 'copy-a', AuditEventTypes::SHARE_GRANTED, $params[3]] ? [['id' => 1]] : []),
			'quarantine' => 1,
			default => [],
		};

		$this->assertTrue($this->scanner()->run());

		$this->assertSame(['candidate', 'sharedSource', 'sharedAudit', 'quarantine'], $this->kinds());
		$this->assertStringContainsString(ShareQuarantineScanner::REASON_COPY_SHARED_BEFORE_ROW, $this->warnings[0]);
		$this->assertSame('2026-09-01T10:00:10+00:00', $this->queries[2][1][3]->format(DATE_ATOM));
	}//end testAShareGrantedEntryBeforeTheRowQuarantines()

	/**
	 * The pass pages by row id until a page comes back short.
	 *
	 * @return void
	 */
	public function testThePassPagesByRowId(): void {
		$pages = [[$this->candidate('a'), $this->candidate('b')], [$this->candidate('c')]];
		$this->answer = function (string $kind, array $params) use (&$pages): array|int {
			return ($kind === 'candidate') ? array_shift($pages) : [];
		};

		$this->assertTrue($this->scanner(pageSize: 2)->run());

		$candidates = array_values(array_filter($this->queries, fn (array $query): bool => $query[0] === 'candidate'));
		$this->assertCount(2, $candidates);
		$this->assertSame(['secret', AuditEventTypes::SECRET_CREATED, ''], $candidates[0][1]);
		$this->assertSame(['secret', AuditEventTypes::SECRET_CREATED, 'b'], $candidates[1][1]);
		$this->assertSame(['GHSA-m5p9-6pw7-pf3g: the share quarantine scan completed and quarantined 0 row(s)'], $this->infos);
	}//end testThePassPagesByRowId()

	/**
	 * A pass the scan was reopened during does not record completion.
	 *
	 * @return void
	 */
	public function testAPassReopenedMidwayDoesNotCount(): void {
		$this->answer = function (string $kind): array|int {
			$this->config[ShareQuarantineScanner::GENERATION_KEY] = 'gen-2';
			return [];
		};

		$this->assertFalse($this->scanner()->run());

		$this->assertArrayNotHasKey(ShareQuarantineScanner::COMPLETED_KEY, $this->config);
		$this->assertSame(
			['GHSA-m5p9-6pw7-pf3g: the share quarantine scan was reopened during this pass, which therefore does not count as completed'],
			$this->warnings
		);
		$this->assertSame([], $this->infos);
	}//end testAPassReopenedMidwayDoesNotCount()

	/**
	 * A failing pass is logged, written to the output and left pending.
	 *
	 * @return void
	 */
	public function testAFailingPassStaysPending(): void {
		$this->answer = function (): array|int {
			throw new RuntimeException('disk full');
		};
		$message = 'GHSA-m5p9-6pw7-pf3g: the share quarantine scan failed and will run again from a background job: disk full';
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($message);

		$this->assertFalse($this->scanner()->run($output));

		$this->assertSame([$message], $this->errors);
		$this->assertArrayNotHasKey(ShareQuarantineScanner::COMPLETED_KEY, $this->config);
	}//end testAFailingPassStaysPending()

	/**
	 * An audit or SIEM failure is logged and the row stays quarantined.
	 *
	 * @return void
	 */
	public function testAFailingAuditIsLoggedAndTheRowStaysQuarantined(): void {
		$this->answer = fn (string $kind): array|int => match ($kind) {
			'candidate' => [$this->candidate('a', ['created_entry_id' => 1])],
			'quarantine' => 1,
			default => [],
		};
		$this->audit->method('record')->willThrowException(new RuntimeException('audit down'));
		$this->siem->expects($this->never())->method('enqueue');

		$this->assertTrue($this->scanner()->run());

		$this->assertSame(
			['GHSA-m5p9-6pw7-pf3g: the audit entry for quarantined keepiq_share_targets row a could not be recorded or forwarded: audit down'],
			$this->errors
		);
		$this->assertCount(1, $this->warnings);
		$this->assertSame(['GHSA-m5p9-6pw7-pf3g: the share quarantine scan completed and quarantined 1 row(s)'], $this->infos);
	}//end testAFailingAuditIsLoggedAndTheRowStaysQuarantined()

	/**
	 * Without a SIEM payload nothing is queued.
	 *
	 * @return void
	 */
	public function testNoPayloadQueuesNothing(): void {
		$this->answer = fn (string $kind): array|int => match ($kind) {
			'candidate' => [$this->candidate('a', ['created_entry_id' => 1])],
			'quarantine' => 1,
			default => [],
		};
		$this->audit->expects($this->once())->method('record');
		$this->siem->method('buildPayload')->willReturn(null);
		$this->siem->expects($this->never())->method('enqueue');

		$this->assertTrue($this->scanner()->run());
		$this->assertSame([], $this->errors);
	}//end testNoPayloadQueuesNothing()

	/**
	 * A row a signal catches on the spot is quarantined, committed and held back.
	 *
	 * @return void
	 */
	public function testARowCaughtOnTheSpotIsHeldBack(): void {
		$this->answer = fn (string $kind, array $params): array|int => match ($kind) {
			'candidate' => ($params[2] === '7' ? [$this->candidate('7', ['created_entry_id' => 1])] : []),
			'quarantine' => 1,
			'isQuarantined' => ($params === ['7'] ? [['id' => '7']] : []),
			default => [],
		};
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$row = new ShareTarget();
		$row->setId(7);
		$this->assertSame(ShareQuarantineScanner::HELD_QUARANTINED, $this->scanner()->heldBack($row));

		$this->assertSame(['candidate', 'sharedSource', 'sharedAudit', 'quarantine', 'isQuarantined'], $this->kinds());
		$this->assertCount(1, $this->warnings);
	}//end testARowCaughtOnTheSpotIsHeldBack()

	/**
	 * A row quarantined elsewhere since it was loaded is held back without judging it again.
	 *
	 * @return void
	 */
	public function testARowQuarantinedElsewhereIsRefused(): void {
		$this->answer = fn (string $kind): array|int => ($kind === 'isQuarantined' ? [['id' => '7']] : []);

		$row = new ShareTarget();
		$row->setId(7);

		try {
			$this->scanner()->assertNotHeldBack($row, 'revoked');
			$this->fail('expected a conflict');
		} catch (ConflictException $exception) {
			$this->assertSame(
				'This share is quarantined for an administrator to review and cannot be revoked; ask an administrator to release or drop it',
				$exception->getMessage()
			);
		}

		$this->assertSame(['candidate', 'isQuarantined'], $this->kinds());
	}//end testARowQuarantinedElsewhereIsRefused()

	/**
	 * A row neither caught nor quarantined goes through.
	 *
	 * @return void
	 */
	public function testAnInnocentRowGoesThrough(): void {
		$this->answer = fn (string $kind): array|int => ($kind === 'candidate' ? [$this->candidate('7')] : []);

		$row = new ShareTarget();
		$row->setId(7);
		$this->assertNull($this->scanner()->heldBack($row));
		$this->assertSame(['candidate', 'sharedSource', 'sharedAudit', 'isQuarantined'], $this->kinds());
	}//end testAnInnocentRowGoesThrough()
}//end class
