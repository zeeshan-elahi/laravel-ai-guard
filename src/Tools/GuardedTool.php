<?php

namespace ZeeshanElahi\AiGuard\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Stringable;
use Throwable;
use ZeeshanElahi\AiGuard\Audit\AuditLogger;
use ZeeshanElahi\AiGuard\Content\FieldFilter;
use ZeeshanElahi\AiGuard\Content\UntrustedContent;
use ZeeshanElahi\AiGuard\Exceptions\GuardedToolFailure;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Output\OutputScanner;
use ZeeshanElahi\AiGuard\Policy\CombinedPolicy;
use ZeeshanElahi\AiGuard\Policy\MissingPolicy;
use ZeeshanElahi\AiGuard\Policy\PolicyDecision;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * Wraps a tool so its policy is checked in code before it runs. The model sees the same
 * name, description and schema as the original tool.
 */
class GuardedTool implements Guarded
{
	/** @var array<string, PolicyDecision> */
	protected array $blockedCalls = [];

	public function __construct(
		protected Tool $inner,
		protected ?ToolPolicy $policy,
		protected GuardContext $context,
		protected AuditLogger $audit,
	) {}

	public function name(): string
	{
		return ToolNameResolver::resolve($this->inner);
	}

	public function inner(): Tool
	{
		return $this->inner;
	}

	public function holdsStream(): bool
	{
		return $this->context->holdsStream();
	}

	public function restrictsFields(): bool
	{
		return $this->policy?->returnFields() !== null;
	}

	public function withAdditionalPolicies(array $policies): static
	{
		$isPlaceholder = ($this->policy === null || $this->policy instanceof MissingPolicy) ? true : false;
		$all = $isPlaceholder ? $policies : [$this->policy, ...$policies];
		$name = $this->name();

		$copy = clone $this;
		$copy->policy = count($all) === 1 ? $all[0] : new CombinedPolicy($name, $all);

		return $copy;
	}

	public function description(): Stringable|string
	{
		return $this->inner->description();
	}

	public function schema(JsonSchema $schema): array
	{
		return $this->inner->schema($schema);
	}

	public function handle(Request $request): Stringable|string
	{
		$refusal = $this->refusal($request);

		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$result = $this->inner->handle($request);
		} catch (ValidationException $exception) {
			// The SDK hands validation messages back to the model as the result, so it can retry.
			$messages = $exception->validator->errors()->all();
			$message = implode(' ', $messages) ?: $exception->getMessage();
			$name = $this->name();
			$payload = $this->payload($request);

			$this->audit->record('tool.failed', $this->context->agent(), null, $name, 'failed', 'validation', $message, $payload);

			if (! config('ai-guard.enabled', true)) {
				throw $exception;
			}

			return $this->safeText($message, $name);
		} catch (Throwable $exception) {
			throw $this->failure($request, $exception);
		}

		return $this->release($request, (string) $result);
	}

	/**
	 * Check a call before it runs. Returns what the model is told when the policy blocks it, or
	 * null when the call may run.
	 */
	public function refusal(Request $request): ?string
	{
		app(GuardContext::class)->activate($this->context);

		$name = $this->name();
		$payload = $this->payload($request);

		if (config('ai-guard.enabled', true) && $this->policy !== null) {
			// A call refused while the SDK asked about approval stays refused, whatever ran since.
			$callKey = $this->callKey($request);
			$decision = $this->blockedCalls[$callKey] ?? $this->decide($request);

			if (! $decision->allowed) {
				$this->audit->record('tool.blocked', $this->context->agent(), null, $name, 'blocked', $decision->rule, $decision->reason, $payload);

				$blockedMessage = str_replace(':reason', (string) $decision->reason, (string) config('ai-guard.blocked_message'));
				app(GuardContext::class)->rememberOwnMessage($blockedMessage);

				return $blockedMessage;
			}
		}

		$this->context->recordCall($name);

		return null;
	}

	/**
	 * Log a call whose tool threw, and return the exception to let through to the SDK.
	 */
	public function failure(Request $request, Throwable $exception): Throwable
	{
		$name = $this->name();
		$payload = $this->payload($request);

		$this->audit->record('tool.failed', $this->context->agent(), null, $name, 'failed', null, $exception->getMessage(), $payload);

		return $this->safeException($exception, $name);
	}

	/**
	 * Prepare a finished call's result for the model: fields trimmed, logged and marked.
	 */
	public function release(Request $request, string $result): string
	{
		$name = $this->name();
		$payload = $this->payload($request);
		$fields = $this->policy?->returnFields();

		if (config('ai-guard.enabled', true) && $fields !== null) {
			$filtered = (new FieldFilter)->filter($result, $fields);

			if (! $filtered->structured) {
				$this->audit->record('tool.withheld', $this->context->agent(), null, $name, 'withheld', 'return_fields', 'The result was not JSON, so its fields could not be checked.', $payload);

				return (string) config('ai-guard.withheld_message');
			}

			$result = (string) $filtered->content;
			$payload['removed_fields'] = $filtered->removed;
		}

		$this->audit->record('tool.allowed', $this->context->agent(), null, $name, 'allowed', null, null, $payload);

		return $this->markUntrusted($result, $name);
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function payload(Request $request): array
	{
		return ['arguments' => $request->all(), 'invocation_id' => $this->context->invocationId()];
	}

	protected function markUntrusted(string $content, string $name): string
	{
		// The SDK's skill loader returns instructions the app wrote for the model to follow.
		$isMarked = (
			config('ai-guard.enabled', true) &&
			config('ai-guard.untrusted.enabled', true) &&
			! $this->inner instanceof LoadSkill
		);

		return $isMarked ? UntrustedContent::wrap($content, $name, $this->context->boundary()) : $content;
	}

	/**
	 * Check the call against the policy. A rule that throws blocks the call, and its error stays
	 * out of the model's sight.
	 */
	protected function decide(Request $request): PolicyDecision
	{
		try {
			$name = $this->name();
			$declaredArguments = ToolPolicy::declaredArguments($this->inner);
			$declaredKeys = ToolPolicy::declaredKeys($this->inner);

			return $this->policy->evaluate($request, $this->context, $name, $declaredArguments, $declaredKeys);
		} catch (Throwable $exception) {
			report($exception);

			return PolicyDecision::block('policy_error', 'The policy for this tool could not be checked.');
		}
	}

	protected function callKey(Request $request): string
	{
		$identity = [$request->toolCallId(), $request->all()];

		return md5((string) json_encode($identity, JSON_PARTIAL_OUTPUT_ON_ERROR));
	}

	/**
	 * The exception to let through to the SDK, which sends its message to the model.
	 */
	protected function safeException(Throwable $exception, string $name): Throwable
	{
		if (! config('ai-guard.enabled', true)) {
			return $exception;
		}

		$originalMessage = $exception->getMessage();
		$safeMessage = $this->safeText($originalMessage, $name);

		return new GuardedToolFailure($safeMessage, $exception);
	}

	/**
	 * Error text the model may read: secrets removed and marked as untrusted, or nothing at all
	 * for a tool with a field list, because the fields in it can't be checked.
	 */
	protected function safeText(string $message, string $name): string
	{
		if ($this->policy?->returnFields() !== null) {
			return (string) config('ai-guard.withheld_message');
		}

		[$redacted] = (new OutputScanner)->redactSecrets($message);

		return $this->markUntrusted($redacted, $name);
	}
}
