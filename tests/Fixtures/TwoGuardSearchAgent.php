<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Promptable;
use Laravel\Ai\Providers\Tools\WebSearch;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * A queued-style agent where only the second guard knows what the user typed.
 */
class TwoGuardSearchAgent implements Agent, HasMiddleware
{
	use Promptable;

	public function instructions(): string
	{
		return 'You search.';
	}

	public function middleware(): array
	{
		$policy = ToolPolicy::for(WebSearch::class)->requiresUserIntent(['search']);

		return [new GuardTools([$policy]), new GuardTools([], self::class, 'What is my order status?')];
	}
}
