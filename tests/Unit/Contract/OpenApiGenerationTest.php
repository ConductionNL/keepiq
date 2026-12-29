<?php

/**
 * openapi.json is what scripts/generate-openapi.php generates,
 * and the generator reads the statuses a controller method declares with `@openapi-status`.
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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the generator as CI would, on the app and on a one-controller fixture app.
 */
#[CoversNothing]
class OpenApiGenerationTest extends TestCase {

	/**
	 * A fixture helper that answers 409.
	 */
	private const CONFLICT_HELPER = "\n\tprivate function conflict(): JSONResponse {\n"
		. "\t\treturn new JSONResponse(data: [], statusCode: Http::STATUS_CONFLICT);\n\t}\n";

	/**
	 * Fixture class constants: a status code, and a number that is not one.
	 */
	private const CONSTANTS = "\n\tprivate const STATUS_LOCKED = 423;\n\n\tprivate const MAX_LIMIT = 500;\n";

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
			message: 'openapi.json is not what scripts/generate-openapi.php generates. Run `composer openapi:check` to see why, '
				. 'and `php scripts/generate-openapi.php` to regenerate it. Never edit openapi.json by hand: declare a status '
				. "the script cannot see with an @openapi-status tag on the controller method.\n" . $stderr
		);
	}//end testTheCommittedDocumentIsAFreshGeneration()

	/**
	 * --check fails on a document that lost a response a fresh generation has.
	 *
	 * @return void
	 */
	public function testCheckFailsOnAStaleDocument(): void {
		$this->fixture(doc: "\t * @openapi-status 404\n", body: 'return $this->missing();');
		$this->assertSame(expected: 0, actual: self::generate(arguments: ['--root=' . $this->fixture])[0]);
		$this->assertSame(expected: 0, actual: self::generate(arguments: ['--check', '--root=' . $this->fixture])[0]);

		$this->editDocument(
			edit: static function (array $document): array {
				unset($document['paths']['/things/{id}']['get']['responses']['404']);
				return $document;
			}
		);
		[$exit, $stderr] = self::generate(arguments: ['--check', '--root=' . $this->fixture]);

		$this->assertSame(expected: 1, actual: $exit);
		$this->assertStringContainsString(needle: 'openapi.json differs from a fresh generation', haystack: $stderr);
	}//end testCheckFailsOnAStaleDocument()

	/**
	 * --check accepts a document whose only difference is info.version.
	 *
	 * @return void
	 */
	public function testCheckIgnoresInfoVersion(): void {
		$this->fixture(doc: "\t * @openapi-status 404\n", body: 'return $this->missing();');
		$this->assertSame(expected: 0, actual: self::generate(arguments: ['--root=' . $this->fixture])[0]);

		$this->editDocument(
			edit: static function (array $document): array {
				$document['info']['version'] = '0.0.1';
				return $document;
			}
		);
		[$exit, $stderr] = self::generate(arguments: ['--check', '--root=' . $this->fixture]);

		$this->assertSame(expected: 0, actual: $exit, message: $stderr);
		$this->assertStringContainsString(needle: '"version": "0.0.1"', haystack: (string)file_get_contents($this->fixture . '/openapi.json'));
	}//end testCheckIgnoresInfoVersion()

	/**
	 * A status that comes from a helper method fails the run until the route method declares it.
	 *
	 * @return void
	 */
	public function testAStatusFromAHelperNeedsATag(): void {
		$this->fixture(doc: '', body: 'return $this->missing();');

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'FixtureController::show (GET /api/v1/things/{id})', haystack: $stderr);
		$this->assertStringContainsString(needle: '404 in missing()', haystack: $stderr);
		$this->assertFileDoesNotExist(filename: $this->fixture . '/openapi.json');
	}//end testAStatusFromAHelperNeedsATag()

	/**
	 * A status passed as an expression fails the run until the route method declares it.
	 *
	 * @return void
	 */
	public function testAStatusExpressionNeedsATag(): void {
		$this->fixture(doc: '', body: '$status = 409; return new JSONResponse(data: [], statusCode: $status);');

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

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

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 0, actual: $exit, message: $stderr);
		$document = json_decode((string)file_get_contents($this->fixture . '/openapi.json'), true);
		$this->assertSame(
			expected: ['200', '400', '401', '404', '409', '423'],
			actual: array_map('strval', array_keys($document['paths']['/things/{id}']['get']['responses']))
		);
		$this->assertSame(expected: 'Show a thing', actual: $document['paths']['/things/{id}']['get']['summary']);
	}//end testTaggedStatusesAreDocumented()

	/**
	 * A tag does not cover a helper's code it leaves out: the run fails until the code is documented or declared unreachable.
	 *
	 * @return void
	 */
	public function testATaggedMethodStillNeedsEveryHelperCode(): void {
		$this->fixture(doc: "\t * @openapi-status 404\n", body: 'return $this->conflict();', helpers: self::CONFLICT_HELPER);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: '409 in conflict()', haystack: $stderr);
	}//end testATaggedMethodStillNeedsEveryHelperCode()

	/**
	 * A helper's code declared in @openapi-status-unreachable passes and stays out of the document.
	 *
	 * @return void
	 */
	public function testAnUnreachableCodeIsAccepted(): void {
		$this->fixture(
			doc: "\t * @openapi-status 404\n\t * @openapi-status-unreachable 409\n",
			body: 'return $this->conflict();',
			helpers: self::CONFLICT_HELPER
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 0, actual: $exit, message: $stderr);
		$this->assertSame(expected: ['200', '401', '404'], actual: $this->documentedStatuses());
	}//end testAnUnreachableCodeIsAccepted()

	/**
	 * A code cannot be both documented and declared unreachable.
	 *
	 * @return void
	 */
	public function testACodeCannotBeDocumentedAndUnreachable(): void {
		$this->fixture(
			doc: "\t * @openapi-status 404 409\n\t * @openapi-status-unreachable 409\n",
			body: 'return $this->conflict();',
			helpers: self::CONFLICT_HELPER
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: '@openapi-status-unreachable names 409, which the operation documents', haystack: $stderr);
	}//end testACodeCannotBeDocumentedAndUnreachable()

	/**
	 * `@openapi-status none` accepts a status expression and adds no code.
	 *
	 * @return void
	 */
	public function testNoneAcceptsAStatusExpression(): void {
		$this->fixture(
			doc: "\t * @openapi-status none\n",
			body: '$status = Http::STATUS_OK; return new JSONResponse(data: [], statusCode: $status);'
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 0, actual: $exit, message: $stderr);
		$this->assertSame(expected: ['200', '401'], actual: $this->documentedStatuses());
	}//end testNoneAcceptsAStatusExpression()

	/**
	 * Only an @openapi-status tag accepts a status expression: @openapi-status-unreachable alone does not.
	 *
	 * @return void
	 */
	public function testAnUnreachableTagDoesNotAcceptAStatusExpression(): void {
		$this->fixture(
			doc: "\t * @openapi-status-unreachable 409\n",
			body: 'if ($id === \'\') { return $this->conflict(); } return $this->locked();',
			helpers: self::CONFLICT_HELPER . "\n\tprivate function locked(): JSONResponse {\n"
				. "\t\t\$status = 423;\n\t\treturn new JSONResponse(data: [], statusCode: \$status);\n\t}\n"
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'status $status in locked()', haystack: $stderr);
	}//end testAnUnreachableTagDoesNotAcceptAStatusExpression()

	/**
	 * A STATUS_* constant of the class counts as its code in the route method, and a constant with another name does not.
	 *
	 * @return void
	 */
	public function testAStatusConstantOfTheClassIsDocumented(): void {
		$this->fixture(
			doc: '',
			body: '$limit = self::MAX_LIMIT; return new JSONResponse(data: [$limit], statusCode: self::STATUS_LOCKED);',
			helpers: self::CONSTANTS
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 0, actual: $exit, message: $stderr);
		$this->assertSame(expected: ['200', '401', '423'], actual: $this->documentedStatuses());
	}//end testAStatusConstantOfTheClassIsDocumented()

	/**
	 * A STATUS_* constant whose number is not in the script's STATUS list stays an expression, so it needs a tag.
	 *
	 * @return void
	 */
	public function testAStatusConstantOutsideTheStatusListNeedsATag(): void {
		$this->fixture(
			doc: '',
			body: 'return new JSONResponse(data: [], statusCode: self::STATUS_TEAPOT);',
			helpers: "\n\tprivate const STATUS_TEAPOT = 418;\n"
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'status self::STATUS_TEAPOT', haystack: $stderr);
	}//end testAStatusConstantOutsideTheStatusListNeedsATag()

	/**
	 * A helper's STATUS_* constant is checked like its Http::STATUS_* constants, also on a tagged method.
	 *
	 * @return void
	 */
	public function testAHelpersStatusConstantNeedsDocumenting(): void {
		$this->fixture(
			doc: "\t * @openapi-status 404\n",
			body: 'if ($id === \'\') { return $this->missing(); } return $this->locked();',
			helpers: self::CONSTANTS . "\n\tprivate function locked(): JSONResponse {\n"
				. "\t\treturn new JSONResponse(data: [], statusCode: static::STATUS_LOCKED);\n\t}\n"
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: '423 in locked()', haystack: $stderr);
	}//end testAHelpersStatusConstantNeedsDocumenting()

	/**
	 * A helper reached only through another helper, by a self:: call, is checked like a direct one.
	 *
	 * @return void
	 */
	public function testAHelperReachedThroughAnotherHelperIsChecked(): void {
		$this->fixture(
			doc: '',
			body: 'return $this->first();',
			helpers: "\n\tprivate function first(): JSONResponse {\n\t\treturn self::second();\n\t}\n"
				. "\n\tprivate static function second(): JSONResponse {\n"
				. "\t\treturn new JSONResponse(data: [], statusCode: Http::STATUS_CONFLICT);\n\t}\n"
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: '409 in second()', haystack: $stderr);
	}//end testAHelperReachedThroughAnotherHelperIsChecked()

	/**
	 * A helper called through static:: is checked.
	 *
	 * @return void
	 */
	public function testAStaticCallIsFollowed(): void {
		$this->fixture(doc: '', body: 'return static::conflict();', helpers: self::CONFLICT_HELPER);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: '409 in conflict()', haystack: $stderr);
	}//end testAStaticCallIsFollowed()

	/**
	 * Helpers that call each other end the walk, and the code one of them mentions is still reported.
	 *
	 * @return void
	 */
	public function testACallCycleEndsAndStillReports(): void {
		$this->fixture(
			doc: '',
			body: 'return $this->first();',
			helpers: "\n\tprivate function first(): JSONResponse {\n\t\treturn \$this->second();\n\t}\n"
				. "\n\tprivate function second(): JSONResponse {\n"
				. "\t\tif (\$this->retry === true) {\n\t\t\treturn \$this->first();\n\t\t}\n\n"
				. "\t\treturn new JSONResponse(data: [], statusCode: Http::STATUS_CONFLICT);\n\t}\n"
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: '409 in second()', haystack: $stderr);
	}//end testACallCycleEndsAndStillReports()

	/**
	 * A status expression passed to setStatus() needs a tag.
	 *
	 * @return void
	 */
	public function testASetStatusExpressionNeedsATag(): void {
		$this->fixture(
			doc: '',
			body: '$response = new JSONResponse(data: []); $status = 409; $response->setStatus($status); return $response;'
		);

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'status $status', haystack: $stderr);
	}//end testASetStatusExpressionNeedsATag()

	/**
	 * An unreachable code that no method the route calls names fails the run.
	 *
	 * @return void
	 */
	public function testAStaleUnreachableCodeFails(): void {
		$this->fixture(doc: "\t * @openapi-status 404\n\t * @openapi-status-unreachable 409\n", body: 'return $this->missing();');

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(
			needle: '@openapi-status-unreachable names 409, which no method of its class it calls mentions',
			haystack: $stderr
		);
	}//end testAStaleUnreachableCodeFails()

	/**
	 * A response built without arguments passes no status.
	 *
	 * @return void
	 */
	public function testAResponseWithoutArgumentsNeedsNoTag(): void {
		$this->fixture(doc: '', body: 'return new Response();');

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 0, actual: $exit, message: $stderr);
		$this->assertSame(expected: ['200', '401'], actual: $this->documentedStatuses());
	}//end testAResponseWithoutArgumentsNeedsNoTag()

	/**
	 * A status expression passed positionally to a response constructor needs a tag too.
	 *
	 * @param string $response The response construction.
	 *
	 * @return void
	 */
	#[DataProvider('positionalStatuses')]
	public function testAPositionalStatusExpressionNeedsATag(string $response): void {
		$this->fixture(doc: '', body: '$status = 409; return ' . $response . ';');

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertStringContainsString(needle: 'status $status', haystack: $stderr);
	}//end testAPositionalStatusExpressionNeedsATag()

	/**
	 * Responses with the status as a positional argument.
	 *
	 * @return array<string,array{string}>
	 */
	public static function positionalStatuses(): array {
		return [
			'Response' => ['new Response($status)'],
			'DataDownloadResponse' => ["new DataDownloadResponse('data', 'a.csv', 'text/csv', \$status)"],
			'TemplateResponse' => ["new TemplateResponse('keepiq', 'index', [], 'user', \$status)"],
			'TooManyRequestsResponse' => ['new TooManyRequestsResponse($status)'],
			'PublicTemplateResponse' => ["new PublicTemplateResponse('keepiq', 'index', [], \$status)"],
			'StandaloneTemplateResponse' => ["new StandaloneTemplateResponse('keepiq', 'index', [], 'user', \$status)"],
		];
	}//end positionalStatuses()

	/**
	 * A tag with an unknown status code, or none, fails the run.
	 *
	 * @param string $tag The tag line.
	 *
	 * @return void
	 */
	#[DataProvider('wrongTags')]
	public function testAWrongTagFails(string $tag): void {
		$this->fixture(doc: "\t * $tag\n", body: 'return $this->missing();');

		[$exit, $stderr] = self::generate(arguments: ['--root=' . $this->fixture]);

		$this->assertSame(expected: 2, actual: $exit);
		$this->assertMatchesRegularExpression(pattern: '/FixtureController::show: @openapi-status(-unreachable)? names/', string: $stderr);
	}//end testAWrongTagFails()

	/**
	 * Tags the generator refuses.
	 *
	 * @return array<string,array{string}>
	 */
	public static function wrongTags(): array {
		return [
			'unknown code' => ['@openapi-status 404 299'],
			'not a code' => ['@openapi-status 404 notfound'],
			'no code' => ['@openapi-status'],
			'none and a code' => ['@openapi-status none 404'],
			'unreachable none' => ['@openapi-status-unreachable none'],
			'unreachable unknown code' => ['@openapi-status-unreachable 299'],
		];
	}//end wrongTags()

	/**
	 * The status codes the fixture's generated document gives GET /things/{id}.
	 *
	 * @return list<string>
	 */
	private function documentedStatuses(): array {
		$document = json_decode((string)file_get_contents($this->fixture . '/openapi.json'), true);

		return array_map('strval', array_keys($document['paths']['/things/{id}']['get']['responses']));
	}//end documentedStatuses()

	/**
	 * Rewrites the fixture's openapi.json in the generator's own encoding.
	 *
	 * @param callable(array<string,mixed>):array<string,mixed> $edit Changes the decoded document.
	 *
	 * @return void
	 */
	private function editDocument(callable $edit): void {
		$file = $this->fixture . '/openapi.json';
		$document = $edit(json_decode((string)file_get_contents($file), true));
		file_put_contents($file, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
	}//end editDocument()

	/**
	 * Writes a fixture app with one /api/v1 route to FixtureController::show().
	 *
	 * @param string $doc Docblock lines after the summary.
	 * @param string $body The body of show().
	 * @param string $helpers More methods of the class, beside missing().
	 *
	 * @return void
	 */
	private function fixture(string $doc, string $body, string $helpers = ''): void {
		$this->fixture = sys_get_temp_dir() . '/keepiq-openapi-' . bin2hex(random_bytes(6));
		mkdir($this->fixture . '/appinfo', 0700, true);
		mkdir($this->fixture . '/lib/Controller', 0700, true);
		file_put_contents(
			$this->fixture . '/appinfo/routes.php',
			"<?php\nreturn ['routes' => [['name' => 'fixture#show', 'url' => '/api/v1/things/{id}', 'verb' => 'GET']]];\n"
		);
		file_put_contents($this->fixture . '/appinfo/info.xml', "<?xml version=\"1.0\"?>\n<info><version>1.0.0</version></info>\n");
		file_put_contents(
			$this->fixture . '/lib/Controller/FixtureController.php',
			"<?php\nclass FixtureController {\n"
			. "\t/**\n\t * Show a thing.\n\t *\n$doc\t * @return JSONResponse\n\t */\n"
			. "\tpublic function show(string \$id): JSONResponse {\n\t\t$body\n\t}\n\n"
			. "\tprivate function missing(): JSONResponse {\n\t\treturn new JSONResponse(data: [], statusCode: Http::STATUS_NOT_FOUND);\n\t}\n"
			. "$helpers}\n"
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
			[PHP_BINARY, '-d', 'max_execution_time=10', dirname(__DIR__, 3) . '/scripts/generate-openapi.php', ...$arguments],
			[1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);
		self::assertIsResource(actual: $process);
		$stderr = (string)stream_get_contents($pipes[2]);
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
		foreach (array_diff((array)scandir($path), ['.', '..']) as $entry) {
			$child = $path . '/' . $entry;
			if (is_dir($child) === true) {
				self::remove(path: $child);
				continue;
			}

			unlink($child);
		}

		rmdir($path);
	}//end remove()
}//end class
