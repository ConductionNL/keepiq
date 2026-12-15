<?php

/**
 * openapi.json is what scripts/generate-openapi.php generates, and the
 * generator reads the statuses a controller method declares with
 * `@openapi-status`.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Contract
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;

/**
 * Runs the generator as CI would, on the app and on a one-controller fixture app.
 *
 * @coversNothing
 */
class OpenApiGenerationTest extends TestCase {

	/**
	 * The fixture app directory of the running test.
	 *
	 * @var string|null
	 */
	private ?string $fixture = null;

	/**
	 * Removes the fixture app.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ($this->fixture !== null) {
			self::remove(path: $this->fixture);
			$this->fixture = null;
		}

		parent::tearDown();
	}//end tearDown()

	/**
	 * The committed openapi.json equals a fresh generation.
	 *
	 * @return void
	 */
	public function testTheCommittedDocumentIsAFreshGeneration(): void {
		[$exit, $stderr] = self::generate(arguments: ['--check']);

		$this->assertSame(
			expected: 0,
			actual: $exit,
			message: "openapi.json is not what scripts/generate-openapi.php generates. Run `composer openapi:check` to see why, "
				."and `php scripts/generate-openapi.php` to regenerate it. Never edit openapi.json by hand: declare a status "
				."the script cannot see with an @openapi-status tag on the controller method.\n".$stderr
		);
	}//end testTheCommittedDocumentIsAFreshGeneration()

	/**
	 * A status that comes from a helper method fails the run until the route method declares it.
	 *
	 * @return void
	 */
	public function testAStatusFromAHelperNeedsATag(): void {
		$this->fixture(doc: '', body: 'return $this->missing();');

		[$exit, $stderr] = self::generate(arguments: ['--root='.$this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'FixtureController::show (GET /api/v1/things/{id})', haystack: $stderr);
		$this->assertStringContainsString(needle: '404 in missing()', haystack: $stderr);
		$this->assertFileDoesNotExist(filename: $this->fixture.'/openapi.json');
	}//end testAStatusFromAHelperNeedsATag()

	/**
	 * A status passed as an expression fails the run until the route method declares it.
	 *
	 * @return void
	 */
	public function testAStatusExpressionNeedsATag(): void {
		$this->fixture(doc: '', body: '$status = 409; return new JSONResponse(data: [], statusCode: $status);');

		[$exit, $stderr] = self::generate(arguments: ['--root='.$this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'status $status', haystack: $stderr);
	}//end testAStatusExpressionNeedsATag()

	/**
	 * The codes of every @openapi-status tag join the ones the body names.
	 *
	 * @return void
	 */
	public function testTaggedStatusesAreDocumented(): void {
		$this->fixture(
			doc: "\t * @openapi-status 404\n\t * @openapi-status 409 423\n",
			body: 'if ($id === \'\') { return new JSONResponse(data: [], statusCode: Http::STATUS_BAD_REQUEST); } return $this->missing();'
		);

		[$exit, $stderr] = self::generate(arguments: ['--root='.$this->fixture]);

		$this->assertSame(expected: 0, actual: $exit, message: $stderr);
		$document = json_decode((string) file_get_contents($this->fixture.'/openapi.json'), true);
		$this->assertSame(
			expected: ['200', '400', '401', '404', '409', '423'],
			actual: array_map('strval', array_keys($document['paths']['/things/{id}']['get']['responses']))
		);
		$this->assertSame(expected: 'Show a thing', actual: $document['paths']['/things/{id}']['get']['summary']);
	}//end testTaggedStatusesAreDocumented()

	/**
	 * A tag with an unknown status code, or none, fails the run.
	 *
	 * @param string $tag The tag line.
	 *
	 * @return void
	 *
	 * @dataProvider wrongTags
	 */
	public function testAWrongTagFails(string $tag): void {
		$this->fixture(doc: "\t * $tag\n", body: 'return $this->missing();');

		[$exit, $stderr] = self::generate(arguments: ['--root='.$this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'FixtureController::show: @openapi-status names', haystack: $stderr);
	}//end testAWrongTagFails()

	/**
	 * Tags the generator refuses.
	 *
	 * @return array<string,array{string}>
	 */
	public static function wrongTags(): array {
		return [
			'unknown code' => ['@openapi-status 404 299'],
			'not a code'   => ['@openapi-status 404 notfound'],
			'no code'      => ['@openapi-status'],
		];
	}//end wrongTags()

	/**
	 * Writes a fixture app with one /api/v1 route to FixtureController::show().
	 *
	 * @param string $doc  Docblock lines after the summary.
	 * @param string $body The body of show().
	 *
	 * @return void
	 */
	private function fixture(string $doc, string $body): void {
		$this->fixture = sys_get_temp_dir().'/keepiq-openapi-'.bin2hex(random_bytes(6));
		mkdir($this->fixture.'/appinfo', 0700, true);
		mkdir($this->fixture.'/lib/Controller', 0700, true);
		file_put_contents(
			$this->fixture.'/appinfo/routes.php',
			"<?php\nreturn ['routes' => [['name' => 'fixture#show', 'url' => '/api/v1/things/{id}', 'verb' => 'GET']]];\n"
		);
		file_put_contents($this->fixture.'/appinfo/info.xml', "<?xml version=\"1.0\"?>\n<info><version>1.0.0</version></info>\n");
		file_put_contents(
			$this->fixture.'/lib/Controller/FixtureController.php',
			"<?php\nclass FixtureController {\n"
			."\t/**\n\t * Show a thing.\n\t *\n$doc\t * @return JSONResponse\n\t */\n"
			."\tpublic function show(string \$id): JSONResponse {\n\t\t$body\n\t}\n\n"
			."\tprivate function missing(): JSONResponse {\n\t\treturn new JSONResponse(data: [], statusCode: Http::STATUS_NOT_FOUND);\n\t}\n}\n"
		);
	}//end fixture()

	/**
	 * Runs scripts/generate-openapi.php.
	 *
	 * @param list<string> $arguments The script's arguments.
	 *
	 * @return array{int,string} The exit code and what the script wrote to stderr.
	 */
	private static function generate(array $arguments): array {
		$process = proc_open(
			[PHP_BINARY, dirname(__DIR__, 3).'/scripts/generate-openapi.php', ...$arguments],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);
		self::assertIsResource(actual: $process);
		stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		return [proc_close($process), $stderr];
	}//end generate()

	/**
	 * Deletes a directory tree the test made.
	 *
	 * @param string $path The directory.
	 *
	 * @return void
	 */
	private static function remove(string $path): void {
		foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
			$child = $path.'/'.$entry;
			if (is_dir($child) === true) {
				self::remove(path: $child);
				continue;
			}

			unlink($child);
		}

		rmdir($path);
	}//end remove()
}//end class
