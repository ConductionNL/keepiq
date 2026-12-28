<?php

/**
 * Golden test for the string primary key of the UUID-keyed entities.
 *
 * For every entity that keeps its id as a string it records what getId()
 * returns and which fields are dirty after setId() with a string, an int and
 * the same value again, and after fromRow(). Compared with
 * golden/string-primary-key.json; KEEPIQ_RECORD_GOLDEN=1 rewrites that file.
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
use OCA\Keepiq\Db\Attachment;
use OCA\Keepiq\Db\AttachmentGrant;
use OCA\Keepiq\Db\CACertificate;
use OCA\Keepiq\Db\CertificateMetadata;
use OCA\Keepiq\Db\ComplianceReport;
use OCA\Keepiq\Db\DashboardSetting;
use OCA\Keepiq\Db\DeviceApproval;
use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EphemeralSend;
use OCA\Keepiq\Db\ExpiryPolicy;
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\GroupShare;
use OCA\Keepiq\Db\HoneyAlert;
use OCA\Keepiq\Db\HoneyFlag;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\MachineLease;
use OCA\Keepiq\Db\PasskeyCredential;
use OCA\Keepiq\Db\RecoveryApproval;
use OCA\Keepiq\Db\RecoveryEnrolment;
use OCA\Keepiq\Db\RecoveryKey;
use OCA\Keepiq\Db\RecoveryOfficer;
use OCA\Keepiq\Db\RecoveryRequest;
use OCA\Keepiq\Db\RotationFlag;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\ShareSaveStage;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\SiemQueueItem;
use OCA\Keepiq\Db\SiemSink;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMember;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the string primary key of the UUID-keyed entities.
 */
#[CoversTrait(StringPrimaryKey::class)]
#[CoversClass(AttachmentGrant::class)]
#[CoversClass(Attachment::class)]
#[CoversClass(ComplianceReport::class)]
#[CoversClass(DashboardSetting::class)]
#[CoversClass(RotationFlag::class)]
#[CoversClass(ExpiryPolicy::class)]
#[CoversClass(CertificateMetadata::class)]
#[CoversClass(FederatedShare::class)]
#[CoversClass(HoneyAlert::class)]
#[CoversClass(EphemeralSend::class)]
#[CoversClass(LinkShare::class)]
#[CoversClass(Application::class)]
#[CoversClass(SecretType::class)]
#[CoversClass(ShareSaveStage::class)]
#[CoversClass(RecoveryRequest::class)]
#[CoversClass(EmergencyContact::class)]
#[CoversClass(EncryptionSuite::class)]
#[CoversClass(CACertificate::class)]
#[CoversClass(RecoveryKey::class)]
#[CoversClass(Folder::class)]
#[CoversClass(FederatedInbound::class)]
#[CoversClass(FederationPartner::class)]
#[CoversClass(TeamFolderMember::class)]
#[CoversClass(HoneyFlag::class)]
#[CoversClass(MachineLease::class)]
#[CoversClass(PasskeyCredential::class)]
#[CoversClass(RecoveryEnrolment::class)]
#[CoversClass(SecretDelegation::class)]
#[CoversClass(SecretRequest::class)]
#[CoversClass(Secret::class)]
#[CoversClass(SiemQueueItem::class)]
#[CoversClass(GroupShare::class)]
#[CoversClass(SecretVersion::class)]
#[CoversClass(RecoveryApproval::class)]
#[CoversClass(DeviceApproval::class)]
#[CoversClass(RecoveryOfficer::class)]
#[CoversClass(SuiteMigration::class)]
#[CoversClass(TeamFolder::class)]
#[CoversClass(ShareTarget::class)]
#[CoversClass(SiemSink::class)]
class StringPrimaryKeyGoldenTest extends TestCase {

	private const GOLDEN = __DIR__ . '/golden/string-primary-key.json';

	/**
	 * The UUID-keyed entity classes.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function entities(): array {
		$out = [];
		foreach ([
			'AttachmentGrant',
			'Attachment',
			'ComplianceReport',
			'DashboardSetting',
			'RotationFlag',
			'ExpiryPolicy',
			'CertificateMetadata',
			'FederatedShare',
			'HoneyAlert',
			'EphemeralSend',
			'LinkShare',
			'Application',
			'SecretType',
			'ShareSaveStage',
			'RecoveryRequest',
			'EmergencyContact',
			'EncryptionSuite',
			'CACertificate',
			'RecoveryKey',
			'Folder',
			'FederatedInbound',
			'FederationPartner',
			'TeamFolderMember',
			'HoneyFlag',
			'MachineLease',
			'PasskeyCredential',
			'RecoveryEnrolment',
			'SecretDelegation',
			'SecretRequest',
			'Secret',
			'SiemQueueItem',
			'GroupShare',
			'SecretVersion',
			'RecoveryApproval',
			'DeviceApproval',
			'RecoveryOfficer',
			'SuiteMigration',
			'TeamFolder',
			'ShareTarget',
			'SiemSink',
		] as $name) {
			$out[$name] = ['OCA\\Keepiq\\Db\\' . $name];
		}

		return $out;
	}//end entities()

	/**
	 * The id behaviour of one entity class matches the record.
	 *
	 * @param string $class The entity class.
	 *
	 * @return void
	 */
	#[DataProvider('entities')]
	public function testIdMatchesGolden(string $class): void {
		$fresh = new $class();
		$trace = ['fresh' => $fresh->getId(), 'freshDirty' => array_keys($fresh->getUpdatedFields())];

		$fresh->setId('0f9a-uuid');
		$trace['afterString'] = $fresh->getId();
		$trace['dirtyAfterString'] = array_keys($fresh->getUpdatedFields());

		$fresh->resetUpdatedFields();
		$fresh->setId('0f9a-uuid');
		$trace['dirtyAfterSame'] = array_keys($fresh->getUpdatedFields());

		$fresh->setId(42);
		$trace['afterInt'] = $fresh->getId();
		$trace['afterIntType'] = gettype($fresh->getId());

		$row = $class::fromRow(['id' => 'row-id']);
		$trace['fromRow'] = $row->getId();
		$trace['fromRowDirty'] = array_keys($row->getUpdatedFields());

		$golden = is_file(self::GOLDEN) ? json_decode((string)file_get_contents(self::GOLDEN), true) : [];
		$short = substr($class, strrpos($class, '\\') + 1);
		if (getenv('KEEPIQ_RECORD_GOLDEN') === '1') {
			$golden[$short] = $trace;
			ksort($golden);
			if (is_dir(dirname(self::GOLDEN)) === false) {
				mkdir(dirname(self::GOLDEN), 0777, true);
			}

			file_put_contents(self::GOLDEN, json_encode($golden, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}

		$this->assertSame($golden[$short] ?? null, $trace);
	}//end testIdMatchesGolden()
}//end class
