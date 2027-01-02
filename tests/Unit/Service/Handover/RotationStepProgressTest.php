<?php

/**
 * Tests for RotationStepProgress.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/declarative-pages-g2-handover-rotation/specs/declarative-pages/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Service\Handover\RotationStepProgress;
use PHPUnit\Framework\TestCase;

/**
 * The step a rotation request waits on.
 */
final class RotationStepProgressTest extends TestCase {

	/**
	 * The steps come in order, and the current one moves as each is done.
	 *
	 * @return void
	 */
	public function testTheCurrentStepFollowsTheDoneSteps(): void {
		$request = new RotationRequest();
		$steps   = (new RotationStepProgress())->forRequest(request: $request)['steps'];
		$this->assertSame(expected: ['vault', 'target', 'handover'], actual: array_column($steps, 'id'));
		$this->assertSame(expected: 'vault', actual: (new RotationStepProgress())->forRequest(request: $request)['currentStep']);

		$request->setStepVaultAt(new DateTime());
		$this->assertSame(expected: 'target', actual: (new RotationStepProgress())->forRequest(request: $request)['currentStep']);

		$request->setStepTargetAt(new DateTime());
		$this->assertSame(expected: 'handover', actual: (new RotationStepProgress())->forRequest(request: $request)['currentStep']);

		$request->setStepHandoverAt(new DateTime());
		$this->assertSame(expected: '', actual: (new RotationStepProgress())->forRequest(request: $request)['currentStep']);
	}//end testTheCurrentStepFollowsTheDoneSteps()

	/**
	 * Skipped steps count as done, so the request waits on the handover.
	 *
	 * @return void
	 */
	public function testSkippedStepsWaitOnTheHandover(): void {
		$request = new RotationRequest();
		$request->setStepsSkipped(true);

		$progress = (new RotationStepProgress())->forRequest(request: $request);
		$this->assertSame(expected: 'handover', actual: $progress['currentStep']);
		$this->assertTrue(condition: $progress['vaultDone']);
		$this->assertTrue(condition: $progress['targetDone']);
	}//end testSkippedStepsWaitOnTheHandover()

	/**
	 * The done flags follow the step dates when nothing was skipped.
	 *
	 * @return void
	 */
	public function testTheDoneFlagsFollowTheStepDates(): void {
		$request = new RotationRequest();
		$request->setStepVaultAt(new DateTime());

		$progress = (new RotationStepProgress())->forRequest(request: $request);
		$this->assertTrue(condition: $progress['vaultDone']);
		$this->assertFalse(condition: $progress['targetDone']);
	}//end testTheDoneFlagsFollowTheStepDates()
}//end class
