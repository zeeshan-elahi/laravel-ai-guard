<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Closure;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\AgentTool;
use ZeeshanElahi\AiGuard\Middleware\GuardOutput;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * A router with both guards in the order the README shows, output first, whose hand-off and
 * policies a test sets.
 */
#[MaxSteps(10)]
class HandoffRouterAgent implements Agent, HasMiddleware, HasTools
{
	use Promptable;

	public static ?AgentTool $handoff = null;

	/** @var array<int, ToolPolicy> */
	public static array $policies = [];

	public static bool $guardsTools = true;

	/** @var array<int, bool> */
	public static array $strict = [];

	public function instructions(): string
	{
		return 'You route requests.';
	}

	public function tools(): iterable
	{
		return [self::$handoff];
	}

	public function middleware(): array
	{
		$output = new GuardOutput(agent: self::class);
		$capture = new class
		{
			public function handle(PendingStep $step, Closure $next): mixed
			{
				foreach ($step->tools as $tool) {
					HandoffRouterAgent::$strict[] = Strict::isAppliedTo($tool);
				}

				return $next($step);
			}
		};
		$tools = self::$guardsTools ? [new GuardTools(self::$policies, self::class)] : [];

		return [$output, ...$tools, $capture];
	}
}
