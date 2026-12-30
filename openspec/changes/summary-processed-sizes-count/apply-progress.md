# Apply Progress: summary-processed-sizes-count

## Batch 1 — 2026-12-30

Tasks were run sequentially by one worker (2.1/2.2/3.1/4.1 depend on 1.1 and on each other's output; sdd-batch.js grouping overridden).

### Completed
- [1.1] Size outcome constants and helpers in `Ilove_Img_Compress_Resources`
- [2.1] Shared predicate in counters; reworked `render_compress_details()`
- [2.2] Per-size outcome writer, `compress_file()`, per-size failure handling, job-outcome rule
- [3.1] `tests/manual/verify-size-outcomes.php` (not executed)

### Files changed
- admin/Ilove_Img_Compress_Resources.php (modified)
- admin/Ilove_Img_Compress_Process.php (modified)
- tests/manual/verify-size-outcomes.php (created)
- readme.txt (modified)

### Deviations
- 1.1: `get_size_outcome()` trusts a stored `applied` status only when `0 < compressed < initial`; otherwise falls back to legacy derivation (avoids division by zero, keeps summary/detail consistent).
- 2.2: added `@throws \Throwable` to `compress()` docblock (phpcs rule, 401 rethrow).
- 2.1: thickbox `title` uses `esc_attr`; summary badge shows `0%` when total saving rounds to 0 while rows show `-<1%`.

### Issues
- 4.1: PARTIAL — `languages/iloveimg.pot` not regenerated: `npm run i18n:pot` fails at `wp i18n make-pot` (wp not on PATH; system PHP lacks mbstring; Local's PHP binary missing libtidy). readme.txt entry added.
- orchestrator: WP-CLI probes (new probe, verify-bulk-skip.php, verify-image-refresh.php) not executed — Local DB not running; must be run from the Local site shell. phpstan + phpcs clean.

---

## Batch 2 — 2026-12-30 (verify round 1 fixes)

### Completed
- [5.4] `$image[3]` read with `empty()`
- [5.1] Shared-file dedup (`$processed_paths`, `SIZE_REASON_SHARED_FILE`, label)
- [5.2] `Ilove_Img_Compress_Backup::unmark_processed()`; marker rollback on 0-applied branch and outer catch when `! $was_processed && ! $file_written`
- [5.3] Probe `ilove_img_outcomes_shared_and_marker()` with forced size set (not executed)

### Files changed
- admin/Ilove_Img_Compress_Process.php, admin/Ilove_Img_Compress_Resources.php, admin/Ilove_Img_Compress_Backup.php (modified)
- tests/manual/verify-size-outcomes.php (modified)

### Deviations
- 5.2: `compress_file()` wraps execute + download, so `$file_written` is set before the call and restored to its previous value when the call returns false (returns before any download) or throws 401. Other exceptions keep it true (marker kept — conservative). Watermark sets its flag right before `download()`, so for non-401 errors watermark may unmark where compress keeps the marker; both are safe.

### Issues
- orchestrator: probe still not executed (no WP-CLI/DB); alias-size metadata trick in the probe is unverified at runtime.

---

## Batch 3 — 2026-12-30 (verify round 2 fixes)

### Completed
- [6.1] `compress_file( string $path_file, bool &$file_written )` sets the flag right before `download()`; `$written_before_call` restore logic removed; docblock updated
- [6.2] Marker rollback before the status reset on both error exits; residual race documented
- [6.3] Probe: no-URL `remove_filter` in `finally`; override uses new signature; new checks "non-401 exception before download → marker removed" and "exception after simulated write → marker kept"

### Files changed
- admin/Ilove_Img_Compress_Process.php, tests/manual/verify-size-outcomes.php (modified)

### Deviations
None

### Issues
- orchestrator: probe still not executed (no WP-CLI/DB).
