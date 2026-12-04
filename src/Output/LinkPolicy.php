<?php

namespace ZeeshanElahi\AiGuard\Output;

/**
 * Judges one address as a browser would be given it, for the checks that read it out of parsed
 * HTML: whether it points to a host outside the allowed domains.
 */
class LinkPolicy
{
	/** Schemes that send a request to a host. */
	protected const NETWORK_SCHEMES = 'https?|ftp|wss?';

	protected LinkScanner $scanner;

	/**
	 * @param  array<int, string>  $allowedHosts  lower case; their subdomains are allowed too
	 */
	public function __construct(protected array $allowedHosts)
	{
		$this->scanner = new LinkScanner($allowedHosts);
	}

	/**
	 * The domains the app allows: the configured list and its own address.
	 *
	 * @return array<int, string>
	 */
	public static function configuredHosts(): array
	{
		$configured = (array) config('ai-guard.output.links.allowed_domains', []);
		$hosts = array_map(fn ($host) => strtolower(trim((string) $host)), $configured);
		$appUrl = (string) config('app.url');
		$appHost = parse_url($appUrl, PHP_URL_HOST);

		if (is_string($appHost) && $appHost !== '') {
			$hosts[] = strtolower($appHost);
		}

		return array_values(array_filter(array_unique($hosts)));
	}

	/**
	 * @return array<int, string>
	 */
	public function allowedHosts(): array
	{
		return $this->allowedHosts;
	}

	public function isOutside(string $address): bool
	{
		// A browser drops tabs and line breaks, trims spaces and control characters, and reads
		// a backslash as a slash.
		$joined = str_replace(["\t", "\r", "\n"], '', $address);
		$trimmed = trim($joined, "\x00..\x20");
		$normalised = str_replace('\\', '/', $trimmed);
		$schemePattern = '~^(?:'.self::NETWORK_SCHEMES.'):~i';
		$hasScheme = (preg_match($schemePattern, $normalised) === 1) ? true : false;

		if (! $hasScheme && ! str_starts_with($normalised, '//')) {
			return false;
		}

		// Anything but exactly two slashes is read differently by different parsers.
		$formPattern = '~^(?:(?:'.self::NETWORK_SCHEMES.'):)?//(?!/)~i';

		if (preg_match($formPattern, $normalised) !== 1) {
			return true;
		}

		$withoutScheme = (string) preg_replace($schemePattern, '', $normalised);
		$readable = $this->withReadableHost($withoutScheme);

		return $this->scanner->isForeign($readable);
	}

	/**
	 * Renderers percent-encode a domain written in another alphabet. Those bytes are decoded in
	 * the host so it can be compared with the allowed domains; the host is judged as strictly
	 * afterwards.
	 */
	protected function withReadableHost(string $address): string
	{
		return (string) preg_replace_callback(
			'~^//[^/?#]*+~',
			fn (array $match) => (string) preg_replace_callback('~(?:%[89a-f][0-9a-f])++~i', fn (array $bytes) => rawurldecode($bytes[0]), $match[0]),
			$address,
		);
	}
}
