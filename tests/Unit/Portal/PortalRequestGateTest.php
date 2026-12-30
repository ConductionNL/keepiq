<?php

/**
 * Unit tests for PortalRequestGate: the switch, the client claim, trust substantial, one use of a jti, the administrator role, and the limits (REQ-PHO-005, REQ-PHO-005c, REQ-COS-004, REQ-HHD-005).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Portal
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

namespace OCA\Keepiq\Tests\Unit\Portal;

use OCA\Keepiq\Db\UsedProofNonceMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalAssertionVerifier;
use OCA\Keepiq\Portal\PortalRequestGate;
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCP\IRequest;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Who reaches the portal endpoints.
 */
class PortalRequestGateTest extends TestCase {
	/**
	 * Whether handovers are on.
	 *
	 * @var bool
	 */
	private bool $enabled = true;

	/**
	 * The claims the verifier returns, or null.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $claims = null;

	/**
	 * Taken jtis.
	 *
	 * @var array<string, true>
	 */
	private array $taken = [];

	/**
	 * Whether the subject is an administrator.
	 *
	 * @var bool
	 */
	private bool $administrator = true;

	/**
	 * The limiter.
	 *
	 * @var ILimiter&Stub
	 */
	private ILimiter $limiter;

	/**
	 * The gate with fakes.
	 *
	 * @return PortalRequestGate
	 */
	private function gate(): PortalRequestGate {
		$verifier = $this->createStub(PortalAssertionVerifier::class);
		$verifier->method('verify')->willReturnCallback(fn (): ?array => $this->claims);
		$settings = $this->createStub(HandoverSettings::class);
		$settings->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$settings->method('minTrust')->willReturn('substantial');
		$directory = $this->createStub(ClientDirectory::class);
		$directory->method('administrator')->willReturnCallback(
			fn (string $client, string $ref): ?array => ($this->administrator === true ? ['subjectRef' => $ref, 'name' => 'Fatima el Idrissi', 'isAdministrator' => true] : null)
		);
		$jtis = $this->createStub(UsedProofNonceMapper::class);
		$jtis->method('claim')->willReturnCallback(
			function (string $hash): bool {
				if (isset($this->taken[$hash]) === true) {
					return false;
				}

				$this->taken[$hash] = true;
				return true;
			}
		);
		$this->limiter ??= $this->createStub(ILimiter::class);

		return new PortalRequestGate(
			verifier: $verifier,
			settings: $settings,
			directory: $directory,
			usedJtis: $jtis,
			throttler: $this->createStub(IThrottler::class),
			limiter: $this->limiter,
		);
	}//end gate()

	/**
	 * A request carrying an assertion header.
	 *
	 * @return IRequest
	 */
	private function request(): IRequest {
		$request = $this->createStub(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('198.51.100.7');
		$request->method('getHeader')->willReturn('header.payload.signature');
		return $request;
	}//end request()

	/**
	 * Claims of a verified assertion.
	 *
	 * @param array<string, mixed> $override Changes
	 *
	 * @return array<string, mixed>
	 */
	private function verified(array $override = []): array {
		return array_merge(['sub' => 'portal:fatima', 'trust' => 'substantial', 'jti' => 'jti-' . count($this->taken), 'exp' => time() + 50, 'clientOrganisation' => 'client-zuiddrecht'], $override);
	}//end verified()

	/**
	 * A verified administrator is admitted with the client from the claim.
	 *
	 * @return void
	 */
	public function testAVerifiedAdministratorIsAdmitted(): void {
		$this->claims = $this->verified();
		$subject      = $this->gate()->admit(request: $this->request(), action: PortalRequestGate::ACTION_REVEAL);
		$this->assertSame('portal:fatima', $subject->subjectRef);
		$this->assertSame('client-zuiddrecht', $subject->clientOrganisationId);
		$this->assertSame('Fatima el Idrissi', $subject->name);
	}//end testAVerifiedAdministratorIsAdmitted()

	/**
	 * Turning handovers off stops reveals at once.
	 *
	 * @return void
	 */
	public function testTurningOffStopsReveals(): void {
		$this->enabled = false;
		$this->claims  = $this->verified();
		$this->assertCheck(check: 'disabled', action: PortalRequestGate::ACTION_REVEAL);
	}//end testTurningOffStopsReveals()

	/**
	 * An assertion that does not verify.
	 *
	 * @return void
	 */
	public function testAnUnverifiedAssertion(): void {
		$this->assertCheck(check: 'assertion', action: PortalRequestGate::ACTION_LIST);
	}//end testAnUnverifiedAssertion()

	/**
	 * Without the client claim there is no access.
	 *
	 * @return void
	 */
	public function testWithoutTheClientClaim(): void {
		$this->claims = $this->verified(override: ['clientOrganisation' => '']);
		$this->assertCheck(check: 'client_claim', action: PortalRequestGate::ACTION_LIST);
	}//end testWithoutTheClientClaim()

	/**
	 * A password-only session cannot reveal, and the refusal carries the subject for the audit.
	 *
	 * @return void
	 */
	public function testTrustLowCannotReveal(): void {
		$this->claims = $this->verified(override: ['trust' => 'low']);
		$refused      = $this->assertCheck(check: 'trust', action: PortalRequestGate::ACTION_REVEAL);
		$this->assertSame(['subjectRef' => 'portal:fatima', 'clientOrganisationId' => 'client-zuiddrecht'], $refused->getContext());
	}//end testTrustLowCannotReveal()

	/**
	 * Trust low may still list.
	 *
	 * @return void
	 */
	public function testTrustLowMayList(): void {
		$this->claims = $this->verified(override: ['trust' => 'low']);
		$this->assertSame('portal:fatima', $this->gate()->admit(request: $this->request(), action: PortalRequestGate::ACTION_LIST)->subjectRef);
	}//end testTrustLowMayList()

	/**
	 * An assertion presented twice reveals nothing the second time.
	 *
	 * @return void
	 */
	public function testAReplayedAssertion(): void {
		$this->claims = $this->verified(override: ['jti' => 'once']);
		$gate         = $this->gate();
		$gate->admit(request: $this->request(), action: PortalRequestGate::ACTION_REVEAL);
		$this->assertCheck(check: 'replay', action: PortalRequestGate::ACTION_REVEAL, gate: $gate);
	}//end testAReplayedAssertion()

	/**
	 * A colleague whose administrator role was removed cannot reveal.
	 *
	 * @return void
	 */
	public function testARemovedAdministrator(): void {
		$this->administrator = false;
		$this->claims        = $this->verified();
		$this->assertCheck(check: 'role', action: PortalRequestGate::ACTION_REVEAL);
	}//end testARemovedAdministrator()

	/**
	 * Over the limit answers 429.
	 *
	 * @return void
	 */
	public function testOverTheLimit(): void {
		$this->limiter = $this->createStub(ILimiter::class);
		$this->limiter->method('registerAnonRequest')->willThrowException($this->createStub(IRateLimitExceededException::class));
		$this->claims = $this->verified();
		$refused      = $this->assertCheck(check: 'throttled', action: PortalRequestGate::ACTION_REVEAL);
		$this->assertSame(429, $refused->getStatus());
	}//end testOverTheLimit()

	/**
	 * The reveal limits of design D3.
	 *
	 * @return void
	 */
	public function testTheRevealLimits(): void {
		$this->assertSame([10, 30], PortalRequestGate::LIMITS[PortalRequestGate::ACTION_REVEAL]);
		$this->assertSame([120, 0], PortalRequestGate::LIMITS[PortalRequestGate::ACTION_LIST]);
		$this->assertSame([20, 0], PortalRequestGate::LIMITS[PortalRequestGate::ACTION_ROTATION]);
	}//end testTheRevealLimits()

	/**
	 * Assert a refusal with a check.
	 *
	 * @param string                 $check  The check
	 * @param string                 $action The action
	 * @param PortalRequestGate|null $gate   A gate to reuse
	 *
	 * @return HandoverException
	 */
	private function assertCheck(string $check, string $action, ?PortalRequestGate $gate = null): HandoverException {
		try {
			($gate ?? $this->gate())->admit(request: $this->request(), action: $action);
		} catch (HandoverException $refused) {
			$this->assertSame($check, $refused->getCheck());
			if ($check !== 'throttled') {
				$this->assertSame(404, $refused->getStatus());
			}

			return $refused;
		}

		$this->fail('The request was admitted');
	}//end assertCheck()
}//end class
