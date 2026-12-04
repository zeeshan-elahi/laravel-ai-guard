<?php

namespace ZeeshanElahi\AiGuard\Output;

use Generator;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Laravel\Ai\Streaming\Events\ToolInputDelta;
use Laravel\Ai\Streaming\Events\ToolInputError;

/**
 * Sends the events of a step that was held back, once its response has been checked. Text,
 * reasoning and tool calls are taken from the checked response; arguments streamed piece by
 * piece are not sent at all.
 */
class HeldStream
{
	/**
	 * @param  \Closure(array<mixed>): array<mixed>  $cleanData  checks data a provider tool reported
	 */
	public function __construct(protected \Closure $cleanData) {}

	/**
	 * @param  array<int, StreamEvent>  $events
	 * @return Generator<int, StreamEvent>
	 */
	public function release(array $events, ?StepResponse $response): Generator
	{
		$text = $response?->text ?? '';
		$reasoning = $response?->reasoning ?? '';
		$calls = [];

		foreach ($response?->toolCalls ?? [] as $toolCall) {
			$calls[$toolCall->id] = $toolCall;
		}

		foreach ($events as $event) {
			if ($event instanceof TextDelta) {
				// The whole checked text goes out in place of the first piece.
				if ($text !== '') {
					yield $this->textDelta($event, $text);
					$text = '';
				}
			} elseif ($event instanceof ReasoningDelta) {
				if ($reasoning !== '') {
					yield $this->reasoningDelta($event, $reasoning);
					$reasoning = '';
				}
			} elseif ($event instanceof ToolCallEvent) {
				$checkedCall = $calls[$event->toolCall->id] ?? null;

				if ($checkedCall !== null) {
					yield $this->toolCall($event, $checkedCall);
				}
			} elseif ($event instanceof ToolInputError) {
				yield $this->withoutInput($event);
			} elseif ($event instanceof ProviderToolEvent && str_ends_with($event->status, 'delta')) {
				// A fragment can't be checked on its own, and the finished item follows whole.
				continue;
			} elseif ($event instanceof ProviderToolEvent) {
				$copy = clone $event;
				$copy->data = ($this->cleanData)($event->data);

				yield $copy;
			} elseif (! $event instanceof ToolInputDelta) {
				yield $event;
			}
		}
	}

	protected function textDelta(TextDelta $event, string $text): TextDelta
	{
		$copy = clone $event;
		$copy->delta = $text;

		return $copy;
	}

	protected function reasoningDelta(ReasoningDelta $event, string $reasoning): ReasoningDelta
	{
		$copy = clone $event;
		$copy->delta = $reasoning;
		$copy->summary = null;

		return $copy;
	}

	protected function toolCall(ToolCallEvent $event, ToolCall $toolCall): ToolCallEvent
	{
		$copy = clone $event;
		$copy->toolCall = $toolCall;

		return $copy;
	}

	protected function withoutInput(ToolInputError $event): ToolInputError
	{
		$copy = clone $event;
		$copy->input = '';

		return $copy;
	}
}
