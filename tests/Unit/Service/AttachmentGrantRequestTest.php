<?php

/**
 * Unit tests for AttachmentGrantRequest.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\AttachmentGrantRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Service\AttachmentGrantRequest
 */
class AttachmentGrantRequestTest extends TestCase {
	private function make(string $copy='copy-1', string $recipient='bob', string $key='wrapped', string $type='user'): AttachmentGrantRequest {
		return new AttachmentGrantRequest('att-1', 'alice', $copy, $recipient, $key, $type);
	}

	public function testCompleteUserRequestIsAccepted(): void {
		$this->make()->assertValid();
		$this->addToAssertionCount(1);
	}

	public function testApplicationRecipientIsAccepted(): void {
		$this->make(type: 'application')->assertValid();
		$this->addToAssertionCount(1);
	}

	public function testRecipientTypeDefaultsToUser(): void {
		$request = new AttachmentGrantRequest('att-1', 'alice', 'copy-1', 'bob', 'wrapped');
		$this->assertSame('user', $request->recipientType);
	}

	public static function incompleteProvider(): array {
		return [
			'no copy'    => ['', 'bob', 'wrapped'],
			'no recipient' => ['copy-1', '', 'wrapped'],
			'no key'     => ['copy-1', 'bob', ''],
		];
	}

	#[DataProvider('incompleteProvider')]
	public function testIncompleteRequestIsRefused(string $copy, string $recipient, string $key): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('copySecretId, recipientId, and wrappedFileKey are required');
		$this->make($copy, $recipient, $key)->assertValid();
	}

	public function testUnknownRecipientTypeIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('recipientType must be user or application');
		$this->make(type: 'group')->assertValid();
	}
}
