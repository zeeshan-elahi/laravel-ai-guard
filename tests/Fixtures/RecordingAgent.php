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
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * A guarded agent that records the tool results each model call receives.
 */
#[MaxSteps(10)]
class RecordingAgent implements Agent, HasMiddleware, HasTools
{
	use Promptable;

	/** @var array<int, object> */
	public static array $tools = [];

	/** @var array<int, ToolPolicy> */
	public static array $policies = [];

	public static ?string $userMessage = null;

	/** @var array<int, string> */
	public static array $seen = [];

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
		$guard = new GuardTools(self::$policies, self::class, self::$userMessage);
		$capture = new class
		{
			public function handle(PendingStep $step, Closure $next): mixed
			{
				foreach ($step->messages as $message) {
					if ($message instanceof ToolResultMessage) {
						foreach ($message->toolResults as $toolResult) {
							RecordingAgent::$seen[] = $toolResult->text();
						}
					}
				}

				return $next($step);
			}
		};

		return [$guard, $capture];
	}
}
