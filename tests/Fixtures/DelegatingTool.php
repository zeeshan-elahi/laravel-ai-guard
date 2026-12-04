<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * An application tool that prompts another agent itself, instead of listing it as a sub-agent.
 */
class DelegatingTool implements Tool
{
	public function description(): string
	{
		return 'Ask the order team.';
	}

	public function handle(Request $request): string
	{
		$task = (string) $request['task'];

		return (new OrderAgent)->prompt($task)->text;
	}

	public function schema(JsonSchema $schema): array
	{
		return ['task' => $schema->string()->required()];
	}
}
