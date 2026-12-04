<?php

namespace ZeeshanElahi\AiGuard\Policy;

use Laravel\Ai\Tools\Request;
use ZeeshanElahi\AiGuard\GuardContext;

/**
 * Several policies declared for one tool. A call must pass every one of them, and only fields
 * that every field list allows reach the model.
 */
class CombinedPolicy extends ToolPolicy
{
	/**
	 * @param  array<int, ToolPolicy>  $policies
	 */
	public function __construct(string $tool, protected array $policies)
	{
		parent::__construct($tool);
	}

	public function evaluate(
		Request $request,
		GuardContext $context,
		?string $toolName = null,
		?array $declaredArguments = null,
		?array $declaredKeys = null,
	): PolicyDecision {
		foreach ($this->policies as $policy) {
			$decision = $policy->evaluate($request, $context, $toolName, $declaredArguments, $declaredKeys);

			if (! $decision->allowed) {
				return $decision;
			}
		}

		return PolicyDecision::allow();
	}

	public function returnFields(): ?array
	{
		$allowed = null;

		foreach ($this->policies as $policy) {
			$fields = $policy->returnFields();

			if ($fields === null) {
				continue;
			}

			$allowed = $allowed === null ? $fields : $this->overlap($allowed, $fields);
		}

		return $allowed;
	}

	/**
	 * The paths both lists allow. A path covers every path below it, so the narrower one is kept.
	 *
	 * @param  array<int, string>  $first
	 * @param  array<int, string>  $second
	 * @return array<int, string>
	 */
	protected function overlap(array $first, array $second): array
	{
		$overlap = [];

		foreach ($first as $firstPath) {
			foreach ($second as $secondPath) {
				if ($firstPath === $secondPath || str_starts_with($firstPath, $secondPath.'.')) {
					$overlap[] = $firstPath;
				} elseif (str_starts_with($secondPath, $firstPath.'.')) {
					$overlap[] = $secondPath;
				}
			}
		}

		return array_values(array_unique($overlap));
	}
}
