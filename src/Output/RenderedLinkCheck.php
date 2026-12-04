<?php

namespace ZeeshanElahi\AiGuard\Output;

use DOMDocument;
use DOMElement;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\DisallowedRawHtml\DisallowedRawHtmlExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Block\AbstractBlock;
use RuntimeException;
use Throwable;

/**
 * An optional second check on answers, after the pattern pass: render the Markdown, read every
 * address out of the resulting HTML, and if one points outside the allowed domains, give up the
 * formatting and every link in the answer. The Markdown is rendered both with its raw HTML as
 * written and with the tags GitHub-flavoured Markdown disallows shown as text, because each of
 * the two can reveal markup the other hides. It is best effort: an app that renders with
 * something else, or a browser, may read the same text differently.
 */
class RenderedLinkCheck
{
	/** Attributes whose value a browser may fetch or follow. */
	protected const ADDRESS_ATTRIBUTES = [
		'action', 'archive', 'background', 'codebase', 'data', 'data-src', 'formaction', 'href', 'imagesrcset',
		'longdesc', 'lowsrc', 'manifest', 'ping', 'poster', 'src', 'srcset', 'xlink:href',
	];

	/** Attributes that hold several addresses, separated by spaces or commas. */
	protected const LIST_ATTRIBUTES = ['archive', 'imagesrcset', 'ping', 'srcset'];

	/** The characters that count against the parser's delimiter limit. */
	protected const DELIMITER_CHARACTERS = '~[*_\~\[\]]~';

	/** Anything in a text that could be read as an address with a host. */
	protected const ADDRESS_IN_TEXT = '~\S*?(?:(?:https?|ftp|wss?):|//|\\\\\\\\|www\.)\S*+~i';

	protected const WITHHELD = '[text removed: it held a link that could not be removed safely]';

	/** Stands for something in the HTML that can't be read, which counts as an outside address. */
	protected const UNREADABLE = '//unreadable.invalid';

	/** How deep and how busy the Markdown may be before the rest is read as plain text. */
	protected const MAX_NESTING = 100;

	protected const MAX_DELIMITERS = 1000;

	/** What markup and links are written with, replaced so that plain text can't become either. */
	protected const INERT_CHARACTERS = ['<' => '‹', '>' => '›', '[' => '(', ']' => ')'];

	protected LinkPolicy $links;

	/**
	 * @param  array<int, string>  $allowedHosts  lower case; their subdomains are allowed too
	 */
	public function __construct(array $allowedHosts)
	{
		$this->links = new LinkPolicy($allowedHosts);
	}

	/**
	 * The text as written when its rendering holds no outside address; otherwise its plain text
	 * with every address removed. Angle and square brackets in that plain text are replaced, so
	 * that something the original only displayed can't turn into markup or a link.
	 */
	public function enforce(string $markdown): string
	{
		// Without any of these there is no way to write an address.
		if (preg_match('~[/\\\\&%]|www\.~i', $markdown) !== 1) {
			return $markdown;
		}

		try {
			// Past either limit the parser reads the rest as plain text, which another renderer may not.
			if ($this->exceedsParserLimits($markdown)) {
				return self::WITHHELD;
			}

			if ($this->outsideAddresses($markdown) === []) {
				return $markdown;
			}

			$document = $this->parse($markdown);
			$plain = $this->plainText($document);
			$plain = strtr($plain, self::INERT_CHARACTERS);
			$stripped = preg_replace(self::ADDRESS_IN_TEXT, '[link removed]', $plain);

			if ($stripped === null || $this->outsideAddresses($stripped) !== []) {
				return self::WITHHELD;
			}

			return $stripped;
		} catch (Throwable $exception) {
			report($exception);

			return self::WITHHELD;
		}
	}

	/**
	 * The addresses outside the allowed domains that rendering the text would produce.
	 *
	 * @return array<int, string>
	 */
	public function outsideAddresses(string $markdown): array
	{
		$asWritten = $this->parse($markdown);
		$filtered = $this->parse($markdown, true);
		$foundAsWritten = $this->addressesIn($asWritten);
		$foundFiltered = $this->addressesIn($filtered);

		return array_values(array_unique([...$foundAsWritten, ...$foundFiltered]));
	}

	protected function exceedsParserLimits(string $markdown): bool
	{
		// The delimiter limit applies to one block, and a block never runs across a blank line.
		$chunks = preg_split('~\R[ \t]*\R~', $markdown) ?: [$markdown];

		foreach ($chunks as $chunk) {
			if (preg_match_all(self::DELIMITER_CHARACTERS, $chunk) > self::MAX_DELIMITERS) {
				return true;
			}
		}

		$converter = $this->converter(false);
		$document = $converter->convert($markdown)->getDocument();

		foreach ($document->iterator() as $node) {
			if ($node instanceof AbstractBlock && $node->getDepth() >= self::MAX_NESTING) {
				return true;
			}
		}

		return false;
	}

	protected function parse(string $markdown, bool $filtersRawHtml = false): object
	{
		$page = $this->toPage($markdown, $filtersRawHtml);

		// The parser that reads HTML as browsers do arrived in PHP 8.4.
		if (class_exists(\Dom\HTMLDocument::class)) {
			return \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
		}

		return $this->parseWithOlderParser($page);
	}

	protected function converter(bool $filtersRawHtml): MarkdownConverter
	{
		$settings = [
			'html_input' => 'allow',
			'allow_unsafe_links' => true,
			'max_nesting_level' => self::MAX_NESTING,
			'max_delimiters_per_line' => self::MAX_DELIMITERS,
		];
		$environment = new Environment($settings);
		$environment->addExtension(new CommonMarkCoreExtension);
		$environment->addExtension(new AutolinkExtension);
		$environment->addExtension(new TableExtension);
		$environment->addExtension(new StrikethroughExtension);

		if ($filtersRawHtml) {
			$environment->addExtension(new DisallowedRawHtmlExtension);
		}

		return new MarkdownConverter($environment);
	}

	protected function toPage(string $markdown, bool $filtersRawHtml): string
	{
		$converter = $this->converter($filtersRawHtml);
		$html = (string) $converter->convert($markdown);
		$charset = '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">';

		return '<!DOCTYPE html><html><head>'.$charset.'</head><body>'.$html.'</body></html>';
	}

	protected function parseWithOlderParser(string $page): DOMDocument
	{
		$document = new DOMDocument;
		$wereInternal = libxml_use_internal_errors(true);
		$document->loadHTML($page);
		$errors = libxml_get_errors();
		libxml_clear_errors();
		libxml_use_internal_errors($wereInternal);

		foreach ($errors as $error) {
			// A fatal error, such as too much nesting, means part of the page was not read.
			if ($error->level === LIBXML_ERR_FATAL) {
				throw new RuntimeException('The HTML could not be read: '.trim($error->message));
			}
		}

		return $document;
	}

	/**
	 * @return array<int, string>
	 */
	protected function addressesIn(object $document): array
	{
		$found = [];

		foreach ($document->getElementsByTagName('*') as $element) {
			foreach ($this->candidates($element) as $address) {
				if ($this->links->isOutside($address)) {
					$found[] = $address;
				}
			}
		}

		return $found;
	}

	/**
	 * Every value on an element that could be used as an address.
	 *
	 * @param  DOMElement|\Dom\Element  $element
	 * @return array<int, string>
	 */
	protected function candidates(object $element): array
	{
		$candidates = [];
		$elementName = strtolower($element->nodeName);
		$httpEquivalent = strtolower(trim((string) $element->getAttribute('http-equiv')));
		$isRefresh = ($elementName === 'meta' && $httpEquivalent === 'refresh') ? true : false;

		foreach ($element->attributes as $attribute) {
			$name = strtolower($attribute->nodeName);
			$value = (string) $attribute->nodeValue;

			if ($name === 'srcdoc') {
				$candidates[] = self::UNREADABLE;
			} elseif ($name === 'style') {
				array_push($candidates, ...$this->addressesInStyle($value));
			} elseif ($name === 'content' && $isRefresh) {
				array_push($candidates, ...$this->addressesInRefresh($value));
			} elseif ($name === 'content' && preg_match('~url\s*=\s*["\']?([^"\']+)~i', $value, $match) === 1) {
				$candidates[] = $match[1];
			} elseif (in_array($name, self::LIST_ATTRIBUTES, true)) {
				array_push($candidates, ...preg_split('~[\s,]+~', $value));
			} elseif (in_array($name, self::ADDRESS_ATTRIBUTES, true)) {
				$candidates[] = $value;
			}
		}

		if ($elementName === 'style') {
			$styles = (string) $element->textContent;
			array_push($candidates, ...$this->addressesInStyle($styles));
		}

		// The older parser leaves entities it doesn't know as written.
		$decoded = array_map(fn (string $value) => html_entity_decode($value, ENT_QUOTES | ENT_HTML5), $candidates);

		return array_values(array_unique([...$candidates, ...$decoded]));
	}

	/**
	 * The address of a page refresh, which a browser reads after the delay with or without
	 * `url=`, and with or without quotes.
	 *
	 * @return array<int, string>
	 */
	protected function addressesInRefresh(string $content): array
	{
		$pattern = '~^\s*[\d.]*\s*[;,\s]\s*(?:url\s*=\s*)?(?:"([^"]*)|\'([^\']*)|(.*))~is';

		if (preg_match($pattern, $content, $match) !== 1) {
			return [];
		}

		return array_values(array_filter(array_slice($match, 1), fn (string $address) => $address !== ''));
	}

	/**
	 * The addresses in a style. One written with escapes or entities, or listed in an image set,
	 * can't be read by pattern, so such a style counts as holding an outside address.
	 *
	 * @return array<int, string>
	 */
	protected function addressesInStyle(string $style): array
	{
		// A quoted address runs to its matching quote and may hold the other quote or a bracket.
		$pattern = '~(?:url\(|@import(?=\s*["\']))\s*(?:"([^"]*)|\'([^\']*)|([^)]*))~i';
		preg_match_all($pattern, $style, $matches);
		$captured = [...$matches[1], ...$matches[2], ...$matches[3]];
		$addresses = array_values(array_filter($captured, fn (string $address) => $address !== ''));
		$isUnreadable = (preg_match('~[\\\\&]|image-set~i', $style) === 1) ? true : false;

		return $isUnreadable ? [...$addresses, self::UNREADABLE] : $addresses;
	}

	protected function plainText(object $document): string
	{
		$bodies = $document->getElementsByTagName('body');
		$body = $bodies->item(0);

		if ($body === null) {
			return '';
		}

		foreach (['script', 'style'] as $name) {
			$elements = iterator_to_array($body->getElementsByTagName($name));

			foreach ($elements as $element) {
				$element->parentNode->removeChild($element);
			}
		}

		return trim((string) $body->textContent);
	}
}
