<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use ZeeshanElahi\AiGuard\Policy\ToolPolicy;

/**
 * A refund policy whose answer can change between two checks of the same call.
 */
class RefundSwitch
{
	public static bool $isOpen = true;

	/**
	 * @return array<int, ToolPolicy>
	 */
	public static function policies(): array
	{
		$policy = ToolPolicy::for(ApprovableRefund::class)->when(fn () => self::$isOpen, 'Refunds are closed.');

		return [$policy];
	}
}
