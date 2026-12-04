<?php

namespace ZeeshanElahi\AiGuard\Listeners;

use Error;
use Exception;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Tools\ToolNameResolver;
use ReflectionProperty;
use ZeeshanElahi\AiGuard\Audit\AuditLogger;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Output\OutputScanner;
use ZeeshanElahi\AiGuard\Tools\Guarded;

/**
 * A call that resumes after a human approval runs the tool unwrapped, and the SDK puts its
 * error message into the stored history and the response. The event is dispatched before that
 * message is read, so secrets are removed from the exception here. Everything else about the
 * exception stays as it was.
 */
class RedactResumedFailures
{
	public function __construct(protected AuditLogger $audit) {}

	public function handle(ToolFailed $event): void
	{
		$context = app(GuardContext::class)->forInvocation($event->invocationId);

		if (! config('ai-guard.enabled', true) || $context === null || ! $context->resuming($event->invocationId)) {
			return;
		}

		// A wrapped tool logs and cleans its own failures.
		if ($event->tool instanceof Guarded) {
			return;
		}

		$exception = $event->exception;
		$message = $exception->getMessage();
		[$redacted] = (new OutputScanner)->redactSecrets($message);
		$name = ToolNameResolver::resolve($event->tool);
		$payload = ['arguments' => $event->arguments, 'invocation_id' => $event->invocationId, 'after_approval' => true];

		$this->audit->record('tool.failed', $context->agent(), null, $name, 'failed', null, $redacted, $payload);

		if ($redacted !== $message) {
			$baseClass = $exception instanceof Error ? Error::class : Exception::class;
			(new ReflectionProperty($baseClass, 'message'))->setValue($exception, $redacted);
		}
	}
}
