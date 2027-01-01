#!/usr/bin/env php
<?php
/**
 * Generates openapi.json for the versioned Keepiq API (/api/v1).
 *
 * The document is derived from appinfo/routes.php and the controller methods those routes reach: one operation per route under /api/v1, its summary and description from the method's docblock, path parameters from the route, query or body parameters from the method signature, and the HTTP status codes the method body names itself:
 * Http::STATUS_* constants, and `self::STATUS_*` or `static::STATUS_*` constants the controller class itself declares as a plain number in this script's STATUS list (`const STATUS_X = 423;`).
 * Routes outside /api/v1 (settings, preferences, health, metrics, the SPA) are not part of the versioned API and are left out.
 *
 * A status the method body does not name, because it comes from a helper method, a variable, another class or any other class constant (another name, inherited, `= Http::STATUS_LOCKED`, several in one declaration), is declared on the method with an `@openapi-status` tag, for example `@openapi-status 403 404 409`.
 * The tag lists status codes separated by spaces, may appear more than once, and is merged with the codes the body names; a code this script does not know fails the run.
 *
 * The run also checks the route method and the methods of its own controller class it calls through `$this->`, `self::` or `static::`, directly or through each other:
 * - a status code such a called method mentions fails the run when the operation does not document it, tagged or not.
 *   A mention is any `Http::STATUS_*` or class STATUS_* constant as above anywhere in the method's code,
 *   so a comparison or a comment counts too, not only a response the method answers.
 *   A code the route cannot reach goes in `@openapi-status-unreachable 403 409`, which silences only those codes.
 *   A code both documented and declared unreachable fails, and so does an unreachable code no called method mentions.
 * - a status passed to a response constructor or setStatus() that is not such a constant fails the run until the route method carries an `@openapi-status` tag.
 *   `@openapi-status none` is that tag when the expression takes no code beyond the documented ones.
 *   Any `@openapi-status` tag, `none` or one added for a helper's code included, accepts every status expression in the route's call tree,
 *   also ones added later: the script does not check that the tag still covers them.
 * It does not follow methods of other classes, `parent::` calls, callables such as `[$this, 'x']` or methods declared without a visibility keyword, and it does not see a response class's own default status, such as the 404 of `new NotFoundResponse()`: a status from those needs the tag by hand.
 * Statuses that middleware answers, such as 428 from #[VaultKeyProofRequired] or 429 from a rate limit, are not described in the document.
 *
 * Error bodies are described as they are sent. On a /api/v1/ alias of an
 * unversioned route, ApiContractMiddleware turns a JSON error body into an
 * RFC 9457 problem (application/problem+json, schema Problem: type, title,
 * status, detail, with the original members kept). A route the app declares
 * under /api/v1/ itself keeps its body as before: application/json with a
 * `message` and, on a refusal, an `error` code (schema Error), unless the
 * request's Accept header asks for application/problem+json; then it gets
 * the same problem form, so both media types are described.
 *
 * Usage: php scripts/generate-openapi.php [--check] [--root=<app dir>]
 *   --check  exit 1 when the committed openapi.json differs from the output, apart from info.version, which OpenApiController replaces with the installed version
 *   --root   read appinfo/ and lib/Controller/ from another app directory and write its openapi.json there (for tests)
 * Exit 2 when a route or a docblock is wrong. tests/Unit/Contract/OpenApiGenerationTest.php runs --check in CI; composer openapi:check runs it locally.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

$check = in_array('--check', $argv, true);
$root = dirname(__DIR__);
foreach ($argv as $arg) {
	if (str_starts_with($arg, '--root=') === true) {
		$root = substr($arg, strlen('--root='));
	}
}

// routes.php adds the /api/v1/ aliases through ApiPathAliases, so load the app's classes first.
require_once dirname(__DIR__) . '/vendor/autoload.php';

$routes = (require $root . '/appinfo/routes.php')['routes'];
$info = simplexml_load_file($root . '/appinfo/info.xml');

const PREFIX = '/api/v1';
const STATUS = [
	'OK' => 200, 'CREATED' => 201, 'ACCEPTED' => 202, 'NO_CONTENT' => 204, 'NOT_MODIFIED' => 304,
	'BAD_REQUEST' => 400, 'UNAUTHORIZED' => 401, 'FORBIDDEN' => 403, 'NOT_FOUND' => 404,
	'METHOD_NOT_ALLOWED' => 405, 'REQUEST_TIMEOUT' => 408, 'CONFLICT' => 409, 'GONE' => 410, 'PRECONDITION_FAILED' => 412,
	'REQUEST_ENTITY_TOO_LARGE' => 413, 'UNSUPPORTED_MEDIA_TYPE' => 415, 'UNPROCESSABLE_ENTITY' => 422,
	'LOCKED' => 423, 'PRECONDITION_REQUIRED' => 428, 'TOO_MANY_REQUESTS' => 429,
	'INTERNAL_SERVER_ERROR' => 500, 'NOT_IMPLEMENTED' => 501, 'BAD_GATEWAY' => 502,
	'SERVICE_UNAVAILABLE' => 503, 'GATEWAY_TIMEOUT' => 504,
];
const DESCRIPTIONS = [
	200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No content', 304 => 'Not modified',
	400 => 'The request is invalid', 401 => 'Not logged in', 403 => 'Not allowed',
	404 => 'Not found', 405 => 'Method not allowed', 408 => 'Request timeout', 409 => 'Conflict with the current state',
	410 => 'Gone', 412 => 'Precondition failed', 413 => 'Request too large',
	415 => 'Unsupported media type', 422 => 'The request cannot be processed',
	423 => 'Locked', 428 => 'Refused; the body carries an `error` code', 429 => 'Too many requests',
	500 => 'Internal server error', 501 => 'Not implemented', 502 => 'Upstream failure',
	503 => 'Service unavailable', 504 => 'Upstream timeout',
];

/**
 * The offset of the bracket that closes the one at $open, or $open when it is never closed.
 *
 * @param string $src  The source
 * @param int    $open The offset of the opening bracket, `(` or `{`
 *
 * @return int
 */
function closingBracket(string $src, int $open): int
{
	$pair = [$src[$open] => 1, ['(' => ')', '{' => '}'][$src[$open]] => -1];
	$depth = 0;
	for ($j = $open; $j < strlen($src); $j++) {
		$depth += $pair[$src[$j]] ?? 0;
		if ($depth === 0) {
			return $j;
		}
	}

	return $open;
}

/**
 * The body of the method whose signature ends at $sigEnd: balanced braces from the first one after it, or '' for an abstract method.
 *
 * @param string $src    The source
 * @param int    $sigEnd The offset of the signature's closing parenthesis
 *
 * @return string
 */
function methodBody(string $src, int $sigEnd): string
{
	$open = strpos($src, '{', $sigEnd);
	$semicolon = strpos($src, ';', $sigEnd);
	if ($open === false || ($semicolon !== false && $semicolon < $open)) {
		return '';
	}

	return substr($src, $open, closingBracket(src: $src, open: $open) - $open);
}

/**
 * The methods with each `self::STATUS_X` or `static::STATUS_X` of a class constant `STATUS_X = <status code>` written as the Http::STATUS_* constant of that code.
 * The rest of the script then reads them as the codes they are; a constant with another name or value stays an expression.
 *
 * @param array<string,array{body:string}> $methods The methods of the class
 * @param string                           $src     The class source
 *
 * @return array<string,array{body:string}>
 */
function withStatusConstants(array $methods, string $src): array
{
	preg_match_all('/\bconst\s+(?:int\s+)?(STATUS_\w+)\s*=\s*(\d{3})\s*;/', $src, $consts);
	$names = array_flip(STATUS);
	$http = [];
	foreach ($consts[1] as $i => $const) {
		if (isset($names[(int) $consts[2][$i]]) === true) {
			$http[$const] = 'Http::STATUS_' . $names[(int) $consts[2][$i]];
		}
	}

	foreach ($methods as $name => $method) {
		$methods[$name]['body'] = preg_replace_callback(
			'/\b(?:self|static)::(STATUS_\w+)\b/',
			static fn (array $ref): string => $http[$ref[1]] ?? $ref[0],
			$method['body']
		);
	}

	return $methods;
}

/**
 * Parses one controller file into its methods.
 *
 * @param string $file The controller source file
 *
 * @return array<string,array{public:bool,doc:string,attrs:string,params:list<array{name:string,type:string,optional:bool}>,body:string}>
 */
function controllerMethods(string $file): array
{
	static $cache = [];
	if (isset($cache[$file]) === true) {
		return $cache[$file];
	}

	$src = (string) file_get_contents($file);
	$methods = [];
	preg_match_all('/(public|protected|private)\s+(?:static\s+)?function\s+(\w+)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE);
	foreach ($m[2] as $i => [$name, $offset]) {
		// Docblock and attributes: the text between the previous member's end and this signature.
		$head = substr($src, 0, $m[0][$i][1]);
		$docStart = strrpos($head, '/**');
		$doc = '';
		$attrs = '';
		if ($docStart !== false) {
			$block = substr($head, $docStart);
			$docEnd = strpos($block, '*/');
			$tail = substr($block, $docEnd + 2);
			// Only attributes and whitespace may sit between the docblock and the signature.
			if (preg_match('/[;{}]/', preg_replace('/#\[.*?\]\s*$/ms', '', $tail)) !== 1) {
				$doc = substr($block, 0, $docEnd + 2);
				$attrs = $tail;
			}
		}

		$pos = strpos($src, '(', $offset + strlen($name));
		$sigEnd = closingBracket(src: $src, open: $pos);
		$sig = substr($src, $pos + 1, $sigEnd - $pos - 1);
		$params = [];
		foreach (preg_split('/,(?![^\[(]*[\])])/', $sig) as $part) {
			if (preg_match('/(?:#\[[^\]]*\]\s*)*(?:(?:private|protected|public|readonly)\s+)*([?\w|\\\\]+)?\s*\$(\w+)(\s*=)?/', trim($part), $pm) === 1) {
				$params[] = ['name' => $pm[2], 'type' => ltrim($pm[1], '?'), 'optional' => isset($pm[3]) || str_starts_with($pm[1], '?')];
			}
		}

		$methods[$name] = ['public' => $m[1][$i][0] === 'public', 'doc' => $doc, 'attrs' => $attrs, 'params' => $params, 'body' => methodBody(src: $src, sigEnd: $sigEnd)];
	}

	return $cache[$file] = withStatusConstants(methods: $methods, src: $src);
}

/**
 * The summary (first sentence) and description (the prose before the tags) of a docblock.
 *
 * @param string $doc The docblock
 *
 * @return array{0:string,1:string}
 */
function docText(string $doc): array
{
	$lines = [];
	foreach (preg_split('/\R/', $doc) as $line) {
		$line = preg_replace('#^\s*/?\*+/?\s?#', '', $line);
		if (str_starts_with(ltrim($line), '@') === true) {
			break;
		}

		$lines[] = rtrim($line);
	}

	$text = trim(preg_replace('/\s+/', ' ', implode(' ', $lines)));
	$summary = $text;
	if (preg_match('/^(.+?[.!?])(\s|$)/', $text, $sm) === 1) {
		$summary = $sm[1];
	}

	return [rtrim($summary, '.'), $text];
}

/**
 * The media types of an error response.
 *
 * @param bool $alias Whether the route is a /api/v1/ alias of an unversioned route
 *
 * @return array<string,mixed>
 */
function errorContent(bool $alias): array
{
	if ($alias === true) {
		return ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]];
	}

	return [
		'application/problem+json' => ['schema' => ['allOf' => [['$ref' => '#/components/schemas/Problem'], ['$ref' => '#/components/schemas/Error']]]],
		'application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']],
	];
}

/**
 * JSON-schema type of a PHP parameter type.
 *
 * @param string $type The PHP type
 *
 * @return array<string,mixed>
 */
function schemaOf(string $type): array
{
	$type = strtolower(explode('|', $type)[0]);
	return match ($type) {
		'int' => ['type' => 'integer'],
		'float' => ['type' => 'number'],
		'bool' => ['type' => 'boolean'],
		'array' => ['type' => 'array', 'items' => new stdClass()],
		'string', '' => ['type' => 'string'],
		default => ['type' => 'string'],
	};
}

/**
 * The status codes of a method body's Http::STATUS_* constants.
 *
 * @param string $body     The method body
 * @param string $where    Class::method, for the error
 * @param list<string> $problems Collects the errors
 *
 * @return array<int,true>
 */
function bodyStatuses(string $body, string $where, array &$problems): array
{
	$codes = [];
	preg_match_all('/Http::STATUS_([A-Z_]+)/', $body, $sc);
	foreach ($sc[1] as $const) {
		if (isset(STATUS[$const]) === false) {
			$problems[] = "$where: Http::STATUS_$const is not in this script's STATUS list; add it there";
			continue;
		}

		$codes[STATUS[$const]] = true;
	}

	return $codes;
}

/**
 * The status codes of a docblock's tags of one kind, or null when it has none.
 * `@openapi-status none` declares that the method answers no status beyond the documented ones, so it yields no code.
 *
 * @param string       $doc      The docblock
 * @param string       $tag      The tag name: openapi-status or openapi-status-unreachable
 * @param string       $where    Class::method, for the error
 * @param list<string> $problems Collects the errors
 *
 * @return array<int,true>|null
 */
function taggedStatuses(string $doc, string $tag, string $where, array &$problems): ?array
{
	if (preg_match_all('#@' . $tag . '(?![\w-])(.*?)(?:\*/)?$#m', $doc, $tags) === 0) {
		return null;
	}

	$codes = [];
	foreach ($tags[1] as $list) {
		$list = trim($list);
		if ($list === 'none' && $tag === 'openapi-status') {
			continue;
		}

		if ($list === '') {
			$problems[] = "$where: @$tag names no status code";
			continue;
		}

		$codes += listedStatusCodes(list: $list, tag: $tag, where: $where, problems: $problems);
	}

	return $codes;
}

/**
 * The status codes one tag line lists, recording each entry that is not a known status code.
 *
 * @param string       $list     The text after the tag
 * @param string       $tag      The tag name, for the error
 * @param string       $where    Class::method, for the error
 * @param list<string> $problems Collects the errors
 *
 * @return array<int,true>
 */
function listedStatusCodes(string $list, string $tag, string $where, array &$problems): array
{
	$codes = [];
	foreach (preg_split('/\s+/', $list) as $code) {
		if (preg_match('/^\d{3}$/', $code) !== 1 || isset(DESCRIPTIONS[(int) $code]) === false) {
			$problems[] = "$where: @$tag names '$code', which is not a status code in this script's DESCRIPTIONS list";
			continue;
		}

		$codes[(int) $code] = true;
	}

	return $codes;
}

/**
 * The arguments of the call whose opening parenthesis ends at $offset, split on the commas at its own depth.
 *
 * @param string $body   The source
 * @param int    $offset The offset just after the opening parenthesis
 *
 * @return array<int,string> The arguments by position
 */
function callArguments(string $body, int $offset): array
{
	$args = [];
	$depth = 0;
	$current = '';
	for ($j = $offset; $j < strlen($body); $j++) {
		$char = $body[$j];
		if ($depth === 0 && ($char === ',' || $char === ')')) {
			$args[] = trim($current);
			$current = '';
			if ($char === ')') {
				break;
			}

			continue;
		}

		$depth += match ($char) {
			'(', '[', '{' => 1,
			')', ']', '}' => -1,
			default => 0,
		};
		$current .= $char;
	}

	// No arguments, or a trailing comma, leaves an empty one; the keys stay the positions.
	return array_filter($args, static fn (string $arg): bool => $arg !== '');
}

/**
 * The position of the status among a response constructor's positional arguments, from the Nextcloud signatures; 0 for setStatus() and -1 when unknown.
 *
 * @param string $class The response class, or '' for setStatus()
 *
 * @return int
 */
function statusPosition(string $class): int
{
	return match ($class) {
		'', 'Response', 'NotFoundResponse', 'TooManyRequestsResponse' => 0,
		'JSONResponse', 'DataResponse', 'DataDisplayResponse', 'MessageResponse', 'TextPlainResponse', 'FileDisplayResponse',
		'StreamResponse', 'StreamTraversableResponse', 'RedirectResponse' => 1,
		'DownloadResponse', 'ZipResponse' => 2,
		'DataDownloadResponse', 'PublicTemplateResponse' => 3,
		'TemplateResponse', 'StandaloneTemplateResponse' => 4,
		default => -1,
	};
}

/**
 * The status arguments of the responses a method body builds or changes.
 * That is the statusCode or status argument of a new ...Response(), the positional one where the constructor takes the status, and the argument of setStatus().
 *
 * @param string $body The method body
 *
 * @return list<string>
 */
function statusArguments(string $body): array
{
	$found = [];
	preg_match_all('/(?:new\s+\\\\?(?:\w+\\\\)*(\w*Response)|->setStatus)\s*\(/', $body, $calls, PREG_OFFSET_CAPTURE);
	foreach ($calls[0] as $c => [$call, $offset]) {
		$position = statusPosition(class: $calls[1][$c][0] ?? '');
		foreach (callArguments(body: $body, offset: $offset + strlen($call)) as $i => $arg) {
			if (preg_match('/^(\w+)\s*:(?!:)\s*(.*)$/s', $arg, $named) === 1) {
				if ($named[1] === 'statusCode' || $named[1] === 'status') {
					$found[] = $named[2];
				}
			} elseif ($i === $position) {
				$found[] = $arg;
			}
		}
	}

	return $found;
}

/**
 * What one method body answers that the operation does not show.
 * That is a status argument that is not an Http::STATUS_* constant and, in a helper, an Http::STATUS_* constant whose code is not in $codes.
 *
 * @param string          $body   The method body
 * @param string          $in     Where the body is, for the message: '' for the route method, " in helper()" for a helper
 * @param array<int,true> $codes  The codes the operation documents
 *
 * @return array{0:list<string>,1:array<string,int>} The status expressions, and the undocumented codes by where they are
 */
function bodyHiddenStatuses(string $body, string $in, array $codes): array
{
	$expressions = [];
	foreach (statusArguments(body: $body) as $argument) {
		if (preg_match('/^Http::STATUS_[A-Z_]+$/', $argument) !== 1) {
			$expressions[] = 'status ' . preg_replace('/\s+/', ' ', $argument) . $in;
		}
	}

	// The route method's own constants are documented already.
	$literals = [];
	if ($in !== '') {
		preg_match_all('/Http::STATUS_([A-Z_]+)/', $body, $sc);
		foreach (array_unique($sc[1]) as $const) {
			if (isset(STATUS[$const]) === true && isset($codes[STATUS[$const]]) === false) {
				$literals[STATUS[$const] . $in] = STATUS[$const];
			}
		}
	}

	return [$expressions, $literals];
}

/**
 * What a route method answers that the operation does not show, in its own body or a method of its class it calls, directly or through another one.
 * The class's methods are followed through $this->, self:: and static:: calls.
 *
 * @param array<string,array{body:string}> $methods The methods of the controller
 * @param string                           $action  The route method
 * @param array<int,true>                  $codes   The codes the operation documents
 *
 * @return array{0:list<string>,1:array<string,int>} The status expressions, and the undocumented codes by where they are
 */
function hiddenStatuses(array $methods, string $action, array $codes): array
{
	$expressions = [];
	$literals = [];
	$queue = [$action];
	$visited = [$action => true];
	while ($queue !== []) {
		$name = array_shift($queue);
		$body = $methods[$name]['body'];
		[$bodyExpressions, $bodyLiterals] = bodyHiddenStatuses(body: $body, in: $name === $action ? '' : " in $name()", codes: $codes);
		array_push($expressions, ...$bodyExpressions);
		$literals += $bodyLiterals;
		// The methods of the class this body calls that are not queued yet.
		preg_match_all('/(?:\$this->|self::|static::)(\w+)\s*\(/', $body, $calls);
		foreach (array_keys(array_diff_key(array_intersect_key(array_flip($calls[1]), $methods), $visited)) as $callee) {
			$visited[$callee] = true;
			$queue[] = $callee;
		}
	}

	return [array_values(array_unique($expressions)), $literals];
}

$paths = [];
$operationIds = [];
$problems = [];
foreach ($routes as $route) {
	$url = '/' . ltrim($route['url'], '/');
	if (str_starts_with($url, PREFIX . '/') === false || $url === PREFIX . '/openapi.json') {
		continue;
	}

	$path = substr($url, strlen(PREFIX));
	$verb = strtolower($route['verb'] ?? 'GET');
	[$controller, $action] = explode('#', $route['name']);
	$class = ucfirst($controller) . 'Controller';
	$file = $root . '/lib/Controller/' . $class . '.php';
	$methods = controllerMethods($file);
	$method = $methods[$action] ?? null;
	if ($method === null || $method['public'] === false) {
		fwrite(STDERR, "generate-openapi: {$route['name']} has no method $class::$action\n");
		exit(2);
	}

	[$summary, $description] = docText($method['doc']);
	// Only the /api/v1/ aliases ApiPathAliases adds answer errors as problem details.
	$alias = str_ends_with((string) ($route['postfix'] ?? ''), \OCA\Keepiq\Middleware\Support\ApiPathAliases::ALIAS_POSTFIX);
	$public = str_contains($method['attrs'], 'PublicPage');
	// Application routes are public pages to Nextcloud and authenticated by JwtAuthMiddleware.
	$bearer = str_contains((string) file_get_contents($file), 'extends ApplicationApiController');
	$tag = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $controller));
	$operationId = $tag . '-' . strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $action));
	if (isset($route['postfix']) === true) {
		$operationId .= '-' . strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $route['postfix']));
	}

	if (isset($operationIds[$operationId]) === true) {
		$operationId .= '-' . $verb;
	}

	$operationIds[$operationId] = true;

	preg_match_all('/\{(\w+)\}/', $path, $pp);
	$pathParams = $pp[1];
	$parameters = [];
	foreach ($pathParams as $name) {
		$type = 'string';
		foreach ($method['params'] as $param) {
			if ($param['name'] === $name) {
				$type = $param['type'];
			}
		}

		$schema = schemaOf($type);
		if (isset($route['requirements'][$name]) === true && $schema['type'] === 'string') {
			$schema['pattern'] = '^' . $route['requirements'][$name] . '$';
		}

		$parameters[] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => $schema];
	}

	$fields = [];
	foreach ($method['params'] as $param) {
		if (in_array($param['name'], $pathParams, true) === false) {
			$fields[] = $param;
		}
	}

	$operation = ['operationId' => $operationId, 'summary' => $summary !== '' ? $summary : $route['name']];
	$operation['description'] = $description !== '' ? $description : $operation['summary'] . '.';

	$operation['tags'] = [$tag];
	if (in_array($verb, ['get', 'delete', 'head'], true) === true) {
		foreach ($fields as $field) {
			$parameters[] = ['name' => $field['name'], 'in' => 'query', 'required' => $field['optional'] === false, 'schema' => schemaOf($field['type'])];
		}
	} elseif ($fields !== []) {
		$properties = [];
		$required = [];
		foreach ($fields as $field) {
			$properties[$field['name']] = schemaOf($field['type']);
			if ($field['optional'] === false) {
				$required[] = $field['name'];
			}
		}

		$body = ['type' => 'object', 'properties' => $properties];
		if ($required !== []) {
			$body['required'] = $required;
		}

		$operation['requestBody'] = ['content' => ['application/json' => ['schema' => $body]]];
	}

	if ($parameters !== []) {
		$operation['parameters'] = $parameters;
	}

	$where = "$class::$action";
	$tagged = taggedStatuses(doc: $method['doc'], tag: 'openapi-status', where: $where, problems: $problems);
	$unreachable = taggedStatuses(doc: $method['doc'], tag: 'openapi-status-unreachable', where: $where, problems: $problems) ?? [];
	$codes = bodyStatuses(body: $method['body'], where: $where, problems: $problems) + ($tagged ?? []);
	foreach ($methods as $name => $other) {
		if ($name !== $action) {
			bodyStatuses(body: $other['body'], where: "$class::$name", problems: $problems);
		}
	}

	if (array_filter(array_keys($codes), static fn (int $c): bool => $c < 300) === []) {
		$codes[200] = true;
	}

	if ($public === false || $bearer === true) {
		$codes[401] = true;
	}

	$label = "$where (" . strtoupper($verb) . " $url)";
	foreach (array_keys(array_intersect_key($unreachable, $codes)) as $code) {
		$problems[] = "$label: @openapi-status-unreachable names $code, which the operation documents";
	}

	// A status code a helper mentions is always checked, and an unreachable one must be a code a helper mentions.
	[$expressions, $literals] = hiddenStatuses(methods: $methods, action: $action, codes: $codes);
	$undocumented = array_keys(array_diff($literals, array_keys($unreachable)));
	if ($undocumented !== []) {
		$problems[] = "$label answers statuses it does not document: " . implode(', ', $undocumented)
			. '; add each to an @openapi-status tag on the method, or to @openapi-status-unreachable when the route cannot reach it';
	}

	$stale = array_diff(array_keys($unreachable), $literals, array_keys($codes));
	if ($stale !== []) {
		$problems[] = "$label: @openapi-status-unreachable names " . implode(' ', $stale) . ', which no method of its class it calls mentions; remove it';
	}

	// A status expression is accepted once the method declares its codes in an @openapi-status tag.
	if ($tagged === null && $expressions !== []) {
		$problems[] = "$label answers statuses this script cannot read: " . implode(', ', $expressions)
			. '; declare the codes they can take in an @openapi-status tag on the method, or `@openapi-status none` when they take no other';
	}

	ksort($codes);
	$responses = [];
	foreach (array_keys($codes) as $code) {
		if ($code < 400) {
			$response = ['description' => DESCRIPTIONS[$code], 'headers' => ['API-Version' => ['$ref' => '#/components/headers/API-Version']]];
			if ($code !== 204 && $code !== 304) {
				$response['content'] = ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => true]]];
			}

			$responses[(string) $code] = $response;
			continue;
		}

		$responses[(string) $code] = [
			'description' => DESCRIPTIONS[$code] ?? 'Error',
			'content' => errorContent(alias: $alias),
		];
	}

	$operation['responses'] = $responses;
	if ($bearer === true) {
		$operation['security'] = [['bearerAuth' => []]];
	} elseif ($public === true) {
		$operation['security'] = [];
	}

	$paths[$path][$verb] = $operation;
}

if ($problems !== []) {
	fwrite(STDERR, 'generate-openapi: ' . implode("\ngenerate-openapi: ", array_unique($problems)) . "\n");
	exit(2);
}

$paths['/openapi.json']['get'] = [
	'operationId' => 'open-api-show',
	'summary' => 'This OpenAPI document',
	'description' => 'The OpenAPI document of the versioned Keepiq API, with info.version set to the installed app version. Public and readable cross-origin.',
	'tags' => ['open-api'],
	'security' => [],
	'responses' => [
		'200' => [
			'description' => 'The OpenAPI document',
			'headers' => [
				'API-Version' => ['$ref' => '#/components/headers/API-Version'],
				'access-control-allow-origin' => ['description' => 'Always `*`.', 'schema' => ['type' => 'string', 'enum' => ['*']]],
			],
			'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => true]]],
		],
		'404' => ['description' => 'The document is not installed', 'content' => errorContent(alias: false)],
	],
];
ksort($paths);

$tags = [];
foreach ($paths as $operations) {
	foreach ($operations as $operation) {
		$tags[$operation['tags'][0]] = ['name' => $operation['tags'][0]];
	}
}

ksort($tags);

$version = (string) $info->version;
$document = [
	'openapi' => '3.0.3',
	'info' => [
		'title' => 'Keepiq',
		'version' => $version,
		'description' => 'The versioned JSON API of Keepiq, the password and secrets vault for Nextcloud: secrets, folders, shares, '
			. 'emergency access, recovery, applications and the admin API. Authenticate as a Nextcloud user: a browser session, or an app '
			. 'password over HTTP Basic with the header OCS-APIRequest: true. Generated from appinfo/routes.php by '
			. 'scripts/generate-openapi.php; secret payloads are encrypted on the client and their shape is not described here. '
			. 'Errors on the /api/v1/ paths of the unversioned routes are RFC 9457 problem details (application/problem+json); '
			. 'the routes Keepiq declares under /api/v1/ itself, such as the admin API, answer errors as application/json, and as '
			. 'application/problem+json when the request\'s Accept header asks for it.',
		'contact' => ['name' => 'Conduction B.V.', 'email' => 'info@conduction.nl', 'url' => 'https://conduction.nl'],
		'license' => ['name' => 'EUPL-1.2', 'url' => 'https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12'],
	],
	'servers' => [[
		'url' => 'https://{host}/index.php/apps/keepiq/api/v1',
		'description' => 'The Keepiq API on a Nextcloud instance.',
		'variables' => ['host' => ['default' => 'localhost', 'description' => 'The host name of the Nextcloud instance.']],
	]],
	'security' => [['basicAuth' => []]],
	'tags' => array_values($tags),
	'paths' => $paths,
	'components' => [
		'securitySchemes' => [
			'basicAuth' => ['type' => 'http', 'scheme' => 'basic', 'description' => 'A Nextcloud user name and app password.'],
			'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT', 'description' => 'An application token from POST /token, for the /app routes.'],
		],
		'headers' => ['API-Version' => ['description' => 'The full version of the Keepiq app that answered.', 'schema' => ['type' => 'string']]],
		'schemas' => ['Problem' => [
			'type' => 'object',
			'description' => 'An RFC 9457 problem detail. The members of the error body the route sent (`message`, `error`) are kept beside these.',
			'properties' => [
				'type' => ['type' => 'string', 'description' => 'A URI naming the problem type; `about:blank` when the status says it all.'],
				'title' => ['type' => 'string', 'description' => 'The reason phrase of the HTTP status.'],
				'status' => ['type' => 'integer', 'description' => 'The HTTP status code.'],
				'detail' => ['type' => 'string', 'description' => 'A human-readable explanation of this occurrence.'],
				'message' => ['type' => 'string', 'description' => 'The human-readable explanation the route sent.'],
				'error' => ['type' => 'string', 'description' => 'A machine-readable code, on a refusal.'],
			],
			'required' => ['type', 'title', 'status'],
			'additionalProperties' => true,
		], 'Error' => [
			'type' => 'object',
			'properties' => [
				'message' => ['type' => 'string', 'description' => 'A human-readable explanation.'],
				'error' => ['type' => 'string', 'description' => 'A machine-readable code, on a refusal.'],
			],
			'additionalProperties' => true,
		]],
	],
];

$out = $root . '/openapi.json';
if ($check === true) {
	$committed = is_file($out) === true ? (string) file_get_contents($out) : '';
	// OpenApiController replaces info.version with the installed version when it serves the document,
	// and info.xml is bumped by hand outside releases too (hand-made release PRs, a version bump that runs a migration), so a version-only difference must not fail those PRs.
	$document['info']['version'] = json_decode($committed, true)['info']['version'] ?? $version;
	if ($committed !== json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") {
		fwrite(STDERR, "generate-openapi: openapi.json differs from a fresh generation; run php scripts/generate-openapi.php "
			. "and commit the result. Do not edit openapi.json by hand: a status the script cannot see goes in an "
			. "@openapi-status tag on the controller method.\n");
		exit(1);
	}

	exit(0);
}

$json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

file_put_contents($out, $json);
echo 'openapi.json: ' . count($paths) . ' paths, ' . count($operationIds) + 1 . " operations\n";
