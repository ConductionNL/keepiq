<?php

/**
 * Keepiq RotationStepProgress
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Db\RotationRequest;

/**
 * The three approval steps of a rotation request and the one it waits on.
 *
 * @spec openspec/changes/declarative-pages-g2-handover-rotation/specs/declarative-pages/spec.md
 */
final class RotationStepProgress {

	/**
	 * The three approval steps, in order.
	 */
	private const STEPS = [
		['id' => 'vault', 'name' => 'Rotate in the vault'],
		['id' => 'target', 'name' => 'Change on the target'],
		['id' => 'handover', 'name' => 'Hand over the new item'],
	];

	/**
	 * The steps, the one the request waits on, and whether the vault and target steps are done.
	 *
	 * Skipped steps count as done, so a skipped request waits on the handover; once
	 * all three are done the current step is ''.
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return array{steps: list<array{id: string, name: string}>, currentStep: string, vaultDone: bool, targetDone: bool}
	 *
	 * @spec openspec/changes/declarative-pages-g2-handover-rotation/specs/declarative-pages/spec.md#scenario-the-page-is-a-detail-page-over-the-rotation-request-endpoint
	 */
	public function forRequest(RotationRequest $request): array {
		$done    = $this->doneSteps(request: $request);
		$current = array_search(needle: false, haystack: $done, strict: true);
		if (is_string($current) === false) {
			$current = '';
		}

		return [
			'steps'       => self::STEPS,
			'currentStep' => $current,
			'vaultDone'   => $done['vault'],
			'targetDone'  => $done['target'],
		];
	}//end forRequest()

	/**
	 * Whether each step is done, skipped steps counted as done.
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return array<string, bool> Done per step id, in step order.
	 */
	private function doneSteps(RotationRequest $request): array {
		$skipped = $request->getStepsSkipped() === true;

		return [
			'vault'    => $skipped || $request->getStepVaultAt() !== null,
			'target'   => $skipped || $request->getStepTargetAt() !== null,
			'handover' => $request->getStepHandoverAt() !== null,
		];
	}//end doneSteps()
}//end class
