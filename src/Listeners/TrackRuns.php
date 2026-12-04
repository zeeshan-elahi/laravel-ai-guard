<?php

namespace ZeeshanElahi\AiGuard\Listeners;

use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use ZeeshanElahi\AiGuard\GuardContext;

/**
 * Records every prompted run and the run it was prompted from, so a sub-agent is judged against
 * the user's message and not against the task it was handed.
 */
class TrackRuns
{
	public function handle(PromptingAgent $event): void
	{
		$prompt = $event->prompt;
		$parentInvocationId = $prompt->parentInvocationId;
		$userMessage = self::userMessage($prompt);
		$agentClass = $prompt->agent::class;

		app(GuardContext::class)->track($event->invocationId, $parentInvocationId, $userMessage, $agentClass);
	}

	/**
	 * The user's message behind a prompt. A resume adds no new one, so it is the newest one in the
	 * history, read in the same order the SDK uses to build the history it resumes from.
	 */
	public static function userMessage(AgentPrompt $prompt): ?string
	{
		if (! $prompt->hasApprovalDecisions()) {
			return $prompt->prompt;
		}

		$history = self::history($prompt);

		return GuardContext::latestUserMessage($history);
	}

	/**
	 * The history a resume continues from.
	 *
	 * @return array<int, mixed>
	 */
	public static function history(AgentPrompt $prompt): array
	{
		$agent = $prompt->agent;
		$adHocMessages = $prompt->messages ?? [];
		$conversationMessages = $agent instanceof Conversational ? $agent->messages() : [];

		return [...$adHocMessages, ...$conversationMessages];
	}
}
