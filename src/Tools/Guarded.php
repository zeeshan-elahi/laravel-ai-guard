<?php

namespace ZeeshanElahi\AiGuard\Tools;

use Laravel\Ai\Contracts\Tool;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * A tool this package has already wrapped.
 */
interface Guarded extends Tool
{
	public function inner(): Tool;

	/**
	 * A copy of this wrapper whose calls must also pass the given policies.
	 *
	 * @param  array<int, ToolPolicy>  $policies
	 */
	public function withAdditionalPolicies(array $policies): static;
}
