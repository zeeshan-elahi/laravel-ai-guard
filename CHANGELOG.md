# Changelog

## 0.2.2

Security fixes. Upgrade.

- A hand-off to a sub-agent was never wrapped: a parent's policy that denied, limited or required intent for it was ignored. Hand-offs now meet policies like any tool call, including when streamed or resumed after approval, and the sub-agent's answer reaches the parent marked as untrusted. With `tools.without_policy` set to `block`, every sub-agent now needs a policy. When a parent streams, a sub-agent that has `GuardOutput` or a field list on its hand-off runs to completion first instead of streaming.

- The result of a call resumed after a human approval reached the model unmarked, untrimmed, and with any secrets in it or in its error message. It is now cleaned before the model's next step; stored history is not changed. With the untrusted mark on, secrets are also removed from stored results that don't carry it, such as ones saved before the guard was added.
- Structured output and model reasoning are now checked by `GuardOutput`, streamed reasoning included.
- A tool that threw while running after a human approval put its secrets into the stored history and the response, and the failure was not audited. A validation error on that path is returned by the SDK as an ordinary result: its secrets are removed before the model reads it, but the stored copy keeps them and it is not audited as a failure.
- New optional link check, off by default and best effort: renders each answer with `league/commonmark` and reads the addresses in the result. New config key `output.links.parser_check` (default `false`).
- New `SafeHtml` class: `markdown()` renders an answer with its HTML shown as text, and `clean()` cleans HTML your app renders. Both keep links and images to allowed domains only.
- New requirements: `league/commonmark` and `symfony/html-sanitizer`.
- A held stream keeps the policies and strictness of an app's own sub-agent hand-off classes.
- New config key `output.stream` (default `pass`) and `GuardOutput` argument `holdStream`: with `hold`, streamed text is sent only after it has been checked.
- Call limits started again when a run resumed after an approval. Earlier calls in the resumed history now count.
- Bare `www.` links, including ones wrapped in underscores, and addresses with tabs or line breaks inside quotes, passed the link filter.
- `argumentsFromUserMessage()` now also checks booleans and any array key the schema doesn't declare.
- Provider-hosted tools can now be denied, or offered only when the user asks. A policy for one with rules that need the call removes it, and so does `tools.without_policy` set to `block` when no policy names it.
- New `userMessage` argument on `GuardTools`, for sub-agents the app resumes itself and queued agents.
- Tools deferred inside `ToolSearch` ran with no policy, field list, untrusted tag or audit row on providers that support tool search. They are now guarded.
- A document wrapped with `UntrustedContent::wrap()` inside the prompt counted as the user's own words. The user-message rules now ignore wrapped blocks.
- Only the first policy for a tool was applied. All of them now are.
- A policy naming an argument the tool doesn't have, or an empty `requiresUserIntent()` list, let the call through. Both now block.
- A policy that matches no tool is logged as `policy.unmatched`.
- New config key `tools.without_policy` (default `allow`); `block` refuses tools that no policy names.
- `GuardOutput` now removes links to other domains and other users' identifiers from tool-call arguments. Links the user typed are kept. New config key `output.links.in_tool_arguments` (default `true`).
- A tool's exception message reached the model unmarked. Secrets are now removed and the message is marked as untrusted, or withheld for a tool with a field list. The exception your app sees is a `GuardedToolFailure` wrapping the original.
- `onlyReturnFields()` passed any text in front of the JSON. Only the `SimilaritySearch` line is kept.
- The untrusted-content notice now covers tags from earlier runs. If you published the config, update `untrusted.notice`.
- The link filter could be passed with a URL that continued after a quote or bracket, with a second URL glued to an allowed one, with Markdown or HTML written to dodge its patterns, or with encoded or escaped slashes. Every place a URL starts with a scheme, `www.` or `//` and a dotted or numeric host is now judged on its own, and one that can be read two ways counts as outside. It remains pattern matching: for example, an address written in HTML entities inside a `style` attribute is not read. Clean the HTML you show with `SafeHtml`, and see the limits in the README.
- A call refused while the SDK asked about approval could run unapproved if the policy's answer changed before it executed. It now stays refused.
- Policies in a second `GuardTools` middleware were ignored, and a resumed call was unchecked when the middleware was listed by class name.
- A policy naming an MCP server tool by class never applied.
- Adding an extra argument with the misspelt name passed the unknown-argument check.
- `argumentsFromUserMessage()` accepted part of a longer value, such as the tail of an email address.
- Validation messages and errors thrown by policy rules reached the model unmarked. Secrets could be written to the audit log.
- `#[Strict]` tools lost strict mode when guarded. The SDK's skill loader was marked as untrusted.
- Identifier checks now also cover numeric arguments, and your allowed-list closure runs only when something matches.

Behaviour changes: a secret-shaped value in the result of a call resumed after approval, such as a newly created API key, now reaches the model redacted; tool exceptions arrive as `GuardedToolFailure`, so exception handling keyed on the original class needs to look at `getPrevious()`; validation messages are marked, or withheld for a tool with a field list; a policy rule that throws now blocks the call; policies in a second guard middleware now apply; `argumentsFromUserMessage()` is stricter; URLs in tool arguments are filtered; the skill loader is exempt from `tools.without_policy`; external links in structured output are replaced, and a redacted number there becomes a string. A `GuardTools` subclass should override `declaredPolicies()`, not `policyFor()`.

Known limits are listed in the README: among them, streamed text is not filtered unless `output.stream` is `hold`, and the link filter is pattern matching.

## 0.2.1

Security fix for agents that prompt other agents. Upgrade if a guarded agent uses sub-agents, or prompts an agent from inside a tool.

- A sub-agent's `requiresUserIntent()` and `argumentsFromUserMessage()` rules checked the task written by the parent model, so planted text relayed into a task could satisfy them. They now check the user's own message.
- A guarded sub-agent overwrote the parent's guard state: later parent tool calls could be checked against the task, the parent's `maxCallsPerRun()` counts started again, and its boundary tag changed. Each run now keeps its own state.
- Behaviour change: a sub-agent can no longer act on a record the user never typed, and `maxCallsPerRun()` counts are shared by every delegation to the same agent class under one first run.

## 0.2.0

- Tool calls that need human approval are checked by their policy before the pause. A call the policy blocks is no longer sent to a reviewer.
- Calls that resume after an approval are checked again, on the arguments actually being run, including arguments edited with `Decision::edit()`. A blocked call does not run, and is logged as `tool.blocked` with `after_approval: true`.
- New config key `approvals.untrimmed_results` (default `block`): a resumed call to a tool with `onlyReturnFields()` is blocked unless set to `allow`.
- Requires `laravel/ai` 1.4.2 or newer.
- Behaviour change: reviewers no longer see calls the policy would block.

## 0.1.0

- First release.
