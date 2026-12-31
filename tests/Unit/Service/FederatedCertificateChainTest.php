<?php

/**
 * Unit tests for the chain Keepiq accepts in a partner's certificate answer.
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

use OCA\Keepiq\Service\FederatedCertificateService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A partner's chain is accepted only as a list of exactly an intermediate and a root, each a string.
 */
class FederatedCertificateChainTest extends TestCase {

	/**
	 * The chains to judge, with whether Keepiq accepts them.
	 *
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public static function chains(): array {
		return [
			'an intermediate and a root' => [['INTERMEDIATE-PEM', 'ROOT-PEM'], true],
			'only a root'                => [['ROOT-PEM'], false],
			'three certificates'         => [['LEAF', 'INTERMEDIATE', 'ROOT'], false],
			'keyed instead of a list'    => [['intermediate' => 'I', 'root' => 'R'], false],
			'a number among them'        => [['INTERMEDIATE-PEM', 42], false],
			'no array at all'            => ['INTERMEDIATE-PEM', false],
			'missing'                    => [null, false],
		];
	}//end chains()

	/**
	 * Each chain is accepted or refused as its row says.
	 *
	 * @param mixed $chain    The chain of the answer
	 * @param bool  $accepted Whether Keepiq accepts it
	 *
	 * @return void
	 */
	#[DataProvider('chains')]
	public function testOnlyAnIntermediateAndARootAreAccepted(mixed $chain, bool $accepted): void {
		$isPemPair = new ReflectionMethod(FederatedCertificateService::class, 'isPemPair');

		$this->assertSame(expected: $accepted, actual: $isPemPair->invoke(null, $chain));
	}//end testOnlyAnIntermediateAndARootAreAccepted()
}//end class
