<?php

namespace ZeeshanElahi\AiGuard\Tools;

use Generator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\AgentTool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;
use ZeeshanElahi\AiGuard\AgentMiddleware;
use ZeeshanElahi\AiGuard\Audit\AuditLogger;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Middleware\GuardOutput;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * Wraps a hand-off to a sub-agent, so it meets the policies like any other tool call. It stays
 * an AgentTool, which is what lets the SDK stream the sub-agent's work.
 */
class GuardedAgentTool extends AgentTool implements Guarded
{
	protected GuardedApprovableTool $gate;

	public function __construct(
		protected AgentTool $delegation,
		?ToolPolicy $policy,
		GuardContext $context,
		AuditLogger $audit,
	) {
		$agent = $delegation->agent();
		parent::__construct($agent);

		$this->gate = new GuardedApprovableTool($delegation, $policy, $context, $audit);
	}

	public function inner(): Tool
	{
		return $this->delegation;
	}

	public function withAdditionalPolicies(array $policies): static
	{
		$copy = clone $this;
		$copy->gate = $this->gate->withAdditionalPolicies($policies);

		return $copy;
	}

	public function name(): string
	{
		return $this->gate->name();
	}

	public function description(): Stringable|string
	{
		return $this->delegation->description();
	}

	public function schema(JsonSchema $schema): array
	{
		return $this->delegation->schema($schema);
	}

	public function handle(Request $request): string
	{
		return (string) $this->gate->handle($request);
	}

	public function stream(Request $request): Generator
	{
		// Text can't be taken back once streamed, so an answer that must be checked or trimmed
		// is produced whole.
		if ($this->mustRunWhole()) {
			return $this->handle($request);
		}

		$refusal = $this->gate->refusal($request);

		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$result = yield from $this->delegation->stream($request);
		} catch (Throwable $exception) {
			throw $this->gate->failure($request, $exception);
		}

		return $this->gate->release($request, (string) $result);
	}

	public function requireApproval(?string $reason = null): static
	{
		$this->delegation->requireApproval($reason);

		return $this;
	}

	public function withoutApproval(): static
	{
		$this->delegation->withoutApproval();

		return $this;
	}

	public function shouldRequestApproval(Request $request): ?Approval
	{
		return $this->gate->shouldRequestApproval($request);
	}

	protected function mustRunWhole(): bool
	{
		if (! config('ai-guard.enabled', true)) {
			return false;
		}

		$agent = $this->delegation->agent();
		$outputGuards = AgentMiddleware::of($agent, GuardOutput::class);
		$checksOutput = ($outputGuards !== [] && config('ai-guard.output.enabled', true)) ? true : false;
		$isSetToHold = (config('ai-guard.output.stream', 'pass') === 'hold') ? true : false;

		return $checksOutput || $isSetToHold || $this->gate->holdsStream() || $this->gate->restrictsFields();
	}
}
