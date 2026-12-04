<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use ZeeshanElahi\AiGuard\Middleware\GuardTools;

/**
 * A guard an agent lists by class name.
 */
class ClosingGuard extends GuardTools
{
	public function __construct()
	{
		$policies = RefundSwitch::policies();

		parent::__construct($policies);
	}
}
