<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

/**
 * Stands in for an MCP server tool, which the SDK wraps in its own class.
 */
class McpPrimitive
{
	public function name(): string
	{
		return 'delete-order';
	}
}
