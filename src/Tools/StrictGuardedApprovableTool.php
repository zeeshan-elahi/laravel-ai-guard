<?php

namespace ZeeshanElahi\AiGuard\Tools;

use Laravel\Ai\Attributes\Strict;

/**
 * The wrapper for a tool marked Strict, so the SDK keeps asking for a strict schema.
 */
#[Strict]
class StrictGuardedApprovableTool extends GuardedApprovableTool {}
