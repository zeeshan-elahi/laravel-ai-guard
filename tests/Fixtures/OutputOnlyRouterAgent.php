<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use ZeeshanElahi\AiGuard\Middleware\GuardOutput;

/**
 * A router that checks its own output but guards no tools.
 */
class OutputOnlyRouterAgent extends RouterAgent
{
	public function tools(): iterable
	{
		return [new OrderAgent];
	}

	public function middleware(): array
	{
		return [new GuardOutput(agent: self::class)];
	}
}
