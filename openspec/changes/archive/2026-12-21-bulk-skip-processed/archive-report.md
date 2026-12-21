# Archive Report: bulk-skip-processed

**Archived**: 2026-12-21 | **Branch**: fix/bulk-skip-processed | **Final verdict**: PASS

## Shipped
- The server no longer compresses an image that is already compressed (any processed size in `iloveimg_compress`,
  whatever its status). It also won't start a second job for an image that is still being compressed (and hasn't
  timed out). Both checks run after the existing nonce, `upload_files` and `edit_post` checks, and they write nothing.
- The "Compress" bulk action (media list view and plugin media page) filters out compressed images before sending,
  counts the images the server skipped, and shows one notice with compressed, skipped and failed counts. No rows are
  left with a spinner.
- When the single-row action skips an image, it shows an info notice ("already compressed") instead of the success
  notice (fix for R1-CR1).
- WP-CLI probe `tests/manual/verify-bulk-skip.php` for the server-side scenarios.

## Specs synced
| Domain | Action | Details |
|--------|--------|---------|
| bulk-processing | Created | 6 requirements, 18 scenarios (new main spec, copied from the change) |

## Retro
Signals recorded: 3 | baseline-excluded: 0 | malformed: 0

Metrics: verify rounds 3 | outliers 0

| Lesson | Scope | Area | Hits | Status | Pitfall | Check |
|--------|-------|------|------|--------|---------|-------|
| test-gate.phpcs-scans-tooling (proposed, not offered) | project | — | 1 | candidate | Full repo phpcs gate exits non zero because it also scans the untracked framework tooling under .claude/ | Exclude .claude/ in the phpcs ruleset so the full repo phpcs run reflects only plugin code |

No lessons were offered for promotion (none reached 2 hits).

### Pending promotion
None

## Follow-ups
- Mirror change in `iloveimg-wp-watermark` (`openspec/changes/bulk-skip-processed/`): keep both implementations aligned.
- R1-TST1 LOW: exclude `.claude/` in the phpcs ruleset so `vendor/bin/phpcs -s ./` is a meaningful gate again.
- R1-SEC1 LOW: `isSkippedFragment` should match `<span class="iloveimg-skipped"`, not the bare class name.
- R1-CR2 LOW: add the `@param` for `wasSkipped` to the `settle()` JSDoc in `dev/js/bulk/queue.js`.
- R1-CR3 LOW: `(int)` cast on `compressed` (accepted as-is).
- R1-SEC2 / R1-SEC3 / R1-SEC4 LOW (pre-existing): unparsed `id` in a jQuery selector; `.html()` with server data in
  `restoreFile.js` and `compress/index.js`.
- Round 3 notice change (info vs success) has not been re-checked in a browser.
- The implementation is still uncommitted on `fix/bulk-skip-processed`.
