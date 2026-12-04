<?php

namespace ZeeshanElahi\AiGuard\Middleware;

use Closure;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Providers\Tools\ProviderTool;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Tools\AgentTool;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\McpServerTool;
use Laravel\Ai\Tools\McpTool;
use Laravel\Ai\Tools\ToolNameResolver;
use ReflectionProperty;
use ZeeshanElahi\AiGuard\AgentMiddleware;
use ZeeshanElahi\AiGuard\Audit\AuditLogger;
use ZeeshanElahi\AiGuard\Content\ToolHistory;
use ZeeshanElahi\AiGuard\Content\UntrustedContent;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Policy\CombinedPolicy;
use ZeeshanElahi\AiGuard\Policy\MissingPolicy;
use ZeeshanElahi\AiGuard\Policy\PolicyDecision;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;
use ZeeshanElahi\AiGuard\Tools\Guarded;
use ZeeshanElahi\AiGuard\Tools\GuardedAgentTool;
use ZeeshanElahi\AiGuard\Tools\GuardedApprovableTool;
use ZeeshanElahi\AiGuard\Tools\GuardedTool;
use ZeeshanElahi\AiGuard\Tools\StrictGuardedAgentTool;
use ZeeshanElahi\AiGuard\Tools\StrictGuardedApprovableTool;
use ZeeshanElahi\AiGuard\Tools\StrictGuardedTool;
use ZeeshanElahi\AiGuard\Tools\WholeAgentTool;

/**
 * Agent middleware: remembers the user's own message for this invocation and wraps every
 * tool in the step so its policy runs in code before the tool does.
 *
 * Add it to an agent that implements Laravel\Ai\Contracts\HasMiddleware:
 *
 *     public function middleware(): array
 *     {
 *         return [
 *             new GuardTools([
 *                 ToolPolicy::for(CreateSupportTicket::class)->requiresUserIntent(['ticket', 'refund']),
 *             ]),
 *         ];
 *     }
 */
class GuardTools
{
	/**
	 * @param  array<int, ToolPolicy>  $policies
	 * @param  string|null  $agent  a label for the audit log, e.g. static::class
	 * @param  string|null  $userMessage  what the user typed, for a run whose history can't show it:
	 *                                    a sub-agent the app resumes itself, or a queued agent.
	 *                                    Never pass text written by a model.
	 */
	public function __construct(
		protected array $policies = [],
		protected ?string $agent = null,
		protected ?string $userMessage = null,
	) {}

	/**
	 * Use the message the app gave, if any. A run prompted from inside another run keeps the
	 * message of the user who started the first one.
	 */
	public function applyUserMessage(GuardContext $context, bool $isDelegated): void
	{
		if ($this->userMessage !== null && ! $isDelegated) {
			$context->setUserMessage($this->userMessage);
		}
	}

	public function handle(PendingStep $step, Closure $next): mixed
	{
		$context = app(GuardContext::class);

		$context->sync($step, $this->agent);
		$isDelegated = $context->isDelegated($step->invocationId);

		// What any of the agent's guards says the user typed holds for all of them.
		foreach ($this->guardsOfStep($step) as $guard) {
			$guard->applyUserMessage($context, $isDelegated);
		}

		// The tools stay tied to this step's run, even after another agent runs from inside one of them.
		$context = $context->pinned();

		if ($step->isFirstStep()) {
			$this->reportUnusedPolicies($step->tools);
		}

		$offeredTools = array_values(array_filter($step->tools, fn ($tool) => $this->mayOffer($tool, $step, $context)));
		$guardedTools = array_map(fn ($tool) => $this->guard($tool, $context), $offeredTools);
		$step = $step->withTools($guardedTools);

		if (config('ai-guard.enabled', true)) {
			$namedTools = $this->toolsByName($guardedTools);
			$messages = (new ToolHistory($this, $context))->clean($step->messages, $namedTools);

			if ($messages !== $step->messages) {
				$step = $step->withMessages($messages);
			}
		}

		if ($step->tools !== [] && config('ai-guard.enabled', true) && config('ai-guard.untrusted.enabled', true)) {
			$step = $step->withInstructions(trim(($step->instructions ?? '')."\n\n".UntrustedContent::notice($context->boundary())));
		}

		return $next($step);
	}

	/**
	 * Whether a tool may be offered to the model at all. Only provider-hosted tools are decided
	 * here: no call of theirs passes through the app, so a policy they can't meet removes them.
	 */
	protected function mayOffer(mixed $tool, PendingStep $step, GuardContext $context): bool
	{
		if (! $tool instanceof ProviderTool || $tool instanceof ToolSearch || ! config('ai-guard.enabled', true)) {
			return true;
		}

		$policies = $this->providerPolicies($tool);
		$decision = PolicyDecision::allow();

		foreach ($policies as $policy) {
			$decision = $policy->evaluateBeforeCall($context);

			if (! $decision->allowed) {
				break;
			}
		}

		$blocksUnlisted = (config('ai-guard.tools.without_policy', 'allow') === 'block') ? true : false;

		if ($policies === [] && $blocksUnlisted && ! $this->isListedByAnotherGuard($tool, $step)) {
			$decision = PolicyDecision::block('deny', 'No policy is declared for this tool.');
		}

		if (! $decision->allowed && $step->isFirstStep()) {
			$name = class_basename($tool);
			app(AuditLogger::class)->record('tool.blocked', $context->agent(), null, $name, 'blocked', $decision->rule, $decision->reason);
		}

		return $decision->allowed;
	}

	/**
	 * @return array<int, ToolPolicy>
	 */
	public function providerPolicies(ProviderTool $tool): array
	{
		$name = class_basename($tool);
		$matching = array_filter($this->policies, fn (ToolPolicy $policy) => $policy->matches($name, $tool::class));

		return array_values($matching);
	}

	/**
	 * This guard and the others the step's agent declares.
	 *
	 * @return array<int, GuardTools>
	 */
	protected function guardsOfStep(PendingStep $step): array
	{
		$agent = $step->options?->agent;
		$declared = $agent !== null ? AgentMiddleware::of($agent, self::class) : [];

		return [$this, ...$declared];
	}

	protected function isListedByAnotherGuard(ProviderTool $tool, PendingStep $step): bool
	{
		foreach ($this->guardsOfStep($step) as $guard) {
			if ($guard->providerPolicies($tool) !== []) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param  array<int, mixed>  $tools
	 * @return array<string, Tool>
	 */
	protected function toolsByName(array $tools): array
	{
		$named = [];

		foreach ($this->wrappableTools($tools) as $tool) {
			$name = ToolNameResolver::resolve($tool);
			$named[$name] = $tool;
		}

		return $named;
	}

	protected function guard(mixed $tool, GuardContext $context): mixed
	{
		// Tool search is a provider feature, but the tools deferred inside it run in this app.
		if ($tool instanceof ToolSearch) {
			$deferredTools = array_map(fn ($deferred) => $this->guard($deferred, $context), $tool->tools);

			return $tool->withTools($deferredTools);
		}

		// Provider-hosted tools never run in this app.
		if (! $tool instanceof Tool) {
			return $tool;
		}

		// Another guard middleware wrapped it first: this one's policies apply as well.
		if ($tool instanceof Guarded) {
			$declared = $this->declaredPolicies($tool->inner());

			return $declared === [] ? $tool : $tool->withAdditionalPolicies($declared);
		}

		$policy = $this->policyFor($tool);
		$audit = app(AuditLogger::class);
		$wrapper = $this->wrapperClass($tool);

		return new $wrapper($tool, $policy, $context, $audit);
	}

	/**
	 * The SDK reads the Strict attribute from the tool it is given, so a strict tool needs a
	 * strict wrapper.
	 *
	 * @return class-string<Guarded>
	 */
	protected function wrapperClass(Tool $tool): string
	{
		$isStrict = Strict::isAppliedTo($tool);

		if ($tool instanceof AgentTool) {
			return $isStrict ? StrictGuardedAgentTool::class : GuardedAgentTool::class;
		}

		if ($tool instanceof Approvable) {
			return $isStrict ? StrictGuardedApprovableTool::class : GuardedApprovableTool::class;
		}

		return $isStrict ? StrictGuardedTool::class : GuardedTool::class;
	}

	/**
	 * The policy this middleware applies to a tool.
	 */
	public function policyFor(Tool $tool): ?ToolPolicy
	{
		return self::resolvePolicy([$this], $tool);
	}

	/**
	 * The policy for a tool known only by name.
	 */
	public function policyForName(string $name): ?ToolPolicy
	{
		$matching = array_filter($this->policies, fn (ToolPolicy $policy) => $policy->tool === $name || class_basename($policy->tool) === $name);
		$declared = array_values($matching);

		if (count($declared) > 1) {
			return new CombinedPolicy($name, $declared);
		}

		return $declared[0] ?? null;
	}

	/**
	 * Every policy the given guard middlewares declare for a tool, as one. Also used to check
	 * calls that resume after a human approval, so policies stay declared in one place.
	 *
	 * @param  array<int, GuardTools>  $guards
	 */
	public static function resolvePolicy(array $guards, Tool $tool): ?ToolPolicy
	{
		$declared = [];

		foreach ($guards as $guard) {
			$declared = [...$declared, ...$guard->declaredPolicies($tool)];
		}

		$name = ToolNameResolver::resolve($tool);

		if (count($declared) > 1) {
			return new CombinedPolicy($name, $declared);
		}

		// The SDK's skill loader returns the app's own instructions, so it needs no policy.
		$needsPolicy = (config('ai-guard.tools.without_policy', 'allow') === 'block' && ! $tool instanceof LoadSkill);

		if ($declared === [] && $needsPolicy) {
			return (new MissingPolicy($name))->deny('No policy is declared for this tool.');
		}

		return $declared[0] ?? null;
	}

	/**
	 * @return array<int, ToolPolicy>
	 */
	public function declaredPolicies(Tool $tool): array
	{
		$matching = array_filter($this->policies, fn (ToolPolicy $policy) => $this->matches($policy, $tool));

		return array_values($matching);
	}

	/**
	 * Match by tool name or class. The SDK wraps MCP tools and sub-agents in classes of its own,
	 * so the class of what is wrapped counts too.
	 */
	protected function matches(ToolPolicy $policy, Tool $tool): bool
	{
		$name = ToolNameResolver::resolve($tool);
		$declaredTool = $tool instanceof WholeAgentTool ? $tool->delegation() : $tool;
		$classes = [$declaredTool::class];

		if ($tool instanceof McpServerTool || $tool instanceof McpTool) {
			$wrapped = (new ReflectionProperty($tool, 'tool'))->getValue($tool);
			$classes[] = $wrapped::class;
		}

		if ($tool instanceof AgentTool) {
			$agent = $tool->agent();
			array_push($classes, $agent::class, AgentTool::class);
		}

		foreach ($classes as $class) {
			if ($policy->matches($name, $class)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Log a policy that protects nothing: a misspelt name, or a tool the guard cannot wrap.
	 *
	 * @param  array<int, mixed>  $tools
	 */
	protected function reportUnusedPolicies(array $tools): void
	{
		$wrappable = $this->wrappableTools($tools);
		$audit = app(AuditLogger::class);

		$providerTools = array_filter($tools, fn ($tool) => $tool instanceof ProviderTool && ! $tool instanceof ToolSearch);

		foreach ($this->policies as $policy) {
			$matchesATool = (
				collect($wrappable)->contains(fn (Tool $tool) => $this->matches($policy, $tool)) ||
				collect($providerTools)->contains(fn (ProviderTool $tool) => $policy->matches(class_basename($tool), $tool::class))
			);

			if (! $matchesATool) {
				$audit->record('policy.unmatched', $this->agent, null, $policy->tool, 'warning', 'unmatched', 'This policy matches no tool the guard can check.');
			}
		}
	}

	/**
	 * The tools of a step that policies can apply to, including those deferred inside tool search.
	 *
	 * @param  array<int, mixed>  $tools
	 * @return array<int, Tool>
	 */
	protected function wrappableTools(array $tools): array
	{
		$wrappable = [];

		foreach ($tools as $tool) {
			if ($tool instanceof ToolSearch) {
				$wrappable = [...$wrappable, ...$this->wrappableTools($tool->tools)];
			} elseif ($tool instanceof Tool) {
				$wrappable[] = $tool instanceof Guarded ? $tool->inner() : $tool;
			}
		}

		return $wrappable;
	}
}
