<?php

namespace ZeeshanElahi\AiGuard;

use ArrayObject;

/**
 * What the guard knows about one agent run. Each run has its own, so an agent prompted from
 * inside another run cannot overwrite the state of the run that prompted it.
 */
class RunState
{
	public ?string $syncKey = null;

	public ?string $boundary = null;

	public bool $resuming = false;

	/**
	 * @param  ArrayObject<string, int>  $toolCalls  runs per tool name, shared by repeated delegations to one agent
	 */
	public function __construct(
		public ?string $invocationId = null,
		public ?string $userMessage = null,
		public ?string $agent = null,
		public ArrayObject $toolCalls = new ArrayObject,
	) {}
}
