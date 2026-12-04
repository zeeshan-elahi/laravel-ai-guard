<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

class ClassStringRefundAgent extends RefundAgent
{
	public function middleware(): array
	{
		return [ClosingGuard::class];
	}
}
