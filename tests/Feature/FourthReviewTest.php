<?php

namespace ZeeshanElahi\AiGuard\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Responses\Data\ToolCall;
use PHPUnit\Framework\Attributes\DataProvider;
use ZeeshanElahi\AiGuard\Output\OutputScanner;
use ZeeshanElahi\AiGuard\Policy\ToolPolicy;
use ZeeshanElahi\AiGuard\Tests\Fixtures\ApprovableRefund;
use ZeeshanElahi\AiGuard\Tests\Fixtures\CreateSupportTicket;
use ZeeshanElahi\AiGuard\Tests\Fixtures\HandoffRouterAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\OrderAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\RecordingAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\RefundHandoff;
use ZeeshanElahi\AiGuard\Tests\Fixtures\RememberingRecordingAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\StrictRefundHandoff;
use ZeeshanElahi\AiGuard\Tests\TestCase;

class FourthReviewTest extends TestCase
{
	use RefreshDatabase;

	protected const QUESTION = 'What is the status of order ORD-10012?';

	protected function defineDatabaseMigrations(): void
	{
		$this->loadMigrationsFrom(__DIR__.'/../../vendor/laravel/ai/database/migrations');
	}

	protected function setUp(): void
	{
		parent::setUp();

		RecordingAgent::$userMessage = null;
		CreateSupportTicket::$created = [];
		HandoffRouterAgent::$policies = [];
		HandoffRouterAgent::$guardsTools = true;
		HandoffRouterAgent::$strict = [];
		OrderAgent::$policies = null;
		config(['app.url' => 'https://shop.example.com']);
	}

	public function test_a_held_stream_keeps_the_policy_of_a_custom_hand_off(): void
	{
		config(['ai-guard.output.stream' => 'hold']);
		HandoffRouterAgent::$handoff = new RefundHandoff(new OrderAgent);
		HandoffRouterAgent::$policies = [ToolPolicy::for(RefundHandoff::class)->deny()];

		$this->handOff();

		OrderAgent::assertNeverPrompted();
	}

	public function test_a_call_in_an_earlier_stored_turn_does_not_count_after_an_approval(): void
	{
		RecordingAgent::$tools = [new CreateSupportTicket, new ApprovableRefund];
		RecordingAgent::$policies = [ToolPolicy::for(CreateSupportTicket::class)->maxCallsPerRun(1)];
		$ticketInput = ['order_number' => 'ORD-10012', 'reason' => 'y'];
		$refund = new ToolCall('call-2', 'ApprovableRefund', ['order_number' => 'ORD-10012']);
		RememberingRecordingAgent::fake([
			new ToolCall('call-1', 'CreateSupportTicket', $ticketInput),
			'Opened.',
			$refund,
			new ToolCall('call-3', 'CreateSupportTicket', $ticketInput),
			'Done.',
		]);
		$user = (object) ['id' => 1];

		$first = (new RememberingRecordingAgent)->forUser($user)->prompt('Open a ticket.');
		$paused = (new RememberingRecordingAgent)->continue($first->conversationId, as: $user)->prompt('Refund order ORD-10012.');
		$decisions = Decisions::from(['call-2' => Decision::approve()]);
		(new RememberingRecordingAgent)->continue($paused->conversationId, as: $user)->prompt($decisions);

		$this->assertCount(2, CreateSupportTicket::$created);
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function toolGuard(): array
	{
		return ['with a tool guard' => [true], 'without one' => [false]];
	}

	#[DataProvider('toolGuard')]
	public function test_a_held_stream_keeps_a_strict_hand_off_strict(bool $guardsTools): void
	{
		config(['ai-guard.output.stream' => 'hold']);
		HandoffRouterAgent::$handoff = new StrictRefundHandoff(new OrderAgent);
		HandoffRouterAgent::$guardsTools = $guardsTools;

		$this->handOff();

		$this->assertNotSame([], HandoffRouterAgent::$strict);
		$this->assertNotContains(false, HandoffRouterAgent::$strict);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function leaks(): array
	{
		return [
			'trailing space after a tab' => ["<div style=\"background:url('https://shop.example.com\t.SECRET.evil.test ')\">"],
			'leading space before a tab' => ["<div style=\"background:url(' https://shop.example.com\t.SECRET.evil.test')\">"],
			'tabs beyond the window' => ["<div style=\"background:url('https://".str_repeat("\t", 3000)."SECRET.evil.test')\">"],
		];
	}

	#[DataProvider('leaks')]
	public function test_the_link_is_removed(string $text): void
	{
		$scanner = new OutputScanner;

		[$answer] = $scanner->redactLinks($text);
		[$argument] = $scanner->redactArgumentLinks($text, null);

		$this->assertStringNotContainsString('SECRET', $answer);
		$this->assertStringNotContainsString('SECRET', $argument);
	}

	public function test_many_tabs_after_a_scheme_do_not_slow_the_filter(): void
	{
		$started = microtime(true);

		(new OutputScanner)->redactLinks(str_repeat("https://\t", 50000));

		$this->assertLessThan(3.0, microtime(true) - $started);
	}

	protected function handOff(): void
	{
		$name = HandoffRouterAgent::$handoff->name();
		HandoffRouterAgent::fake([new ToolCall('call-1', $name, ['task' => 'Check.']), 'Done.']);
		OrderAgent::fake(['The order shipped.']);

		foreach ((new HandoffRouterAgent)->stream(self::QUESTION) as $event) {
			unset($event);
		}
	}
}
