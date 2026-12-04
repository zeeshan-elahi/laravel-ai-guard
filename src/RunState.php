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

	/** @var array<string, true> hashes of the results of calls that ran unwrapped on resume */
	public array $resumedResults = [];

	/**
	 * @param  ArrayObject<string, int>  $toolCalls  runs per tool name, shared by repeated delegations to one agent
	 */
	public function __construct(
		public ?string $invocationId = null,
		public ?string $userMessage = null,
		public ?string $agent = null,
		public ArrayObject $toolCalls = new ArrayObject,
	) {}

	/** Whether streamed text is held back until checked, so nothing may stream around it. */
	public bool $holdsStream = false;
}
