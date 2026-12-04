<?php

namespace ZeeshanElahi\AiGuard;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;

/**
 * Finds an agent's middleware of one kind, including entries it lists by class name.
 */
class AgentMiddleware
{
	/**
	 * @template T of object
	 *
	 * @param  class-string<T>  $class
	 * @return array<int, T>
	 */
	public static function of(Agent $agent, string $class): array
	{
		$middleware = $agent instanceof HasMiddleware ? $agent->middleware() : [];
		$found = [];

		foreach ($middleware as $entry) {
			$resolved = is_string($entry) ? resolve($entry) : $entry;

			if ($resolved instanceof $class) {
				$found[] = $resolved;
			}
		}

		return $found;
	}
}
