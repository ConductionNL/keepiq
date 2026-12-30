<?php

/**
 * Golden test for findById of the mappers of string-keyed tables.
 *
 * For every such mapper it records the query builder calls findById makes,
 * the entity it returns for one row and the error for none or two rows.
 * The connection, builder and result are recorders. Compared with
 * golden/find-by-string-id.json; KEEPIQ_RECORD_GOLDEN=1 rewrites that file.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Db\Attachment;
use OCA\Keepiq\Db\AttachmentGrant;
use OCA\Keepiq\Db\AttachmentGrantMapper;
use OCA\Keepiq\Db\AttachmentMapper;
use OCA\Keepiq\Db\ComplianceReport;
use OCA\Keepiq\Db\ComplianceReportMapper;
use OCA\Keepiq\Db\DashboardSetting;
use OCA\Keepiq\Db\DashboardSettingMapper;
use OCA\Keepiq\Db\DeviceApproval;
use OCA\Keepiq\Db\DeviceApprovalMapper;
use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Db\EmergencyContactMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\EphemeralSend;
use OCA\Keepiq\Db\EphemeralSendMapper;
use OCA\Keepiq\Db\ExpiryPolicy;
use OCA\Keepiq\Db\ExpiryPolicyMapper;
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Db\FindsByStringId;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\GroupShare;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\HoneyAlert;
use OCA\Keepiq\Db\HoneyAlertMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\MachineLease;
use OCA\Keepiq\Db\MachineLeaseMapper;
use OCA\Keepiq\Db\PasskeyCredential;
use OCA\Keepiq\Db\PasskeyMapper;
use OCA\Keepiq\Db\RecoveryApproval;
use OCA\Keepiq\Db\RecoveryApprovalMapper;
use OCA\Keepiq\Db\RecoveryEnrolment;
use OCA\Keepiq\Db\RecoveryEnrolmentMapper;
use OCA\Keepiq\Db\RecoveryKey;
use OCA\Keepiq\Db\RecoveryKeyMapper;
use OCA\Keepiq\Db\RecoveryOfficer;
use OCA\Keepiq\Db\RecoveryOfficerMapper;
use OCA\Keepiq\Db\RecoveryRequest;
use OCA\Keepiq\Db\RecoveryRequestMapper;
use OCA\Keepiq\Db\RotationFlag;
use OCA\Keepiq\Db\RotationFlagMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Db\SiemSink;
use OCA\Keepiq\Db\SiemSinkMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Db\SuiteMigrationMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Tests for findById of the mappers of string-keyed tables.
 */
#[CoversTrait(FindsByStringId::class)]
#[CoversClass(DashboardSettingMapper::class)]
#[CoversClass(SecretDelegationMapper::class)]
#[CoversClass(TeamFolderMapper::class)]
#[CoversClass(ApplicationMapper::class)]
#[CoversClass(AttachmentMapper::class)]
#[CoversClass(ComplianceReportMapper::class)]
#[CoversClass(DeviceApprovalMapper::class)]
#[CoversClass(EmergencyContactMapper::class)]
#[CoversClass(EncryptionSuiteMapper::class)]
#[CoversClass(EphemeralSendMapper::class)]
#[CoversClass(ExpiryPolicyMapper::class)]
#[CoversClass(FederatedInboundMapper::class)]
#[CoversClass(FederatedShareMapper::class)]
#[CoversClass(FederationPartnerMapper::class)]
#[CoversClass(FolderMapper::class)]
#[CoversClass(HoneyAlertMapper::class)]
#[CoversClass(LinkShareMapper::class)]
#[CoversClass(MachineLeaseMapper::class)]
#[CoversClass(PasskeyMapper::class)]
#[CoversClass(RecoveryApprovalMapper::class)]
#[CoversClass(RecoveryEnrolmentMapper::class)]
#[CoversClass(RecoveryKeyMapper::class)]
#[CoversClass(RecoveryOfficerMapper::class)]
#[CoversClass(RecoveryRequestMapper::class)]
#[CoversClass(RotationFlagMapper::class)]
#[CoversClass(SecretMapper::class)]
#[CoversClass(SecretRequestMapper::class)]
#[CoversClass(TeamFolderMemberMapper::class)]
#[CoversClass(AttachmentGrantMapper::class)]
#[CoversClass(SecretTypeMapper::class)]
#[CoversClass(GroupShareMapper::class)]
#[CoversClass(SiemSinkMapper::class)]
#[CoversClass(SuiteMigrationMapper::class)]
#[CoversClass(SecretVersionMapper::class)]
#[UsesClass(DashboardSetting::class)]
#[UsesClass(SecretDelegation::class)]
#[UsesClass(TeamFolder::class)]
#[UsesClass(Application::class)]
#[UsesClass(Attachment::class)]
#[UsesClass(ComplianceReport::class)]
#[UsesClass(DeviceApproval::class)]
#[UsesClass(EmergencyContact::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(EphemeralSend::class)]
#[UsesClass(ExpiryPolicy::class)]
#[UsesClass(FederatedInbound::class)]
#[UsesClass(FederatedShare::class)]
#[UsesClass(FederationPartner::class)]
#[UsesClass(Folder::class)]
#[UsesClass(HoneyAlert::class)]
#[UsesClass(LinkShare::class)]
#[UsesClass(MachineLease::class)]
#[UsesClass(RecoveryApproval::class)]
#[UsesClass(RecoveryEnrolment::class)]
#[UsesClass(RecoveryKey::class)]
#[UsesClass(RecoveryOfficer::class)]
#[UsesClass(RecoveryRequest::class)]
#[UsesClass(RotationFlag::class)]
#[UsesClass(Secret::class)]
#[UsesClass(SecretRequest::class)]
#[UsesClass(TeamFolderMember::class)]
#[UsesClass(AttachmentGrant::class)]
#[UsesClass(SecretType::class)]
#[UsesClass(GroupShare::class)]
#[UsesClass(SiemSink::class)]
#[UsesClass(SuiteMigration::class)]
#[UsesClass(SecretVersion::class)]
#[UsesClass(PasskeyCredential::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class FindsByStringIdGoldenTest extends TestCase {

	private const GOLDEN = __DIR__ . '/golden/find-by-string-id.json';

	/**
	 * The mappers of string-keyed tables, each with 0, 1 and 2 rows answered.
	 *
	 * @return array<string,array{0:string,1:int}>
	 */
	public static function mappers(): array {
		$out = [];
		foreach ([
			'DashboardSettingMapper',
			'SecretDelegationMapper',
			'TeamFolderMapper',
			'ApplicationMapper',
			'AttachmentMapper',
			'ComplianceReportMapper',
			'DeviceApprovalMapper',
			'EmergencyContactMapper',
			'EncryptionSuiteMapper',
			'EphemeralSendMapper',
			'ExpiryPolicyMapper',
			'FederatedInboundMapper',
			'FederatedShareMapper',
			'FederationPartnerMapper',
			'FolderMapper',
			'HoneyAlertMapper',
			'LinkShareMapper',
			'MachineLeaseMapper',
			'PasskeyMapper',
			'RecoveryApprovalMapper',
			'RecoveryEnrolmentMapper',
			'RecoveryKeyMapper',
			'RecoveryOfficerMapper',
			'RecoveryRequestMapper',
			'RotationFlagMapper',
			'SecretMapper',
			'SecretRequestMapper',
			'TeamFolderMemberMapper',
			'AttachmentGrantMapper',
			'SecretTypeMapper',
			'GroupShareMapper',
			'SiemSinkMapper',
			'SuiteMigrationMapper',
			'SecretVersionMapper',
		] as $name) {
			foreach ([0, 1, 2] as $rows) {
				$out[$name . ' ' . $rows . ' rows'] = ['OCA\\Keepiq\\Db\\' . $name, $rows];
			}
		}

		return $out;
	}//end mappers()

	/**
	 * findById matches the record.
	 *
	 * @param string $class The mapper class.
	 * @param int $rows How many rows the result yields.
	 *
	 * @return void
	 */
	#[DataProvider('mappers')]
	public function testFindByIdMatchesGolden(string $class, int $rows): void {
		$calls = [];
		$answers = array_slice([['id' => 'row-1'], ['id' => 'row-2']], 0, $rows);

		$result = $this->createMock(IResult::class);
		foreach (['fetch', 'fetchAssociative'] as $method) {
			if (method_exists(IResult::class, $method) === false) {
				continue;
			}

			$result->method($method)->willReturnCallback(function () use (&$answers, &$calls) {
				$calls[] = 'fetch';
				return array_shift($answers) ?? false;
			});
		}
		$result->method('closeCursor')->willReturnCallback(function () use (&$calls) {
			$calls[] = 'closeCursor';
			return true;
		});

		$expr = $this->createStub(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(function (...$args) use (&$calls) {
			$calls[] = ['eq', $args];
			return 'eq(' . implode(',', array_map('strval', $args)) . ')';
		});

		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'andWhere', 'setMaxResults', 'orderBy'] as $method) {
			$qb->method($method)->willReturnCallback(function (...$args) use ($method, &$calls, &$qb) {
				$calls[] = [$method, array_map(static fn ($a) => is_scalar($a) ? $a : gettype($a), $args)];
				return $qb;
			});
		}

		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(function (...$args) use (&$calls) {
			// Only the value: the default type parameter differs between Nextcloud versions.
			$calls[] = ['createNamedParameter', [$args[0]]];
			return ':param';
		});
		$qb->method('executeQuery')->willReturnCallback(function () use (&$calls, $result) {
			$calls[] = 'executeQuery';
			return $result;
		});

		$db = $this->createStub(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$mapper = new $class($db);
		try {
			$entity = $mapper->findById('wanted-id');
			$outcome = ['entity' => get_class($entity), 'id' => $entity->getId()];
		} catch (Throwable $error) {
			$outcome = ['threw' => get_class($error)];
		}

		$trace = ['calls' => $calls, 'outcome' => $outcome];
		$golden = is_file(self::GOLDEN) ? json_decode((string)file_get_contents(self::GOLDEN), true) : [];
		$key = substr($class, strrpos($class, '\\') + 1) . ' ' . $rows;
		if (getenv('KEEPIQ_RECORD_GOLDEN') === '1') {
			$golden[$key] = $trace;
			ksort($golden);
			if (is_dir(dirname(self::GOLDEN)) === false) {
				mkdir(dirname(self::GOLDEN), 0777, true);
			}

			file_put_contents(self::GOLDEN, json_encode($golden, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}

		$this->assertSame($golden[$key] ?? null, $trace);
	}//end testFindByIdMatchesGolden()
}//end class
