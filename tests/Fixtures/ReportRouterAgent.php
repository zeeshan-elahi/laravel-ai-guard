<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

class ReportRouterAgent extends RouterAgent
{
	public function tools(): iterable
	{
		return [new ReportAgent];
	}
}
