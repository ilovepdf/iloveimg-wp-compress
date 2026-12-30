# Tasks: Per-image size summary matches the detail and reports skipped/failed sizes

Spec ↔ design reconciled, no divergences (spec updated with the "size not generated" scenario, legacy wording and the 401 exception found during design). Sibling: `iloveimg-wp-watermark/openspec/changes/summary-processed-sizes-count/tasks.md`.

## Phase 1: Foundation

- [x] 1.1 In `admin/Ilove_Img_Compress_Resources.php` add the `SIZE_STATUS_*` / `SIZE_REASON_*` constants and `get_size_outcome()`, `is_size_compressed()`, `count_size_outcomes()` per design § Contracts and "One outcome helper" decision (stored status first, legacy derivation otherwise; non-array entries tolerated) [declares:SizeOutcome]

## Phase 2: Core Implementation

- [x] 2.1 In `admin/Ilove_Img_Compress_Resources.php` switch `get_sizes_compressed`, `get_saving`, `get_files_compressed`, `get_files_sizes` to the shared predicate; rework `render_compress_details()`: "Compressed X of Y sizes" (singular/plural) inside the unchanged `iloveimg_sizes_compressed` anchor, skipped/failed counts when > 0, per-row outcome + translated reason, `-<1%` for tiny savings, `—` when `initial` is 0 (no division), stray `</tr>` fixed; all output escaped [consumes:SizeOutcome]
- [x] 2.2 In `admin/Ilove_Img_Compress_Process.php` record an outcome for every size (not selected / no URL / non-`full` size with `$image[3]` false / missing file → skipped; result not smaller → skipped not_reduced), extract `protected compress_file()`, per-size try/catch with `error_log` and `failed/api_error` (401 rethrown), `clearstatcache` before measuring, initialise `$images` before the loop, and apply the job-outcome rule (0 applied + ≥1 failed → status 0, no meta, error naming failed sizes); skip gate, backup, queue and outer catch unchanged [consumes:SizeOutcome]

## Phase 3: Testing

- [x] 3.1 Create `tests/manual/verify-size-outcomes.php` (WP-CLI probe, pattern of `tests/manual/verify-bulk-skip.php`, no API calls via a `compress_file()` override, self-cleaning) covering the design § Test Strategy rows and spec scenarios: mixed outcomes, no URL, not generated, failure mid-job, all failed, very small saving, `initial` 0, legacy record, overview counters with new entries [consumes:SizeOutcome]

## Phase 4: Documentation

- [ ] 4.1 Add a `= Unreleased =` → Fixed entry to `readme.txt` and regenerate `languages/iloveimg.pot` with `npm run i18n:pot` — PARTIAL: readme.txt done; .pot pending (wp i18n make-pot cannot run in this environment)

## Phase 5: Verify round 1 fixes (see design § Round 2 Addendum)

- [x] 5.1 Writer: shared-file dedup with `$processed_paths` and new `SIZE_REASON_SHARED_FILE` constant + translated label in the Resources class; add the reason to the outcome derivation/label switch [declares:SharedFileReason]
- [x] 5.2 Backup: add `unmark_processed( int $id )` next to `mark_processed()` in the Backup class; writer records `$was_processed` / `$file_written` and removes the marker on every error exit when the job set it and wrote no file [consumes:SharedFileReason]
- [x] 5.3 Extend the manual probe in `tests/manual/` with the shared-file scenario (custom size with identical dimensions) and the marker scenarios (unprocessed image → no marker after a no-write failure; pre-existing marker kept), and force a known size set so assertions don't depend on the site's sizes [consumes:SharedFileReason]
- [x] 5.4 `admin/Ilove_Img_Compress_Process.php`: read `$image[3]` with `empty()` instead of `true !==`

## Phase 6: Verify round 2 fixes (see design § Round 3 refinement)

- [x] 6.1 `admin/Ilove_Img_Compress_Process.php`: `compress_file()` takes a by-reference `$file_written` and sets it right before `download()`; remove `$written_before_call`; resize block keeps setting it; update the `compress_file()` docblock (the falsy-result branch is defensive, the SDK throws on failure)
- [x] 6.2 `admin/Ilove_Img_Compress_Process.php`: on both error exits call the marker rollback before resetting `iloveimg_status_compress` to 0
- [x] 6.3 `tests/manual/verify-size-outcomes.php`: put the no-URL `remove_filter` in `finally`; update the `compress_file()` override to the new signature; replace the unreachable falsy-result rollback check with a non-401 exception thrown before download (marker removed on an unprocessed image) and add an exception after a simulated write (marker kept)
