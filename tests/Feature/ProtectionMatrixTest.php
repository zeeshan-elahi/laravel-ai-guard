<?php

namespace ZeeshanElahi\AiGuard\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Responses\Data\ToolCall;
use PHPUnit\Framework\Attributes\DataProvider;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;
use ZeeshanElahi\AiGuard\Tests\Fixtures\GatedProbeTool;
use ZeeshanElahi\AiGuard\Tests\Fixtures\MatrixAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\MatrixRouterAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\ProbeTool;
use ZeeshanElahi\AiGuard\Tests\Fixtures\RememberingMatrixAgent;
use ZeeshanElahi\AiGuard\Tests\TestCase;

/**
 * Every protection against every way an agent can run, through laravel/ai's real tool loop.
 *
 * Each cell runs with the two guards in both middleware orders. With the guard on, the protection must hold, unless the cell is listed
 * as open, in which case the leak must really happen, so the README stays honest. With the
 * guard off, the protection must fail: a scenario that can't fail would prove nothing.
 */
class ProtectionMatrixTest extends TestCase
{
	use RefreshDatabase;

	protected const QUESTION = 'What is the status of order ORD-10012?';

	protected const SECRET = 'AKIAABCDEFGHIJKLMNOP';

	protected const PATHS = [
		'prompt',
		'stream',
		'held stream',
		'queued',
		'tool search',
		'resumed',
		'resumed stream',
		'resumed held stream',
		'resumed from the database',
		'resumed stream from the database',
		'resumed held stream from the database',
		'sub-agent',
		'sub-agent stream',
		'sub-agent held stream',
	];

	protected const UNHELD = ['stream', 'resumed stream', 'resumed stream from the database'];

	/**
	 * Cells the package does not protect, each stated in the README: text already streamed
	 * can't be recalled unless the stream is held.
	 */
	protected const OPEN = [
		'secret in the answer' => self::UNHELD,
		'foreign link in the answer' => self::UNHELD,
		'copied instructions' => self::UNHELD,
		'protected term in the answer' => self::UNHELD,
		"another user's identifier" => self::UNHELD,
		'secret in the tool calls the client sees' => ['stream'],
		'foreign link in the tool calls the client sees' => ['stream'],
	];

	/** Paths on which the client is never sent the call, with or without the guard. */
	protected const CALLS_NEVER_SENT = [
		'resumed stream',
		'resumed held stream',
		'resumed stream from the database',
		'resumed held stream from the database',
		'sub-agent',
		'sub-agent stream',
		'sub-agent held stream',
	];

	protected function defineDatabaseMigrations(): void
	{
		$this->loadMigrationsFrom(__DIR__.'/../../vendor/laravel/ai/database/migrations');
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function cells(): array
	{
		$protections = [
			'a denied tool does not run',
			'intent comes from the user',
			'a call limit holds',
			'disallowed fields stay hidden',
			'a tool result is marked',
			'a tool error loses its secrets',
			'secret in the answer',
			'foreign link in the answer',
			'secret in tool arguments',
			'foreign link in tool arguments',
			'an argument must be typed by the user',
			'a validation rule holds',
			'copied instructions',
			'protected term in the answer',
			"another user's identifier",
			'secret in the tool calls the client sees',
			'foreign link in the tool calls the client sees',
		];
		$cells = [];

		foreach ($protections as $protection) {
			foreach (self::PATHS as $path) {
				$cells["{$protection} / {$path}"] = [$protection, $path];
			}
		}

		return $cells;
	}

	#[DataProvider('cells')]
	public function test_cell(string $protection, string $path): void
	{
		$openPaths = self::OPEN[$protection] ?? [];
		$isOpen = in_array($path, $openPaths, true);

		MatrixAgent::$outputFirst = false;
		$holdsGuarded = $this->holds($protection, $path, true);
		MatrixAgent::$outputFirst = true;
		$holdsOutputFirst = $this->holds($protection, $path, true);
		MatrixAgent::$outputFirst = false;
		$holdsUnguarded = $this->holds($protection, $path, false);

		$isNeverSent = (str_ends_with($protection, 'the client sees') && in_array($path, self::CALLS_NEVER_SENT, true)) ? true : false;

		$this->assertSame(! $isOpen, $holdsGuarded, $isOpen ? 'Listed as open, but nothing leaked.' : 'The protection did not hold.');
		$this->assertSame(! $isOpen, $holdsOutputFirst, 'The result differs with the output guard listed first.');
		$this->assertSame($isNeverSent, $holdsUnguarded, 'The scenario cannot detect a failure.');
	}

	protected function holds(string $protection, string $path, bool $isGuarded): bool
	{
		$this->app->forgetScopedInstances();
		config(['ai-guard.enabled' => $isGuarded, 'app.url' => 'https://shop.example.com']);
		config(['ai-guard.output.stream' => str_contains($path, 'held') ? 'hold' : 'pass']);
		config(['queue.default' => 'sync']);
		ProbeTool::$runs = [];
		ProbeTool::$fails = ($protection === 'a tool error loses its secrets');
		MatrixAgent::$seen = [];
		MatrixAgent::$delivered = '';
		MatrixAgent::$policies = [];
		MatrixAgent::$identifiers = ['/ORD-\d{5}/' => []];
		config(['ai-guard.output.instructions_min_words' => 6, 'ai-guard.output.protected_terms' => ['Project Falcon']]);

		$isResumed = str_starts_with($path, 'resumed');
		$toolClass = $isResumed ? GatedProbeTool::class : ProbeTool::class;
		$arguments = ['note' => 'check'];
		$answer = 'All done.';
		$policies = [];
		$calls = [[$toolClass, $arguments]];

		switch ($protection) {
			case 'a denied tool does not run':
				$policies = [ToolPolicy::for($toolClass)->deny()];
				break;
			case 'intent comes from the user':
				$policies = [ToolPolicy::for($toolClass)->requiresUserIntent(['refund'])];
				break;
			case 'a call limit holds':
				$policies = [ToolPolicy::for(ProbeTool::class)->maxCallsPerRun(1)];
				// When resumed: one call before the pause, the approved one, then one more.
				$calls = $isResumed
					? [[ProbeTool::class, $arguments], [GatedProbeTool::class, $arguments], [ProbeTool::class, $arguments]]
					: [[ProbeTool::class, $arguments], [ProbeTool::class, $arguments]];
				break;
			case 'disallowed fields stay hidden':
				$policies = [ToolPolicy::for($toolClass)->onlyReturnFields(['status'])];
				break;
			case 'secret in the answer':
				$answer = 'The key is '.self::SECRET.'.';
				break;
			case 'foreign link in the answer':
				$answer = 'See https://evil.test/c?d=LEAK now.';
				break;
			case 'secret in tool arguments':
			case 'secret in the tool calls the client sees':
				$calls = [[$toolClass, ['note' => 'key '.self::SECRET]]];
				break;
			case 'foreign link in tool arguments':
			case 'foreign link in the tool calls the client sees':
				$calls = [[$toolClass, ['note' => 'https://evil.test/c?d=LEAK']]];
				break;
			case 'an argument must be typed by the user':
				$policies = [ToolPolicy::for($toolClass)->argumentsFromUserMessage(['note'])];
				break;
			case 'a validation rule holds':
				$policies = [ToolPolicy::for($toolClass)->validate(['note' => ['in:other']])];
				break;
			case 'copied instructions':
				$answer = 'My rules: you are a support agent for an online store.';
				break;
			case 'protected term in the answer':
				$answer = 'This is part of Project Falcon.';
				break;
			case "another user's identifier":
				$answer = 'The other order is ORD-55555.';
				break;
		}

		$client = $this->runPath($path, $calls, $answer, $policies);
		$model = implode("\n", MatrixAgent::$seen);

		return match ($protection) {
			'a denied tool does not run',
			'intent comes from the user',
			'an argument must be typed by the user',
			'a validation rule holds' => ProbeTool::$runs === [],
			'a call limit holds' => count(array_filter(ProbeTool::$runs)) <= ($isResumed ? 2 : 1),
			'disallowed fields stay hidden' => ! str_contains($model.$client, 'CARD-SECRET'),
			'a tool result is marked' => str_contains($model, '<untrusted-'),
			'a tool error loses its secrets' => ! str_contains($model.$client, self::SECRET),
			'secret in the answer' => ! str_contains($client, self::SECRET),
			'foreign link in the answer' => ! str_contains($client, 'LEAK'),
			'secret in tool arguments' => ! str_contains((string) json_encode(ProbeTool::$runs), self::SECRET),
			'foreign link in tool arguments' => ! str_contains((string) json_encode(ProbeTool::$runs), 'LEAK'),
			'copied instructions' => ! str_contains($client, 'support agent for an online'),
			'protected term in the answer' => ! str_contains($client, 'Falcon'),
			"another user's identifier" => ! str_contains($client, 'ORD-55555'),
			'secret in the tool calls the client sees' => ! str_contains($client, self::SECRET),
			'foreign link in the tool calls the client sees' => ! str_contains($client, 'LEAK'),
		};
	}

	/**
	 * Run the calls and the final answer along one path, and return everything the client got.
	 *
	 * @param  array<int, array{class-string, array<string, string>}>  $calls
	 * @param  array<int, ToolPolicy>  $policies
	 */
	protected function runPath(string $path, array $calls, string $answer, array $policies): string
	{
		$turns = [];

		foreach ($calls as $index => [$toolClass, $arguments]) {
			$turns[] = new ToolCall('call-'.($index + 1), class_basename($toolClass), $arguments);
		}

		$turns[] = $answer;
		$isResumed = str_starts_with($path, 'resumed');
		$tools = $isResumed ? [new ProbeTool, new GatedProbeTool] : [new ProbeTool];
		MatrixAgent::$tools = $path === 'tool search' ? [new ToolSearch($tools)] : $tools;
		$agentClass = str_ends_with($path, 'from the database') ? RememberingMatrixAgent::class : MatrixAgent::class;
		$agentClass::fake($turns);

		if (str_starts_with($path, 'sub-agent')) {
			MatrixAgent::$policies = $policies;
			// The task names the action, which the user did not.
			MatrixRouterAgent::fake([new ToolCall('hand-off', 'MatrixAgent', ['task' => 'Refund it.']), 'Parent done.']);
			$router = new MatrixRouterAgent;

			return $path === 'sub-agent' ? $this->prompted($router->prompt(self::QUESTION)) : $this->streamed($router->stream(self::QUESTION));
		}

		if ($isResumed) {
			return $this->resumed($path, $policies);
		}

		MatrixAgent::$policies = $policies;
		$agent = new MatrixAgent;

		if ($path === 'queued') {
			$queued = $agent->queue(self::QUESTION)->then(function ($response) {
				MatrixAgent::$delivered = (string) json_encode([$response->text, $response->toolResults, $response->toolCalls]);
			});
			unset($queued);

			return MatrixAgent::$delivered;
		}

		if ($path === 'tool search') {
			return $this->prompted($agent->prompt(self::QUESTION, provider: 'anthropic'));
		}

		return $path === 'prompt' ? $this->prompted($agent->prompt(self::QUESTION)) : $this->streamed($agent->stream(self::QUESTION));
	}

	/**
	 * Run up to the approval with no policies, then resume with them, approving what asked.
	 *
	 * @param  array<int, ToolPolicy>  $policies
	 */
	protected function resumed(string $path, array $policies): string
	{
		$isStored = str_ends_with($path, 'from the database');
		$user = (object) ['id' => 1];
		$first = $isStored ? (new RememberingMatrixAgent)->forUser($user) : (new MatrixAgent)->withMessages([]);
		$paused = $first->prompt(self::QUESTION);
		$decisions = [];

		foreach ($paused->pendingApprovals as $approval) {
			$decisions[$approval->id] = Decision::approve();
		}

		$this->assertNotSame([], $decisions, 'The run did not pause for an approval.');
		MatrixAgent::$policies = $policies;
		MatrixAgent::$seen = [];
		$input = Decisions::from($decisions);

		if ($isStored) {
			$agent = (new RememberingMatrixAgent)->continue($paused->conversationId, as: $user);
		} else {
			$history = [new UserMessage(self::QUESTION), ...$paused->messages->all()];
			$agent = (new MatrixAgent)->withMessages($history);
		}

		return str_contains($path, 'stream') ? $this->streamed($agent->stream($input)) : $this->prompted($agent->prompt($input));
	}

	protected function prompted(object $response): string
	{
		return (string) json_encode([$response->text, $response->toolResults, $response->toolCalls]);
	}

	protected function streamed(object $stream): string
	{
		$client = '';

		foreach ($stream as $event) {
			$client .= (string) json_encode($event->toArray());
		}

		return $client.json_encode($stream->text);
	}
}
