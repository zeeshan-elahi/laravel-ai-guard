<?php

namespace ZeeshanElahi\AiGuard\Listeners;

use Laravel\Ai\Events\ToolInvoked;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Tools\Guarded;

/**
 * A call that resumes after a human approval runs the tool unwrapped, so its result, which for a
 * validation error is the error text, is the one the SDK stores. The result is remembered here,
 * so secrets can be removed from it before the model reads it.
 */
class RememberResumedResults
{
	public function handle(ToolInvoked $event): void
	{
		$context = app(GuardContext::class)->forInvocation($event->invocationId);

		if (! config('ai-guard.enabled', true) || $context === null || ! $context->resuming($event->invocationId)) {
			return;
		}

		// A wrapped tool cleans its own results.
		if ($event->tool instanceof Guarded) {
			return;
		}

		$result = (string) $event->result;
		$context->rememberResumedResult($result);
	}
}
