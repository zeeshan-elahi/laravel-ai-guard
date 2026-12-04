<?php

namespace ZeeshanElahi\AiGuard\Listeners;

use Laravel\Ai\Events\PromptingAgent;
use ZeeshanElahi\AiGuard\GuardContext;

/**
 * Recognises a run that resumes after a human approval. The SDK runs the approved calls before
 * the first step, so the guard middleware never sees them; this listener starts the run first,
 * with the user's original message, so they can be checked.
 */
class TrackResumedRuns
{
	public function handle(PromptingAgent $event): void
	{
		$prompt = $event->prompt;

		if (! $prompt->hasApprovalDecisions()) {
			return;
		}

		$userMessage = TrackRuns::userMessage($prompt);
		$agentClass = $prompt->agent::class;

		app(GuardContext::class)->beginResume($event->invocationId, $userMessage, $agentClass);
	}
}
