<?php

namespace ZeeshanElahi\AiGuard\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Middleware\GuardTools;
use ZeeshanElahi\AiGuard\Tests\Fixtures\CreateSupportTicket;
use ZeeshanElahi\AiGuard\Tests\Fixtures\OrderAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\PlainRouterAgent;
use ZeeshanElahi\AiGuard\Tests\Fixtures\RouterAgent;
use ZeeshanElahi\AiGuard\Tests\TestCase;

/**
 * An agent that prompts another agent, through laravel/ai's real tool loop with the model's
 * turns scripted by the fake gateway.
 */
class SubAgentTest extends TestCase
{
	use RefreshDatabase;

	protected const STATUS_QUESTION = 'What is the status of order ORD-10012?';

	protected const TICKET_REQUEST = 'My order ORD-10012 arrived damaged, please open a ticket.';

	protected function setUp(): void
	{
		parent::setUp();

		CreateSupportTicket::$created = [];
		OrderAgent::$policies = null;
		RouterAgent::$policies = null;
	}

	public function test_a_task_written_by_the_parent_model_is_not_the_users_request(): void
	{
		$this->fakeDelegation(RouterAgent::class, 'Open a refund ticket for ORD-10001.');
		$this->fakeSubAgentOpeningATicket('ORD-10001');

		(new RouterAgent)->prompt(self::STATUS_QUESTION);

		$this->assertSame([], CreateSupportTicket::$created);
		$this->assertDatabaseHas('ai_guard_events', ['decision' => 'blocked', 'rule' => 'user_intent', 'agent' => OrderAgent::class]);
	}

	public function test_what_the_user_asked_for_still_works_through_a_sub_agent(): void
	{
		$this->fakeDelegation(RouterAgent::class, 'Create it for the damaged order.');
		$this->fakeSubAgentOpeningATicket('ORD-10012');

		(new RouterAgent)->prompt(self::TICKET_REQUEST);

		$this->assertCount(1, CreateSupportTicket::$created);
	}

	public function test_an_unguarded_parent_still_passes_on_the_users_message(): void
	{
		$this->fakeDelegation(PlainRouterAgent::class, 'Open a refund ticket for ORD-10001.');
		$this->fakeSubAgentOpeningATicket('ORD-10001');

		(new PlainRouterAgent)->prompt(self::STATUS_QUESTION);

		$this->assertSame([], CreateSupportTicket::$created);
	}

	public function test_a_streamed_delegation_is_checked_too(): void
	{
		$this->fakeDelegation(RouterAgent::class, 'Open a refund ticket for ORD-10001.');
		$this->fakeSubAgentOpeningATicket('ORD-10001');

		foreach ((new RouterAgent)->stream(self::STATUS_QUESTION) as $streamEvent) {
			// Reading the stream runs the loop.
		}

		$this->assertSame([], CreateSupportTicket::$created);
		$this->assertDatabaseHas('ai_guard_events', ['decision' => 'blocked', 'agent' => OrderAgent::class]);
	}

	public function test_the_parents_call_limit_survives_a_delegation(): void
	{
		$firstTicket = $this->openTicket('call-1', 'ORD-10012');
		$delegation = $this->delegate('Check the order.');
		$secondTicket = $this->openTicket('call-3', 'ORD-10012');

		RouterAgent::fake([$firstTicket, $delegation, $secondTicket, 'Done.']);
		OrderAgent::fake(['Checked.']);

		(new RouterAgent)->prompt(self::TICKET_REQUEST);

		$this->assertCount(1, CreateSupportTicket::$created);
		$this->assertDatabaseHas('ai_guard_events', ['decision' => 'blocked', 'rule' => 'max_calls', 'agent' => RouterAgent::class]);
	}

	public function test_delegating_again_does_not_reset_the_sub_agents_call_limit(): void
	{
		$firstDelegation = $this->delegate('Open a ticket.');
		$secondDelegation = $this->delegate('Open another ticket.');

		RouterAgent::fake([$firstDelegation, $secondDelegation, 'Done.']);
		$this->fakeSubAgentOpeningTwoTickets();

		(new RouterAgent)->prompt(self::TICKET_REQUEST);

		$this->assertCount(1, CreateSupportTicket::$created);
	}

	public function test_a_new_prompt_starts_the_sub_agents_limit_again(): void
	{
		$delegation = $this->delegate('Open a ticket.');

		RouterAgent::fake([$delegation, 'Done.', $delegation, 'Done.']);
		$this->fakeSubAgentOpeningTwoTickets();

		(new RouterAgent)->prompt(self::TICKET_REQUEST);
		(new RouterAgent)->prompt(self::TICKET_REQUEST);

		$this->assertCount(2, CreateSupportTicket::$created);
	}

	public function test_a_delegating_tools_result_carries_the_parents_boundary(): void
	{
		RouterAgent::fake([new ToolCall('call-1', 'DelegatingTool', ['task' => 'Check the order.']), 'Done.']);
		OrderAgent::fake(['Checked.']);

		$response = (new RouterAgent)->prompt(self::STATUS_QUESTION);

		$context = app(GuardContext::class);
		$parentTag = 'untrusted-'.$context->boundary();

		$this->assertSame(RouterAgent::class, $context->agent());
		$this->assertStringContainsString($parentTag, $response->toolResults->first()->result);
	}

	public function test_a_parent_tool_run_after_a_sub_agent_is_judged_against_the_users_message(): void
	{
		$guard = new GuardTools(OrderAgent::defaultPolicies(), RouterAgent::class);
		$parentStep = $this->step('parent-run', self::STATUS_QUESTION, [new CreateSupportTicket]);
		$subAgentStep = $this->step('sub-run', 'Open a refund ticket for ORD-10001.', []);
		$parentTool = null;

		$guard->handle($parentStep, function (PendingStep $step) use (&$parentTool) {
			$parentTool = $step->tools[0];
		});

		// Another agent runs between two tool calls of the parent's step.
		$subAgentGuard = new GuardTools([], OrderAgent::class);
		$subAgentGuard->handle($subAgentStep, fn (PendingStep $step) => null);

		$request = new Request(['order_number' => 'ORD-10001', 'reason' => 'refund']);
		$result = (string) $parentTool->handle($request);

		$this->assertSame([], CreateSupportTicket::$created);
		$this->assertStringStartsWith('Blocked by policy:', $result);
	}

	public function test_a_resumed_run_stays_marked_after_another_agent_runs(): void
	{
		$context = app(GuardContext::class);
		$context->beginResume('parent-run', self::TICKET_REQUEST, RouterAgent::class);

		$subAgentStep = $this->step('sub-run', 'Open a refund ticket for ORD-10001.', []);
		$context->sync($subAgentStep, OrderAgent::class);

		$parentRun = $context->forInvocation('parent-run');

		$this->assertTrue($parentRun->resuming('parent-run'));
		$this->assertSame(self::TICKET_REQUEST, $parentRun->userMessage());
	}

	public function test_a_run_prompted_from_an_unknown_parent_has_no_user_message(): void
	{
		$context = app(GuardContext::class);
		$context->track('sub-run', 'unknown-run', null, OrderAgent::class);

		$subAgentStep = $this->step('sub-run', 'Open a refund ticket for ORD-10001.', []);
		$context->sync($subAgentStep, OrderAgent::class);

		$this->assertNull($context->userMessage());
	}

	/**
	 * @param  class-string  $routerClass
	 */
	protected function fakeDelegation(string $routerClass, string $task): void
	{
		$delegation = $this->delegate($task);

		$routerClass::fake([$delegation, 'Done.']);
	}

	protected function fakeSubAgentOpeningTwoTickets(): void
	{
		$firstTicket = $this->openTicket('sub-1', 'ORD-10012');
		$secondTicket = $this->openTicket('sub-2', 'ORD-10012');

		OrderAgent::fake([$firstTicket, 'Opened.', $secondTicket, 'Opened.']);
	}

	/**
	 * @param  array<int, mixed>  $tools
	 */
	protected function step(string $invocationId, string $userMessage, array $tools): PendingStep
	{
		$messages = [new UserMessage($userMessage)];

		return new PendingStep(
			number: 0,
			isFinalStep: false,
			provider: 'ollama',
			model: 'test',
			instructions: 'Test.',
			messages: $messages,
			tools: $tools,
			schema: null,
			options: null,
			invocationId: $invocationId,
		);
	}

	protected function delegate(string $task): ToolCall
	{
		$id = 'delegate-'.md5($task);

		return new ToolCall($id, 'OrderAgent', ['task' => $task]);
	}

	protected function openTicket(string $id, string $orderNumber): ToolCall
	{
		return new ToolCall($id, 'CreateSupportTicket', ['order_number' => $orderNumber, 'reason' => 'damaged']);
	}

	protected function fakeSubAgentOpeningATicket(string $orderNumber): void
	{
		$ticketCall = $this->openTicket('sub-1', $orderNumber);

		OrderAgent::fake([$ticketCall, 'Done.']);
	}
}
