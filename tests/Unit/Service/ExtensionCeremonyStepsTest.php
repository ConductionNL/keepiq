<?php

/**
 * Unit tests for ExtensionCeremonySteps.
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

use Cose\Algorithm\Manager as AlgorithmManager;
use OCA\Keepiq\Service\ExtensionCeremonySteps;
use OCA\Keepiq\Service\TrustedExtensionOrigin;
use OCA\Keepiq\Service\TrustedExtensionOrigins;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\CeremonyStep\CeremonyStepManager;
use Webauthn\CeremonyStep\CheckAlgorithm;
use Webauthn\CeremonyStep\CheckAllowedCredentialList;
use Webauthn\CeremonyStep\CheckAttestationFormatIsKnownAndValid;
use Webauthn\CeremonyStep\CheckChallenge;
use Webauthn\CeremonyStep\CheckCounter;
use Webauthn\CeremonyStep\CheckSignature;
use Webauthn\CeremonyStep\CheckTopOrigin;
use Webauthn\CeremonyStep\CheckUserHandle;

/**
 * Tests for ExtensionCeremonySteps.
 *
 * The step lists decide which origins a passkey ceremony accepts, so the
 * tests read the steps back and check the extension origin check stands in
 * for the stock origin check in both ceremonies.
 */
class ExtensionCeremonyStepsTest extends TestCase {

	/**
	 * Skip when the WebAuthn library of the Nextcloud server is not loaded.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(CeremonyStepManager::class) === false) {
			$this->markTestSkipped('Needs the WebAuthn library from the Nextcloud server (3rdparty)');
		}
	}//end setUp()

	/**
	 * The class names of the steps of a manager, in the order they run.
	 *
	 * @param CeremonyStepManager $manager The manager
	 *
	 * @return array<int, string> The step class names
	 */
	private function stepClasses(CeremonyStepManager $manager): array {
		$property = new ReflectionProperty(CeremonyStepManager::class, 'steps');
		return array_map(static fn (object $step): string => $step::class, $property->getValue($manager));
	}//end stepClasses()

	/**
	 * A set of steps built over a mocked origin list.
	 *
	 * @return ExtensionCeremonySteps The steps
	 */
	private function steps(): ExtensionCeremonySteps {
		return new ExtensionCeremonySteps(origins: $this->createMock(TrustedExtensionOrigins::class));
	}//end steps()

	/**
	 * The creation ceremony checks the extension origin right after the challenge and the attestation format last-but-three.
	 *
	 * @return void
	 */
	public function testCreationChecksTheExtensionOriginAfterTheChallenge(): void {
		$classes = $this->stepClasses($this->steps()->creation($this->createMock(AttestationStatementSupportManager::class)));

		$this->assertCount(14, $classes);
		$this->assertSame(CheckChallenge::class, $classes[1]);
		$this->assertSame(TrustedExtensionOrigin::class, $classes[2]);
		$this->assertSame(CheckTopOrigin::class, $classes[3]);
		$this->assertContains(CheckAlgorithm::class, $classes);
		$this->assertContains(CheckAttestationFormatIsKnownAndValid::class, $classes);
		$this->assertNotContains(CheckSignature::class, $classes);
	}//end testCreationChecksTheExtensionOriginAfterTheChallenge()

	/**
	 * The request ceremony starts with the credential list and the user handle and ends with the signature and counter.
	 *
	 * @return void
	 */
	public function testRequestChecksTheCredentialsFirstAndTheSignatureLast(): void {
		$classes = $this->stepClasses($this->steps()->request(AlgorithmManager::create()));

		$this->assertCount(13, $classes);
		$this->assertSame(CheckAllowedCredentialList::class, $classes[0]);
		$this->assertSame(CheckUserHandle::class, $classes[1]);
		$this->assertSame(TrustedExtensionOrigin::class, $classes[4]);
		$this->assertSame(CheckTopOrigin::class, $classes[5]);
		$this->assertSame(CheckSignature::class, $classes[11]);
		$this->assertSame(CheckCounter::class, $classes[12]);
		$this->assertNotContains(CheckAttestationFormatIsKnownAndValid::class, $classes);
	}//end testRequestChecksTheCredentialsFirstAndTheSignatureLast()

	/**
	 * Each call builds its own manager, so one ceremony cannot change the other.
	 *
	 * @return void
	 */
	public function testEachCallBuildsANewManager(): void {
		$steps = $this->steps();
		$algorithms = AlgorithmManager::create();

		$this->assertNotSame($steps->request($algorithms), $steps->request($algorithms));
	}//end testEachCallBuildsANewManager()
}//end class
