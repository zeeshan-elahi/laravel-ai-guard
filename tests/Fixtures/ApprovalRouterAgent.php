<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Tools\AgentTool;

/**
 * A router whose hand-off to the order sub-agent waits for a human.
 */
class ApprovalRouterAgent extends RouterAgent
{
	public function tools(): iterable
	{
		$delegation = (new AgentTool(new OrderAgent))->requireApproval();

		return [$delegation];
	}
}
