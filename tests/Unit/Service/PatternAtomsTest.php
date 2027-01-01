<?php

/**
 * Unit tests for PatternAtoms.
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

use OCA\Keepiq\Service\PatternAtoms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The lengths PatternAtoms reads at a position, and the 0 it answers for what the dialects read apart.
 */
#[CoversClass(PatternAtoms::class)]
class PatternAtomsTest extends TestCase {

	/**
	 * A `\x` escape needs exactly two hex digits.
	 *
	 * @return void
	 */
	public function testAHexEscapeNeedsTwoHexDigits(): void {
		$atoms = new PatternAtoms();

		$this->assertSame(4, $atoms->escapeLength(pattern: 'a\x41b', index: 1));
		$this->assertSame(0, $atoms->escapeLength(pattern: 'a\x4Gb', index: 1));
		$this->assertSame(0, $atoms->escapeLength(pattern: '\x4', index: 0));
	}//end testAHexEscapeNeedsTwoHexDigits()

	/**
	 * An empty class, a negated empty class and an unterminated class are refused.
	 *
	 * @return void
	 */
	public function testEmptyAndUnterminatedClassesAreRefused(): void {
		$atoms = new PatternAtoms();

		$this->assertSame(0, $atoms->classLength(pattern: '[]a]', index: 0));
		$this->assertSame(0, $atoms->classLength(pattern: '[^]a]', index: 0));
		$this->assertSame(0, $atoms->classLength(pattern: 'x[ab', index: 1));
		$this->assertSame(4, $atoms->classLength(pattern: '[^a]', index: 0));
	}//end testEmptyAndUnterminatedClassesAreRefused()

	/**
	 * Inside a class `\-` is a two-character literal dash and `\b` is refused.
	 *
	 * @return void
	 */
	public function testAnEscapedDashInAClassIsALiteral(): void {
		$atoms = new PatternAtoms();

		$this->assertSame(6, $atoms->classLength(pattern: '[a\-z]', index: 0));
		$this->assertSame(0, $atoms->classLength(pattern: '[\b]', index: 0));
		$this->assertSame(0, $atoms->classLength(pattern: '[[:alpha:]]', index: 0));
	}//end testAnEscapedDashInAClassIsALiteral()

	/**
	 * A group opening reads its length, lookahead flag and name; a construct only PCRE reads is refused.
	 *
	 * @return void
	 */
	public function testAGroupOpeningIsReadByItsKind(): void {
		$atoms = new PatternAtoms();

		$this->assertSame(['length' => 1, 'look' => false, 'name' => null], $atoms->groupOpening(pattern: '(a)', index: 0));
		$this->assertSame(['length' => 3, 'look' => false, 'name' => null], $atoms->groupOpening(pattern: '(?:a)', index: 0));
		$this->assertSame(['length' => 3, 'look' => true, 'name' => null], $atoms->groupOpening(pattern: '(?=a)', index: 0));
		$this->assertSame(['length' => 3, 'look' => true, 'name' => null], $atoms->groupOpening(pattern: '(?!a)', index: 0));
		$this->assertSame(['length' => 8, 'look' => false, 'name' => 'year'], $atoms->groupOpening(pattern: '(?<year>a)', index: 0));
		$this->assertNull($atoms->groupOpening(pattern: '(?i)a', index: 0));
		$this->assertNull($atoms->groupOpening(pattern: '(?<=a)b', index: 0));
		$this->assertNull($atoms->groupOpening(pattern: '(?<' . str_repeat('n', 33) . '>a)', index: 0));
	}//end testAGroupOpeningIsReadByItsKind()

	/**
	 * A bounded quantifier is written out up to its upper bound, an open one once more than its minimum.
	 *
	 * @return void
	 */
	public function testCopiesFollowTheQuantifierBound(): void {
		$atoms = new PatternAtoms();

		$this->assertSame(5, $atoms->copies(quantifier: '{2,5}'));
		$this->assertSame(3, $atoms->copies(quantifier: '{2,}'));
		$this->assertSame(3, $atoms->copies(quantifier: '{3}'));
		$this->assertSame(1, $atoms->copies(quantifier: '{0}'));
		$this->assertSame(1, $atoms->copies(quantifier: '*'));
	}//end testCopiesFollowTheQuantifierBound()

	/**
	 * Plain, non-capturing, lookahead and named groups are read.
	 *
	 * @return void
	 */
	public function testGroupOpeningReadsTheConstructsBothDialectsShare(): void {
		$atoms = new PatternAtoms();

		$this->assertSame(['length' => 1, 'look' => false, 'name' => null], $atoms->groupOpening(pattern: '(a)', index: 0));
		$this->assertSame(['length' => 3, 'look' => false, 'name' => null], $atoms->groupOpening(pattern: '(?:a)', index: 0));
		$this->assertSame(['length' => 3, 'look' => true, 'name' => null], $atoms->groupOpening(pattern: '(?=a)', index: 0));
		$this->assertSame(['length' => 3, 'look' => true, 'name' => null], $atoms->groupOpening(pattern: '(?!a)', index: 0));
		$this->assertSame(['length' => 6, 'look' => false, 'name' => 'id'], $atoms->groupOpening(pattern: '(?<id>a)', index: 0));
		$this->assertSame(['length' => 1, 'look' => false, 'name' => null], $atoms->groupOpening(pattern: 'x(a)', index: 1));
	}//end testGroupOpeningReadsTheConstructsBothDialectsShare()

	/**
	 * Inline flags, atomic groups, comments, lookbehinds and a name over 32 characters answer null.
	 *
	 * @return void
	 */
	public function testGroupOpeningRefusesWhatTheDialectsReadApart(): void {
		$atoms = new PatternAtoms();

		$this->assertNull($atoms->groupOpening(pattern: '(?i)a', index: 0));
		$this->assertNull($atoms->groupOpening(pattern: '(?>a)', index: 0));
		$this->assertNull($atoms->groupOpening(pattern: '(?#c)', index: 0));
		$this->assertNull($atoms->groupOpening(pattern: '(?<=a)b', index: 0));
		$this->assertNull($atoms->groupOpening(pattern: '(?<!a)b', index: 0));

		$name = str_repeat('a', 32);
		$opening = $atoms->groupOpening(pattern: '(?<'.$name.'>x)', index: 0);
		$this->assertSame($name, $opening['name']);
		$this->assertSame(36, $opening['length']);
		$this->assertNull($atoms->groupOpening(pattern: '(?<'.$name.'a>x)', index: 0));
	}//end testGroupOpeningRefusesWhatTheDialectsReadApart()

	/**
	 * Only a fixed `{n}` is not a choice point.
	 *
	 * @return void
	 */
	public function testOnlyAFixedCountIsNotVariable(): void {
		$atoms = new PatternAtoms();

		$this->assertTrue($atoms->isVariable(quantifier: '?'));
		$this->assertTrue($atoms->isVariable(quantifier: '*'));
		$this->assertTrue($atoms->isVariable(quantifier: '+'));
		$this->assertTrue($atoms->isVariable(quantifier: '{2,}'));
		$this->assertTrue($atoms->isVariable(quantifier: '{2,5}'));
		$this->assertFalse($atoms->isVariable(quantifier: '{3}'));
		$this->assertFalse($atoms->isVariable(quantifier: '{4,4}'));
	}//end testOnlyAFixedCountIsNotVariable()

	/**
	 * A quantifier is `*`, `+`, `?` or a counted `{m}`, `{m,}`, `{m,n}`; anything else has length 0.
	 *
	 * @return void
	 */
	public function testQuantifierLengthReadsTheQuantifierAtAPosition(): void {
		$atoms = new PatternAtoms();

		$this->assertSame(1, $atoms->quantifierLength(pattern: 'a*b', index: 1));
		$this->assertSame(1, $atoms->quantifierLength(pattern: 'a+', index: 1));
		$this->assertSame(1, $atoms->quantifierLength(pattern: 'a?', index: 1));
		$this->assertSame(3, $atoms->quantifierLength(pattern: 'a{3}', index: 1));
		$this->assertSame(4, $atoms->quantifierLength(pattern: 'a{3,}b', index: 1));
		$this->assertSame(5, $atoms->quantifierLength(pattern: 'a{3,5}b', index: 1));
		$this->assertSame(0, $atoms->quantifierLength(pattern: 'a{x}', index: 1));
		$this->assertSame(0, $atoms->quantifierLength(pattern: 'a{3', index: 1));
		$this->assertSame(0, $atoms->quantifierLength(pattern: 'ab', index: 1));
	}//end testQuantifierLengthReadsTheQuantifierAtAPosition()
}//end class
