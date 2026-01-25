<?php declare(strict_types=1);

/**
 * Test: Nette\McpInspector\Redactor recognizes sensitive keys by words and hides data and text.
 */

use Nette\McpInspector\Redactor;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


// the table shared with tests of Tracy\Redactor, judged by the default entries
const SecretKeys = [
	'password', 'PASSWORD', 'DB_PASSWORD', 'userPassword', 'password2', 'user-password-hash', 'db.password', 'passwd', 'pass',
	'SMTP_PASS', 'passPhrase', 'pwd', 'pw', 'PHP_AUTH_PW', 'secret', 'clientSecret', 'APP_SECRET', 'token', 'refresh_token',
	'csrfToken', 'X-Auth-Token', 'X-Api-Key', 'API_KEY', 'api_key', 'apiKey', 'APIKey', 'apikey', 'private_key', 'privateKey',
	'AWS_ACCESS_KEY_ID', 'authorization', 'Authorization', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'credential',
	'credentials', 'dsn', 'DATABASE_DSN', 'database.default.dsn', 'creditcard', 'credit_card', 'creditCard', 'cc', 'cc_number',
	'ccNumber', 'pin', 'PIN_CODE',
];

const VisibleKeys = [
	'', 'user', 'PHP_AUTH_USER', 'AUTH_TYPE', 'auth', 'author', 'author_id', 'authorName', 'shipping', 'spinner', 'account',
	'accept', 'passenger', 'compass', 'passport', 'bypass', 'tokenizer', 'secretary', 'pwned', 'api', 'key', 'cacheKey',
	'keyApi', 'connection', 'HTTP_HOST',
];


test('default entries', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach (SecretKeys as $key) {
		Assert::true($redactor->isSensitive($key), $key);
	}

	foreach (VisibleKeys as $key) {
		Assert::false($redactor->isSensitive($key), $key);
	}
});


test('entries are matched by words, the whole key exactly', function () {
	$redactor = new Redactor(['api_key', 'a[b]', 'pin']);
	Assert::true($redactor->isSensitive('X-Api-Key'));
	Assert::true($redactor->isSensitive('A[B]'));
	Assert::true($redactor->isSensitive('userPin'));
	Assert::false($redactor->isSensitive('apikey'));
	Assert::false($redactor->isSensitive('password'));
	Assert::false(new Redactor()->isSensitive('password'));
});


test('pathological keys', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach (['A', 'Aa', 'aA', 'A1', '_', 'AAa', 'api', 'api ', 'apiKe'] as $fragment) {
		$key = str_repeat($fragment, (int) ceil(10000 / strlen($fragment)));
		Assert::false($redactor->isSensitive($key), $fragment);
	}

	Assert::true($redactor->isSensitive(str_repeat('A', 10000) . 'Password'));
});


test('everything under a sensitive key is hidden, null is kept', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	Assert::same(
		['user' => 'john', 'password' => '*****', 'pin' => '*****', 'db' => ['token' => '*****', 'list' => [1]], 'cc' => null],
		$redactor->hide([
			'user' => 'john',
			'password' => ['primary' => 'a', 'b'],
			'pin' => 1234,
			'db' => ['token' => 'x', 'list' => [1]],
			'cc' => null,
		]),
	);
	Assert::same(42, $redactor->hide(42));
});


test('pairs in text are hidden', function () {
	Assert::same(<<<'TXT'
		| Key | Value |
		| DB_PASSWORD | ***** |
		| DB_USER | root |
		password: *****
		- Authorization: *****
		'apiKey' => '*****',
		"author" => "john"
		$options = ['token' => '*****', 'private_key' => '*****']
		[2026-01-16 06-30-52] boom  @  http://example.com/?user=john&password=*****
		php bin/console --password=*****
		TXT, new Redactor(Redactor::DefaultKeys)->hide(<<<'TXT'
			| Key | Value |
			| DB_PASSWORD | s3cret |
			| DB_USER | root |
			password: hunter2
			- Authorization: Bearer abc123
			'apiKey' => 'abc-123',
			"author" => "john"
			$options = ['token' => 'xyz', 'private_key' => 'k']
			[2026-01-16 06-30-52] boom  @  http://example.com/?user=john&password=x&token=y
			php bin/console --password=x
			TXT));
});


test('a value in quotes is hidden whole', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach ([
		'password: "it\'s", user: "john"' => 'password: "*****", user: "john"',
		'password: "a, b|c", user: "john"' => 'password: "*****", user: "john"',
		'"password": "a\"b", "user": "john"' => '"password": "*****", "user": "john"',
		"'password' => 'a\"b', 'user' => 'john'" => "'password' => '*****', 'user' => 'john'",
		"password: 'it's me', user: john\nid: 1" => "password: '*****\nid: 1",
		"'private_key' => 'BEGIN\nMII\nEND',\n'user' => 'john'" => "'private_key' => '*****',\n'user' => 'john'",
		"password: \"a, b\nuser: john" => "password: \"*****\nuser: john",
		'password: "", user: "john"' => 'password: "", user: "john"',
	] as $text => $expected) {
		Assert::same($expected, $redactor->hide($text));
	}
});


test('pairs in escaped JSON are hidden', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach ([
		['password' => 'hunter2', 'user' => 'john'],
		['password' => 'a"b\'c, d', 'user' => 'john'],
		['password' => ['a' => 'x}"y', 'b' => [1, 2]], 'user' => 'john'],
	] as $data) {
		$json = json_encode($data);
		$hidden = str_replace(json_encode($data['password']), is_array($data['password']) ? '*****' : '"*****"', $json);
		for ($i = 0; $i < 4; $i++) {
			Assert::same($hidden, $redactor->hide($json));
			[$json, $hidden] = [json_encode($json), json_encode($hidden)];
		}
	}

	Assert::same('{\"pin\":*****,\"user\":\"john\"}', $redactor->hide('{\"pin\":1234,\"user\":\"john\"}'));
});


test('a value in brackets is hidden with all it holds', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach ([
		'"password": {"a": "hunter2", "b": ["x}"]}, "user": "john"' => '"password": *****, "user": "john"',
		"'password' => ['a' => 'hunter2', 'b'], 'user' => 'john'" => "'password' => *****, 'user' => 'john'",
		"'password' => array (\n\t'a' => 'hunter2',\n),\n'user' => 'john'" => "'password' => *****,\n'user' => 'john'",
		"\"password\": {\n\t\"a\": \"hunter2\",\n\t\"b" => '"password": *****',
		'password: [x]yz!, user: john' => 'password: *****, user: john',
		'password: (x, user: john' => 'password: *****, user: john',
	] as $text => $expected) {
		Assert::same($expected, $redactor->hide($text));
	}
});


test('pathological text', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	foreach ([
		'a:', 'a=b&', '|a|', "'a'=>", 'password:', ',.', '(', 'a-', 'a.', 'password:"', 'password:{', 'password:\"', '\\',
	] as $fragment) {
		$s = str_repeat($fragment, (int) ceil(10000 / strlen($fragment)));
		Assert::type('string', $redactor->hide($s), $fragment);
	}

	$s = str_repeat('a=b&', 50_000); // a long line takes linear memory
	Assert::same($s, $redactor->hide($s));
});


test('values under sensitive keys are collected at any depth and hidden anywhere', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	Assert::same('first-secret', $redactor->hideValues('first-secret')); // a no-op without collected values

	$redactor->collectValues(
		['database' => ['password' => 'first-secret', 'user' => 'john-the-user']],
		['token' => ['x' => 'second-secret', 'y' => ['z' => 'third-secret']], 'pin' => 123_456_789, 'pass' => 'short'],
	);
	Assert::same(
		['msg' => '***** ***** ***** john-the-user 123456789 short'],
		$redactor->hide(['msg' => 'first-secret second-secret third-secret john-the-user 123456789 short']),
	);
});


test('credentials after an authorization scheme are collected also alone', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	$redactor->collectValues(['authorization' => 'Bearer abcdef123']);
	Assert::same('*****', $redactor->hideValues('Bearer abcdef123'));
	Assert::same('token ***** rejected, abcdef12', $redactor->hideValues('token abcdef123 rejected, abcdef12'));
});


test('URL-encoded and JSON-escaped forms of values are hidden', function () {
	$redactor = new Redactor(['password']);
	$redactor->collectValues(['password' => 'a b/c"d~é']);
	Assert::same('?q=*****', $redactor->hideValues('?q=' . urlencode('a b/c"d~é')));
	Assert::same('?q=*****', $redactor->hideValues('?q=' . rawurlencode('a b/c"d~é')));
	Assert::same('{"p":"*****"}', $redactor->hideValues(json_encode(['p' => 'a b/c"d~é'])));
	Assert::same(
		'{"p":"*****"}',
		$redactor->hideValues(json_encode(['p' => 'a b/c"d~é'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
	);
});


test('reference cycles are collected within a depth limit', function () {
	$data = ['password' => 'cyclic-secret'];
	$data['self'] = &$data;
	$redactor = new Redactor(['password']);
	$redactor->collectValues($data);
	Assert::same('*****', $redactor->hideValues('cyclic-secret'));
});


test('a table row is judged on its own', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	Assert::same("| Config |\n| password | ***** |", $redactor->hide("| Config |\n| password | s3cret |"));
	Assert::same("| password | ***** |\n| pin | ***** |", $redactor->hide("| password | s3cret |\n| pin | 1234 |"));
	Assert::same("| password | ***** | b |\n| c | d |", $redactor->hide("| password | a | b |\n| c | d |"));
	Assert::notContains('s3cret', $redactor->hide("| pin |\n| password | s3cret |"));
});


test('Tracy\Redactor follows the same contract', function () { // the last test, skip() ends the file
	if (!class_exists(Tracy\Redactor::class)) {
		Tester\Environment::skip('Tracy\Redactor requires Tracy 2.13');
	}

	Assert::same([], array_diff(Redactor::DefaultKeys, Tracy\Redactor::DefaultKeys));
	$ours = new Redactor(Redactor::DefaultKeys);
	$tracy = new Tracy\Redactor(Redactor::DefaultKeys);
	foreach ([...SecretKeys, ...VisibleKeys] as $key) {
		Assert::same($ours->isSensitive($key), $tracy->isSensitive($key), $key);
	}

	$ours->collectValues(['authorization' => 'Bearer abcdef123', 'pin' => 'a b/c"d~é']);
	$tracy->collectValues(['authorization' => 'Bearer abcdef123', 'pin' => 'a b/c"d~é']);
	$text = 'Bearer abcdef123, abcdef123, ' . urlencode('a b/c"d~é') . ', ' . json_encode('a b/c"d~é');
	Assert::same($tracy->hideValues($text), $ours->hideValues($text));

	Assert::same(Redactor::HiddenValue, Tracy\Redactor::HiddenValue);
	Assert::same(Redactor::MinValueLength, Tracy\Redactor::MinValueLength);
});
