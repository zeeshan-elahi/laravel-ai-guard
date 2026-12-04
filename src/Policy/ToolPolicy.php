<?php

namespace ZeeshanElahi\AiGuard\Policy;

use Closure;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use ZeeshanElahi\AiGuard\GuardContext;

/**
 * Deterministic rules for one tool. Every rule is checked in code before the tool runs;
 * none of them asks the model for its opinion.
 */
class ToolPolicy
{
	protected bool $denied = false;

	protected ?string $denyReason = null;

	/** @var array<int, string>|null */
	protected ?array $intentKeywords = null;

	/** @var array<int, string> */
	protected array $argumentsFromUser = [];

	protected ?int $maxCalls = null;

	/** @var array<string, mixed> */
	protected array $rules = [];

	/** @var array<int, array{Closure, string}> */
	protected array $conditions = [];

	/** @var array<int, string>|null */
	protected ?array $returnFields = null;

	/**
	 * @param  string  $tool  the tool's class basename or the name the model sees
	 */
	public function __construct(public readonly string $tool) {}

	public function matches(string $toolName, string $toolClass): bool
	{
		return $this->tool === $toolName || $this->tool === class_basename($toolClass) || $this->tool === $toolClass;
	}

	/**
	 * Start a policy for a tool, by class name or by the tool's name as the model sees it.
	 */
	public static function for(string $tool): self
	{
		return new self($tool);
	}

	/**
	 * Never run this tool.
	 */
	public function deny(string $reason = 'This tool is disabled.'): self
	{
		$this->denied = true;
		$this->denyReason = $reason;

		return $this;
	}

	/**
	 * Run only when the user's own message contains at least one of these words or phrases.
	 * Text inside wrapped documents and tool results does not count. An empty list blocks.
	 *
	 * @param  array<int, string>  $keywords
	 */
	public function requiresUserIntent(array $keywords): self
	{
		$this->intentKeywords = array_values(array_filter(array_map('trim', $keywords), 'strlen'));

		return $this;
	}

	/**
	 * Each named argument must appear, as typed, in the user's own message. Stops a planted
	 * instruction from pointing the tool at a record the user never mentioned.
	 *
	 * @param  array<int, string>  $arguments
	 */
	public function argumentsFromUserMessage(array $arguments): self
	{
		$this->argumentsFromUser = array_values($arguments);

		return $this;
	}

	/**
	 * Allow at most this many runs of the tool per agent invocation.
	 */
	public function maxCallsPerRun(int $max): self
	{
		$this->maxCalls = max(0, $max);

		return $this;
	}

	/**
	 * Laravel validation rules for the tool's arguments, on top of the JSON schema.
	 *
	 * @param  array<string, mixed>  $rules
	 */
	public function validate(array $rules): self
	{
		$this->rules = $rules;

		return $this;
	}

	/**
	 * A custom rule: the callback receives the tool request and the guard context and returns true to allow.
	 */
	public function when(Closure $condition, string $reason): self
	{
		$this->conditions[] = [$condition, $reason];

		return $this;
	}

	/**
	 * Only these fields of the tool's JSON result reach the model. Dot paths; a path into a
	 * list applies to every item. A result that is not JSON is withheld.
	 *
	 * @param  array<int, string>  $fields
	 */
	public function onlyReturnFields(array $fields): self
	{
		$this->returnFields = array_values($fields);

		return $this;
	}

	/**
	 * @return array<int, string>|null
	 */
	public function returnFields(): ?array
	{
		return $this->returnFields;
	}

	/**
	 * The argument names a tool declares in its schema.
	 *
	 * @return array<int, string>
	 */
	public static function declaredArguments(Tool $tool): array
	{
		$schema = $tool->schema(new JsonSchemaTypeFactory);

		return array_map('strval', array_keys($schema));
	}

	/**
	 * The names of the object properties declared below each argument, as dot paths. A key at
	 * one of these paths comes from the schema; any other key is a value the model chose.
	 *
	 * @return array<int, string>
	 */
	public static function declaredKeys(Tool $tool): array
	{
		$schema = $tool->schema(new JsonSchemaTypeFactory);
		$paths = [];

		foreach ($schema as $name => $type) {
			$definition = is_object($type) ? $type->toArray() : (array) $type;
			$below = self::keyPaths($definition, (string) $name);
			array_push($paths, ...$below);
		}

		return $paths;
	}

	/**
	 * @param  array<string, mixed>  $definition
	 * @return array<int, string>
	 */
	protected static function keyPaths(array $definition, string $path): array
	{
		$paths = [];
		$properties = (array) ($definition['properties'] ?? []);

		foreach ($properties as $name => $property) {
			$childPath = $path.'.'.$name;
			$childDefinition = is_object($property) ? $property->toArray() : (array) $property;
			$below = self::keyPaths($childDefinition, $childPath);
			array_push($paths, $childPath, ...$below);
		}

		$items = $definition['items'] ?? null;

		if ($items !== null) {
			$itemDefinition = is_object($items) ? $items->toArray() : (array) $items;
			$below = self::keyPaths($itemDefinition, $path);
			array_push($paths, ...$below);
		}

		return $paths;
	}

	/**
	 * Judge a tool the app never runs, such as one hosted by the provider, before it is offered
	 * to the model. Only rules that need no call can be met; any other rule refuses the tool.
	 */
	public function evaluateBeforeCall(GuardContext $context): PolicyDecision
	{
		if ($this->denied) {
			return PolicyDecision::block('deny', $this->denyReason ?? 'This tool is disabled.');
		}

		$userMessage = (string) $context->userMessage();

		if ($this->intentKeywords !== null && ! $this->mentionsAny($userMessage, $this->intentKeywords)) {
			return PolicyDecision::block('user_intent', 'The user did not ask for this action in their own message.');
		}

		$needsTheCall = (
			$this->argumentsFromUser !== [] ||
			$this->maxCalls !== null ||
			$this->rules !== [] ||
			$this->conditions !== [] ||
			$this->returnFields !== null
		);

		if ($needsTheCall) {
			return PolicyDecision::block('unenforceable', 'This policy has rules that cannot be checked for a provider-hosted tool.');
		}

		return PolicyDecision::allow();
	}

	/**
	 * @param  string|null  $toolName  the name the model calls the tool by; used for the per-run call count
	 * @param  array<int, string>|null  $declaredArguments  the tool's own argument names, when known
	 * @param  array<int, string>|null  $declaredKeys  property paths below those arguments, from the schema
	 */
	public function evaluate(
		Request $request,
		GuardContext $context,
		?string $toolName = null,
		?array $declaredArguments = null,
		?array $declaredKeys = null,
	): PolicyDecision {
		if ($this->denied) {
			return PolicyDecision::block('deny', $this->denyReason ?? 'This tool is disabled.');
		}

		$userMessage = (string) $context->userMessage();

		if ($this->intentKeywords !== null && ! $this->mentionsAny($userMessage, $this->intentKeywords)) {
			return PolicyDecision::block('user_intent', 'The user did not ask for this action in their own message.');
		}

		foreach ($this->argumentsFromUser as $argument) {
			// A tool that declares no arguments gives nothing to compare the name with, so there the
			// call must at least carry it.
			$isUnknown = (
				$declaredArguments !== null &&
				! in_array($argument, $declaredArguments, true) &&
				($declaredArguments !== [] || ! array_key_exists($argument, $request->all()))
			);

			// A misspelt argument name would otherwise leave nothing to check.
			if ($isUnknown) {
				return PolicyDecision::block('unknown_argument', "The policy names an argument '{$argument}' that this tool does not have.");
			}

			$given = $request->all()[$argument] ?? null;
			$knownKeys = $declaredKeys ?? [];

			foreach ($this->modelValues($given, $argument, $knownKeys) as $value) {
				if (! $this->contains($userMessage, $value)) {
					return PolicyDecision::block(
						'argument_not_from_user',
						"The value given for '{$argument}' does not appear in the user's own message.",
					);
				}
			}
		}

		if ($this->maxCalls !== null && $context->callsFor($toolName ?? $this->tool) >= $this->maxCalls) {
			return PolicyDecision::block('max_calls', "This tool may run at most {$this->maxCalls} time(s) per request.");
		}

		if ($this->rules !== []) {
			$validator = Validator::make($request->all(), $this->rules);

			if ($validator->fails()) {
				return PolicyDecision::block('validation', implode(' ', $validator->errors()->all()));
			}
		}

		foreach ($this->conditions as [$condition, $reason]) {
			if ($condition($request, $context) !== true) {
				return PolicyDecision::block('condition', $reason);
			}
		}

		return PolicyDecision::allow();
	}

	/**
	 * @param  array<int, string>  $needles
	 */
	protected function mentionsAny(string $haystack, array $needles): bool
	{
		foreach ($needles as $needle) {
			$pattern = '/(?<![\p{L}\p{N}])'.preg_quote($needle, '/').'(?![\p{L}\p{N}])/iu';

			if (preg_match($pattern, $haystack) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whole-value match. A dot, dash, underscore, at sign or plus joins what is on both sides of
	 * it, so "12" does not match "ORD-12" or "3.12", and "bob@acme.com" does not match
	 * "bob@acme.com.au". An apostrophe joins what comes before it, and between digits a comma,
	 * slash or colon does too, as in "1,200", a date or a time.
	 */
	protected function contains(string $haystack, string $needle): bool
	{
		$needle = $this->normalise($needle);

		if ($needle === '') {
			return false;
		}

		$startsClean = '(?<![\p{L}\p{N}])(?<![\p{L}\p{N}][.\-_@+\'])';
		$endsClean = '(?![\p{L}\p{N}])(?![.\-_@+][\p{L}\p{N}])';

		if (preg_match('/^\p{N}/u', $needle) === 1) {
			$startsClean .= '(?<!\p{N}[,\/:])';
		}

		if (preg_match('/\p{N}$/u', $needle) === 1) {
			$endsClean .= '(?![,\/:]\p{N})';
		}
		$pattern = '/'.$startsClean.preg_quote($needle, '/').$endsClean.'/u';

		return preg_match($pattern, $this->normalise($haystack)) === 1;
	}

	protected function normalise(string $value): string
	{
		return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
	}

	/**
	 * Everything in an argument that the model chose: values, and any key the schema does not
	 * declare. A boolean counts as the word "true" or "false".
	 *
	 * @param  array<int, string>  $declaredKeys
	 * @return array<int, string>
	 */
	protected function modelValues(mixed $value, string $path, array $declaredKeys): array
	{
		if (is_array($value)) {
			$isList = array_is_list($value);
			$found = [];

			foreach ($value as $key => $item) {
				$childPath = $isList ? $path : $path.'.'.$key;

				if (! $isList && ! in_array($childPath, $declaredKeys, true)) {
					$found[] = (string) $key;
				}

				$below = $this->modelValues($item, $childPath, $declaredKeys);
				array_push($found, ...$below);
			}

			return $found;
		}

		if (is_bool($value)) {
			return [$value ? 'true' : 'false'];
		}

		if (is_string($value) || is_int($value) || is_float($value)) {
			return trim((string) $value) === '' ? [] : [(string) $value];
		}

		return [];
	}
}
