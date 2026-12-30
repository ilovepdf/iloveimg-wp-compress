# Design: Per-image size summary matches the detail and reports skipped/failed sizes

## Technical Approach

The fix stays inside the two classes that already own this logic. No new class or file is added under `admin/`.

1. **Writer** (`Ilove_Img_Compress_Process::compress()`, `admin/Ilove_Img_Compress_Process.php:135-209`) records an
   entry for every size it considers: `full` plus every `get_intermediate_image_sizes()` size. Each entry keeps the
   existing `initial` / `compressed` keys and gains `status` and, for non-applied sizes, `reason`. Each selected size
   gets its API call inside its own `try/catch`. A failing size is recorded as `failed / api_error`, logged, and the loop
   moves on to the next size.
2. **Reader**: one static helper, `Ilove_Img_Compress_Resources::get_size_outcome()`, works out the outcome of an entry.
   It uses the stored `status` when there is one, and otherwise derives it from `initial` / `compressed` (legacy meta).
   The summary count, the detail rows, the summary percent badge and the three overview counters all use it through
   `is_size_compressed()`. That gives one predicate for "compressed" everywhere sizes are counted.
3. **Rendering**: `render_compress_details()` shows "Compressed X of Y sizes" (Y = number of detail rows), followed by
   "N skipped" and "N failed" when they are above zero. Each row shows its size or its outcome with the reason. The
   `iloveimg_sizes_compressed` thickbox link and the `iloveimg__badge__percent` marker stay, so the JS done-detection
   contract (`dev/js/common/rowStatus.js`) still works and no JS change or rebuild is needed.

**Root cause also found while designing (it explains the ticket's symptom in this plugin):**
`wp_get_attachment_image_src( $id, $size )` falls back to the **full** image URL when WordPress did not generate that
intermediate size (for example, the original is smaller than the size). In that case it returns `$image[3] === false`
(`is_intermediate`). Today the loop then compresses the original file again under each missing size's name and counts it
as a compressed size when the second pass saves bytes. That is how the summary can say "5 sizes" when the image has only
3 real files. The writer now treats a non-`full` size with `is_intermediate === false` as `skipped / file_missing`
("no file for this size"). **The sibling iloveimg-wp-watermark change must apply the same check.**

## Architecture Decisions

### Decision: Outcome stored in the existing per-size meta entry, with `initial` and `compressed` always present

**Choice**: Every entry in `iloveimg_compress` has this shape:

| status | reason | initial | compressed |
|--------|--------|---------|------------|
| `applied` | (absent) | int bytes | int bytes, `0 < compressed < initial` |
| `skipped` | `not_selected` | int bytes | `null` |
| `skipped` | `file_missing` | `0` | `null` |
| `skipped` | `not_reduced` | int bytes | int bytes, `compressed >= initial` |
| `failed` | `api_error` | int bytes | `null` |

The values are class constants on `Ilove_Img_Compress_Resources` (see Contracts), so the writer and the reader cannot
drift apart. The vocabulary matches the sibling change exactly: watermark uses the same values except `not_reduced`.

**Alternatives considered**:
- Leave out `initial` on skipped/failed entries and guard every reader: the previous plugin version reads
  `$image['initial']` directly (`get_saving`, `get_files_compressed`, `get_files_sizes`, the detail row), so a rollback
  would raise PHP 8 "undefined array key" warnings.
- Store outcomes in a separate meta key: two sources of truth per image, plus more work in `Backup::restore`
  (`Ilove_Img_Compress_Backup.php:275` deletes only `iloveimg_compress`).

**Rationale**: With `initial = 0` and `compressed = null`, the previous version reads every new entry safely. It treats a
`null` `compressed` as "Not compressed" and never divides by `initial` in that case. It also ignores the extra keys. Old
readers and the bulk skip gate keep working without changes.

**Reversible**: Yes. Reverting the code leaves meta the previous version already understands. No migration is needed.

### Decision: One outcome helper; trust the stored status, derive it for legacy entries

**Choice**: `get_size_outcome( $entry )` returns `array{status: string, reason: string}` as follows:
1. If `status` is one of the three known values, return it, with `reason` if it is a string (otherwise `''`).
2. Legacy entry with an int `compressed` and `0 < compressed < initial`: `applied`.
3. Legacy entry where `compressed` is `null` or missing: `skipped / not_selected`. Legacy writers stored `null` only for
   sizes that were not selected, because a failure aborted the job before the meta was written.
4. Any other legacy entry (`compressed` set but `>= initial`, or `0`): `skipped / not_reduced`.
5. Something other than an array: `skipped / ''`, shown with a generic "Skipped" label.

`is_size_compressed( $entry )` is `'applied' === get_size_outcome( $entry )['status']`. It replaces the inline predicate
in `get_sizes_compressed` (`:170`), `get_saving` (`:87`), `get_files_compressed` (`:418`) and `get_files_sizes`
(`:479`). For legacy data the result is the same, because rule 2 is the old predicate. For new data the writer stores
`applied` only when that same byte condition holds.

**Alternatives considered**: Always derive the outcome from bytes and use `status` only for the reason. That makes
`status` redundant for `applied` and cannot tell `failed` apart from `not_selected` (both `compressed = null`).

**Rationale**: The summary and the detail can no longer disagree because both read the same value. Legacy rows render
correctly with no migration.

**Reversible**: Yes.

### Decision: The "already compressed" skip gate keeps its own predicate

**Choice**: Leave `Process.php:76-84` unchanged (`compressed > 0` on any entry).

**Alternatives considered**: Switch it to `is_size_compressed()`.

**Rationale**: The `bulk-processing` spec defines a compressed image as "at least one size processed by the API, whether
or not that size saved bytes", including the scenario "Compressed image with no savings". That is a different question
from "did this size get smaller". New `failed` and `skipped` entries always have `compressed = null` except
`not_reduced`, which really was processed, so the gate behaves exactly as the spec requires. Changing it would make
images with no savings compress again and break that scenario.

**Reversible**: Yes (no change).

### Decision: Each size's failure is isolated; 401 still aborts the job

**Choice**: For each selected size, the full-size resize (if enabled) and the compress call run inside
`try { … } catch ( \Throwable $e )`:
- If `$e->getCode()` is `401`, rethrow. The outer catch (`:222-237`) keeps its current behaviour: status 0 and the
  "Check your plugin credentials" message. Every later size would fail with the same error, so continuing would only
  produce N identical failures and hide the useful message.
- Any other exception, or a falsy `execute()`: record `failed / api_error`, call `error_log()` with the size name and the
  SDK message (same pattern and phpcs ignore as `:225`), and continue with the next size.

The API call moves into a new `protected function compress_file( string $path_file ): bool`. It runs
`CompressImageTask` with `addFile`, `execute` and `download`, returns `false` when `execute()` is falsy, and lets SDK
exceptions propagate. This is the only seam the manual probe needs (it overrides it in a subclass). No API call is made
in the probe.

**Alternatives considered**:
- Keep the abort-on-first-failure behaviour: rejected by the user.
- Continue even on 401: wastes N requests and replaces an actionable message with a generic one.
- Mock the SDK with a test double library: adds a dependency, and there is no test infrastructure.

**Rationale**: The user asked for "continue and mark as failed". Raw SDK text is never shown to the user. It goes to the
log, and the row shows "Failed: compression error".

**Reversible**: Yes.

### Decision: Job outcome

**Choice**: After the loop:
- **At least one applied, or no failures**: write `iloveimg_compress`, set status `2`, return
  `error => false, images => $images`. This is today's success path. It also covers "everything skipped".
- **No size applied and at least one failed**: do **not** write `iloveimg_compress`, set status `0`, delete
  `iloveimg_compress_started`, and return `error => true` with
  `sprintf( __( 'Could not compress these sizes: %s. Please try again.', 'iloveimg' ), implode( ', ', $failed ) )`.
  The size names are slugs from `get_intermediate_image_sizes()`, and `Plugin.php:324` already escapes the output with
  `esc_html()`.

**Alternatives considered**: Write the meta in the error case too, so the failed rows are visible. Any `not_reduced`
entry has `compressed > 0`, so the skip gate would block the retry that the proposal requires. With no applied size,
`get_status_of_column()` would not show the details anyway (`:359`).

**Rationale**: The image stays eligible for a retry, which matches today's failure behaviour. A partially failed job is
kept and shows its failed rows. Retrying only the failed sizes is out of scope; the user can Restore and compress again.

**Known limitation**: The status-poll endpoint (`ilove_img_compress_library_is_compressed`, `Plugin.php:367-369`) still
shows its generic "Try again or buy more credits" message for status 0, because the list of failed sizes is not
persisted. Only the trigger response names them. Persisting it would need a new meta or transient, which is not justified
here (YAGNI).

**Reversible**: Yes.

### Decision: How sizes are classified, and in what order

**Choice**, for each size in `full` plus the intermediate sizes:
1. If `wp_get_attachment_image_src()` returns no array or no URL, **or** the size is not `full` and `$image[3]` is not
   `true`: `skipped / file_missing`, `initial 0`.
2. If the resolved path is empty or `! file_exists()`: `skipped / file_missing`, `initial 0`.
3. `initial = filesize()`. If the size is not in `iloveimg_field_sizes`: `skipped / not_selected`.
4. Selected: resize `full` if that option is on, then `compress_file()`:
   - throws or returns false: `failed / api_error`
   - succeeds: `compressed = filesize()` after `clearstatcache( true, $path_file )` (PHP caches `filesize()`, and the
     same path was measured before the download). Then `applied` if `0 < compressed < initial`, otherwise
     `skipped / not_reduced`.

**Alternatives considered**:
- Add a separate `not_generated` reason for sizes WordPress never created: it is clearer, but it changes the vocabulary
  the user confirmed and the sibling shares. The `file_missing` label is worded "No file for this size", which is
  accurate for both cases. This can be revisited in both plugins together.
- Leave out rows for sizes that were not generated: the user asked that omitted sizes be shown, not hidden.
- Check "not selected" before "file missing": that hides the fact that a size has no file. File checks come first, as in
  today's order.

**Rationale**: This removes the double compression of the original and the inflated count. It keeps the existing loop
order and the guard comments (C3, H4).

**Reversible**: Yes.

### Decision: Summary and detail markup

**Choice** (`render_compress_details()`):
- **Header row**: it is now closed with `</tr>`, and the stray `</tr>` at `:255` is removed. Columns stay File Name,
  Original, Compressed.
- **Original column**: `round( initial / 1024 ) KB`, or `—` when `initial` is 0.
- **Compressed column**:
  - `applied`: `round( compressed / 1024 ) KB` plus `<small class="iloveimg__badge__percent">-N%</small>`, where
    N = `100 - round( compressed * 100 / initial )`. When N < 1 it shows `-<1%` instead of "Not compressed". This
    removes the bytes-versus-rounded-percent conflict. The division only happens for `applied`, where `initial > 0`, so
    there is no division by zero.
  - otherwise: a translated label for the status and reason (one msgid per pair so translators get whole sentences):
    "Skipped: not selected in settings", "Skipped: no file for this size", "Skipped: no size reduction",
    "Failed: compression error", plus generic "Skipped" / "Failed" for unknown reasons.
- **Summary link** (class `thickbox iloveimg_sizes_compressed`, same href):
  `_n( 'Compressed %1$d of %2$d size', 'Compressed %1$d of %2$d sizes', $total, 'iloveimg' )`.
  After the link, in the same `<p>`, `<span class="iloveimg-sizes-outcome">` holds `_n( '%d skipped', … )` and
  `_n( '%d failed', … )` when they are above zero, separated by ", ". Everything is escaped with `esc_html()`.
- **Summary badge**: `<small class="iloveimg__badge__percent">` is still always emitted. Its value is now
  `self::get_saving( $sizes )`, which uses the same formula over the applied entries only, instead of totals summed in
  the loop over every truthy `compressed` (which included `not_reduced` sizes).
- **Counts** come from a new `count_size_outcomes( $sizes )`. `get_sizes_compressed()` returns its `applied` value
  (same signature), so `get_status_of_column()` and `show_media_info()` need no change.

**Alternatives considered**:
- A fourth "Result" column: it widens the 550px thickbox, and the Compressed cell is already the place where
  "Not compressed" appears today.
- New SCSS for failed rows: not needed to meet the acceptance criteria (YAGNI), and it would force a rebuild.

**Rationale**: Y equals the number of rows and X equals the rows showing a percent badge. That is the acceptance
criterion. The JS contracts (`iloveimg__badge__percent`, `iloveimg_sizes_compressed`, the thickbox inline id) are
unchanged.

**Reversible**: Yes.

### Decision: i18n and changelog

**Choice**: New strings use the `iloveimg` text domain. Regenerate `languages/iloveimg.pot` with `npm run i18n:pot`;
`.github/scripts/make-pot.mjs` keeps the header. `.po` / `.mo` / JSON files are not edited, so new strings fall back to
English until translators update them. This repo has no `CHANGELOG.md`; add a line under `= Unreleased =` → `Fixed` in
`readme.txt`, which is the repo's convention.

**Alternatives considered**: Hand-editing the `.pot`: error-prone, and the project has a script for it.

**Reversible**: Yes.

## Data Flow

    compress($id)                                    meta iloveimg_compress
      │ skip gate (unchanged: any compressed > 0) ──→ return skipped
      │ queue/backup/mark_processed (unchanged)
      ▼
    for size in [full, ...intermediate]:
      src = wp_get_attachment_image_src
      ├─ no url / non-intermediate fallback / no file ─→ {initial:0, compressed:null, skipped, file_missing}
      ├─ not in iloveimg_field_sizes ─────────────────→ {initial:N, compressed:null, skipped, not_selected}
      └─ selected: try compress_file(path)
           ├─ ok, 0<c<initial ────────────────────────→ {initial:N, compressed:c, applied}
           ├─ ok, c>=initial ─────────────────────────→ {initial:N, compressed:c, skipped, not_reduced}
           ├─ false / Throwable (≠401) ── error_log ──→ {initial:N, compressed:null, failed, api_error}
           └─ Throwable 401 ── rethrow ─→ outer catch (status 0, credentials msg, no meta)
    after loop:
      applied≥1 or failed=0 → update meta, status 2 → render_compress_done_fragment
      applied=0 and failed≥1 → status 0, no meta  → <p>Could not compress these sizes: …</p>

    render_compress_details($id)
      meta ──→ count_size_outcomes ──→ "Compressed X of Y sizes" [+ "N skipped", "N failed"]
        └────→ get_size_outcome per row ──→ size + badge  |  outcome label

Sequence (single click, partial failure):

    Browser JS        Plugin::ilove_img_compress_library     Process::compress        iLoveIMG API
        │ POST id,nonce ──→│ nonce→caps→edit_post               │                        │
        │                  │──────────── compress(id) ─────────→│                        │
        │                  │                                    │ full: compress_file ──→│ ok (smaller)
        │                  │                                    │ medium: compress_file →│ throws 5xx
        │                  │                                    │   error_log, failed    │
        │                  │                                    │ large: compress_file ─→│ ok (not smaller)
        │                  │                                    │ update meta, status 2  │
        │                  │←─────── error=false, images ───────│                        │
        │←─ done fragment (badge, "Compressed 1 of 3 sizes, 1 skipped, 1 failed") ─│     │
        │ isDoneFragment → applyFragment (unchanged)            │                        │

## Contracts

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `Ilove_Img_Compress_Resources::SIZE_STATUS_APPLIED` / `SIZE_STATUS_SKIPPED` / `SIZE_STATUS_FAILED` (`'applied'`, `'skipped'`, `'failed'`) | const | `admin/Ilove_Img_Compress_Resources.php` | `admin/Ilove_Img_Compress_Process.php`, `tests/manual/verify-size-outcomes.php` |
| `Ilove_Img_Compress_Resources::SIZE_REASON_NOT_SELECTED` / `SIZE_REASON_FILE_MISSING` / `SIZE_REASON_NOT_REDUCED` / `SIZE_REASON_API_ERROR` | const | `admin/Ilove_Img_Compress_Resources.php` | `admin/Ilove_Img_Compress_Process.php`, `tests/manual/verify-size-outcomes.php` |
| `iloveimg_compress` per-size entry `{initial:int, compressed:int\|null, status:string, reason?:string}` | data schema (post meta, shared vocabulary with iloveimg-wp-watermark) | `admin/Ilove_Img_Compress_Process.php` | `admin/Ilove_Img_Compress_Resources.php`, `tests/manual/verify-size-outcomes.php` |
| `Ilove_Img_Compress_Resources::get_size_outcome( $entry ): array` (`status`, `reason`) | func | `admin/Ilove_Img_Compress_Resources.php` | `render_compress_details`, `count_size_outcomes`, `is_size_compressed`, probe |
| `Ilove_Img_Compress_Resources::is_size_compressed( $entry ): bool` | func | `admin/Ilove_Img_Compress_Resources.php` | `get_saving`, `get_files_compressed`, `get_files_sizes`, `count_size_outcomes` |
| `Ilove_Img_Compress_Resources::count_size_outcomes( $sizes ): array` (`applied`, `skipped`, `failed`, `total`) | func | `admin/Ilove_Img_Compress_Resources.php` | `get_sizes_compressed`, `render_compress_details`, probe |
| `Ilove_Img_Compress_Process::compress_file( string $path_file, bool &$file_written ): bool` (protected; sets `$file_written` right before `download()`) | func (test seam) | `admin/Ilove_Img_Compress_Process.php` | `compress()`, probe subclass |
| `iloveimg__badge__percent`, `iloveimg_sizes_compressed`, `#iloveimg_detaills_compress_{id}` | HTML contract (unchanged) | `render_compress_details` | `dev/js/common/rowStatus.js`, `dev/js/bulk/index.js`, `dev/scss/pages/_settings.scss` |

## File Changes

| File | Action | Description |
|------|--------|-------------|
| `admin/Ilove_Img_Compress_Process.php` | Modify | The loop records every size with status/reason, skips the non-intermediate fallback, isolates each size's failure (401 is rethrown), uses `clearstatcache` before the post-download `filesize`, extracts `compress_file()`, and applies the job-outcome rule with an error that names the failed sizes. The skip gate, backup, queue and outer catch are unchanged. |
| `admin/Ilove_Img_Compress_Resources.php` | Modify | Adds the status/reason constants, `get_size_outcome()`, `is_size_compressed()`, `count_size_outcomes()` and a private outcome-label helper. `get_sizes_compressed`, `get_saving`, `get_files_compressed` and `get_files_sizes` now use the shared predicate. `render_compress_details()` gets the new summary text, per-row outcome labels, the `<1%` case, the `—` for `initial` 0, the fixed `</tr>`, and the badge from `get_saving()`. |
| `tests/manual/verify-size-outcomes.php` | Create | WP-CLI probe (see Test Strategy). It needs no API and cleans up after itself. |
| `languages/iloveimg.pot` | Modify | Regenerated with `npm run i18n:pot`. |
| `readme.txt` | Modify | Adds a `= Unreleased =` → `Fixed` entry: the summary shows "Compressed X of Y sizes" with skipped/failed sizes and reasons; one failing size no longer discards the others; sizes WordPress did not generate are no longer compressed from the original. |

No JS/SCSS change, so no `npm run build` is needed beyond the one `i18n:pot` runs.

## New Modules

None

## Test Strategy

| Component | Test type | Key scenarios | Notes |
|-----------|-----------|---------------|-------|
| `get_size_outcome` / `count_size_outcomes` / `is_size_compressed` | manual probe (pure) | New entries of every status/reason; legacy `compressed` null, smaller, equal, larger, `0`; entry with `initial` 0; entry that is not an array; unknown status falls back to derivation | No DB access needed |
| `render_compress_details` | manual probe (output buffer) | Seeded meta with 2 applied (one with `<1%` saving), 1 not_selected, 1 file_missing, 1 failed: the summary contains "Compressed 2 of 5 sizes", "1 failed" and "2 skipped"; the number of `iloveimg__badge__percent` occurrences in rows equals 2 (+1 summary badge); the labels are present; legacy meta renders with no PHP warning; `initial` 0 gives no division error | Reuse the attachment/cleanup pattern from `tests/manual/verify-bulk-skip.php` |
| `Process::compress` writer | manual probe (subclass overriding `compress_file`) | Mixed run (success, not reduced, false, exception): every size recorded, status 2, the earlier success kept; all selected fail: error names the sizes, status 0, no meta, image still not skipped by the gate; exception with code 401: credentials message, no meta; a size missing from the metadata (non-intermediate fallback): `file_missing` and `compress_file` not called for it | Force options with `pre_option_iloveimg_options_compress` (resize off). Temporary GD attachments; remove the auto-compress hook first; delete the backup and attachments at the end |
| Overview counters | manual probe | `get_files_compressed` / `get_files_sizes` / `get_saving` with new skipped/failed entries give the same totals as the applied-only legacy equivalent, with no warnings | |
| Regression | rerun existing probes | `tests/manual/verify-bulk-skip.php`, `tests/manual/verify-image-refresh.php` still pass (skip gate, done fragment badge) | |
| Quality gates | static | `vendor/bin/phpstan analyse --memory-limit=-1`, `vendor/bin/phpcs -s ./` | |
| UI | manual | A small image (some sizes not generated), a single click and a bulk run: the summary matches the thickbox rows | Local site |

## Round 2 Addendum (verify findings)

Decided by the orchestrator with the user after verify round 1; mirrored in both plugins.

1. **Shared-file dedup.** Keep a `$processed_paths` map (resolved absolute path → first size name) in the writer loop. After the file checks and the "not selected" check, if the path was already sent for another size, record `skipped` with new reason constant `SIZE_REASON_SHARED_FILE` (`'shared_file'`, label "Skipped: same file as another size") and do not call the service. Add the path to the map before the service call, so a failed call is not retried for an alias. *Why a new reason*: `file_missing` would be false for an existing file; the vocabulary is extended in both plugins together (reversible: older readers treat unknown reasons via the legacy keys, which stay `null`/not applied).
2. **Processed marker rollback.** Read `$was_processed = Ilove_Img_Compress_Backup::is_processed( $id )` before `mark_processed()`. Track `$file_written` (set to true immediately before any call that may write the image file: download / resize / compress). On every error exit after `mark_processed()` (the "nothing applied" branch and the outer catch, e.g. a 401), if `! $was_processed && ! $file_written`, call a new `Ilove_Img_Compress_Backup::unmark_processed( int $id )` (deletes only `PROCESSED_META`; placed next to `mark_processed()`). Backups created during the job are kept (they hold the unmodified original; "an existing backup is never replaced" still holds). *Why*: the marker is shared by both plugins and means "file modified"; leaving it after a no-op job blocks the first backup when backups were off.
3. **Compress only:** `$image[3]` read with `empty()` instead of `true !==` to avoid an undefined-key warning when filters return a 3-element array.

### Round 3 refinement (verify round 2)

- `$file_written` is set inside `compress_file()` (by-reference flag, same pattern as watermark's `apply_watermark_to_file()`) immediately before `download()`, the only call that writes the file; the resize-full block still sets it before resizing. The restore-on-false/401 logic (`$written_before_call`) is removed. *Why*: the SDK's `execute()` always returns the task and signals failures with exceptions, so the previous rule never rolled back for real failures.
- On every error exit, roll the marker back **before** resetting `iloveimg_status_compress` to 0, so a concurrent watermark job never sees "status free + marker still set". Known residual: a narrow cross-plugin race remains (documented, not solved — would need locking across plugins).
