<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Closure;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Promptable;
use ZeeshanElahi\AiGuard\Middleware\GuardOutput;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * An agent with both guards, whose tools and policies a test sets, recording the tool results
 * its model receives.
 */
#[MaxSteps(10)]
class MatrixAgent implements Agent, HasMiddleware, HasTools
{
	use Promptable;

	/** @var array<int, object> */
	public static array $tools = [];

	/** @var array<int, ToolPolicy> */
	public static array $policies = [];

	/** @var array<int, string> */
	public static array $seen = [];

	public static string $delivered = '';

	public static bool $outputFirst = false;

	/** @var array<string, array<int, string>> */
	public static array $identifiers = [];

	public function instructions(): string
	{
		return 'You are a support agent for an online store.';
	}

	public function tools(): iterable
	{
		return self::$tools;
	}

	public function middleware(): array
	{
		$tools = new GuardTools(self::$policies, self::class);
		$output = new GuardOutput(self::$identifiers, self::class);
		$capture = new class
		{
			public function handle(PendingStep $step, Closure $next): mixed
			{
				foreach ($step->messages as $message) {
					if ($message instanceof ToolResultMessage) {
						foreach ($message->toolResults as $toolResult) {
							MatrixAgent::$seen[] = $toolResult->text();
						}
					}
				}

				return $next($step);
			}
		};

		return self::$outputFirst ? [$output, $tools, $capture] : [$tools, $output, $capture];
	}
}
