# Token Tracker: ia209875-1562-image-cache-busting

> Best-effort record of token usage for this SDD run. Missing data renders as
> `[unavailable]` and NEVER blocks the flow. Sub-agent tokens come from each Task
> completion notification's `usage` block; the orchestrator total is parsed post-hoc from
> the local session transcript JSONL (`[unavailable]` on failure).

**Status**: complete
**Generated**: 2026-12-17

## Per-agent / per-phase

| Phase | Agent | Model / Tier | Tokens | Tool uses | Duration | Tasks covered |
|-------|-------|--------------|--------|-----------|----------|---------------|
| apply | crombie-worker-js | [unavailable] | 23,323 | 6 | 19s | 3.3,3.4,3.5 |
| apply | crombie-worker-php | [unavailable] | 39,244 | 4 | 42s | 1.1,1.2,1.3,2.1,3.1,3.2 |
| apply | crombie-worker-tests | [unavailable] | 59,622 | 14 | 165s | 4.1,4.2,4.3,4.4,5.1 |
| verify | crombie-reviewer | claude-sonnet-5-5 / sonnet | 33,046 | 4 | 32s | — |
| verify | crombie-security-high | claude-sonnet-5-5 / sonnet | 51,162 | 13 | 57s | — |
| verify | crombie-worker | claude-sonnet-5-5 / sonnet | 18,943 | 6 | 28s | — |

## Orchestrator

| Scope | Model / Tier | Tokens (in / out) | Notes |
|-------|---------------|--------------------|-------|
| whole feature | [unavailable] | [unavailable] | Session transcript could not be located or parsed. |

## Aggregate

| Phase | Tokens |
|-------|--------|
| apply | 122,189 |
| verify | 103,151 |
| **Sub-agent total** | 225,340 |
| **Orchestrator total** | [unavailable] |
| **Grand total** | 225,340 (sub-agents only; orchestrator [unavailable]) |
