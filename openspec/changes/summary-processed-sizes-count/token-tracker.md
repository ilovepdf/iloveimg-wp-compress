# Token Tracker: summary-processed-sizes-count

> Best-effort record of token usage for this SDD run. Missing data renders as
> `[unavailable]` and NEVER blocks the flow. Sub-agent tokens come from each Task
> completion notification's `usage` block; the orchestrator total is parsed post-hoc from
> the local session transcript JSONL (`[unavailable]` on failure).

**Status**: partial (through apply)
**Generated**: 2026-12-30

## Per-agent / per-phase

| Phase | Agent | Model / Tier | Tokens | Tool uses | Duration | Tasks covered |
|-------|-------|--------------|--------|-----------|----------|---------------|
| explore | crombie-explore-medium | claude-haiku-5-5 / haiku | 58,199 | 16 | 56s | — |
| design | crombie-architect | claude-opus-5-5 / opus | 95,192 | 26 | 235s | — |
| apply | crombie-worker-high | claude-sonnet-5-5 / sonnet | [unavailable] | [unavailable] | [unavailable] | 1.1,2.1,2.2,3.1,4.1 |
| apply | crombie-worker-high | claude-sonnet-5-5 / sonnet | [unavailable] | [unavailable] | [unavailable] | 5.1,5.2,5.3,5.4 |
| apply | crombie-worker-high | claude-sonnet-5-5 / sonnet | [unavailable] | [unavailable] | [unavailable] | 6.1,6.2,6.3 |

## Orchestrator

| Scope | Model / Tier | Tokens (in / out) | Notes |
|-------|---------------|--------------------|-------|
| whole feature | [unavailable] | [unavailable] | Not yet captured (captured at sdd-archive finalize) |

## Aggregate

| Phase | Tokens |
|-------|--------|
| explore | 58,199 |
| design | 95,192 |
| apply | [unavailable] |
| **Sub-agent total** | 153,391 (partial) |
| **Orchestrator total** | [unavailable] |
| **Grand total** | 153,391 (sub-agents only; orchestrator [unavailable]) |
