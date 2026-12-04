<?php

namespace ZeeshanElahi\AiGuard;

use ArrayObject;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\PendingStep;
use ZeeshanElahi\AiGuard\Content\UntrustedContent;

/**
 * State of the agent runs in one request or queued job. Every run has its own state; one of
 * them is current, and the guarded tools of a run hold a view pinned to that run.
 *
 * Bound as a scoped singleton, so it resets between requests and queued jobs. The middleware
 * starts a new run when it sees a new invocation. A run that resumes after a human approval
 * is started before its first step, from the prompt event, and marked as resuming.
 *
 * A run prompted from inside another run (a sub-agent, or a tool that prompts an agent) takes
 * its user message from the run that prompted it: the text it was prompted with was written by
 * a model or by application code, so it can't stand in for what the user asked.
 */
class GuardContext
{
	protected RunState $run;

	/** @var array<string, RunState> */
	protected array $runs = [];

	/** @var array<string, array{rootId: string, userMessage: ?string, delegatedAgent: ?string}> */
	protected array $lineage = [];

	/** @var array<string, ArrayObject<string, int>> */
	protected array $delegatedToolCalls = [];

	/** @var array<string, true> */
	protected array $ownMessages = [];

	public function __construct()
	{
		$this->run = new RunState;
	}

	/**
	 * Record where a prompted run comes from, before its first step.
	 *
	 * @param  string|null  $parentInvocationId  the run it was prompted from, if any
	 * @param  string|null  $promptMessage  the user's message, used only for a run with no parent
	 */
	public function track(string $invocationId, ?string $parentInvocationId, ?string $promptMessage, string $agentClass): void
	{
		if ($parentInvocationId === null) {
			$this->lineage[$invocationId] = [
				'rootId' => $invocationId,
				'userMessage' => $promptMessage,
				'delegatedAgent' => null,
			];

			return;
		}

		$parentRun = $this->runs[$parentInvocationId] ?? null;
		$parentLineage = $this->lineage[$parentInvocationId] ?? null;

		// A parent the guard has never seen leaves the message empty, so intent rules block.
		$userMessage = $parentRun !== null ? $parentRun->userMessage : ($parentLineage['userMessage'] ?? null);

		$this->lineage[$invocationId] = [
			'rootId' => $parentLineage['rootId'] ?? $parentInvocationId,
			'userMessage' => $userMessage,
			'delegatedAgent' => $agentClass,
		];
	}

	/**
	 * Remember text the guard itself put in place of a tool result, so it is not marked as
	 * untrusted when it comes round again in the history.
	 */
	public function rememberOwnMessage(string $message): void
	{
		$this->ownMessages[$message] = true;
	}

	public function isOwnMessage(string $message): bool
	{
		return isset($this->ownMessages[$message]);
	}

	/**
	 * Remember the result of a call that ran outside the guard when this run resumed.
	 */
	public function rememberResumedResult(string $result): void
	{
		$key = md5($result);
		$this->run->resumedResults[$key] = true;
	}

	public function isResumedResult(string $result): bool
	{
		$key = md5($result);

		return isset($this->run->resumedResults[$key]);
	}

	/**
	 * Whether a run was prompted from inside another run.
	 */
	public function isDelegated(?string $invocationId): bool
	{
		return $invocationId !== null && ($this->lineage[$invocationId]['delegatedAgent'] ?? null) !== null;
	}

	/**
	 * Start the state of a run and make it current.
	 */
	public function begin(?string $invocationId, ?string $userMessage, ?string $agent = null): void
	{
		$run = new RunState($invocationId, $userMessage, $agent);
		$run->boundary = bin2hex(random_bytes(6));
		$run->syncKey = $invocationId;

		$lineage = $invocationId !== null ? ($this->lineage[$invocationId] ?? null) : null;
		$delegatedAgent = $lineage['delegatedAgent'] ?? null;

		if ($delegatedAgent !== null) {
			// Call limits are shared by every delegation to the same agent under one first run,
			// so delegating again does not hand out a fresh allowance.
			$countKey = $lineage['rootId'].'|'.$delegatedAgent;
			$run->userMessage = $lineage['userMessage'];
			$run->toolCalls = $this->delegatedToolCalls[$countKey] ??= new ArrayObject;
		}

		if ($invocationId !== null) {
			$this->runs[$invocationId] = $run;
		}

		$this->run = $run;
	}

	/**
	 * Start a run that resumes after a human approval. The approved calls run before any step,
	 * so the middleware has not seen this run yet. Steps after the resume carry the same
	 * invocation id, so the middleware keeps this run's boundary tag and call counts.
	 */
	public function beginResume(string $invocationId, ?string $userMessage, ?string $agent = null): void
	{
		$this->begin($invocationId, $userMessage, $agent);
		$this->run->resuming = true;
	}

	/**
	 * Whether the given invocation is a run that resumed after a human approval.
	 */
	public function resuming(?string $invocationId): bool
	{
		return $this->run->resuming && $invocationId !== null && $invocationId === $this->run->invocationId;
	}

	/**
	 * Make the run of this step current, starting it when it is one we have not seen. Safe to call
	 * from several guard middlewares on the same step: only the first call starts the run.
	 */
	public function sync(PendingStep $step, ?string $agent = null): void
	{
		// laravel/ai gives every prompt an invocation id. Without one (a hand-built step), the
		// first step's messages identify the run, so a second guard middleware on the same
		// step does not restart it and change the boundary tag.
		$messages = $step->messages;
		$last = end($messages);
		$key = $step->invocationId
			?? ($step->isFirstStep() ? 'step:'.count($messages).':'.(is_object($last) ? spl_object_id($last) : md5(serialize($last))) : $this->run->syncKey);

		if ($key !== $this->run->syncKey) {
			// Only an invocation id is reliable enough to bring an earlier run back: a key built
			// from a hand-built step's messages can repeat.
			$knownRun = $step->invocationId !== null ? ($this->runs[$step->invocationId] ?? null) : null;

			if ($knownRun !== null) {
				$this->run = $knownRun;
			} else {
				$userMessage = self::latestUserMessage($messages);

				$this->begin($step->invocationId, $userMessage, $agent);
				$this->run->syncKey = $key;
			}
		}

		if ($agent !== null && $this->run->agent === null) {
			$this->run->agent = $agent;
		}
	}

	/**
	 * A view fixed on the current run. It keeps pointing at that run when another one becomes current.
	 */
	public function pinned(): self
	{
		$view = new self;
		$view->run = $this->run;

		return $view;
	}

	/**
	 * A view of the run with this invocation id, or null when the guard has not started it.
	 */
	public function forInvocation(string $invocationId): ?self
	{
		$run = $this->runs[$invocationId] ?? null;

		if ($run === null) {
			return null;
		}

		$view = new self;
		$view->run = $run;

		return $view;
	}

	/**
	 * Make the run behind a view current again, for code that reads the shared context while
	 * that run's tool is running.
	 */
	public function activate(self $view): void
	{
		$this->run = $view->run;
	}

	/**
	 * The newest message written by the user. Tool results are a separate role, so text the
	 * model read from a document or a tool can never stand in for the user's request.
	 *
	 * @param  array<int, mixed>  $messages
	 */
	public static function latestUserMessage(array $messages): ?string
	{
		foreach (array_reverse($messages) as $message) {
			$message = $message instanceof Message ? $message : Message::tryFrom($message);

			if ($message->role === MessageRole::User) {
				return $message->content;
			}
		}

		return null;
	}

	/**
	 * Set the user's message explicitly, for agents that are run without the guard middleware.
	 */
	public function setUserMessage(?string $userMessage): void
	{
		$this->run->userMessage = $userMessage;
	}

	public function holdStream(): void
	{
		$this->run->holdsStream = true;
	}

	public function holdsStream(): bool
	{
		return $this->run->holdsStream;
	}

	public function invocationId(): ?string
	{
		return $this->run->invocationId;
	}

	/**
	 * What the user wrote, without any document marked as untrusted inside it.
	 */
	public function userMessage(): ?string
	{
		$message = $this->run->userMessage;

		return $message === null ? null : UntrustedContent::strip($message);
	}

	/**
	 * Random per run; names the tag that marks untrusted content.
	 */
	public function boundary(): string
	{
		return $this->run->boundary ??= bin2hex(random_bytes(6));
	}

	public function agent(): ?string
	{
		return $this->run->agent;
	}

	public function callsFor(string $tool): int
	{
		return $this->run->toolCalls[$tool] ?? 0;
	}

	public function recordCall(string $tool): void
	{
		$this->run->toolCalls[$tool] = $this->callsFor($tool) + 1;
	}
}
