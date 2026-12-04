<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

/**
 * A router with no guard of its own that hands tasks to a guarded sub-agent.
 */
#[MaxSteps(10)]
class PlainRouterAgent implements Agent, HasTools
{
	use Promptable;

	public function instructions(): string
	{
		return 'You route customer requests for an online store.';
	}

	public function tools(): iterable
	{
		return [new OrderAgent];
	}
}
