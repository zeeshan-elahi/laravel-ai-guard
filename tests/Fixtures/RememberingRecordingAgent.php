<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Conversational;

/**
 * The recording agent, with its conversation kept in the SDK's database store.
 */
class RememberingRecordingAgent extends RecordingAgent implements Conversational
{
	use RemembersConversations;
}
