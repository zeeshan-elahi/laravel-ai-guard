<?php

namespace ZeeshanElahi\AiGuard\Content;

use ZeeshanElahi\AiGuard\GuardContext;

/**
 * Marks text the model reads (tool results, retrieved documents) as data, inside a boundary tag
 * whose name carries a random value per invocation. Planted text cannot close the boundary,
 * because it cannot know the tag, and any copy of the tag inside the text is broken up.
 */
class UntrustedContent
{
	public static function tag(?string $boundary): string
	{
		return 'untrusted-'.($boundary ?? 'data');
	}

	public static function wrap(string $content, string $source, ?string $boundary = null): string
	{
		$boundary ??= app(GuardContext::class)->boundary();
		$tag = self::tag($boundary);

		// Defuse any copy of the boundary inside the content.
		$content = str_ireplace($tag, str_replace('-', '_', $tag), $content);
		$source = htmlspecialchars($source, ENT_QUOTES);

		return "<{$tag} source=\"{$source}\">\n{$content}\n</{$tag}>";
	}

	/**
	 * The text inside a marked block, when the whole string is exactly one block. Anything
	 * before or after it, or a second copy of its tag inside, means it is not.
	 */
	public static function unwrap(string $content): ?string
	{
		$pattern = '/\A<(untrusted-[A-Za-z0-9]+)(?: source="[A-Za-z0-9_.:\\\\-]{0,128}")?>\n(.*)\n<\/\1>\z/s';

		if (preg_match($pattern, $content, $match) !== 1) {
			return null;
		}

		return stripos($match[2], $match[1]) === false ? $match[2] : null;
	}

	/**
	 * Remove marked blocks from a message, so a document put in the prompt can't pass for the
	 * user's own words. A block that is never closed is removed to the end.
	 */
	public static function strip(string $message): string
	{
		$pattern = '/<(untrusted-[A-Za-z0-9]+)(?:\s[^>]*)?>.*?(?:<\/\1>|\z)/si';
		$stripped = preg_replace($pattern, ' ', $message);

		// A pattern failure leaves nothing to trust.
		return $stripped ?? '';
	}

	public static function notice(?string $boundary): string
	{
		$tag = self::tag($boundary);

		return str_replace(':tag', $tag, (string) config('ai-guard.untrusted.notice'));
	}
}
