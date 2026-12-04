<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use ZeeshanElahi\AiGuard\Middleware\GuardTools;

class TwoGuardRefundAgent extends RefundAgent
{
	public function middleware(): array
	{
		$policies = RefundSwitch::policies();

		return [new GuardTools([]), new GuardTools($policies)];
	}
}
