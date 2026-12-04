<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * A guarded agent that can open tickets itself, hand a task to the order sub-agent, or reach
 * that same agent through a tool of its own.
 */
#[MaxSteps(10)]
class RouterAgent implements Agent, HasMiddleware, HasTools
{
	use Promptable;

	/** @var array<int, ToolPolicy>|null */
	public static ?array $policies = null;

	public function instructions(): string
	{
		return 'You route customer requests for an online store.';
	}

	public function tools(): iterable
	{
		return [new OrderAgent, new DelegatingTool, new CreateSupportTicket];
	}

	public function middleware(): array
	{
		$policies = self::$policies ?? OrderAgent::defaultPolicies();

		return [new GuardTools($policies, self::class)];
	}
}
