<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use ZeeshanElahi\AiGuard\Middleware\GuardOutput;

class SummaryAgent implements Agent, HasMiddleware, HasStructuredOutput
{
	use Promptable;

	public function instructions(): string
	{
		return 'You summarise orders.';
	}

	public function schema(JsonSchema $schema): array
	{
		return ['summary' => $schema->string()->required(), 'notes' => $schema->array()];
	}

	public function middleware(): array
	{
		return [new GuardOutput(['/ORD-\d{5}/' => ['ORD-10020']], self::class)];
	}
}
