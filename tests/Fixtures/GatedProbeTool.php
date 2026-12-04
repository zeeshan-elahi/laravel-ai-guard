<?php

namespace ZeeshanElahi\AiGuard\Tests\Fixtures;

use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;

/**
 * The probe tool behind a human approval.
 */
class GatedProbeTool extends ProbeTool implements Approvable
{
	use InteractsWithApprovals;
}
