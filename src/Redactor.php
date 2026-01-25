<?php declare(strict_types=1);

namespace Nette\McpInspector;

use function is_array, is_string, strlen;
use const JSON_INVALID_UTF8_SUBSTITUTE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, PREG_OFFSET_CAPTURE, PREG_SET_ORDER;


/**
 * Decides which data in tool results is sensitive and hides it. The rule, the default keys and the collected
 * values follow Tracy\Redactor, whose code they copy; hiding whole results and pairs in text is the inspector's own.
 */
final class Redactor
{
	public const HiddenValue = '*****';

	/** shorter values are hidden only under their key */
	public const MinValueLength = 6;

	public const DefaultKeys = [
		'password', 'passwd', 'pass', 'pwd', 'pw', 'secret', 'token', 'api key', 'apikey', 'private key', 'access key',
		'authorization', 'credential', 'credentials', 'dsn', 'creditcard', 'credit card', 'cc', 'pin',
	];

	private const MaxCollectDepth = 10;

	/** @var array<string, true>  whole keys, lowercase */
	private array $keys = [];

	/** finds words of any entry among the words of a key */
	private ?string $pattern;

	/** @var array<string, bool> */
	private array $matches = [];

	/** @var array<string, string>  collected values in all their forms => HiddenValue */
	private array $values = [];


	/**
	 * @param  string[]  $keysToHide
	 */
	public function __construct(array $keysToHide = [])
	{
		$words = [];
		foreach ($keysToHide as $key) {
			$this->keys[strtolower($key)] = true;
			if (($entry = trim(self::splitWords($key))) !== '') {
				$words[$entry] = true;
			}
		}

		$this->pattern = $words ? '# (?:' . implode('|', array_keys($words)) . ') #' : null;
	}


	public function isSensitive(string $key): bool
	{
		return $this->matches[$key] ??= $this->matchKey($key);
	}


	/**
	 * Matches the whole key, or an entry whose words occur among the key's words as a consecutive run.
	 */
	private function matchKey(string $key): bool
	{
		return isset($this->keys[strtolower($key)])
			|| ($this->pattern !== null && preg_match($this->pattern, self::splitWords($key)));
	}


	/**
	 * Splits camelCase, snake_case, kebab-case etc. into lowercase words, digits apart, as ' word word '.
	 */
	private static function splitWords(string $s): string
	{
		preg_match_all('#[A-Z]+(?![a-z])|[A-Z]?[a-z]+|[0-9]+#', $s, $m);
		return ' ' . strtolower(implode(' ', $m[0])) . ' ';
	}


	/**
	 * Remembers string values stored under sensitive keys at any depth, so that hideValues() hides them anywhere.
	 * @param  mixed[]  ...$data
	 */
	public function collectValues(array ...$data): void
	{
		foreach ($data as $arr) {
			$this->collectFrom($arr, sensitive: false, depth: 0);
		}
	}


	/** @param  mixed[]  $data */
	private function collectFrom(array $data, bool $sensitive, int $depth): void
	{
		foreach ($data as $key => $value) {
			$hidden = $sensitive || $this->isSensitive((string) $key);
			if (is_string($value)) {
				if ($hidden) {
					$this->addValue($value);
				}
			} elseif (is_array($value) && $depth < self::MaxCollectDepth) {
				$this->collectFrom($value, $hidden, $depth + 1);
			}
		}
	}


	/**
	 * Registers the value with its URL-encoded and JSON-escaped forms, credentials after an authorization scheme also alone.
	 */
	private function addValue(string $value): void
	{
		if (strlen($value) < self::MinValueLength) {
			return;
		} elseif (preg_match('#^[a-z]+ (\S+)$#Di', $value, $m)) {
			$this->addValue($m[1]);
		}

		$forms = [
			$value,
			urlencode($value),
			rawurlencode($value),
			substr(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1),
			substr(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1),
		];
		foreach ($forms as $form) {
			$this->values[$form] = self::HiddenValue;
		}
	}


	/**
	 * Hides every occurrence of the collected values in the string.
	 */
	public function hideValues(string $s): string
	{
		return $this->values ? strtr($s, $this->values) : $s;
	}


	/**
	 * Hides everything under a sensitive key (a non-null value or a whole subtree), and in every string
	 * the values of sensitive pairs and the collected values.
	 */
	public function hide(mixed $data): mixed
	{
		if (is_string($data)) {
			return $this->hideValues($this->hidePairs($data));
		} elseif (!is_array($data)) {
			return $data;
		}

		foreach ($data as $key => $value) {
			$data[$key] = $value !== null && $this->isSensitive((string) $key)
				? self::HiddenValue
				: $this->hide($value);
		}

		return $data;
	}


	/**
	 * Hides values of sensitive keys in text: markdown table rows (`| KEY | value |`), `key: value`,
	 * `key = value`, `key=value` in a query string and `'key' => value` pairs, also in JSON escaped in a string.
	 */
	private function hidePairs(string $text): string
	{
		$text = preg_replace_callback(
			// the last | is left to the next row
			'~^(\|[^|\n]++\|\s*+)([^|]*+)(?=\|)~m',
			fn(array $m) => $this->isSensitive(trim($m[1], "| \t\n\v\f\r"))
				? $m[1] . self::HiddenValue . substr($m[2], strlen(rtrim($m[2], " \t\n\v\f\r")))
				: $m[0],
			$text,
		);

		// only the key and the separator are matched, so that a pair inside the value of another key (http://…?password=…) is found too
		preg_match_all(
			// (*SKIP) prevents quadratic time on a long word such as a--a--a
			'~(?<![\w.]|\w-)(?|(\\\\{0,15}+["\'])([A-Za-z_][\w.-]*+)\1|()([A-Za-z_][\w.-]*+)(*SKIP))\s*+(?:=>|:|=)\s*+~',
			$text,
			$matches,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
		);
		$res = '';
		$pos = 0;
		foreach ($matches as $m) {
			if ($m[0][1] >= $pos && $this->isSensitive($m[2][0])) {
				[$start, $end] = self::findValue($text, $m[0][1] + strlen($m[0][0]));
				if ($start < $end) {
					$res .= substr($text, $pos, $start - $pos) . self::HiddenValue;
					$pos = $end;
				}
			}
		}

		return $res . substr($text, $pos);
	}


	/**
	 * Finds the value at the position: the content of quotes, brackets with all they hold, or text up to a delimiter.
	 * @return array{int, int}  its start and end
	 */
	private static function findValue(string $text, int $pos): array
	{
		if (preg_match('~\\\\*+["\']~A', $text, $m, 0, $pos)) {
			$start = $pos + strlen($m[0]);
			$end = self::findClosingQuote($text, $start, $m[0]);
			if ($end === null || preg_match('~\w~A', $text, $foo, 0, $end + strlen($m[0]))) { // none, or an unescaped one inside the content
				$end ??= $start;
				$end += strcspn($text, "\r\n", $end);
			}
			return [$start, $end];
		}

		$end = preg_match('~(?:array\s*+\(|[[{])~Ai', $text, $m, 0, $pos)
			? self::findClosingBracket($text, $pos)
			: $pos;
		return [$pos, $end + strcspn($text, "\"'\r\n,|", $end)];
	}


	/**
	 * Finds the end of a string. A quote with more backslashes than the opening one belongs to the content.
	 */
	private static function findClosingQuote(string $text, int $start, string $quote): ?int
	{
		$pos = $start;
		while (($pos = strpos($text, $quote, $pos)) !== false) {
			if ($text[$pos - 1] !== '\\') {
				return $pos;
			}
			$pos++;
		}

		return null;
	}


	/**
	 * Finds the position behind the bracket closing the first one, or the end of the text.
	 */
	private static function findClosingBracket(string $text, int $pos): int
	{
		$depth = 0;
		// (*SKIP) prevents quadratic time on a long run of backslashes
		while (preg_match('~\\\\++(*SKIP)["\']|[]["\'(){}]~', $text, $m, PREG_OFFSET_CAPTURE, $pos)) {
			[$token, $pos] = $m[0];
			$pos += strlen($token);
			if (strpbrk($token, '"\'')) {
				$end = self::findClosingQuote($text, $pos, $token);
				$pos = $end === null ? $pos : $end + strlen($token);
			} else {
				$depth += strpbrk($token, '[({') ? 1 : -1;
				if ($depth === 0) {
					return $pos;
				}
			}
		}

		return strlen($text);
	}
}
