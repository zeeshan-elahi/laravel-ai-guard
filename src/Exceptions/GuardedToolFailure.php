<?php

namespace ZeeshanElahi\AiGuard\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Replaces an exception from a guarded tool, because the SDK shows its message to the model.
 * The message here is safe to show; the original exception is kept as the previous one.
 */
class GuardedToolFailure extends RuntimeException
{
	public function __construct(string $safeMessage, Throwable $original)
	{
		parent::__construct($safeMessage, 0, $original);
	}
}
