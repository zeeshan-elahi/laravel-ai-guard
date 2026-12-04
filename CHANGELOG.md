# Changelog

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
