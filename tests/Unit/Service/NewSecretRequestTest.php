<?php

/**
 * Keepiq NewSecretRequest Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/secret-requests/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Service\NewSecretRequest;
use OCA\Keepiq\Service\RequestedFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The input of a new secret request, and its re-request and other-suite copies.
 */
#[CoversClass(NewSecretRequest::class)]
#[UsesClass(RequestedFields::class)]
class NewSecretRequestTest extends TestCase {

	/**
	 * A request for two fields with an expiry.
	 *
	 * @return NewSecretRequest
	 */
	private function request(): NewSecretRequest {
		return new NewSecretRequest(
			secretId: 'secret-1',
			encryptionSuiteId: 'suite-user',
			requestedFields: new RequestedFields(names: ['username', 'password']),
			expiresAt: new DateTime('2027-01-31 12:00:00'),
		);
	}//end request()

	/**
	 * A new request carries its input and is not a re-request; the expiry is optional.
	 *
	 * @return void
	 */
	public function testANewRequestCarriesItsInput(): void {
		$request = $this->request();

		$this->assertSame(expected: 'secret-1', actual: $request->secretId);
		$this->assertSame(expected: 'suite-user', actual: $request->encryptionSuiteId);
		$this->assertSame(expected: ['username', 'password'], actual: $request->requestedFields->names);
		$this->assertSame(expected: '2027-01-31 12:00:00', actual: $request->expiresAt?->format('Y-m-d H:i:s'));
		$this->assertFalse(condition: $request->isReRequest());
		$this->assertNull(actual: (new NewSecretRequest(secretId: 's', encryptionSuiteId: 'e', requestedFields: new RequestedFields(names: [])))->expiresAt);
	}//end testANewRequestCarriesItsInput()

	/**
	 * The re-request copy is marked, keeps the input, and leaves the original unmarked.
	 *
	 * @return void
	 */
	public function testAReRequestCopyIsMarkedAndLeavesTheOriginal(): void {
		$request = $this->request();
		$again = $request->asReRequest();

		$this->assertNotSame(expected: $request, actual: $again);
		$this->assertTrue(condition: $again->isReRequest());
		$this->assertFalse(condition: $request->isReRequest());
		$this->assertSame(expected: $request->secretId, actual: $again->secretId);
		$this->assertSame(expected: $request->requestedFields, actual: $again->requestedFields);
	}//end testAReRequestCopyIsMarkedAndLeavesTheOriginal()

	/**
	 * The other-suite copy changes only the suite and keeps the re-request mark.
	 *
	 * @return void
	 */
	public function testTheOtherSuiteCopyChangesOnlyTheSuite(): void {
		$request = $this->request();
		$plain = $request->withSuite(encryptionSuiteId: 'suite-app');
		$marked = $request->asReRequest()->withSuite(encryptionSuiteId: 'suite-app');

		$this->assertSame(expected: 'suite-app', actual: $plain->encryptionSuiteId);
		$this->assertSame(expected: 'suite-user', actual: $request->encryptionSuiteId);
		$this->assertSame(expected: $request->secretId, actual: $plain->secretId);
		$this->assertSame(expected: $request->requestedFields, actual: $plain->requestedFields);
		$this->assertSame(expected: $request->expiresAt, actual: $plain->expiresAt);
		$this->assertFalse(condition: $plain->isReRequest());
		$this->assertTrue(condition: $marked->isReRequest());
	}//end testTheOtherSuiteCopyChangesOnlyTheSuite()
}//end class
