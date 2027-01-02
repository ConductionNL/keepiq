<?php

/**
 * Tests for the Keepiq link parser.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Reference
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Reference;

use OCA\Keepiq\Reference\KeepiqLink;
use OCA\Keepiq\Reference\KeepiqLinkParser;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeepiqLinkParser::class)]
#[CoversClass(KeepiqLink::class)]
final class KeepiqLinkParserTest extends TestCase {

	private KeepiqLinkParser $parser;

	protected function setUp(): void {
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example.nl/');
		$this->parser = new KeepiqLinkParser($urls);
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function links(): array {
		return [
			'secret' => ['https://cloud.example.nl/apps/keepiq/secrets/s-1', KeepiqLink::KIND_SECRET, 's-1'],
			'secret with index.php' => ['https://cloud.example.nl/index.php/apps/keepiq/secrets/s-1?x=1', KeepiqLink::KIND_SECRET, 's-1'],
			'archived secret' => ['https://cloud.example.nl/apps/keepiq/archive/s-2', KeepiqLink::KIND_SECRET, 's-2'],
			'secret in a folder' => ['https://cloud.example.nl/apps/keepiq/folders/f-1/s-3', KeepiqLink::KIND_SECRET, 's-3'],
			'folder' => ['https://cloud.example.nl/apps/keepiq/folders/f-1', KeepiqLink::KIND_FOLDER, 'f-1'],
			'folder with slash' => ['https://cloud.example.nl/apps/keepiq/folders/f-1/', KeepiqLink::KIND_FOLDER, 'f-1'],
			'application' => ['https://cloud.example.nl/apps/keepiq/applications/a-1', KeepiqLink::KIND_APPLICATION, 'a-1'],
			'send' => ['https://cloud.example.nl/apps/keepiq/send/tok1', KeepiqLink::KIND_BEARER, 'tok1'],
			'link share' => ['https://cloud.example.nl/apps/keepiq/share/link/tok2', KeepiqLink::KIND_BEARER, 'tok2'],
			'share request' => ['https://cloud.example.nl/apps/keepiq/share/request/tok3', KeepiqLink::KIND_BEARER, 'tok3'],
		];
	}

	#[DataProvider('links')]
	public function testParsesEveryItemAndBearerRoute(string $url, string $kind, string $id): void {
		$link = $this->parser->parse($url);

		self::assertNotNull($link);
		self::assertSame($kind, $link->kind);
		self::assertSame($id, $link->id);
	}

	public function testRejectsOtherHostsAppsAndListRoutes(): void {
		self::assertNull($this->parser->parse('https://evil.example.com/apps/keepiq/secrets/s-1'));
		self::assertNull($this->parser->parse('https://cloud.example.nl/apps/files/secrets/s-1'));
		self::assertNull($this->parser->parse('https://cloud.example.nl/apps/keepiq/secrets'));
	}

	public function testCachePrefixIsPerItemAndCarriesNoToken(): void {
		$secret = $this->parser->parse('https://cloud.example.nl/apps/keepiq/archive/s-2');
		$send = $this->parser->parse('https://cloud.example.nl/apps/keepiq/send/tok1');

		self::assertSame('secret/s-2', $secret?->cachePrefix());
		self::assertSame('bearer', $send?->cachePrefix());
		self::assertTrue($send?->isBearer());
	}
}
