<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;

/**
 * Hands its task to the matrix agent.
 */
#[MaxSteps(10)]
class MatrixRouterAgent implements Agent, HasMiddleware, HasTools
{
	use Promptable;

	public function instructions(): string
	{
		return 'You route requests.';
	}

	public function tools(): iterable
	{
		return [new MatrixAgent];
	}

	public function middleware(): array
	{
		return [new GuardTools([], self::class)];
	}
}
