<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use RuntimeException;

/**
 * A tool that records what it was run with, and returns a record holding a field that must not
 * reach the model, or fails with a secret in its message.
 */
class ProbeTool implements Tool
{
	/** @var array<int, array<string, mixed>> */
	public static array $runs = [];

	public static bool $fails = false;

	public function description(): string
	{
		return 'Look something up.';
	}

	public function handle(Request $request): string
	{
		self::$runs[] = $request->all();

		if (self::$fails) {
			throw new RuntimeException('Upstream rejected key AKIAABCDEFGHIJKLMNOP.');
		}

		return '{"status":"ok","card":"CARD-SECRET"}';
	}

	public function schema(JsonSchema $schema): array
	{
		return ['note' => $schema->string()->required()];
	}
}
