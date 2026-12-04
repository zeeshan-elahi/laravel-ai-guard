<?php

namespace ZeeshanElahi\AiGuard\Tests\Feature;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ZeeshanElahi\AiGuard\Output\OutputScanner;
use ZeeshanElahi\AiGuard\Output\RenderedLinkCheck;
use ZeeshanElahi\AiGuard\Output\SafeHtml;
use ZeeshanElahi\AiGuard\Tests\TestCase;

class FifthReviewTest extends TestCase
{
	/** Makes the rendered check fire, in a way the pattern pass does not see. */
	protected const TRIGGER = '<div style="background:url(&#47;&#47;evil.test/a)"></div>';

	protected function setUp(): void
	{
		parent::setUp();

		config(['app.url' => 'https://shop.example.com']);
		config(['ai-guard.output.links.parser_check' => true]);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function inertText(): array
	{
		return [
			'escaped tag' => ['&lt;img src=x onerror=alert(1)&gt;'],
			'tag in a code span' => ['`<img src=x onerror=alert(1)>`'],
			'tag in a code block' => ["```\n<script>alert(1)</script>\n```"],
			'script link in a code span' => ['`[x](javascript:alert(1))`'],
			'script autolink in a code span' => ['`<javascript:alert(1)>`'],
			'script reference in a code block' => ["```\n[x]: javascript:alert(1)\n```\n\n[x]"],
			'twice escaped tag' => ['&amp;lt;img src=x onerror=alert(1)&amp;gt;'],
		];
	}

	#[DataProvider('inertText')]
	public function test_the_fallback_never_makes_text_live(string $text): void
	{
		[$answer] = (new OutputScanner)->redactLinks(self::TRIGGER."\n\n".$text);

		$rendered = Str::markdown($answer);

		foreach ([$answer, $rendered] as $shown) {
			$this->assertDoesNotMatchRegularExpression('~<(?:img|script|a\s)~i', $shown);
			$this->assertDoesNotMatchRegularExpression('~href="javascript~i', $shown);
		}
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function prose(): array
	{
		return [
			'placeholder' => ['Run git checkout <branch> and push.', 'and push.'],
			'generic type' => ['List<String> returns the ids.', 'returns the ids.'],
			'superscript' => ['10<sup>6</sup> rows', '<sup>6</sup> rows'],
			'keyboard' => ['Press <kbd>Enter</kbd> now', '<kbd>Enter</kbd> now'],
			'unknown wrapper' => ['<section>kept words</section>', 'kept words'],
		];
	}

	#[DataProvider('prose')]
	public function test_the_cleaner_keeps_ordinary_prose(string $markdown, string $expected): void
	{
		$cleaned = (new SafeHtml)->clean(Str::markdown($markdown));

		$this->assertStringContainsString($expected, $cleaned);
	}

	public function test_the_cleaner_still_drops_code_that_runs(): void
	{
		$html = '<p>a</p><script>one()</script><style>two{}</style><template><p>three</p></template>'
			.'<iframe>four</iframe><object>five</object><svg><text>six</text></svg><math><mi>seven</mi></math>';

		$cleaned = (new SafeHtml)->clean($html);

		$this->assertSame('<p>a</p>', trim($cleaned));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unreadable(): array
	{
		return [
			'style escapes' => ['<div style="background:url(\\2f\\2f evil.test/SECRET)">x</div>'],
			'image set' => ['<div style="background:image-set(&quot;&#47;&#47;evil.test/SECRET&quot; 1x)">x</div>'],
			'framed document' => ['<iframe srcdoc="&amp;lt;img src=&amp;#47;&amp;#47;evil.test/SECRET&amp;gt;"></iframe>'],
			'named entities' => ['<div style="background:url(&sol;&sol;evil.test/SECRET)">x</div>'],
			'named entities in a link' => ['<a href="&sol;&sol;evil.test/SECRET">x</a>'],
		];
	}

	#[DataProvider('unreadable')]
	public function test_what_cannot_be_read_is_not_passed(string $markdown): void
	{
		$cleaned = (new RenderedLinkCheck(['shop.example.com']))->enforce($markdown);

		$this->assertStringNotContainsString('evil', $cleaned);
	}

	#[DataProvider('unreadable')]
	public function test_the_older_parser_does_not_pass_it_either(string $markdown): void
	{
		$check = new class(['shop.example.com']) extends RenderedLinkCheck
		{
			protected function parse(string $markdown, bool $filtersRawHtml = false): object
			{
				$page = $this->toPage($markdown, $filtersRawHtml);

				return $this->parseWithOlderParser($page);
			}
		};

		$this->assertStringNotContainsString('evil', $check->enforce($markdown));
	}

	public function test_an_international_own_domain_keeps_its_links(): void
	{
		config(['app.url' => 'https://münchen.example']);
		$markdown = '[order](https://münchen.example/1)';

		[$answer] = (new OutputScanner)->redactLinks($markdown);
		$html = Str::markdown($answer);
		$cleaned = (new SafeHtml)->clean($html);

		$this->assertSame($markdown, $answer);
		$this->assertStringContainsString('>order</a>', $cleaned);
		$this->assertStringContainsString('href="https://m', $cleaned);
	}

	public function test_an_encoded_stop_is_still_outside(): void
	{
		$cleaned = (new SafeHtml)->clean('<a href="https://shop.example.com%E3%80%82SECRET.test">x</a>');

		$this->assertStringNotContainsString('SECRET', $cleaned);
	}

	public function test_deeply_nested_markdown_is_quick(): void
	{
		$check = new RenderedLinkCheck(['shop.example.com']);
		$started = microtime(true);

		$check->enforce(str_repeat('> ', 20000).'/');
		$check->enforce(str_repeat('*a ', 20000).'/');

		$this->assertLessThan(5.0, microtime(true) - $started);
	}

	public function test_deeply_nested_html_cannot_hide_an_address_from_the_older_parser(): void
	{
		$check = new class(['shop.example.com']) extends RenderedLinkCheck
		{
			protected function parse(string $markdown, bool $filtersRawHtml = false): object
			{
				$page = $this->toPage($markdown, $filtersRawHtml);

				return $this->parseWithOlderParser($page);
			}
		};

		$cleaned = $check->enforce(str_repeat('<div>', 3000).'<img src="&#47;&#47;evil.test/SECRET">');

		$this->assertStringNotContainsString('evil', $cleaned);
	}
}
