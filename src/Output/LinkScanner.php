<?php

namespace ZeeshanElahi\AiGuard\Output;

use Closure;

/**
 * Finds links to other domains in text and removes them. Every place a URL starts is judged on
 * its own, so a link glued to an allowed one is still seen, and a URL that can be read two ways
 * counts as outside. This is pattern matching, not a Markdown or HTML parser.
 */
class LinkScanner
{
	/**
	 * Where a URL starts: a scheme anywhere, "www." that no letter or digit runs into, since an
	 * underscore may only be emphasis around it, or "//" followed by something that looks like a
	 * host, a numeric one included.
	 */
	protected const START_PATTERN = '~https?://|(?<![A-Za-z0-9./@:\\\\-])www\.(?=[a-z0-9])|(?<![A-Za-z0-9/\\\\])(?<![a-z]:)(?<![a-z][0-9]:)//++(?=(?:\d{8,10}|0x[0-9a-f]{7,8}|\[[0-9a-f]*+:[0-9a-f:.]*+\])(?![\w-])|[^/?#\s"\'<>()]*(?:\.|%[0-9a-f]{2}|。|．|｡)|[^/?#\s<>]*@(?=\[|\d+(?![\w])|[^/?#\s<>"\'@]*(?:\.|%[0-9a-f]{2})))~i';

	/** A "//" at the start of a line that reads as a code comment rather than a link. */
	protected const COMMENT_PATTERN = '~\G//[\w.-]++(?:\(|\[|[^\S\n]*+[=;]|(?<=\.)[^\S\n]++[A-Za-z])~';

	/** Punctuation that ends a sentence or closes a construct around a URL. */
	protected const TRAILING_PATTERN = '~(?:[.,;:!?)\]}\'"*_`\~|]|…|—|–|“|”|‘|’|«|»|。|、|，|！|？|；|：|）|】|」|』)++(?:\z|(*SKIP)(*FAIL))~';

	/** What gets removed from a URL start: up to a space, a tag, a closing quote or a Markdown "](". */
	protected const REST_PATTERN = '~\G(?:[^\s<>\]"\']++|\](?!\((?:https?:|/|#))|["\'](?![\s,}\]>:)]|\z))*+~';

	/** How many URLs of a user's message are remembered as typed by the user. */
	protected const TYPED_URL_LIMIT = 200;

	/** Chinese or Japanese writing just before an address, which marks it as part of a sentence. */
	protected const PROSE_BEFORE_PATTERN = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}、。，！？：；（）「」『』【】]\s{0,3}$/u';

	/** A user-info part followed by something that could be a host. */
	protected const USER_INFO_PATTERN = '~@(?:\[|\d+\z|[^@]*(?:\.|%[0-9a-f]{2}))~i';

	/** A quoted string that starts like an address, as in a CSS url() or a script. */
	protected const QUOTED_ADDRESS_PATTERN = '~(["\'])(\s{0,64}+(?:https?:|//)[^"\']{0,2048}+)\1~i';

	/** How far past a scheme tabs and line breaks are followed to find the host. */
	protected const TAIL_WINDOW = 2048;

	/** HTML attributes that hold an address. */
	protected const URL_ATTRIBUTES = 'src|srcset|href|xlink:href|poster|data|action|formaction|background|data-src|data-srcset';

	/** Characters that may follow a host name without being part of it. */
	protected const CLOSERS = '["\'`()\[\]{},;:!?|*\~…—–“”‘’«»‹›。、，！？；：（）【】「」『』]';

	/**
	 * @param  array<int, string>  $allowedHosts  lower case; their subdomains are allowed too
	 */
	public function __construct(protected array $allowedHosts) {}

	/**
	 * The URLs written in a text, without the punctuation that follows them.
	 *
	 * @return array<int, string>
	 */
	public function urls(string $text): array
	{
		// Each URL may run to the end of the text, so a very long list is cut short.
		$starts = array_slice($this->starts($text) ?? [], 0, self::TYPED_URL_LIMIT);

		return array_map(fn (array $start) => $this->urlAt($text, $start), $starts);
	}

	/**
	 * Replace every URL that points to another domain, keeping the listed ones.
	 *
	 * @param  array<int, string>  $keptUrls
	 */
	public function replaceForeign(string $text, array $keptUrls, int &$count): string
	{
		$starts = $this->starts($text);

		if ($starts === null) {
			$count++;

			return $this->failedCheck();
		}

		$cleaned = '';
		$consumed = 0;
		$judgedUpTo = 0;

		foreach ($starts as $start) {
			if ($start['offset'] < $judgedUpTo || ! $start['foreign']) {
				continue;
			}

			$url = $this->urlAt($text, $start);
			$judgedUpTo = $start['offset'] + strlen($url);

			if (in_array($url, $keptUrls, true)) {
				continue;
			}

			$cleaned .= substr($text, $consumed, $start['offset'] - $consumed).'[link removed]';
			$consumed = $judgedUpTo;
			$count++;
		}

		return $cleaned.substr($text, $consumed);
	}

	/**
	 * Empty HTML attributes and Markdown destinations that only turn into a link to another
	 * domain once entities, escapes, backslashes or line breaks in them are decoded.
	 */
	public function removeDisguised(string $text, int &$count): string
	{
		$attributePattern = '/(?<![\w:-])('.self::URL_ATTRIBUTES.')(\s*+=\s*+)("[^"]*+"|\'[^\']*+\'|[^\s>"\']++)/i';

		$text = $this->replace($attributePattern, $text, function (array $match) use (&$count): string {
			$value = trim($match[3], '"\'');
			$decoded = $this->decodeEntities($value);

			if (! $this->hidesForeignLink($value, $decoded)) {
				return $match[0];
			}

			$count++;

			return $match[1].$match[2].'""';
		});

		// A browser drops tabs and line breaks from an address wherever it is written.
		$text = $this->replace(self::QUOTED_ADDRESS_PATTERN, $text, function (array $match) use (&$count): string {
			$hasBreak = (strpbrk($match[2], "\t\r\n") !== false) ? true : false;

			// A browser also trims the spaces around an address.
			$joined = trim(str_replace(["\t", "\r", "\n"], '', $match[2]));
			// A space in the joined host means a passage of text, not an address.
			$readsAsAddress = (preg_match('~^(?:https?:)?+/*+[^/?#\s]*+(?:[/?#]|$)~i', $joined) === 1);

			if (! $hasBreak || ! $readsAsAddress || ! $this->hidesForeignLink($match[2], $match[2])) {
				return $match[0];
			}

			$count++;

			return $match[1].'[link removed]'.$match[1];
		});

		$destinationPattern = '/(\]\(\s*+<?|\]:[ \t]*+(?:\n[ \t>]*+)?<?)([^\s)>]++)/';

		return $this->replace($destinationPattern, $text, function (array $match) use (&$count): string {
			$decoded = $this->decodeEntities($match[2]);
			$unescaped = (string) preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $decoded);

			if (! $this->hidesForeignLink($match[2], $unescaped)) {
				return $match[0];
			}

			$count++;

			return $match[1];
		});
	}

	/**
	 * Whether a URL points outside the allowed domains.
	 */
	public function isForeign(string $url): bool
	{
		if (preg_match('~^(?:https?:)?//++([^/?#\s]*+)~i', $url, $match) !== 1) {
			return true;
		}

		return $this->isForeignAuthority($match[1]);
	}

	/**
	 * Run a replacement, failing closed: if the pattern engine gives up, the text is dropped
	 * with a visible marker rather than passed on or silently emptied.
	 */
	public function replace(string $pattern, string $text, Closure $callback): string
	{
		$result = preg_replace_callback($pattern, $callback, $text);

		return $result ?? $this->failedCheck();
	}

	protected function failedCheck(): string
	{
		report(new \RuntimeException('The link check failed: '.preg_last_error_msg()));

		return '[text removed: the link check failed]';
	}

	/**
	 * Every place a URL starts, with the host part judged. Null when the text could not be read.
	 *
	 * @return array<int, array{offset: int, length: int, tail: int, authority: string, foreign: bool}>|null
	 */
	protected function starts(string $text): ?array
	{
		$matched = preg_match_all(self::START_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE);

		if ($matched === false) {
			return null;
		}

		$starts = [];

		foreach ($matches[0] as [$prefix, $offset]) {
			// A "www." address has no scheme or slashes: its host begins where it does.
			$isBareHost = (strcasecmp($prefix, 'www.') === 0) ? true : false;
			$prefixLength = $isBareHost ? 0 : strlen($prefix);
			$authority = $this->authorityAt($text, $offset, $prefixLength);
			$hasUserInfo = (preg_match(self::USER_INFO_PATTERN, $authority) === 1);

			if (str_starts_with($prefix, '//') && ! $hasUserInfo && $this->isCodeComment($text, $offset)) {
				continue;
			}

			$next = substr($text, $offset + $prefixLength, 1);
			$tail = '';

			// A browser drops a tab or line break after the scheme and reads on.
			if ($authority === '' && $this->isDroppedByBrowsers($next, $text, $offset)) {
				$window = substr($text, $offset + $prefixLength, self::TAIL_WINDOW);
				preg_match('~\A(?:[\t\r\n]++[^\s\'<>]*+)++~', $window, $match);
				$tail = $match[0] ?? '';
				$joinedTail = str_replace(["\t", "\r", "\n"], '', $tail);
				preg_match('~^[^/?#"]*+~', $joinedTail, $joinedMatch);
				$authority = $joinedMatch[0];
				$ranOut = (strlen($tail) === self::TAIL_WINDOW && $authority === $joinedTail) ? true : false;

				// A host that doesn't end within the window can't be judged, so it counts as outside,
				// and everything up to the end of the quotes or tag goes with it.
				if ($ranOut) {
					$authority .= '?';
					$tail = substr($text, $offset + $prefixLength, strcspn($text, '"\'<>', $offset + $prefixLength));
				}
			}

			// A scheme or slashes with nothing after them name no host. A third slash still can.
			if ($authority === '' && $next !== '/' && $next !== '\\') {
				continue;
			}

			$afterAuthority = substr($text, $offset + $prefixLength + strlen($authority), 1);
			$isInProse = $this->isInProse($text, $offset, $afterAuthority);
			$isForeign = $this->isForeignAuthority($authority, $isInProse);
			$starts[] = ['offset' => $offset, 'length' => $prefixLength, 'tail' => strlen($tail), 'authority' => $authority, 'foreign' => $isForeign];
		}

		return $starts;
	}

	protected function isDroppedByBrowsers(string $character, string $text, int $offset): bool
	{
		if ($character === "\t") {
			return true;
		}

		// A line break counts only inside quotes or brackets; in a sentence it ends the line.
		$before = substr($text, max(0, $offset - 8), min(8, $offset));
		$isEnclosed = (preg_match('/["\'(]\s*$/', $before) === 1);

		return ($character === "\r" || $character === "\n") && $isEnclosed;
	}

	/**
	 * Whether an address sits in a Chinese or Japanese sentence, with no path after the host.
	 * Only there may that writing's punctuation end it; in markup, or as a whole value, it
	 * would be read as part of the host.
	 */
	protected function isInProse(string $text, int $offset, string $afterAuthority): bool
	{
		if ($afterAuthority === '/' || $afterAuthority === '?' || $afterAuthority === '#') {
			return false;
		}

		$from = max(0, $offset - 24);
		$before = mb_strcut($text, $from, $offset - $from, 'UTF-8');

		return preg_match(self::PROSE_BEFORE_PATTERN, $before) === 1;
	}

	/**
	 * What follows the slashes up to the path. A URL written inside quotes ends at the closing
	 * quote, so an address or handle further along is not read as part of it.
	 */
	protected function authorityAt(string $text, int $offset, int $prefixLength): string
	{
		preg_match('~\G[^/?#\s]*+~', $text, $match, 0, $offset + $prefixLength);
		$authority = $match[0];
		$openingQuote = $offset > 0 ? $text[$offset - 1] : '';

		if ($openingQuote !== '"' && $openingQuote !== "'") {
			return $authority;
		}

		$closes = (preg_match('~'.$openingQuote.'(?=[,}\]>)]|\z)~', $authority, $closing, PREG_OFFSET_CAPTURE) === 1);

		return $closes ? substr($authority, 0, $closing[0][1]) : $authority;
	}

	/**
	 * The URL from its start to where it ends, without the punctuation that follows it.
	 *
	 * @param  array{offset: int, length: int, tail: int, authority: string, foreign: bool}  $start
	 */
	protected function urlAt(string $text, array $start): string
	{
		$searchFrom = $start['offset'] + $start['length'] + $start['tail'];
		$pattern = self::REST_PATTERN;

		// With user info the real host comes later, whatever sits in front of the at sign.
		if (str_contains($start['authority'], '@')) {
			$searchFrom += strlen($start['authority']);
			$pattern = '~\G[^\s<>]*+~';
		}

		preg_match($pattern, $text, $match, 0, $searchFrom);
		$length = $searchFrom + strlen($match[0] ?? '') - $start['offset'];
		$url = substr($text, $start['offset'], $length);

		// If the trim can't run, the whole URL is removed rather than none of it.
		return preg_replace(self::TRAILING_PATTERN, '', $url) ?? $url;
	}

	protected function isCodeComment(string $text, int $offset): bool
	{
		$position = $offset;

		while ($position > 0 && ($text[$position - 1] === ' ' || $text[$position - 1] === "\t")) {
			$position--;
		}

		$startsLine = ($position === 0 || $text[$position - 1] === "\n") ? true : false;

		while ($position > 0 && str_contains(" \t\r\n", $text[$position - 1])) {
			$position--;
		}

		// On the line after "[name]:" it is the destination of a Markdown reference.
		if ($position > 1 && $text[$position - 1] === ':' && $text[$position - 2] === ']') {
			return false;
		}

		return $startsLine && preg_match(self::COMMENT_PATTERN, $text, $match, 0, $offset) === 1;
	}

	/**
	 * Judge everything between the slashes and the path. Each part around an at sign is a host
	 * some client could connect to, so all of them must be allowed.
	 */
	protected function isForeignAuthority(string $authority, bool $isInProse = false): bool
	{
		foreach (explode('@', $authority) as $part) {
			if (preg_match('/^([\p{L}\p{N}._-]*+)(?::\d*+)?(.*)$/su', $part, $match) !== 1) {
				return true;
			}

			$host = strtolower(rtrim($match[1], '._-'));
			// Markup ends at an angle bracket; whatever follows it is not part of this host.
			$rest = substr($match[2], 0, strcspn($match[2], '<>'));

			if (! $this->isAllowedHost($host) || $this->extendsHost($rest, $isInProse)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the text after a host name could still be read as part of it.
	 */
	protected function extendsHost(string $rest, bool $isInProse): bool
	{
		if ($rest === '') {
			return false;
		}

		// A Markdown "](" ends the text of a link.
		$rest = explode('](', $rest)[0];

		if ($rest === '') {
			return false;
		}

		// Chinese or Japanese punctuation followed by more of that writing ends the address,
		// unless something further on still reads as part of a host name.
		if ($isInProse && preg_match('/^[。．｡、，！？；：）】」』]++[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $rest) === 1) {
			return preg_match('/[。．｡]\p{Latin}|\.[A-Za-z]{2}|%[0-9A-Fa-f]{2}/u', $rest) === 1;
		}

		// A browser reads these full stops as dots, so a label after one continues the host.
		if (preg_match('/^[。．｡]++[\p{L}\p{N}]/u', $rest) === 1) {
			return true;
		}

		$startsWithCloser = (preg_match('/^'.self::CLOSERS.'/u', $rest) === 1);
		$continuesWithLabel = (preg_match('/\.[\p{L}\p{N}]|%/u', $rest) === 1);
		$usesAnotherDot = (preg_match('/^'.self::CLOSERS.'*?[。．｡][\p{Latin}\p{Greek}\p{Cyrillic}0-9]/u', $rest) === 1);

		return ! $startsWithCloser || $continuesWithLabel || $usesAnotherDot;
	}

	protected function isAllowedHost(string $host): bool
	{
		foreach ($this->allowedHosts as $domain) {
			if ($host === $domain || str_ends_with($host, '.'.$domain)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Decode entities the way a browser does, which accepts numeric ones without a semicolon.
	 */
	protected function decodeEntities(string $value): string
	{
		$terminated = (string) preg_replace('/&#([xX][0-9a-fA-F]++|\d++);?/', '&#$1;', $value);

		return html_entity_decode($terminated, ENT_QUOTES | ENT_HTML5);
	}

	/**
	 * Whether an address reads as a link to another domain only after a browser has worked on
	 * it: decoding, turning backslashes into slashes, dropping line breaks, or accepting
	 * "http:" without both slashes.
	 */
	protected function hidesForeignLink(string $written, string $decoded): bool
	{
		$normalised = str_replace('\\', '/', $decoded);
		$joined = str_replace(["\t", "\r", "\n"], '', $normalised);
		$lacksSlashes = (preg_match('~^\s*+https?:(?!//)~i', $written) === 1) ? true : false;

		if ($joined === $written && ! $lacksSlashes) {
			return false;
		}

		$candidates = [...preg_split('/[\s,]++/', $normalised), ...preg_split('/[\s,]++/', $joined)];

		foreach ($candidates as $candidate) {
			$address = (string) preg_replace('~^https?:/*+~i', '//', $candidate);
			// Without a dot or an encoded character there is no host to speak of, as in code.
			$namesAHost = (preg_match('~^//++(?:[^/?#]*?[^/?#.][.。．｡][^/?#.]|[^/?#]*?%)~u', $address) === 1);

			if ($namesAHost && $this->isForeign($address)) {
				return true;
			}
		}

		return false;
	}
}
