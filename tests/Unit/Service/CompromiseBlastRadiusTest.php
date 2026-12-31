<?php

/**
 * Unit tests for CompromiseBlastRadius, the collector a compromise force-revoke fills.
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
use OCA\Keepiq\Service\CompromiseBlastRadius;
use PHPUnit\Framework\TestCase;

/**
 * Asserts the collector keeps what it is given, in order, and counts failures.
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
 */
class CompromiseBlastRadiusTest extends TestCase {

	/**
	 * A secret with a name so two of them can be told apart.
	 *
	 * @param string $title The secret name
	 *
	 * @return Secret
	 */
	private function secret(string $title): Secret {
		$secret = new Secret();
		$secret->setName($title);

		return $secret;
	}//end secret()

	/**
	 * A fresh collector holds nothing and counts no failure.
	 *
	 * @return void
	 */
	public function testANewCollectorIsEmpty(): void {
		$radius = new CompromiseBlastRadius();

		$this->assertSame(expected: [], actual: $radius->getSealed());
		$this->assertSame(expected: [], actual: $radius->getOutbound());
		$this->assertSame(expected: [], actual: $radius->getGrantors());
		$this->assertSame(expected: 0, actual: $radius->getFailures());
	}//end testANewCollectorIsEmpty()

	/**
	 * A sealed secret keeps the secret its warning points at, in the order added.
	 *
	 * @return void
	 */
	public function testSealedSecretsKeepTheirWarningTargetInOrder(): void {
		$radius = new CompromiseBlastRadius();
		$copy   = $this->secret(title: 'copy');
		$source = $this->secret(title: 'source');
		$own    = $this->secret(title: 'own');

		$radius->addSealed(secret: $copy, target: $source);
		$radius->addSealed(secret: $own, target: $own);

		$sealed = $radius->getSealed();
		$this->assertCount(expectedCount: 2, haystack: $sealed);
		$this->assertSame(expected: $copy, actual: $sealed[0]['secret']);
		$this->assertSame(expected: $source, actual: $sealed[0]['target']);
		$this->assertSame(expected: $own, actual: $sealed[1]['secret']);
		$this->assertSame(expected: $own, actual: $sealed[1]['target']);
	}//end testSealedSecretsKeepTheirWarningTargetInOrder()

	/**
	 * An outbound copy is listed with the user who holds it.
	 *
	 * @return void
	 */
	public function testOutboundCopiesNameTheirHolder(): void {
		$radius = new CompromiseBlastRadius();
		$copy   = $this->secret(title: 'shared');

		$radius->addOutbound(recipientId: 'bob', copy: $copy);

		$this->assertSame(expected: [['recipientId' => 'bob', 'copy' => $copy]], actual: $radius->getOutbound());
	}//end testOutboundCopiesNameTheirHolder()

	/**
	 * An exposed grantor is listed with the revoked contact.
	 *
	 * @return void
	 */
	public function testGrantorsNameTheRevokedContact(): void {
		$radius = new CompromiseBlastRadius();

		$radius->addGrantor(grantorId: 'alice', granteeId: 'mallory');
		$radius->addGrantor(grantorId: 'carol', granteeId: 'mallory');

		$this->assertSame(expected: [
				['grantorId' => 'alice', 'granteeId' => 'mallory'],
				['grantorId' => 'carol', 'granteeId' => 'mallory'],
			], actual: $radius->getGrantors());
	}//end testGrantorsNameTheRevokedContact()

	/**
	 * Each failed lookup adds one to the gap count, and nothing else changes.
	 *
	 * @return void
	 */
	public function testFailuresAreCountedOneByOne(): void {
		$radius = new CompromiseBlastRadius();

		$radius->addFailure();
		$radius->addFailure();
		$radius->addFailure();

		$this->assertSame(expected: 3, actual: $radius->getFailures());
		$this->assertSame(expected: [], actual: $radius->getSealed());
		$this->assertSame(expected: [], actual: $radius->getOutbound());
		$this->assertSame(expected: [], actual: $radius->getGrantors());
	}//end testFailuresAreCountedOneByOne()
}//end class
