<?php

/**
 * Unit tests for NewAttachmentGrant.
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

use DateTime;
use OCA\Keepiq\Db\AttachmentGrant;
use OCA\Keepiq\Service\NewAttachmentGrant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A grant row gives the wrapped file key of an attachment to one recipient.
 *
 * @spec openspec/specs/encrypted-attachments/spec.md#requirement-single-blob-envelope-with-per-recipient-key-wrapping
 */
#[CoversClass(NewAttachmentGrant::class)]
#[UsesClass(AttachmentGrant::class)]
class NewAttachmentGrantTest extends TestCase {

	/**
	 * The row carries the attachment, secret, recipient, wrapped key and suite it was built from.
	 *
	 * @return void
	 */
	public function testTheRowCarriesWhatTheGrantWasBuiltFrom(): void {
		$row = (new NewAttachmentGrant('att-1', 'secret-1', 'user', 'bob', 'wrapped-key', 'suite-1'))->toRow();

		$this->assertSame('att-1', $row->getAttachmentId());
		$this->assertSame('secret-1', $row->getSecretId());
		$this->assertSame('user', $row->getRecipientType());
		$this->assertSame('bob', $row->getRecipientId());
		$this->assertSame('wrapped-key', $row->getWrappedFileKey());
		$this->assertSame('suite-1', $row->getEncryptionSuiteId());
	}//end testTheRowCarriesWhatTheGrantWasBuiltFrom()

	/**
	 * A grant without a suite gives a row without one.
	 *
	 * @return void
	 */
	public function testAGrantWithoutASuiteHasNoSuiteOnItsRow(): void {
		$row = (new NewAttachmentGrant('att-1', 'secret-1', 'user', 'bob', 'wrapped-key', null))->toRow();

		$this->assertNull($row->getEncryptionSuiteId());
	}//end testAGrantWithoutASuiteHasNoSuiteOnItsRow()

	/**
	 * Every row gets its own id and a creation time of now.
	 *
	 * @return void
	 */
	public function testEveryRowGetsAFreshIdAndACreationTime(): void {
		$grant = new NewAttachmentGrant('att-1', 'secret-1', 'user', 'bob', 'wrapped-key', 'suite-1');
		$before = new DateTime();

		$first = $grant->toRow();
		$second = $grant->toRow();

		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first->getId());
		$this->assertNotSame($first->getId(), $second->getId());
		$this->assertGreaterThanOrEqual($before, $first->getCreatedAt());
		$this->assertLessThanOrEqual(new DateTime(), $first->getCreatedAt());
	}//end testEveryRowGetsAFreshIdAndACreationTime()
}//end class
