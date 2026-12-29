<?php

/**
 * Unit tests for ConfirmerCopyResolver: which copy a confirmer may hand on.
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
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Service\ConfirmerCopyResolver;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

/**
 * A confirmer's copy is handed on only with write access, a trusted share row and a copy newer than the key change.
 */
class ConfirmerCopyResolverTest extends TestCase {

	/**
	 * A secret with the given id and timestamps.
	 *
	 * @param string        $id          The secret id.
	 * @param string|null   $updatedAt   The last write, as a date string.
	 * @param string|null   $keyUpdated  The last key change, as a date string.
	 *
	 * @return Secret
	 */
	private function secret(string $id, ?string $updatedAt, ?string $keyUpdated = null): Secret {
		$secret = new Secret();
		$secret->setId($id);
		if ($updatedAt !== null) {
			$secret->setUpdatedAt(new DateTime($updatedAt));
		}

		if ($keyUpdated !== null) {
			$secret->setKeyUpdatedAt(new DateTime($keyUpdated));
		}

		return $secret;
	}//end secret()

	/**
	 * A resolver over a source, a grade, a share row verdict and the copy the row points at.
	 *
	 * @param Secret|null $source  The source, null when it does not exist.
	 * @param string|null $grade   The confirmer's effective grade on the source.
	 * @param string      $verdict One of the ShareRowVerdict states.
	 * @param Secret|null $copy    The copy the row points at, null when it does not exist.
	 *
	 * @return ConfirmerCopyResolver
	 */
	private function resolver(?Secret $source, ?string $grade, string $verdict, ?Secret $copy): ConfirmerCopyResolver {
		$mapper = $this->createMock(originalClassName: SecretMapper::class);
		$mapper->method('findById')->willReturnCallback(
			function (string $id) use ($source, $copy): Secret {
				$found = $copy;
				if ($id === 'src') {
					$found = $source;
				}

				if ($found === null) {
					throw new DoesNotExistException('missing');
				}

				return $found;
			}
		);

		$queries = $this->createMock(originalClassName: TeamFolderQueryService::class);
		$queries->method('resolveGrade')->willReturn($grade);

		$row = new ShareTarget();
		$row->setSecretId('copy');
		$judge = $this->createMock(originalClassName: ShareRowJudge::class);
		$judge->method('forPair')->willReturn(new ShareRowVerdict(state: $verdict, row: $row));

		return new ConfirmerCopyResolver(queries: $queries, rowJudge: $judge, secretMapper: $mapper);
	}//end resolver()

	/**
	 * A write grade, a trusted row and a copy as new as the key change answer the copy's id.
	 *
	 * @return void
	 */
	public function testAnUpToDateWriteCopyIsAnswered(): void {
		$resolver = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: '2026-01-01', keyUpdated: '2026-02-01'),
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: $this->secret(id: 'copy', updatedAt: '2026-02-01')
		);
		$this->assertSame(expected: 'copy', actual: $resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
	}//end testAnUpToDateWriteCopyIsAnswered()

	/**
	 * A source that no longer exists has no copy to hand on.
	 *
	 * @return void
	 */
	public function testAMissingSourceHasNoCopy(): void {
		$resolver = $this->resolver(
			source: null,
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: $this->secret(id: 'copy', updatedAt: '2026-02-01')
		);
		$this->assertNull(actual: $resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
	}//end testAMissingSourceHasNoCopy()

	/**
	 * Only the write grade may hand a copy on; a read grade or no grade answers nothing.
	 *
	 * @return void
	 */
	public function testAGradeBelowWriteHasNoCopy(): void {
		foreach (['read', null] as $grade) {
			$resolver = $this->resolver(
				source: $this->secret(id: 'src', updatedAt: '2026-01-01'),
				grade: $grade,
				verdict: ShareRowVerdict::TRUSTED,
				copy: $this->secret(id: 'copy', updatedAt: '2026-02-01')
			);
			$this->assertNull(actual: $resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
		}
	}//end testAGradeBelowWriteHasNoCopy()

	/**
	 * A share row the judge does not trust leaves the pair out.
	 *
	 * @return void
	 */
	public function testAnUntrustedShareRowHasNoCopy(): void {
		$resolver = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: '2026-01-01'),
			grade: 'write',
			verdict: ShareRowVerdict::NONE,
			copy: $this->secret(id: 'copy', updatedAt: '2026-02-01')
		);
		$this->assertNull(actual: $resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
	}//end testAnUntrustedShareRowHasNoCopy()

	/**
	 * A row whose copy was deleted answers nothing.
	 *
	 * @return void
	 */
	public function testAMissingCopyHasNoCopy(): void {
		$resolver = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: '2026-01-01'),
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: null
		);
		$this->assertNull(actual: $resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
	}//end testAMissingCopyHasNoCopy()

	/**
	 * A copy older than the source's last key change is stale and answers nothing.
	 *
	 * @return void
	 */
	public function testACopyOlderThanTheKeyChangeIsStale(): void {
		$resolver = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: '2026-01-01', keyUpdated: '2026-03-01'),
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: $this->secret(id: 'copy', updatedAt: '2026-02-01')
		);
		$this->assertNull(actual: $resolver->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
	}//end testACopyOlderThanTheKeyChangeIsStale()

	/**
	 * A source without a key change time counts as changed at its last write.
	 *
	 * @return void
	 */
	public function testASourceWithoutKeyChangeTimeUsesItsLastWrite(): void {
		$stale = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: '2026-03-01'),
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: $this->secret(id: 'copy', updatedAt: '2026-02-01')
		);
		$this->assertNull(actual: $stale->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));

		$current = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: '2026-01-01'),
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: $this->secret(id: 'copy', updatedAt: '2026-02-01')
		);
		$this->assertSame(expected: 'copy', actual: $current->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
	}//end testASourceWithoutKeyChangeTimeUsesItsLastWrite()

	/**
	 * A source with no times at all counts as current, and a copy with no write time is never current.
	 *
	 * @return void
	 */
	public function testMissingTimestampsAreHandled(): void {
		$noTimes = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: null),
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: $this->secret(id: 'copy', updatedAt: null)
		);
		$this->assertSame(expected: 'copy', actual: $noTimes->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));

		$undatedCopy = $this->resolver(
			source: $this->secret(id: 'src', updatedAt: '2026-01-01'),
			grade: 'write',
			verdict: ShareRowVerdict::TRUSTED,
			copy: $this->secret(id: 'copy', updatedAt: null)
		);
		$this->assertNull(actual: $undatedCopy->currentWriteCopy(sourceId: 'src', confirmerId: 'anna'));
	}//end testMissingTimestampsAreHandled()
}//end class
