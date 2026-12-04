<?php

namespace ZeeshanElahi\AiGuard\Listeners;

use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use ZeeshanElahi\AiGuard\AgentMiddleware;
use ZeeshanElahi\AiGuard\Audit\AuditLogger;
use ZeeshanElahi\AiGuard\Exceptions\ToolCallBlocked;
use ZeeshanElahi\AiGuard\GuardContext;
use Throwable;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Policy\PolicyDecision;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;
use ZeeshanElahi\AiGuard\Tools\Guarded;

/**
 * Checks a tool call that resumes after a human approval. The SDK runs approved calls before
 * the first step, outside the guard middleware, so without this check an approved call would
 * run with no policy at all. The policy runs on the arguments actually being run, so arguments
 * a reviewer edited are checked like any others.
 *
 * Acts only on runs that TrackResumedRuns marked as resuming: the SDK turns an exception thrown
 * here into a failed tool result on the resume path, but on a normal step it would end the run.
 */
class GuardResumedToolCalls
{
	public function __construct(protected AuditLogger $audit) {}

	public function handle(InvokingTool $event): void
	{
		$sharedContext = app(GuardContext::class);
		$context = $sharedContext->forInvocation($event->invocationId);
		$tool = $event->tool;

		if (! config('ai-guard.enabled', true) || $context === null || ! $context->resuming($event->invocationId)) {
			return;
		}

		// An earlier approved call may have prompted another agent.
		$sharedContext->activate($context);

		// Calls in later steps of the same run are wrapped by the middleware and checked there.
		if ($tool instanceof Guarded) {
			return;
		}

		$guards = AgentMiddleware::of($event->agent, GuardTools::class);

		if ($guards === []) {
			return;
		}

		$isDelegated = $sharedContext->isDelegated($event->invocationId);

		foreach ($guards as $guard) {
			$guard->applyUserMessage($context, $isDelegated);
		}

		$name = ToolNameResolver::resolve($tool);
		$policy = GuardTools::resolvePolicy($guards, $tool);
		$payload = [
			'arguments' => $event->arguments,
			'invocation_id' => $event->invocationId,
			'after_approval' => true,
		];

		if ($policy !== null) {
			try {
				$request = new Request($event->arguments);
				$declaredArguments = ToolPolicy::declaredArguments($tool);
				$declaredKeys = ToolPolicy::declaredKeys($tool);
				$decision = $policy->evaluate($request, $context, $name, $declaredArguments, $declaredKeys);
			} catch (Throwable $exception) {
				report($exception);

				$decision = PolicyDecision::block('policy_error', 'The policy for this tool could not be checked.');
			}

			if (! $decision->allowed) {
				$reason = (string) $decision->reason;

				$this->block($context, $name, $decision->rule, $reason, $payload);
			}

			$hasReturnFields = ($policy->returnFields() !== null) ? true : false;
			$allowsUntrimmed = (config('ai-guard.approvals.untrimmed_results', 'block') === 'allow') ? true : false;

			if ($hasReturnFields && ! $allowsUntrimmed) {
				$reason = 'This tool may only return some of its fields, and after a human approval its full result would be stored.';

				$this->block($context, $name, 'return_fields_on_resume', $reason, $payload);
			}

			if ($hasReturnFields) {
				$payload['warning'] = 'The model reads only the allowed fields, but the full result is stored and returned to the app, because the call resumed after a human approval.';
			}
		}

		$context->recordCall($name);

		$this->audit->record('tool.allowed', $context->agent(), null, $name, 'allowed', null, null, $payload);
	}

	/**
	 * @param  array<string, mixed>  $payload
	 */
	protected function block(GuardContext $context, string $name, ?string $rule, string $reason, array $payload): never
	{
		$this->audit->record('tool.blocked', $context->agent(), null, $name, 'blocked', $rule, $reason, $payload);

		$blockedTemplate = (string) config('ai-guard.blocked_message');
		$blockedMessage = str_replace(':reason', $reason, $blockedTemplate);
		app(GuardContext::class)->rememberOwnMessage($blockedMessage);

		throw new ToolCallBlocked($blockedMessage, $rule);
	}
}
