<?php

/**
 * Unit tests for the missing-row paths of ConfirmerCopyResolver.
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

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Service\ConfirmerCopyResolver;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A confirmer has no current write copy when the source or the copy is gone.
 */
#[CoversClass(ConfirmerCopyResolver::class)]
#[UsesClass(Secret::class)]
#[UsesClass(ShareTarget::class)]
#[UsesClass(ShareRowVerdict::class)]
final class ConfirmerCopyResolverMissingRowsTest extends TestCase {
	/**
	 * A missing source yields no copy, and no grade is resolved.
	 *
	 * @return void
	 */
	public function testAMissingSourceHasNoCopy(): void {
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->expects($this->once())->method('findById')->with(id: 'src')->willThrowException(new DoesNotExistException('gone'));
		$queries = $this->createMock(TeamFolderQueryService::class);
		$queries->expects($this->never())->method('resolveGrade');

		$resolver = new ConfirmerCopyResolver(queries: $queries, rowJudge: $this->createMock(ShareRowJudge::class), secretMapper: $secrets);

		$this->assertNull($resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'bob'));
	}//end testAMissingSourceHasNoCopy()

	/**
	 * A trusted row whose copy is gone yields no copy.
	 *
	 * @return void
	 */
	public function testAMissingCopyHasNoCopy(): void {
		$source = new Secret();
		$source->setId('src');

		$row = new ShareTarget();
		$row->setSecretId('copy-gone');

		$secrets = $this->createMock(SecretMapper::class);
		$secrets->expects($this->exactly(2))->method('findById')->willReturnCallback(
			static function (string $id) use ($source): Secret {
				if ($id === 'src') {
					return $source;
				}

				throw new DoesNotExistException('gone: ' . $id);
			}
		);
		$queries = $this->createMock(TeamFolderQueryService::class);
		$queries->method('resolveGrade')->with(secret: $source, userId: 'bob')->willReturn('write');
		$judge = $this->createMock(ShareRowJudge::class);
		$judge->expects($this->once())->method('forPair')->with(sourceId: 'src', targetUserId: 'bob')
			->willReturn(new ShareRowVerdict(state: ShareRowVerdict::TRUSTED, row: $row));

		$resolver = new ConfirmerCopyResolver(queries: $queries, rowJudge: $judge, secretMapper: $secrets);

		$this->assertNull($resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'bob'));
	}//end testAMissingCopyHasNoCopy()
}//end class
