<?php

/**
 * Log scan of the reveal path inside keepiq (REQ-HHD-008, handover-hardening
 * task 2.6, keepiq's part): a reveal and every way a reveal can fail run
 * through the real controller, service and sealer at debug level, and
 * everything keepiq writes on the way (log records with their context,
 * audit entries, notices, row changes, exception messages and traces with
 * their arguments) is scanned for the handed-over value and the content key.
 *
 * The run on a test instance, which also scans the web server logs and
 * portaliq's relay log, stays the evidence for the gate item `log_scan`.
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

use DateTime;
use OCA\Keepiq\Controller\PortalHandoverController;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalRequestGate;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalHandoverService;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\IRequest;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * Nothing keepiq writes while revealing holds the value or the key.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverRevealLogScanTest extends TestCase {
	private const ITEM = '7d1e2f30-4a5b-4c6d-8e9f-0a1b2c3d4e5f';
	private const CLIENT = 'client-zuiddrecht';
	private const VALUE = 'scan-me-9f8e7d6c5b4a-handover-value';

	/**
	 * Everything keepiq wrote during the run, as text.
	 *
	 * @var array<int, string>
	 */
	private array $written = [];

	/**
	 * The raw content key.
	 *
	 * @var string
	 */
	private string $key = '';

	/**
	 * Whether ICrypto can unwrap.
	 *
	 * @var bool
	 */
	private bool $unwrappable = true;

	/**
	 * Rows the conditional update finds.
	 *
	 * @var integer
	 */
	private int $claimable = 1;

	/**
	 * The previous zend.exception_ignore_args.
	 *
	 * @var string|false
	 */
	private string|false $ignoreArgs = false;

	/**
	 * Keep exception arguments, so a trace shows what a log line would show on a server that keeps them.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
		$this->key        = random_bytes(32);
	}//end setUp()

	/**
	 * Restore the ini setting.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ($this->ignoreArgs !== false) {
			ini_set('zend.exception_ignore_args', $this->ignoreArgs);
		}
	}//end tearDown()

	/**
	 * A sealed item for a client, under the test key.
	 *
	 * @param string $sealedFor The client the additional data names
	 *
	 * @return HandoverItem
	 */
	private function item(string $sealedFor=self::CLIENT): HandoverItem {
		$nonce = random_bytes(12);
		$tag   = '';
		$plain = (string)json_encode(['fields' => [['label' => 'API-sleutel', 'value' => self::VALUE]]]);
		$out   = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag, 'keepiq-handover-v1|' . self::ITEM . '|' . $sealedFor);

		$item = new HandoverItem();
		$item->setId(self::ITEM);
		$item->setHandoverId('handover-1');
		$item->setSecretId('secret-1');
		$item->setLabel('API-sleutel OpenRegister');
		$item->setStatus('sent');
		$item->setExpiresAt(new DateTime('+7 days'));
		$item->setCiphertext(base64_encode($out . $tag));
		$item->setNonce(base64_encode($nonce));
		$item->setWrappedKey('wrapped:' . base64_encode(base64_encode($this->key)));
		return $item;
	}//end item()

	/**
	 * The handover of the item.
	 *
	 * @return Handover
	 */
	private function handover(): Handover {
		$handover = new Handover();
		$handover->setId('handover-1');
		$handover->setClientOrganisationId(self::CLIENT);
		$handover->setClientOrganisationName('Gemeente Zuiddrecht');
		$handover->setCreatedBy('noor');
		$handover->setConfirmationRequired(true);
		$handover->setRecipients((string)json_encode([['subjectRef' => 'portal:fatima', 'name' => 'Fatima el Idrissi']]));
		return $handover;
	}//end handover()

	/**
	 * Record a call's arguments as written text.
	 *
	 * @param string            $where What was called
	 * @param array<int, mixed> $args  Its arguments
	 *
	 * @return void
	 */
	private function record(string $where, array $args): void {
		$this->written[] = $where . ' ' . print_r($args, true);
	}//end record()

	/**
	 * The controller over the real service and sealer; every writer records what it gets.
	 *
	 * @param HandoverItem $item The item the scope finds
	 *
	 * @return PortalHandoverController
	 */
	private function controller(HandoverItem $item): PortalHandoverController {
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(
			function (string $wrapped): string {
				if ($this->unwrappable === false) {
					throw new RuntimeException('HMAC does not match.');
				}

				return (string)base64_decode(substr($wrapped, 8));
			}
		);

		$handover = $this->handover();
		$scope    = $this->createStub(PortalItemScope::class);
		$scope->method('find')->willReturnCallback(fn (): array => [$item, $handover]);

		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('updateWhereStatus')->willReturnCallback(
			function (...$args): int {
				$this->record(where: 'row', args: $args);
				$claimed         = $this->claimable;
				$this->claimable = 0;
				return $claimed;
			}
		);

		$audit = $this->createStub(HandoverAudit::class);
		$audit->method('item')->willReturnCallback(fn (...$args) => $this->record(where: 'audit', args: $args));
		$expiry = $this->createStub(HandoverExpiry::class);
		$expiry->method('expire')->willReturnCallback(
			function (...$args): bool {
				$this->record(where: 'expiry', args: $args);
				return true;
			}
		);
		$notices = $this->createStub(HandoverNotices::class);
		$notices->method('staff')->willReturnCallback(fn (...$args) => $this->record(where: 'notice', args: $args));

		$service = new PortalHandoverService(
			scope: $scope,
			items: $items,
			sealer: new HandoverSealer(crypto: $crypto),
			expiry: $expiry,
			audit: $audit,
			notices: $notices,
			rotation: $this->createStub(RotationRequestService::class),
		);

		$gate = $this->createMock(PortalRequestGate::class);
		$gate->method('admit')->willReturn(new PortalSubject(subjectRef: 'portal:fatima', clientOrganisationId: self::CLIENT, trust: 'substantial', name: 'Fatima el Idrissi'));

		return new PortalHandoverController(
			$this->createStub(IRequest::class),
			$gate,
			$this->createStub(PortalHandoverList::class),
			$service,
			$this->createStub(RotationRequestService::class),
			$this->logger()
		);
	}//end controller()

	/**
	 * A debug-level logger that records every line with its context.
	 *
	 * @return AbstractLogger
	 */
	private function logger(): AbstractLogger {
		$written = &$this->written;
		return new class($written) extends AbstractLogger {
			/**
			 * The shared record.
			 *
			 * @var array<int, string>
			 */
			private array $written;

			/**
			 * Constructor.
			 *
			 * @param array<int, string> $written The shared record
			 */
			public function __construct(array &$written) {
				$this->written = &$written;
			}//end __construct()

			/**
			 * Record a line.
			 *
			 * @param mixed                $level   The level
			 * @param string|Stringable    $message The message
			 * @param array<string, mixed> $context The context
			 *
			 * @return void
			 */
			public function log($level, string|Stringable $message, array $context=[]): void {
				$this->written[] = 'log ' . $level . ' ' . $message . ' ' . print_r($context, true);
			}//end log()
		};
	}//end logger()

	/**
	 * Fail when anything written holds the value or the key, in any of the encodings that travel.
	 *
	 * @return void
	 */
	private function assertNothingLeaked(): void {
		$needles = [
			'value' => self::VALUE,
			'raw key' => $this->key,
			'base64 key' => base64_encode($this->key),
			'hex key' => bin2hex($this->key),
		];
		$this->assertNotEmpty($this->written, 'The run wrote nothing, so the scan proves nothing');
		foreach ($this->written as $line) {
			foreach ($needles as $what => $needle) {
				$this->assertStringNotContainsString($needle, $line, 'The ' . $what . ' was written: ' . substr($line, 0, 120));
			}
		}
	}//end assertNothingLeaked()

	/**
	 * A reveal returns the value once, and only in its answer.
	 *
	 * @return void
	 */
	public function testARevealWritesNeitherTheValueNorTheKey(): void {
		$controller = $this->controller(item: $this->item());

		$response = $controller->reveal(self::ITEM);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame(self::VALUE, $response->getData()['fields'][0]['value']);

		$this->assertNothingLeaked();
	}//end testARevealWritesNeitherTheValueNorTheKey()

	/**
	 * The second reveal of the same item is refused, logged, and carries nothing.
	 *
	 * @return void
	 */
	public function testALostRaceWritesNothingSecret(): void {
		$item = $this->item();
		$this->controller(item: $item)->reveal(self::ITEM);
		$this->claimable = 0;
		$item->setStatus('sent');

		$response = $this->controller(item: $item)->reveal(self::ITEM);
		$this->assertSame(404, $response->getStatus());
		$this->assertStringNotContainsString(self::VALUE, (string)json_encode($response->getData()));

		$this->assertNothingLeaked();
	}//end testALostRaceWritesNothingSecret()

	/**
	 * Additional data that does not verify: the item id and the check are written, nothing else.
	 *
	 * @return void
	 */
	public function testAFailedOpenWritesOnlyTheIdAndTheCheck(): void {
		$response = $this->controller(item: $this->item(sealedFor: 'another-client'))->reveal(self::ITEM);
		$this->assertSame(404, $response->getStatus());

		$joined = implode("\n", $this->written);
		$this->assertStringContainsString(self::ITEM, $joined);
		$this->assertStringContainsString('open_failed', $joined);
		$this->assertNothingLeaked();
	}//end testAFailedOpenWritesOnlyTheIdAndTheCheck()

	/**
	 * An instance secret that changed: the item expires as key_unavailable and nothing secret is written.
	 *
	 * @return void
	 */
	public function testAnUnavailableKeyWritesNothingSecret(): void {
		$this->unwrappable = false;
		$response          = $this->controller(item: $this->item())->reveal(self::ITEM);
		$this->assertSame(404, $response->getStatus());

		$this->assertStringContainsString('key_unavailable', implode("\n", $this->written));
		$this->assertNothingLeaked();
	}//end testAnUnavailableKeyWritesNothingSecret()

	/**
	 * The exception the sealer throws on a failed open, as a server log would print it with
	 * its trace and arguments, holds neither the value nor the key.
	 *
	 * @return void
	 */
	public function testTheSealersExceptionTraceHoldsNoKey(): void {
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(fn (string $wrapped): string => (string)base64_decode(substr($wrapped, 8)));
		$sealer = new HandoverSealer(crypto: $crypto);

		try {
			$sealer->open(item: $this->item(sealedFor: 'another-client'), clientOrganisationId: self::CLIENT);
			$this->fail('A wrongly bound item opened');
		} catch (HandoverException $failure) {
			$this->assertSame('open_failed', $failure->getCheck());
			$this->written[] = $this->printed(failure: $failure);
		}

		$this->assertNothingLeaked();
	}//end testTheSealersExceptionTraceHoldsNoKey()

	/**
	 * An exception with its chain, trace and scalar trace arguments, as text.
	 *
	 * @param Throwable $failure The exception
	 *
	 * @return string
	 */
	private function printed(Throwable $failure): string {
		$text = '';
		for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
			$text .= get_class($current) . ': ' . $current->getMessage() . "\n" . $current->getTraceAsString() . "\n";
			foreach ($current->getTrace() as $frame) {
				foreach ($frame['args'] ?? [] as $arg) {
					if (is_scalar($arg) === true) {
						$text .= (string)$arg . "\n";
					}
				}
			}
		}

		return $text;
	}//end printed()
}//end class
