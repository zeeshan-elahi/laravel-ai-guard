<?php

namespace ZeeshanElahi\AiGuard\Tools;

use Generator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\AgentTool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A hand-off to a sub-agent that never streams the sub-agent's work, for a run whose streamed
 * text is held back until checked.
 */
class WholeAgentTool extends AgentTool
{
	public function __construct(protected AgentTool $delegation)
	{
		$agent = $delegation->agent();
		parent::__construct($agent);
	}

	/**
	 * The hand-off as the app wrote it, whose class and attributes policies and strictness follow.
	 */
	public function delegation(): AgentTool
	{
		return $this->delegation;
	}

	public function name(): string
	{
		return $this->delegation->name();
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
		return (string) $this->delegation->handle($request);
	}

	public function stream(Request $request): Generator
	{
		yield from [];

		return $this->handle($request);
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
		return $this->delegation->shouldRequestApproval($request);
	}
}
