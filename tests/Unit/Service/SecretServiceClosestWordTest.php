<?php

/**
 * Unit tests for the word-level distance the fuzzy secret search uses.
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

use OCA\Keepiq\Service\SecretService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The closest word of a name or URL decides whether a typo still finds the secret.
 */
class SecretServiceClosestWordTest extends TestCase {

	/**
	 * The distance the service reports for a candidate and a term.
	 *
	 * @param string $candidate The lowercased name or URL.
	 * @param string $term      The lowercased search term.
	 *
	 * @return int
	 */
	private function distance(string $candidate, string $term): int {
		$service = (new ReflectionClass(SecretService::class))->newInstanceWithoutConstructor();

		return (new ReflectionMethod(SecretService::class, 'closestWordDistance'))->invoke($service, $candidate, $term);
	}//end distance()

	/**
	 * A typo of one word in a longer name is one edit away from the closest word.
	 *
	 * @return void
	 */
	public function testATypoOfOneWordIsOneEditAway(): void {
		$this->assertSame(1, $this->distance(candidate: 'my github login', term: 'githb'));
	}//end testATypoOfOneWordIsOneEditAway()

	/**
	 * Words are split on spaces, slashes, dots, dashes and underscores, and an exact word is distance zero.
	 *
	 * @return void
	 */
	public function testSeparatorsSplitWordsAndAnExactWordIsZero(): void {
		$this->assertSame(0, $this->distance(candidate: 'https://git-hub.example/sign_in', term: 'sign'));
	}//end testSeparatorsSplitWordsAndAnExactWordIsZero()

	/**
	 * A candidate with no word at all is never close.
	 *
	 * @return void
	 */
	public function testACandidateWithoutWordsIsNeverClose(): void {
		$this->assertSame(PHP_INT_MAX, $this->distance(candidate: ' .-_ ', term: 'anything'));
	}//end testACandidateWithoutWordsIsNeverClose()
}//end class
