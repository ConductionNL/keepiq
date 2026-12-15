<?php

/**
 * Unit tests for EnvironmentLoginRequest: the deposit of a client admin login (REQ-ELH-003, REQ-ELH-004).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCA\Keepiq\Service\Handover\EnvironmentLoginRequest;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\DepositFolders;
use OCA\Keepiq\Service\RequestedFields;
use OCA\Keepiq\Service\SecretRequestService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The request is made per client and environment and filed in the client's folder.
 */
class EnvironmentLoginRequestTest extends TestCase {
	/**
	 * The secret requests.
	 *
	 * @var SecretRequestService&MockObject
	 */
	private SecretRequestService&MockObject $requests;

	/**
	 * The service under test.
	 *
	 * @param boolean     $staff  Whether the caller is handover staff
	 * @param string|null $folder The client's deposit folder
	 *
	 * @return EnvironmentLoginRequest
	 */
	private function service(bool $staff = true, ?string $folder = 'folder-klanten-zuiddrecht'): EnvironmentLoginRequest {
		$directory = $this->createMock(originalClassName: ClientDirectory::class);
		$directory->method('organisation')->willReturnCallback(
			static fn (string $staffUid, string $clientOrganisationId): ?array => ($clientOrganisationId === 'client-zuiddrecht') ? ['id' => 'client-zuiddrecht', 'name' => 'Gemeente Zuiddrecht'] : null
		);
		$directory->method('environment')->willReturnCallback(
			static fn (string $clientOrganisationId, string $environmentRef): ?array => ($environmentRef === 'zuiddrecht.conduction.cloud') ? ['ref' => $environmentRef, 'label' => 'Productie'] : null
		);

		$permission = $this->createMock(originalClassName: HandoverPermission::class);
		$permission->method('isHandoverStaff')->willReturn(value: $staff);

		$folders = $this->createMock(originalClassName: DepositFolders::class);
		$folders->method('folder')->willReturn(value: $folder);

		$this->requests = $this->createMock(originalClassName: SecretRequestService::class);

		return new EnvironmentLoginRequest(directory: $directory, permission: $permission, folders: $folders, requests: $this->requests);
	}//end service()

	/**
	 * Noor's request asks for username, password and url and lands in the Zuiddrecht folder.
	 *
	 * @return void
	 */
	public function testTheRequestIsFiledInTheClientFolder(): void {
		$service = $this->service();
		$request = new SecretRequest();
		$this->requests->expects($this->once())->method('createForUserVault')->with(
			$this->identicalTo('noor'),
			$this->callback(static fn (RequestedFields $fields): bool => $fields->names === ['login', 'key', 'url']),
			$this->callback(static fn (array $placeholder): bool => $placeholder['folderId'] === 'folder-klanten-zuiddrecht' && str_contains($placeholder['name'], 'zuiddrecht.conduction.cloud')),
			$this->isNull()
		)->willReturn(value: $request);

		$this->assertSame($request, $service->create(staffUid: 'noor', clientOrganisationId: 'client-zuiddrecht', environmentRef: 'zuiddrecht.conduction.cloud'));
	}//end testTheRequestIsFiledInTheClientFolder()

	/**
	 * Without a customer-service folder nothing is created, never a personal vault (REQ-ELH-004).
	 *
	 * @return void
	 */
	public function testNoFolderMeansNoRequest(): void {
		$service = $this->service(folder: null);
		$this->requests->expects($this->never())->method('createForUserVault');
		$this->assertRefused(service: $service, client: 'client-zuiddrecht', environment: 'zuiddrecht.conduction.cloud', status: 409, check: 'deposit_folder');
	}//end testNoFolderMeansNoRequest()

	/**
	 * Non-staff, another client and an unknown environment are refused before anything is written.
	 *
	 * @return void
	 */
	public function testOnlyStaffForAKnownClientAndEnvironment(): void {
		$this->assertRefused(service: $this->service(staff: false), client: 'client-zuiddrecht', environment: 'zuiddrecht.conduction.cloud', status: 403, check: 'staff');
		$this->assertRefused(service: $this->service(), client: 'client-elders', environment: 'zuiddrecht.conduction.cloud', status: 403, check: 'client');
		$this->assertRefused(service: $this->service(), client: 'client-zuiddrecht', environment: 'elders.conduction.cloud', status: 422, check: 'environment');
	}//end testOnlyStaffForAKnownClientAndEnvironment()

	/**
	 * Assert a refusal with a status and a check.
	 *
	 * @param EnvironmentLoginRequest $service     The service
	 * @param string                  $client      The client uuid
	 * @param string                  $environment The environment ref
	 * @param integer                 $status      The status
	 * @param string                  $check       The check
	 *
	 * @return void
	 */
	private function assertRefused(EnvironmentLoginRequest $service, string $client, string $environment, int $status, string $check): void {
		try {
			$service->create(staffUid: 'noor', clientOrganisationId: $client, environmentRef: $environment);
			$this->fail('The request was created');
		} catch (HandoverException $refused) {
			$this->assertSame($status, $refused->getStatus());
			$this->assertSame($check, $refused->getCheck());
		}
	}//end assertRefused()
}//end class
