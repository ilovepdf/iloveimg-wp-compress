# Verify Report: bulk-skip-processed

## Round 1

**Round 1 Verdict: FAIL**
> FAIL on any CRITICAL/HIGH finding (reviewer or security) OR any failing test/build/lint.
> PASS otherwise.

Tasks: 9/10 complete. Incomplete: 3.4 Manual browser checklist (user-owned). This is the only planned evidence
for the client-side scenarios, so it is tracked as R1-SC1 rather than as cleanup.

Area context: none resolved for the changed files (`sdd-batch.js --area-files` returned `areaContext: []`, no warnings).
Project map was STALE at verify time; agents were told to verify paths against source.

---

## Spec Compliance (crombie-reviewer)

Evidence "probe" = `tests/manual/verify-bulk-skip.php`, run by crombie-worker this round via WP-CLI: `[OK] all checks`.
There is no automated JS test infrastructure, so client-only scenarios can only be covered by checklist 3.4.

| Requirement | Scenario | Evidence (code / test) | Result |
|-------------|----------|------------------------|--------|
| Server refuses to re-compress a compressed image | Direct request for a compressed image | `admin/Ilove_Img_Compress_Process.php:71-82` / probe (a) | COMPLIANT |
| Server refuses to re-compress a compressed image | Compressed image whose status was reset | `Ilove_Img_Compress_Process.php:71-82` / probe (b) | COMPLIANT |
| Server refuses to re-compress a compressed image | Image only watermarked by the sibling plugin | `Ilove_Img_Compress_Process.php:71-82` / probe (h) | COMPLIANT |
| Server refuses to re-compress a compressed image | Restored image can be compressed again | `Ilove_Img_Compress_Process.php:71-82` / probe (i) (simulates restore by deleting meta) | COMPLIANT |
| Server refuses a second job for an in-flight image | Bulk selection includes an image being compressed | `Ilove_Img_Compress_Process.php:84-89`, `:268-273` / probe (e) | COMPLIANT |
| Server refuses a second job for an in-flight image | Queued image is retried | `is_running()` `Ilove_Img_Compress_Process.php:268-273` / probe (g) | COMPLIANT |
| Server refuses a second job for an in-flight image | Compressed image with no savings | server `Ilove_Img_Compress_Process.php:71-82` / probe (c); client click path `dev/js/compress/index.js:127` untested | PARTIAL |
| Server refuses a second job for an in-flight image | Stale in-flight image | `Ilove_Img_Compress_Process.php:84-89` / probe (f) | COMPLIANT |
| Authorization is unchanged | Unauthorized request for a compressed image | `admin/Ilove_Img_Compress_Plugin.php:290-301` (guard order untouched) / probe handler check: invalid nonce → no marker | COMPLIANT |
| Bulk action skips compressed images | Mixed selection | `dev/js/bulk/index.js:48-65`, `:163-183` / — | UNTESTED |
| Bulk action skips compressed images | Only compressed images selected | `dev/js/bulk/index.js:72-76` / — | UNTESTED |
| Bulk action skips compressed images | Selection includes an image changed after the page loaded | `dev/js/bulk/queue.js:208-210` / server marker: probe handler check; browser: — | UNTESTED |
| Bulk action skips compressed images | Selection includes failures | `dev/js/bulk/index.js:178-181` / — | UNTESTED |
| Bulk action skips compressed images | Non-image attachments in the selection | server: probe (j); client pre-filter `dev/js/bulk/index.js:48-65` untested | PARTIAL |
| Bulk action skips compressed images | Plugin's own media page | shared `attachBulkInterceptor` (own-page row markup not confirmed) / — | UNTESTED |
| Bulk UI leaves no stuck rows | Skipped row after a bulk run | `dev/js/bulk/queue.js` skip → `onFileDone(id, true, html)` / — | UNTESTED |
| Single and "Compress all" do not regress | Single action on an uncompressed image | early returns only / — | UNTESTED |
| Single and "Compress all" do not regress | Compress all | `runQueue` reused, extra result key / — | UNTESTED |

Compliance summary: 8/18 scenarios compliant (2 PARTIAL, 8 UNTESTED, 0 MISSING).

- R1-SC1 HIGH — 8 client-side scenarios are UNTESTED (Mixed selection; Only compressed images selected; Selection
  includes an image changed after the page loaded; Selection includes failures; Plugin's own media page; Skipped row
  after a bulk run; Single action on an uncompressed image; Compress all). The code reads correctly per the reviewer,
  but no test has run → complete the browser checklist in task 3.4 and re-verify.
- R1-SC2 MEDIUM — 2 scenarios PARTIAL (Compressed image with no savings; Non-image attachments in the selection):
  the server side is probe-tested, the client side is not → covered by the same checklist 3.4.

---

## Code Review (crombie-reviewer)

Reviewer verdict: APPROVE_WITH_COMMENTS

`code-scan.js` was not run by the reviewer (its output was truncated and not re-run), so there are no scanner findings.

### Critical 🔴 / High 🟠 (blocks merge — introduced by this change)
- None.

### Medium 🟡 / Low 🟢
- R1-CR1 MEDIUM `dev/js/compress/index.js:127-131` — a skipped single click shows "Image compressed successfully."
  even though nothing was compressed → show a distinct notice (e.g. "Image already compressed.") or no notice for
  skips. Not a spec violation: the spec only requires that the row shows details and not "Could not compress image".
- R1-CR2 LOW `dev/js/bulk/queue.js` — the JSDoc of `settle( id, ok, html, wasSkipped )` has no `@param` for the new
  argument → add it.
- R1-CR3 LOW `admin/Ilove_Img_Compress_Process.php:71-82` — `(int)` cast on `compressed`: float/string values
  below 1 would count as not compressed. Unlikely edge case → acceptable as-is.
- Dismissed by orchestrator: the reviewer asked to confirm that no other caller of `compress()` treats the new
  "already being compressed" error as a real failure. A grep of `admin/` and the bootstrap finds a single caller,
  the AJAX handler at `admin/Ilove_Img_Compress_Plugin.php:305`. Not a finding.

### Pre-existing debt (not introduced by this change — does not block)
- None in the changed regions (reviewer).

---

## Security Audit (crombie-security)

Security verdict: CLEAN

### Critical 🔴 / High 🟠 (blocks deploy — introduced by this change)
- None. The skip branch is reached only after nonce → `upload_files` → `absint` + `edit_post`
  (`admin/Ilove_Img_Compress_Plugin.php:292-307`). The handler does not echo the meta. The early returns run before
  credentials are read or anything is written. The probe exits unless `WP_CLI` is defined, so it is safe to ship.

### Medium 🟡 / Low 🟢 / Pre-existing
- R1-SEC1 LOW `dev/js/common/rowStatus.js:41` — `isSkippedFragment` matches `'iloveimg-skipped'` anywhere in the
  body; user-controlled text in the done fragment could spoof the counter (UI integrity only) → match
  `'<span class="iloveimg-skipped"'`.
- R1-SEC2 LOW (pre-existing code) `dev/js/bulk/index.js:123,130` — `id` is concatenated into a jQuery selector →
  `parseInt( cb.value, 10 )` before use.
- R1-SEC3 LOW (pre-existing) `dev/js/common/backup/restoreFile.js:54,59` — `.html()` with server messages → `.text()`.
- R1-SEC4 LOW (pre-existing) `dev/js/compress/index.js:259` — `jQuery('<div>').html(data)` → `.text()` or sanitize.

Audit gap: the auditor saw `dev/js/bulk/queue.js` and `dev/js/compress/index.js` only through grep hits. The reviewer
read both in full.

---

## Test / Build / Lint (crombie-worker)

| Command | Exit | Result |
|---------|------|--------|
| `vendor/bin/phpstan analyse --memory-limit=-1` | 0 | `[OK] No errors` (16 files) |
| `vendor/bin/phpcs -s ./` | 2 | 10001 errors / 2862 warnings, all in 12 untracked `.claude/*.js` framework files |
| `vendor/bin/phpcs -s <3 changed PHP files>` | 0 | 0 errors / 0 warnings |
| `php -l` × 3 changed PHP files | 0 | No syntax errors |
| `npm run build` | 0 | build-css and build-js OK (`assets/` is gitignored, so `git status` shows no diff) |
| `wp-cli.phar eval-file tests/manual/verify-bulk-skip.php` (Local PHP 8.4, site MySQL socket) | 0 | `[OK] all checks / All checks passed.` (output tail only; no `[FAIL]` seen) |

Result: PASSED for every file in this change. The configured full-repo lint command fails.

Coverage: Not configured (no automated test suite).

- R1-TST1 LOW (environment, not introduced by this change) — the configured gate `vendor/bin/phpcs -s ./` exits 2
  only because it scans the untracked `.claude/` tooling. Strictly, a non-zero lint exit fails the round. The round
  already fails on R1-SC1, so this finding does not change the verdict. → exclude `.claude/` in the phpcs ruleset
  (or do not commit `.claude/`), so the gate is meaningful again.

### Area context (area-lint)

`node .claude/area-lint.js`: No findings (high 0, medium 0, low 0; `areas: []`).

---

## Deviations from Design (context only — not verdict criteria)

- 2.4: only the `isDoneFragment` check at ~127 classifies a trigger response and was changed; ~207 and ~274 are poll
  paths and were left as they were. The reviewer confirms this is correct.
- 1.2: the skipped branch is an `if` before the existing `elseif`/`else` chain and reaches the handler's single
  `wp_die()`. Equivalent to the design.
- 3.1: check (j) uses a PDF-MIME attachment that points at the same fixture file, removed in `finally`.
- 3.3: the probe runs through Local's bundled `wp-cli.phar` because `wp` is not on PATH; full-repo phpcs noise comes
  from `.claude/` (see R1-TST1).

Note: deviations are intentional divergences logged by workers. If reviewer or security flagged
one as a real issue, it appears in their sections above.

---

## Strengths ✅

- The server is the single source of truth. The client pre-filter is only an optimisation, and the server skip
  covers stale pages.
- The early returns write nothing and sit after the authorization guards.
- `is_running()` is small, and a stale job is not treated as running.
- The JS contract is clean: the marker check comes before the done check, the result is `{ succeeded, skipped, failed }`
  on every path (including `total === 0`), and a CONTRACT header documents the cross-repo marker.
- The probe is thorough. It makes no API calls, asserts that status, start time, meta, file hash and backup are
  unchanged, and always cleans up.

---

## Round 2 (after manual checklist — no code changes since Round 1)

**Round 2 Verdict: PASS**

No commits and no source changes since Round 1 (`git diff --stat` is identical; HEAD is still `7293e89a`). The Round 1
automated results (phpstan, scoped phpcs, `php -l`, build, WP-CLI probe, area-lint) therefore still apply and were not
re-run.

The user ran the task 3.4 browser checklist on 2026-12-21 against the built assets and reported every item OK.
tasks.md 3.4 and all of its sub-items are now `[x]` (10/10 tasks complete). Evidence type: manual, user-reported.

Scenarios now COMPLIANT (manual checklist): Mixed selection; Only compressed images selected; Selection includes an
image changed after the page loaded; Selection includes failures; Non-image attachments in the selection (client
side); Plugin's own media page; Skipped row after a bulk run; Compressed image with no savings (client click path);
Single action on an uncompressed image; Compress all; Restored image can be compressed again (re-checked in the
browser). Compliance summary: 18/18 scenarios compliant (8 via the probe, 8 via the manual checklist, 2 via
both: server via the probe, client via the checklist).

### Carried findings

| ID | Status |
|----|--------|
| R1-SC1 | RESOLVED (manual checklist 3.4) |
| R1-SC2 | RESOLVED (manual checklist 3.4) |
| R1-CR1 | OPEN |
| R1-CR2 | OPEN |
| R1-CR3 | OPEN |
| R1-SEC1 | OPEN |
| R1-SEC2 | OPEN |
| R1-SEC3 | OPEN (pre-existing) |
| R1-SEC4 | OPEN (pre-existing) |
| R1-TST1 | OPEN |

Verdict note on R1-TST1: the configured gate `vendor/bin/phpcs -s ./` still exits 2, and every error comes from the
untracked `.claude/` framework tooling, which is not part of this change. The same phpcs run scoped to the changed
files exits 0 with 0 errors. Under the rule for files this change did not touch, R1-TST1 is classified as
environment/pre-existing debt (LOW) and does not block. It should still be fixed by excluding `.claude/` in the phpcs
ruleset, so the gate stays meaningful.

No new findings.

---

## Round 3 (after fix for R1-CR1 — uncommitted working-tree change)

**Round 3 Verdict: PASS**

Fix: in `dev/js/compress/index.js` (~127-139), the single-file trigger `success` handler now checks
`isSkippedFragment( data )` first and shows `showAdminNotice( __( 'This image is already compressed.', 'iloveimg' ), 'info' )`.
A genuine compression (`else if ( isDoneFragment( data ) )`) keeps "Image compressed successfully." with type `success`.
Both branches keep the `notifiedIds` de-duplication and `refreshOverviewPanel()`. The orchestrator reviewed
`git diff dev/js/compress/index.js` and found only the intended hunk; the poll paths and the error branch are unchanged.
`showAdminNotice` accepts `info` (allowlist in `dev/js/components.js`). `npm run build` exit 0.

Evidence for the "Compressed image with no savings" scenario: the row-update behaviour checked in Round 2 is
unchanged. Only the notice text and type changed, and no browser re-check has been done for that yet.

### Carried findings

| ID | Status |
|----|--------|
| R1-CR1 | RESOLVED |
| R1-CR2 | OPEN |
| R1-CR3 | OPEN |
| R1-SEC1 | OPEN |
| R1-SEC2 | OPEN |
| R1-SEC3 | OPEN (pre-existing) |
| R1-SEC4 | OPEN (pre-existing) |
| R1-TST1 | OPEN |

No new findings.

---

# Final Verdict

**Verdict: PASS**

| ID | Severity | Status |
|----|----------|--------|
| R1-CR2 | LOW | OPEN |
| R1-CR3 | LOW | OPEN |
| R1-SEC1 | LOW | OPEN |
| R1-SEC2 | LOW | OPEN |
| R1-SEC3 | LOW | OPEN |
| R1-SEC4 | LOW | OPEN |
| R1-TST1 | LOW | OPEN |
