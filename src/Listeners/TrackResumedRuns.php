<?php

namespace ZeeshanElahi\AiGuard\Listeners;

use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use ZeeshanElahi\AiGuard\GuardContext;

/**
 * Recognises a run that resumes after a human approval. The SDK runs the approved calls before
 * the first step, so the guard middleware never sees them; this listener starts the run first,
 * with the user's original message, so they can be checked.
 */
class TrackResumedRuns
{
	protected const FAILURE_PREFIX = 'The tool call failed: ';

	public function handle(PromptingAgent $event): void
	{
		$prompt = $event->prompt;

		if (! $prompt->hasApprovalDecisions()) {
			return;
		}

		$userMessage = TrackRuns::userMessage($prompt);
		$agentClass = $prompt->agent::class;

		$context = app(GuardContext::class);
		$context->beginResume($event->invocationId, $userMessage, $agentClass);

		// Calls made before the pause belong to the same request, so they still count.
		foreach ($this->callsBeforePause($prompt) as $toolName) {
			$context->recordCall($toolName);
		}
	}

	/**
	 * The tools that ran since the user's latest message, read from the history being resumed.
	 *
	 * @return array<int, string>
	 */
	protected function callsBeforePause(AgentPrompt $prompt): array
	{
		$history = TrackRuns::history($prompt);
		$blockedTemplate = (string) config('ai-guard.blocked_message');
		$blockedPrefix = explode(':reason', $blockedTemplate)[0];
		$calls = [];

		foreach ($history as $message) {
			// The database store returns a user's turn as a plain message.
			$role = ($message instanceof Message ? $message : Message::tryFrom($message))->role;

			if ($role === MessageRole::User) {
				$calls = [];
			}

			if (! $message instanceof ToolResultMessage) {
				continue;
			}

			foreach ($message->toolResults as $result) {
				$text = $result->text();
				$body = str_starts_with($text, self::FAILURE_PREFIX) ? substr($text, strlen(self::FAILURE_PREFIX)) : $text;
				$wasBlocked = ($blockedPrefix !== '' && str_starts_with($body, $blockedPrefix)) ? true : false;

				if (! $result->denied && ! $wasBlocked) {
					$calls[] = $result->name;
				}
			}
		}

		return $calls;
	}
}
