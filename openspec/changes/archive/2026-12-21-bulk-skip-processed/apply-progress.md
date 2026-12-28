# Apply Progress: bulk-skip-processed

## Batch 1 — 2026-12-21 14:05

Two parallel workers, each running one dependency chain on its own files (PHP: 1.1 → 1.2 → 3.1 → 3.2; JS: 2.1 → 2.2 → 2.3 / 2.4).

### Completed
- [1.1] Skip / running early returns in `compress()` and the private `is_running()` helper
- [1.2] `skipped` branch with the `iloveimg-skipped` marker in `ilove_img_compress_library()`
- [2.1] `isSkippedFragment()` in rowStatus.js
- [2.2] `skipped` outcome and `{ succeeded, skipped, failed }` result in queue.js
- [2.3] Bulk pre-filter, empty-selection info notice, four-branch summary in bulk/index.js
- [2.4] Trigger response in compress/index.js accepts the skip marker
- [3.1] `tests/manual/verify-bulk-skip.php` checks (a)–(j)
- [3.2] Handler checks (skip marker, invalid nonce) in the probe

### Files changed
- admin/Ilove_Img_Compress_Process.php (modified)
- admin/Ilove_Img_Compress_Plugin.php (modified)
- tests/manual/verify-bulk-skip.php (created)
- dev/js/common/rowStatus.js (modified)
- dev/js/bulk/queue.js (modified)
- dev/js/bulk/index.js (modified)
- dev/js/compress/index.js (modified)

### Deviations
- 2.4: only the `isDoneFragment` check at line ~127 classifies a trigger response and was changed; the uses at ~207 and ~274 are poll paths (the poll endpoint never emits the marker) and were left unchanged.
- 1.2: the skipped branch is an `if` before the existing `elseif`/`else` chain and reaches the handler's existing single `wp_die()` instead of calling its own.
- 3.1: check (j) uses a PDF-MIME attachment that points at the same fixture file; the file is removed in `finally`.

### Issues
- 3.1: the WP-CLI probe was not executed (`wp` not on PATH); deferred to 3.3.

---

## Batch 2 — 2026-12-21 14:20

### Completed
- [3.3] Quality gates and WP-CLI probe

### Files changed
- None

### Deviations
- 3.3: `vendor/bin/phpcs -s ./` exits non-zero only because of the untracked `.claude/*.js` framework tooling files; the files changed by this change are clean. The probe ran through Local's bundled `wp-cli.phar` with Local's PHP 8.4 and the site MySQL socket, because `wp` is not on PATH.

### Issues
- None

Gate results: PHPStan `[OK] No errors`; `php -l` clean on the 3 PHP files; `npm run build` OK; probe `tests/manual/verify-bulk-skip.php` → `[OK] all checks` (checks a–j plus the handler marker and nonce checks).

---
