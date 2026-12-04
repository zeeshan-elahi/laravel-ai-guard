<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Promptable;
use ZeeshanElahi\AiGuard\Middleware\GuardOutput;

/**
 * A sub-agent whose own answers are checked.
 */
class ReportAgent implements Agent, HasMiddleware
{
	use Promptable;

	public function instructions(): string
	{
		return 'You write reports.';
	}

	public function middleware(): array
	{
		return [new GuardOutput(agent: self::class)];
	}
}
