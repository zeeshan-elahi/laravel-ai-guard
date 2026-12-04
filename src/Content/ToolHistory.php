<?php

namespace ZeeshanElahi\AiGuard\Content;

use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\ToolNameResolver;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Output\OutputScanner;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * Prepares the tool results in the history before the model reads them. A call that resumed
 * after a human approval ran outside the guard, as did anything stored before the guard was
 * added, so its result is trimmed, cleared of secrets and marked here. The stored history is
 * not changed.
 */
class ToolHistory
{
	protected const FAILURE_PREFIX = 'The tool call failed: ';

	public function __construct(
		protected GuardTools $guard,
		protected GuardContext $context,
	) {}

	/**
	 * @param  array<int, mixed>  $messages
	 * @param  array<string, \Laravel\Ai\Contracts\Tool>  $tools  keyed by the name the model sees
	 * @return array<int, mixed>
	 */
	public function clean(array $messages, array $tools): array
	{
		foreach ($messages as $index => $message) {
			if (! $message instanceof ToolResultMessage) {
				continue;
			}

			$results = $message->toolResults->all();
			$cleaned = array_map(fn (ToolResult $result) => $this->cleanResult($result, $tools), $results);

			if ($cleaned !== $results) {
				$collection = collect($cleaned);
				$messages[$index] = new ToolResultMessage($collection);
			}
		}

		return $messages;
	}

	/**
	 * @param  array<string, \Laravel\Ai\Contracts\Tool>  $tools
	 */
	protected function cleanResult(ToolResult $result, array $tools): ToolResult
	{
		$tool = $tools[$result->name] ?? null;
		$loaderName = ToolNameResolver::resolve(new LoadSkill);

		// A rejection is written by the app, and a loaded skill is the app's own instructions.
		if ($result->denied || $result->name === $loaderName) {
			return $result;
		}

		$text = $result->text();
		$hasPrefix = ($result->failed && str_starts_with($text, self::FAILURE_PREFIX)) ? true : false;
		$prefix = $hasPrefix ? self::FAILURE_PREFIX : '';
		$body = substr($text, strlen($prefix));
		$inner = UntrustedContent::unwrap($body);
		$content = $inner ?? $body;
		$withheldMessage = (string) config('ai-guard.withheld_message');
		$isOwnText = (app(GuardContext::class)->isOwnMessage($content) || $content === $withheldMessage) ? true : false;

		if ($isOwnText) {
			return $result;
		}

		// A tool no longer offered can still be matched by the name in its policy.
		$policy = $tool !== null
			? GuardTools::resolvePolicy([$this->guard], $tool)
			: $this->guard->policyForName($result->name);
		$isMarked = ($inner !== null) ? true : false;
		$marksResults = (bool) config('ai-guard.untrusted.enabled', true);
		// A guarded call's result carries the mark, so one without it ran outside the guard.
		$ranOutsideGuard = (
			$this->context->isResumedResult($text) ||
			($marksResults && ! $isMarked)
		);
		$replacement = $this->replacement($result, $policy, $content, $isMarked, $ranOutsideGuard);

		if ($replacement === null) {
			return $result;
		}

		return new ToolResult(
			$result->id,
			$result->name,
			$result->arguments,
			$prefix.$replacement,
			$result->resultId,
			denied: $result->denied,
			failed: $result->failed,
		);
	}

	/**
	 * What the model should read instead, or null when the result is already as it should be.
	 */
	protected function replacement(ToolResult $result, ?ToolPolicy $policy, string $content, bool $isMarked, bool $ranOutsideGuard): ?string
	{
		$fields = $policy?->returnFields();
		$isChanged = false;

		if ($fields !== null) {
			$filtered = $result->failed ? null : (new FieldFilter)->filter($content, $fields);

			if ($filtered === null || ! $filtered->structured) {
				return (string) config('ai-guard.withheld_message');
			}

			if ($filtered->removed !== []) {
				$content = (string) $filtered->content;
				$isChanged = true;
			}
		}

		if ($result->failed || $ranOutsideGuard) {
			[$redacted] = (new OutputScanner)->redactSecrets($content);

			if ($redacted !== $content) {
				$content = $redacted;
				$isChanged = true;
			}
		}

		if ($isMarked && ! $isChanged) {
			return null;
		}

		if (! config('ai-guard.untrusted.enabled', true)) {
			return $isChanged ? $content : null;
		}

		$boundary = $this->context->boundary();

		return UntrustedContent::wrap($content, $result->name, $boundary);
	}
}
