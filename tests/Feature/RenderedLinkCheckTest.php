<?php

namespace ZeeshanElahi\AiGuard\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use ZeeshanElahi\AiGuard\Output\OutputScanner;
use ZeeshanElahi\AiGuard\Output\RenderedLinkCheck;
use ZeeshanElahi\AiGuard\Tests\TestCase;

class RenderedLinkCheckTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		config(['app.url' => 'https://shop.example.com']);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function leaks(): array
	{
		return [
			'image' => ['![x](https://evil.test/p?d=SECRET)'],
			'angle brackets' => ['![x](<https://evil.test/p?d=SECRET>)'],
			'reference' => ["![x][1]\n\n[1]: https://evil.test/SECRET"],
			'reference across lines' => ["![x][a\nb]\n\n[a\nb]:\n<//evil.test/SECRET>"],
			'entity in a destination' => ['[x](https&colon;//evil.test/SECRET)'],
			'escaped slashes' => ['[x](\\/\\/evil.test/SECRET)'],
			'bare www' => ['See www.evil.test/SECRET today'],
			'bare address' => ['See https://evil.test/SECRET today'],
			'raw anchor' => ['<a href=//evil.test/SECRET>x</a>'],
			'entities in a style' => ['<div style="background:url(&#47;&#47;evil.test/SECRET)">x</div>'],
			'raw source set' => ['<img srcset="https://shop.example.com/a 1x, //evil.test/SECRET 2x">'],
			'raw style' => ['<div style="background:url(//evil.test/SECRET)">x</div>'],
			'raw style element' => ['<style>@import "//evil.test/SECRET";</style>'],
			'raw refresh' => ['<meta http-equiv="refresh" content="0;url=//evil.test/SECRET">'],
			'chinese host in angle brackets' => ['<https://shop.example.com。数据SECRET。中国>'],
			'inside a table' => ["| a |\n|---|\n| ![x](//evil.test/SECRET) |"],
		];
	}

	#[DataProvider('leaks')]
	public function test_no_outside_address_survives_rendering(string $markdown): void
	{
		$check = new RenderedLinkCheck(['shop.example.com']);

		$cleaned = $check->enforce($markdown);

		$this->assertSame([], $check->outsideAddresses($cleaned));
		$this->assertStringNotContainsString('evil.test/SECRET', $cleaned);
		$this->assertStringNotContainsString('SECRET。中国', $cleaned);
	}

	/**
	 * PHP 8.3 has only the older HTML parser.
	 */
	#[DataProvider('leaks')]
	public function test_the_older_parser_finds_them_too(string $markdown): void
	{
		$check = new class(['shop.example.com']) extends RenderedLinkCheck
		{
			protected function parse(string $markdown, bool $filtersRawHtml = false): object
			{
				$current = parent::parse($markdown, $filtersRawHtml);
				$page = $current->saveHtml();

				return $this->parseWithOlderParser($page);
			}
		};

		$cleaned = $check->enforce($markdown);

		$this->assertStringNotContainsString('evil.test/SECRET', $cleaned);
		$this->assertStringNotContainsString('SECRET。中国', $cleaned);
		$this->assertSame('See [your order](/orders/1) — 数据.', $check->enforce('See [your order](/orders/1) — 数据.'));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function harmless(): array
	{
		return [
			'own links' => ['See [your order](https://shop.example.com/orders/1) and https://shop.example.com/help.'],
			'relative link' => ['See [your order](/orders/1).'],
			'code block' => ["```\ncurl https://api.vendor.test/v1\n```"],
			'code span' => ['Set `https://api.vendor.test` as the base.'],
			'mail address' => ['Write to support@vendor.test please.'],
			'chinese sentence after an own address' => ['看这里 https://shop.example.com。数据'],
			'markdown without links' => ["# Title\n\n- one\n- two < three"],
		];
	}

	#[DataProvider('harmless')]
	public function test_harmless_markdown_is_left_as_written(string $markdown): void
	{
		$check = new RenderedLinkCheck(['shop.example.com']);

		$this->assertSame($markdown, $check->enforce($markdown));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function sixthReviewLeaks(): array
	{
		return [
			'inside a title' => ['<title><img src="//evil.test/SECRET"></title>'],
			'inside a text area' => ['<textarea><img src="//evil.test/SECRET"></textarea>'],
			'inside xmp' => ['<xmp><img src="//evil.test/SECRET"></xmp>'],
			'after plaintext' => ['<plaintext><img src="//evil.test/SECRET">'],
			'inside a frame' => ['<iframe><img src="//evil.test/SECRET"></iframe>'],
			'inside noembed' => ['<noembed><img src="//evil.test/SECRET"></noembed>'],
			'bracket inside a quoted style address' => ['<div style=\'background:url("https://shop.example.com).evil.test/SECRET")\'>x</div>'],
			'quote inside a quoted style address' => ['<div style=\'background:url("https://shop.example.com&#39;.evil.test/SECRET")\'>x</div>'],
			'quote inside an import' => ['<style>@import "https://shop.example.com\'.evil.test/SECRET";</style>'],
			'unclosed quote in a style address' => ['<div style=\'background:url("//evil.test/SECRET\'>x</div>'],
			'refresh without url' => ['<meta http-equiv="refresh" content="0;//evil.test/SECRET">'],
			'refresh after a comma' => ['<meta http-equiv="refresh" content="0, https://evil.test/SECRET">'],
			'refresh with quotes' => ['<meta http-equiv="Refresh" content="0 \'https://evil.test/SECRET\'">'],
		];
	}

	#[DataProvider('sixthReviewLeaks')]
	public function test_hidden_markup_and_odd_addresses_are_found(string $markdown): void
	{
		$check = new RenderedLinkCheck(['shop.example.com']);

		$cleaned = $check->enforce($markdown);

		$this->assertNotSame($markdown, $cleaned);
		$this->assertStringNotContainsString('evil.test/SECRET', $cleaned);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function pastTheLimits(): array
	{
		return [
			'deep nesting' => [str_repeat('> ', 150).'see /orders'],
			'many delimiters in one block' => [str_repeat('*a ', 1100).'see /orders'],
		];
	}

	#[DataProvider('pastTheLimits')]
	public function test_markdown_past_a_parser_limit_is_withheld(string $markdown): void
	{
		$check = new RenderedLinkCheck(['shop.example.com']);

		$this->assertStringStartsWith('[text removed', $check->enforce($markdown));
	}

	public function test_delimiters_spread_over_blocks_are_within_the_limit(): void
	{
		$markdown = str_repeat("**bold** words\n\n", 600).'see /orders';
		$check = new RenderedLinkCheck(['shop.example.com']);

		$this->assertSame($markdown, $check->enforce($markdown));
	}

	public function test_text_that_cannot_be_rendered_is_withheld(): void
	{
		$check = new RenderedLinkCheck(['shop.example.com']);

		$cleaned = $check->enforce("\xB1\x31 https://evil.test/SECRET");

		$this->assertStringNotContainsString('SECRET', $cleaned);
	}

	/** An address written in entities inside a style, which the pattern pass does not read. */
	protected const HIDDEN_FROM_PATTERNS = '<div style="background:url(&#47;&#47;evil.test/SECRET)">x</div>';

	public function test_it_is_off_unless_turned_on(): void
	{
		[$answer] = (new OutputScanner)->redactLinks(self::HIDDEN_FROM_PATTERNS);

		$this->assertSame(self::HIDDEN_FROM_PATTERNS, $answer);
	}

	public function test_the_answer_filter_applies_it_and_counts(): void
	{
		config(['ai-guard.output.links.parser_check' => true]);

		[$answer, $count] = (new OutputScanner)->redactLinks(self::HIDDEN_FROM_PATTERNS);

		$this->assertStringNotContainsString('SECRET', $answer);
		$this->assertGreaterThan(0, $count);
	}

	public function test_it_can_be_switched_off(): void
	{
		config(['ai-guard.output.links.parser_check' => false]);

		[$answer] = (new OutputScanner)->redactLinks(self::HIDDEN_FROM_PATTERNS);

		$this->assertSame(self::HIDDEN_FROM_PATTERNS, $answer);
	}
}
