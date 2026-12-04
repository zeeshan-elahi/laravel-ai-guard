<?php

namespace ZeeshanElahi\AiGuard\Middleware;

use Closure;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Tools\AgentTool;
use ZeeshanElahi\AiGuard\Audit\AuditLogger;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Output\HeldStream;
use ZeeshanElahi\AiGuard\Output\OutputScanner;
use ZeeshanElahi\AiGuard\Tools\Guarded;
use ZeeshanElahi\AiGuard\Tools\StrictWholeAgentTool;
use ZeeshanElahi\AiGuard\Tools\WholeAgentTool;

/**
 * Agent middleware: checks each model response before the app uses it. A copy of the
 * instructions replaces the whole answer; secrets, protected terms, other users' identifiers and
 * links outside the allowed domains are removed;
 * tool-call arguments are cleaned before any tool runs.
 *
 *     public function middleware(): array
 *     {
 *         return [
 *             new GuardOutput(identifiers: [
 *                 '/ORD-\d{5}/' => fn () => auth()->user()->orders()->pluck('number')->all(),
 *             ]),
 *         ];
 *     }
 *
 * With stream(), text already sent to the client cannot be taken back, unless holding is on:
 * then each step's text is sent once it has been checked. Without it, only the final stored
 * answer and tool-call arguments are still checked.
 */
class GuardOutput
{
	/**
	 * @param  array<string, Closure|array<int, string>|null>  $identifiers  regex => values the current user may see
	 * @param  array<int, string>  $protectedTerms  exact phrases that must never appear in an answer
	 * @param  bool|null  $holdStream  send streamed text only after it is checked; null follows the config
	 */
	public function __construct(
		protected array $identifiers = [],
		protected ?string $agent = null,
		protected array $protectedTerms = [],
		protected ?bool $holdStream = null,
	) {}

	public function handle(PendingStep $step, Closure $next): mixed
	{
		$context = app(GuardContext::class);
		$context->sync($step, $this->agent);
		$context = $context->pinned();
		$isOn = (config('ai-guard.enabled', true) && config('ai-guard.output.enabled', true)) ? true : false;
		$holds = $isOn && $this->holdsStream();

		if ($holds) {
			$context->holdStream();
			$wholeTools = array_map(fn ($tool) => $this->withoutStreaming($tool), $step->tools);
			$step = $step->withTools($wholeTools);
		}

		$result = $next($step);

		if (! $isOn) {
			return $result;
		}

		$check = fn (StepResponse $response) => $this->check($response, $step->instructions, $context);

		if ($result instanceof StepResponse) {
			$check($result);
		} elseif ($result instanceof StepResult && $result->streamed()) {
			return $this->checkStream($result, $check, $holds, $step->instructions, $context);
		} elseif ($result instanceof StepResult) {
			$result->then($check);
		}

		return $result;
	}

	/**
	 * A sub-agent's text is streamed to the client from outside the step, so a held run hands
	 * off without streaming. A hand-off the tool guard wraps already knows to do this.
	 */
	protected function withoutStreaming(mixed $tool): mixed
	{
		if ($tool instanceof ToolSearch) {
			$deferredTools = array_map(fn ($deferred) => $this->withoutStreaming($deferred), $tool->tools);

			return $tool->withTools($deferredTools);
		}

		if (! $tool instanceof AgentTool || $tool instanceof Guarded || $tool instanceof WholeAgentTool) {
			return $tool;
		}

		return Strict::isAppliedTo($tool) ? new StrictWholeAgentTool($tool) : new WholeAgentTool($tool);
	}

	protected function holdsStream(): bool
	{
		$isSetToHold = (config('ai-guard.output.stream', 'pass') === 'hold') ? true : false;

		return $this->holdStream ?? $isSetToHold;
	}

	/**
	 * Check a streamed step. The SDK fills the response's reasoning from the streamed pieces
	 * only after the step, so it is filled and checked here. When holding, nothing but the
	 * start of the step is sent until the response has been checked.
	 *
	 * @param  Closure(StepResponse): void  $check
	 */
	protected function checkStream(StepResult $result, Closure $check, bool $holds, ?string $instructions, GuardContext $context): StepResult
	{
		$source = function () use ($result, $check, $holds, $instructions, $context) {
			$held = [];
			$reasoningDeltas = [];

			foreach ($result as $event) {
				if ($event instanceof ReasoningDelta) {
					$reasoningDeltas[] = $event;
				}

				if ($holds && ! $event instanceof StreamStart) {
					$held[] = $event;

					continue;
				}

				yield $event;
			}

			$response = $result->response();

			if ($response !== null) {
				if ($response->reasoning === '') {
					$response->reasoning = ReasoningDelta::combine($reasoningDeltas);
				}

				$check($response);
			}

			if ($holds) {
				$scanner = new OutputScanner($this->identifiers, $this->protectedTerms);
				$cleanLinks = fn (string $value) => $scanner->redactLinks($value);
				$marker = (string) config('ai-guard.output.redaction', '[redacted]');
				$cleanData = function (array $data) use ($scanner, $instructions, $context, $cleanLinks, $marker) {
					$rules = [];

					return $this->cleanValues($data, $scanner, $instructions, $context, $cleanLinks, $marker, $rules);
				};

				foreach ((new HeldStream($cleanData))->release($held, $response) as $event) {
					yield $event;
				}
			}

			return $response;
		};

		$generator = $source();

		return new StepResult($generator, $result->step, $result->context, $result->startedAt);
	}

	protected function check(StepResponse $response, ?string $instructions, GuardContext $context): void
	{
		$scanner = new OutputScanner($this->identifiers, $this->protectedTerms);
		$audit = app(AuditLogger::class);

		if ($response->text !== '') {
			if ($scanner->leaksInstructions($response->text, $instructions)) {
				$response->text = (string) config('ai-guard.output.leak_message');
				$audit->record('output.blocked', $context->agent(), null, null, 'blocked', 'instructions_leak', 'The answer repeated the agent instructions.');
			} else {
				[$response->text, $secrets] = $scanner->redactSecrets($response->text);
				[$response->text, $foreign] = $scanner->redactForeignIdentifiers($response->text, $context);
				[$response->text, $terms] = $scanner->redactProtectedTerms($response->text, $instructions);
				[$response->text, $links] = $scanner->redactLinks($response->text);

				foreach ($secrets as $rule) {
					$audit->record('output.redacted', $context->agent(), null, null, 'redacted', "secret:{$rule}", 'A secret was removed from the answer.');
				}

				if ($foreign > 0) {
					$audit->record('output.redacted', $context->agent(), null, null, 'redacted', 'foreign_identifier', "{$foreign} identifier(s) not belonging to the user were removed.", ['count' => $foreign]);
				}

				if ($terms > 0) {
					$audit->record('output.redacted', $context->agent(), null, null, 'redacted', 'protected_term', "{$terms} protected term(s) were removed.", ['count' => $terms]);
				}

				if ($links > 0) {
					$audit->record('output.redacted', $context->agent(), null, null, 'redacted', 'external_link', "{$links} link(s) outside the allowed domains were removed.", ['count' => $links]);
				}
			}
		}

		if ($response->structured !== null) {
			$rules = [];
			$leakMessage = (string) config('ai-guard.output.leak_message');
			$cleanLinks = fn (string $value) => $scanner->redactLinks($value);
			$response->structured = $this->cleanValues($response->structured, $scanner, $instructions, $context, $cleanLinks, $leakMessage, $rules);

			foreach (array_unique($rules) as $rule) {
				$audit->record('output.redacted', $context->agent(), null, null, 'redacted', $rule, 'Removed from the structured answer.');
			}
		}

		if ($response->reasoning !== '') {
			$response->reasoning = $this->cleanReasoning($response->reasoning, $scanner, $instructions, $context);
		}

		foreach ($response->toolCalls as $toolCall) {
			$rules = [];
			$userMessage = $context->userMessage();
			$cleanLinks = fn (string $value) => $scanner->redactArgumentLinks($value, $userMessage);
			$marker = (string) config('ai-guard.output.redaction', '[redacted]');
			$toolCall->arguments = $this->cleanValues($toolCall->arguments, $scanner, $instructions, $context, $cleanLinks, $marker, $rules);

			foreach (array_unique($rules) as $rule) {
				$audit->record('output.redacted', $context->agent(), null, $toolCall->name, 'redacted', $rule, 'Removed from tool-call arguments before the tool ran.');
			}
		}
	}

	/**
	 * Model reasoning is stored and often shown, and tends to quote the instructions.
	 */
	protected function cleanReasoning(string $reasoning, OutputScanner $scanner, ?string $instructions, GuardContext $context): string
	{
		$marker = (string) config('ai-guard.output.redaction', '[redacted]');

		if ($scanner->leaksInstructions($reasoning, $instructions)) {
			app(AuditLogger::class)->record('output.redacted', $context->agent(), null, null, 'redacted', 'instructions_leak', 'The reasoning repeated the agent instructions.');

			return $marker;
		}

		[$cleaned, $secrets] = $scanner->redactSecrets($reasoning);
		[$cleaned, $foreign] = $scanner->redactForeignIdentifiers($cleaned, $context);
		[$cleaned, $terms] = $scanner->redactProtectedTerms($cleaned, $instructions);
		[$cleaned, $links] = $scanner->redactLinks($cleaned);

		if ($secrets !== [] || $foreign + $terms + $links > 0) {
			app(AuditLogger::class)->record('output.redacted', $context->agent(), null, null, 'redacted', 'reasoning', 'Content was removed from the reasoning.');
		}

		// An empty value would be filled again from the unchecked pieces of the stream.
		return trim($cleaned) === '' ? $marker : $cleaned;
	}

	/**
	 * Clean every value in a set of tool arguments or a structured answer.
	 *
	 * @param  array<mixed>  $arguments
	 * @param  Closure(string): array{string, int}  $cleanLinks
	 * @param  string  $leakReplacement  what stands in for a value that repeats the instructions
	 * @param  array<int, string>  $rules
	 * @return array<mixed>
	 */
	protected function cleanValues(
		array $arguments,
		OutputScanner $scanner,
		?string $instructions,
		GuardContext $context,
		Closure $cleanLinks,
		string $leakReplacement,
		array &$rules,
	): array {
		foreach ($arguments as $key => $value) {
			if (is_int($value) || is_float($value)) {
				[$cleaned, $foreign] = $scanner->redactForeignIdentifiers((string) $value, $context);

				if ($foreign > 0) {
					$arguments[$key] = $cleaned;
					$rules[] = 'foreign_identifier';
				}
			} elseif (is_array($value)) {
				$arguments[$key] = $this->cleanValues($value, $scanner, $instructions, $context, $cleanLinks, $leakReplacement, $rules);
			} elseif (is_string($value)) {
				if ($scanner->leaksInstructions($value, $instructions)) {
					$arguments[$key] = $leakReplacement;
					$rules[] = 'instructions_leak';

					continue;
				}

				[$arguments[$key], $secrets] = $scanner->redactSecrets($value);

				foreach ($secrets as $rule) {
					$rules[] = "secret:{$rule}";
				}

				[$arguments[$key], $foreign] = $scanner->redactForeignIdentifiers($arguments[$key], $context);

				if ($foreign > 0) {
					$rules[] = 'foreign_identifier';
				}

				[$arguments[$key], $terms] = $scanner->redactProtectedTerms($arguments[$key], $instructions);

				if ($terms > 0) {
					$rules[] = 'protected_term';
				}

				// Links are checked last: a replacement made earlier can turn text into a link.
				[$arguments[$key], $links] = $cleanLinks($arguments[$key]);

				if ($links > 0) {
					$rules[] = 'external_link';
				}
			}
		}

		return $arguments;
	}
}
