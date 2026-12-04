<?php

namespace ZeeshanElahi\AiGuard\Output;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Removes a link or image address that points outside the allowed domains, on top of the HTML
 * sanitizer's own address checks.
 */
class LinkAttributeSanitizer implements AttributeSanitizerInterface
{
	public function __construct(protected LinkPolicy $links) {}

	public function getSupportedElements(): ?array
	{
		return ['a', 'img'];
	}

	public function getSupportedAttributes(): ?array
	{
		return ['href', 'src'];
	}

	public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
	{
		return $this->links->isOutside($value) ? null : $value;
	}
}
