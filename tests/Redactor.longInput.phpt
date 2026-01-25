<?php declare(strict_types=1);

/**
 * Test: Nette\McpInspector\Redactor hides pairs in a long text in linear time, even without JIT.
 * @phpIni pcre.jit=0
 */

use Nette\McpInspector\Redactor;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


test('table rows', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	$spaces = str_repeat(' ', 100_000);
	$start = hrtime(true);

	foreach (["|{$spaces}a", "| a | b{$spaces}a", "| a{$spaces}b | c |"] as $s) {
		Assert::same($s, $redactor->hide($s));
	}

	Assert::same(
		"|{$spaces}token{$spaces}|{$spaces}*****{$spaces}|",
		$redactor->hide("|{$spaces}token{$spaces}|{$spaces}a{$spaces}b{$spaces}|"),
	);
	Assert::true((hrtime(true) - $start) / 1e9 < 1);
});


test('pairs behind a long word', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	$start = hrtime(true);

	foreach ([str_repeat('x', 1_000_000), str_repeat('a--', 10_000), str_repeat('"a--', 10_000)] as $s) {
		Assert::same("$s password: *****", $redactor->hide("$s password: hunter2"));
	}

	Assert::true((hrtime(true) - $start) / 1e9 < 1);
});


test('long values', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	$start = hrtime(true);

	foreach (['a', '\\', "'", "'a", '\"', '\\"\"', '{', '{}', '"a",', 'password:"', "password:\"a\n", "password:'a\"\n"] as $part) {
		foreach (['password: "', 'password: {', '\"password\": \"', ''] as $begin) {
			Assert::type('string', $redactor->hide($begin . str_repeat($part, 10_000)));
		}
	}

	$long = str_repeat('a, ', 300_000);
	Assert::same('password: "*****"', $redactor->hide("password: \"$long\""));
	Assert::same('password: *****, b', $redactor->hide("password: {\"$long\"}, b"));
	Assert::same('password: *****', $redactor->hide('password: {' . str_repeat('\\', 450_000)));
	Assert::true((hrtime(true) - $start) / 1e9 < 6);
});


test('pair in an unclosed quote', function () {
	$redactor = new Redactor(Redactor::DefaultKeys);
	Assert::same('"password: *****', $redactor->hide('"password: hunter2'));
	Assert::same('"a.-password = *****', $redactor->hide('"a.-password = hunter2'));
});
