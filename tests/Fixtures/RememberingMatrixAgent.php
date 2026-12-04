<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Conversational;

/**
 * The matrix agent, with its conversation kept in the SDK's database store.
 */
class RememberingMatrixAgent extends MatrixAgent implements Conversational
{
	use RemembersConversations;
}
