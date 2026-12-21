# Token Tracker: bulk-skip-processed

> Best-effort record of token usage for this SDD run. Missing data renders as
> `[unavailable]` and NEVER blocks the flow. Sub-agent tokens come from each Task
> completion notification's `usage` block; the orchestrator total is parsed post-hoc from
> the local session transcript JSONL (`[unavailable]` on failure).

**Status**: complete
**Generated**: 2026-12-21

## Per-agent / per-phase

| Phase | Agent | Model / Tier | Tokens | Tool uses | Duration | Tasks covered |
|-------|-------|--------------|--------|-----------|----------|---------------|
| explore | explore-server | [unavailable] | 122,591 | 26 | 191s | — |
| explore | explore-client | [unavailable] | 77,349 | 26 | 73s | — |
| design | architect | [unavailable] | 77,939 | 29 | 191s | — |
| apply | crombie-worker-js | [unavailable] | 32,149 | 6 | 35s | 2.1,2.2,2.3,2.4 |
| apply | crombie-worker-php | [unavailable] | 52,088 | 10 | 114s | 1.1,1.2,3.1,3.2 |
| apply | crombie-worker-gates | [unavailable] | 24,466 | 11 | 54s | 3.3 |
| verify | crombie-reviewer | claude-sonnet-5-5 / sonnet | 34,464 | 6 | 39s | — |
| verify | crombie-security | claude-sonnet-5-5 / sonnet | 27,235 | 5 | 23s | — |
| verify | crombie-worker | claude-sonnet-5-5 / sonnet | [unavailable] | [unavailable] | [unavailable] | — |
| verify | crombie-worker-low | claude-sonnet-5-5 / sonnet | 19,413 | 6 | 33s | R1-CR1 |

## Orchestrator

| Scope | Model / Tier | Tokens (in / out) | Notes |
|-------|---------------|--------------------|-------|
| whole feature | [unavailable] | [unavailable] | Session transcript could not be located or parsed. |

## Aggregate

| Phase | Tokens |
|-------|--------|
| explore | 199,940 |
| design | 77,939 |
| apply | 108,703 |
| verify | 81,112 (partial) |
| **Sub-agent total** | 467,694 (partial) |
| **Orchestrator total** | [unavailable] |
| **Grand total** | 467,694 (sub-agents only; orchestrator [unavailable]) |
