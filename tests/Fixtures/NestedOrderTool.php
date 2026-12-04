<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class NestedOrderTool implements Tool
{
	public function description(): string
	{
		return 'Update orders.';
	}

	public function handle(Request $request): string
	{
		return 'Updated.';
	}

	public function schema(JsonSchema $schema): array
	{
		$line = $schema->object(['order_number' => $schema->string()]);

		return [
			'lines' => $schema->array()->items($line),
			'quantities' => $schema->object(),
			'urgent' => $schema->boolean(),
		];
	}
}
