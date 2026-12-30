<?php

/**
 * Unit tests for SubjectRendering.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Notification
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

namespace OCA\Keepiq\Tests\Unit\Notification;

use OCA\Keepiq\Notification\SubjectRendering;
use OCP\IL10N;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * SubjectRendering::text reads a parameter and translates the fallback only when it is missing.
 */
#[CoversClass(SubjectRendering::class)]
class SubjectRenderingTest extends TestCase {
	/**
	 * A rendering with the given parameters whose translator expects the given number of calls.
	 *
	 * @param array<string, mixed> $params The parameters.
	 * @param int                  $calls  How often the translator may be asked.
	 *
	 * @return SubjectRendering
	 */
	private function rendering(array $params, int $calls): SubjectRendering {
		$l10n = $this->createMock(IL10N::class);
		$l10n->expects($this->exactly($calls))->method('t')->willReturnCallback(
			static fn (string $text): string => 'translated ' . $text
		);

		return new SubjectRendering($this->createMock(INotification::class), 'any', $params, $l10n);
	}//end rendering()

	/**
	 * A present parameter is returned as text, without asking the translator.
	 *
	 * @return void
	 */
	public function testPresentParameterIsReturned(): void {
		$r = $this->rendering(params: ['secret_name' => 'Bank', 'count' => 3], calls: 0);

		self::assertSame('Bank', $r->text(key: 'secret_name', fallback: 'a secret'));
		self::assertSame('3', $r->text(key: 'count'));
	}//end testPresentParameterIsReturned()

	/**
	 * A missing or null parameter shows the translated fallback.
	 *
	 * @return void
	 */
	public function testMissingParameterShowsTranslatedFallback(): void {
		$r = $this->rendering(params: ['secret_name' => null], calls: 2);

		self::assertSame('translated a secret', $r->text(key: 'secret_name', fallback: 'a secret'));
		self::assertSame('translated a user', $r->text(key: 'requester', fallback: 'a user'));
	}//end testMissingParameterShowsTranslatedFallback()

	/**
	 * A missing parameter without a fallback is empty and asks no translation.
	 *
	 * @return void
	 */
	public function testMissingParameterWithoutFallbackIsEmpty(): void {
		$r = $this->rendering(params: [], calls: 0);

		self::assertSame('', $r->text(key: 'reason'));
	}//end testMissingParameterWithoutFallbackIsEmpty()
}//end class
