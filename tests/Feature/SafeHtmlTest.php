<?php

namespace ZeeshanElahi\AiGuard\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use ZeeshanElahi\AiGuard\Output\SafeHtml;
use ZeeshanElahi\AiGuard\Tests\TestCase;

class SafeHtmlTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		config(['app.url' => 'https://shop.example.com', 'ai-guard.output.links.allowed_domains' => ['docs.example.org']]);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function leaks(): array
	{
		return [
			'image' => ['<img src="https://evil.test/p?d=SECRET">'],
			'anchor' => ['<a href="https://evil.test/p?d=SECRET">x</a>'],
			'unquoted attribute' => ['<a/href=https://evil.test/SECRET>x</a>'],
			'no scheme' => ['<img src="//evil.test/SECRET">'],
			'three slashes' => ['<img src="///evil.test/SECRET">'],
			'backslashes' => ['<img src="\\\\evil.test\\SECRET">'],
			'scheme without slashes' => ['<a href="https:evil.test/SECRET">x</a>'],
			'tab inside the host' => ["<img src=\"https://shop.example.com\t.evil.test/SECRET\">"],
			'entities' => ['<img src="&#x68;ttps&colon;//evil.test/SECRET">'],
			'user info' => ['<a href="https://shop.example.com@evil.test/SECRET">x</a>'],
			'look-alike host' => ['<a href="https://shop.example.com.evil.test/SECRET">x</a>'],
			'ideographic stop' => ['<img src="https://shop.example.com。SECRET。中国">'],
			'encoded stop' => ['<img src="https://shop.example.com%E3%80%82SECRET.test">'],
			'another scheme' => ['<a href="ftp://evil.test/SECRET">x</a>'],
			'mail' => ['<a href="mailto:a@evil.test?body=SECRET">x</a>'],
			'script link' => ['<a href="javascript:fetch(\'SECRET\')">x</a>'],
			'inline data' => ['<img src="data:image/svg+xml,SECRET">'],
			'source set' => ['<img srcset="https://evil.test/SECRET 2x">'],
			'style attribute' => ['<p style="background:url(//evil.test/SECRET)">x</p>'],
			'style element' => ['<style>body{background:url(//evil.test/SECRET)}</style>'],
			'script element' => ['<script src="//evil.test/SECRET"></script>'],
			'frame' => ['<iframe src="//evil.test/SECRET"></iframe>'],
			'form' => ['<form action="//evil.test/SECRET"><button>Go</button></form>'],
			'refresh' => ['<meta http-equiv="refresh" content="0;url=//evil.test/SECRET">'],
			'vector image' => ['<svg><image href="//evil.test/SECRET"/></svg>'],
			'ping' => ['<a href="/orders" ping="//evil.test/SECRET">x</a>'],
		];
	}

	#[DataProvider('leaks')]
	public function test_the_address_is_removed(string $html): void
	{
		$cleaned = (new SafeHtml)->clean($html);

		$this->assertStringNotContainsString('SECRET', $cleaned);
		$this->assertStringNotContainsString('evil', $cleaned);
	}

	public function test_allowed_addresses_and_formatting_stay(): void
	{
		$html = '<h2>Order</h2><p><strong>Shipped</strong>: <a href="https://shop.example.com/orders/1">view</a>, '
			.'<a href="https://help.docs.example.org/a">help</a>, <a href="/account">account</a></p>'
			.'<ul><li><img src="https://shop.example.com/box.png" alt="box"></li></ul>'
			.'<table><tbody><tr><td>1</td></tr></tbody></table>';

		$cleaned = (new SafeHtml)->clean($html);

		$this->assertStringContainsString('href="https://shop.example.com/orders/1"', $cleaned);
		$this->assertStringContainsString('href="https://help.docs.example.org/a"', $cleaned);
		$this->assertStringContainsString('href="/account"', $cleaned);
		$this->assertStringContainsString('src="https://shop.example.com/box.png"', $cleaned);
		$this->assertStringContainsString('<h2>Order</h2>', $cleaned);
		$this->assertStringContainsString('<td>1</td>', $cleaned);
	}

	#[DataProvider('leaks')]
	public function test_html_inside_a_markdown_answer_is_only_text(string $html): void
	{
		$markdown = "Here it is:\n\n".$html;

		$rendered = (new SafeHtml)->markdown($markdown);

		$this->assertDoesNotMatchRegularExpression('~<(?!/?(?:p|a)\b)~i', $rendered);
		$this->assertDoesNotMatchRegularExpression('~<a\b[^>]*(?:evil|SECRET)~i', $rendered);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function markdownLeaks(): array
	{
		return [
			'image' => ['![x](https://evil.test/SECRET)'],
			'link' => ['[x](https://evil.test/SECRET)'],
			'reference link' => ["[x][r]\n\n[r]: https://evil.test/SECRET"],
			'angle link' => ['<https://evil.test/SECRET>'],
			'bare address' => ['see https://evil.test/SECRET now'],
			'bare www' => ['see www.evil.test/SECRET now'],
			'script link' => ['[x](javascript:fetch(1)//SECRET)'],
			'inline data' => ['![x](data:image/svg+xml,SECRET)'],
		];
	}

	#[DataProvider('markdownLeaks')]
	public function test_a_markdown_address_never_becomes_a_link_or_image(string $markdown): void
	{
		$rendered = (new SafeHtml)->markdown($markdown);

		$this->assertDoesNotMatchRegularExpression('~(?:href|src)="[^"]*SECRET~i', $rendered);
	}

	public function test_markdown_formatting_and_allowed_addresses_stay(): void
	{
		$markdown = "## Order\n\n**Shipped**: [view](https://shop.example.com/orders/1)\n\n| a |\n|---|\n| 1 |";

		$rendered = (new SafeHtml)->markdown($markdown);

		$this->assertStringContainsString('<h2>Order</h2>', $rendered);
		$this->assertStringContainsString('<strong>Shipped</strong>', $rendered);
		$this->assertStringContainsString('href="https://shop.example.com/orders/1"', $rendered);
		$this->assertStringContainsString('<td>1</td>', $rendered);
	}

	public function test_text_after_an_element_name_in_a_markdown_answer_is_kept(): void
	{
		$rendered = (new SafeHtml)->markdown('Use <template> and <object> tags, then reload. `<template>` too, the end');

		$this->assertStringContainsString('&lt;template&gt;', $rendered);
		$this->assertStringContainsString('&lt;object&gt;', $rendered);
		$this->assertStringContainsString('then reload', $rendered);
		$this->assertStringContainsString('the end', $rendered);
	}

	public function test_long_html_is_not_cut_short(): void
	{
		$html = '<p>'.str_repeat('word ', 20000).'the end</p>';

		$this->assertStringContainsString('the end', (new SafeHtml)->clean($html));
	}

	public function test_with_no_allowed_domain_every_absolute_address_goes(): void
	{
		config(['app.url' => '', 'ai-guard.output.links.allowed_domains' => []]);

		$cleaned = (new SafeHtml)->clean('<a href="https://shop.example.com/SECRET">x</a>');

		$this->assertStringNotContainsString('SECRET', $cleaned);
	}

	public function test_hosts_can_be_given_for_one_call(): void
	{
		$cleaned = (new SafeHtml(['partner.test']))->clean('<a href="https://partner.test/a">x</a><a href="https://shop.example.com/b">y</a>');

		$this->assertStringContainsString('https://partner.test/a', $cleaned);
		$this->assertStringNotContainsString('shop.example.com', $cleaned);
	}
}
