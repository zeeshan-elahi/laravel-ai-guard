<?php

namespace ZeeshanElahi\AiGuard\Output;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Cleans the HTML your app is about to show. Pass a Markdown answer to markdown(), or HTML you
 * rendered yourself to clean(). Only the listed elements and attributes come out, and links and
 * images only to relative addresses or the allowed domains. The HTML is parsed and written
 * again by Symfony's HTML sanitizer, so this holds however the markup was written. An element
 * that isn't listed is removed and its text kept, except for scripts, styles, frames and the
 * like, which go with their content.
 */
class SafeHtml
{
	/** The elements an answer rendered from Markdown uses, with the attributes each keeps. */
	protected const ELEMENTS = [
		'a' => ['href', 'title'],
		'b' => [],
		'blockquote' => [],
		'br' => [],
		'code' => ['class'],
		'del' => [],
		'div' => [],
		'em' => [],
		'h1' => [],
		'h2' => [],
		'h3' => [],
		'h4' => [],
		'h5' => [],
		'h6' => [],
		'hr' => [],
		'i' => [],
		'img' => ['src', 'alt', 'title', 'width', 'height'],
		'kbd' => [],
		'li' => [],
		'ol' => ['start'],
		'p' => [],
		'pre' => [],
		's' => [],
		'span' => [],
		'strong' => [],
		'sub' => [],
		'sup' => [],
		'table' => [],
		'tbody' => [],
		'td' => ['align', 'colspan', 'rowspan'],
		'th' => ['align', 'colspan', 'rowspan'],
		'thead' => [],
		'tr' => [],
		'u' => [],
		'ul' => [],
	];

	/** Elements removed with everything inside them, because that content isn't text to read. */
	protected const DROPPED = ['embed', 'frame', 'frameset', 'iframe', 'math', 'noembed', 'noframes', 'object', 'svg'];

	/**
	 * The sanitizer takes no instruction for these inside a page body and would show their
	 * content as text, so a complete element is cut out first. Whatever is left still goes
	 * through the sanitizer.
	 */
	protected const CODE_ELEMENT_PATTERN = '~<(script|style|template|noscript)\b[^>]*+>.*?</\1\s*+>~is';

	/** How deep and how busy Markdown may be before the rest is read as plain text. */
	protected const MAX_NESTING = 100;

	protected const MAX_DELIMITERS = 1000;

	protected LinkPolicy $links;

	/**
	 * @param  array<int, string>|null  $allowedHosts  null for the configured domains and the app's own
	 */
	public function __construct(?array $allowedHosts = null)
	{
		$hosts = $allowedHosts ?? LinkPolicy::configuredHosts();
		$hosts = array_map('strtolower', $hosts);
		$this->links = new LinkPolicy($hosts);
	}

	/**
	 * A Markdown answer as clean HTML. HTML written inside the answer is shown as text, so the
	 * only markup in the result is what the Markdown itself produced, cleaned like any other.
	 */
	public function markdown(string $markdown): string
	{
		$settings = [
			'html_input' => 'escape',
			'allow_unsafe_links' => false,
			'max_nesting_level' => self::MAX_NESTING,
			'max_delimiters_per_line' => self::MAX_DELIMITERS,
		];
		$converter = new GithubFlavoredMarkdownConverter($settings);
		$html = (string) $converter->convert($markdown);

		return $this->clean($html);
	}

	public function clean(string $html): string
	{
		$config = (new HtmlSanitizerConfig)->withMaxInputLength(-1)->defaultAction(HtmlSanitizerAction::Block);

		foreach (self::DROPPED as $element) {
			$config = $config->dropElement($element);
		}

		foreach (self::ELEMENTS as $element => $attributes) {
			$config = $config->allowElement($element, $attributes);
		}

		$allowedHosts = $this->links->allowedHosts();
		$encodedHosts = array_map(fn (string $host) => $this->encodedHost($host), $allowedHosts);
		$hosts = array_values(array_unique([...$allowedHosts, ...$encodedHosts]));
		$schemes = ['http', 'https'];
		$addressCheck = new LinkAttributeSanitizer($this->links);
		$config = $config
			->allowLinkSchemes($schemes)
			->allowMediaSchemes($schemes)
			->allowLinkHosts($hosts)
			->allowMediaHosts($hosts)
			->allowRelativeLinks()
			->allowRelativeMedias()
			->withAttributeSanitizer($addressCheck);

		$withoutCode = preg_replace(self::CODE_ELEMENT_PATTERN, '', $html) ?? $html;

		return (new HtmlSanitizer($config))->sanitize($withoutCode);
	}

	/**
	 * A domain in another alphabet as a Markdown renderer writes it into an address.
	 */
	protected function encodedHost(string $host): string
	{
		$labels = explode('.', $host);
		$encodedLabels = array_map('rawurlencode', $labels);

		return strtolower(implode('.', $encodedLabels));
	}
}
