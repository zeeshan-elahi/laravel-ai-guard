<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Laravel\Ai\Providers\Tools\ToolSearch;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;

/**
 * Offers its ticket tool through tool search, which providers that support it keep wrapped.
 */
#[MaxSteps(10)]
class SearchingAgent implements Agent, HasMiddleware, HasTools
{
	use Promptable;

	public function instructions(): string
	{
		return 'You are a support agent for an online store.';
	}

	public function tools(): iterable
	{
		$deferredTools = [new CreateSupportTicket];

		return [new ToolSearch($deferredTools)];
	}

	public function middleware(): array
	{
		$policies = OrderAgent::defaultPolicies();

		return [new GuardTools($policies, self::class)];
	}
}
