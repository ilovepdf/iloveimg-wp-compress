# Design: Bulk compress skips already-compressed images

## Technical Approach

The fix has two layers. The server is the authority. The client handles the common case so the user gets a clear
summary.

1. **Server guard in `Ilove_Img_Compress_Process::compress()`**
   (`admin/Ilove_Img_Compress_Process.php:49`). Two early returns go right after the MIME check (line 57-66), before
   credentials are read and before the first `update_post_meta` (line 83):
   - **Already compressed.** If the `iloveimg_compress` meta records at least one size whose `compressed` value is
     non-null and greater than 0 (the API rewrote that file, whether or not it saved bytes), return
     `array( 'error' => false, 'skipped' => true, 'images' => <stored meta> )`. The guard writes nothing: no status,
     no `*_started`, no processed marker, no backup, no file.
   - **Running.** If the attachment's own `iloveimg_status_compress` is `1` and `iloveimg_compress_started` is newer
     than `ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT`, return
     `array( 'error' => true, 'error_msg' => __( 'This image is already being compressed.', 'iloveimg' ) )`. The
     status is left at 1.

   Every entry point goes through this method, so the guard covers all of them: bulk, "Compress all", the single
   button, the auto-compress loopback and direct AJAX calls. The AJAX guard order (nonce, then `upload_files`, then
   `edit_post`) in `ilove_img_compress_library()` (Plugin.php:292-302) runs before `compress()` and does not change,
   so an unauthorized caller never learns whether an image is compressed.

2. **AJAX trigger handler** `ilove_img_compress_library()` (Plugin.php:304-324) gets one new branch, checked first:
   `! empty( $images['skipped'] )` emits `render_compress_done_fragment()` followed by
   `<span class="iloveimg-skipped" hidden></span>`, with HTTP 200. The in-flight case needs no new code. The existing
   `error` branch already reads status 1 and emits the `.iloveimg_compressing` fragment through
   `get_status_of_column( $id, false )`, so the client polls the running job to its end.

3. **Client** (`dev/js`):
   - `common/rowStatus.js` gets `isSkippedFragment( html )`, which sits next to `isDoneFragment` with the same
     CONTRACT doc style.
   - `bulk/queue.js` checks `isSkippedFragment` before `isDoneFragment` on the trigger body. It counts a third outcome,
     `skipped`, and resolves `{ succeeded, skipped, failed }`. `onFileDone( id, ok, html )` keeps its signature. A
     skipped file is reported with `ok = true`, so the existing callers swap in the done fragment and clear the
     spinner.
   - `bulk/index.js` drops checked rows that are already compressed (the row has `.iloveimg__badge__percent`) or
     running (the row has `button.iloveimg-compress[disabled]`) and counts them as skipped. If nothing is left after
     that filter, it calls `preventDefault()` and shows an `info` notice instead of letting the native no-JS redirect
     run. The summary notice reports compressed, skipped and failed counts.
   - `compress/index.js` (single button) also accepts the skip marker as success, because zero-savings done
     fragments have no badge. See the decision below.

Mirrored in `iloveimg-wp-watermark` with `iloveimg_watermark` as the predicate, the same `iloveimg-skipped` marker and
the same queue outcome.

## Architecture Decisions

### Decision: Use the `iloveimg_compress` result meta as the skip predicate

**Choice**: Skip only when `iloveimg_compress` post meta records at least one size with a non-null `compressed`
value greater than 0. Savings are not required, because every size sent to the API is overwritten on download
(Process.php:157-164). Meta where no size was processed does not count. This mirrors the watermark sibling, which skips
only when at least one size was watermarked (`get_sizes_watermarked() > 0`).
**Alternatives considered**: `iloveimg_status_compress == 2`; `Ilove_Img_Compress_Backup::is_processed()`;
`get_sizes_compressed() > 0` (sizes with savings, Resources.php:357-368).
**Rationale**: The status is overwritten on every re-run (Process.php:83, 97, 168, 186, 197) and reset to 0 by
`process_attachment()` whenever metadata is regenerated (Plugin.php:441), so it is not a reliable record.
`is_processed()` also returns true for images that are only watermarked (Backup.php:188-192), which would block their
first compression. The savings-based check would keep re-compressing zero-savings images forever. The result meta is
written only after a successful job (Process.php:177) and deleted only by Restore (Backup.php:267-285), so it is the
plugin-specific record of "this file was already compressed".
**Reversible**: Yes. The guard only reads meta that already exists. No data or schema changes.

### Decision: Treat only status 1 (running) as in flight, not status 3 (queued)

**Choice**: The server's in-flight guard matches own status `1` with a fresh `iloveimg_compress_started`. Status `3`
falls through to the normal path.
**Alternatives considered**: `Ilove_Img_Compress_Resources::reset_if_stale()`, which treats a fresh 1 or 3 as in
flight; `Ilove_Img_Compress_Backup::is_in_flight()`.
**Rationale**: Status 3 means the saturation gate turned the request away (Process.php:186-194). No worker drains that
queue. The client's bounded re-queue in `queue.js` (MAX_RETRIES) is the only retry. If fresh 3 counted as in flight, that
retry would hit the guard, poll 202 for up to 300 s and then fail. That would break bulk runs whenever the gate is
saturated. `Backup::is_in_flight()` is private and also includes the watermark job. `compress()` already handles a
running watermark job through the queue branch (line 80-82), and that behaviour should not change. A small private
helper in Process keeps the check local and explicit. Side benefit: today a second request for a running ID can
overwrite status 1 with 3 through the saturation gate. The guard prevents that.
**Spec note**: the spec's "In-flight image" definition says "queued or running". It should be narrowed to "running
(status 1) within the timeout". Spec scenarios are unaffected, because both talk about a running job.
**Reversible**: Yes.

### Decision: Put the guard inside `compress()`, not in the AJAX handler

**Choice**: Early returns at the top of `Ilove_Img_Compress_Process::compress()`, after the MIME check.
**Alternatives considered**: Guarding in `ilove_img_compress_library()`; a client-only filter.
**Rationale**: `compress()` is the single choke point for every way a job starts. Keeping the MIME check first means
non-image attachments still get "not a valid image" and are never counted as skipped (spec: non-image scenario). A
client-only filter cannot see changes made after the page loaded (another tab, auto-compress), so the server has to
decide.
**Reversible**: Yes.

### Decision: Skip return shape `error => false, skipped => true`

**Choice**: The skip result is a success-shaped array with an extra `skipped` key.
**Alternatives considered**: `error => true` with a skip message; a new status value.
**Rationale**: The only caller tests `! $images['error']` (Plugin.php:307). With `error => false`, a caller that
ignores `skipped` still renders the correct done fragment, so the change only adds behaviour. An error-shaped result
would send the handler into its status-reading error branch. A new status value is ruled out because
`reset_if_stale` and `is_in_flight` assume 0-3.
**Reversible**: Yes.

### Decision: Skip marker `<span class="iloveimg-skipped" hidden></span>` after the done fragment

**Choice**: The fixed cross-repo contract. HTTP 200, the normal done fragment, then the hidden marker span. The client
checks for the marker before `isDoneFragment`.
**Alternatives considered**: A JSON response; a 2xx status code other than 200; a data attribute on the existing
details markup.
**Rationale**: It stays inside the existing HTML-fragment contract, so `applyFragment` updates the row unchanged and
the URL-map cache-bust still runs. JSON would need a second parsing branch in every client. The marker is detected
by substring, like `iloveimg_compressing` and `iloveimg__badge__percent`. It is shared with the watermark plugin and
must not change on one side only.
**Reversible**: Yes, but it has to be changed in both repos together.

### Decision: Client pre-filter by DOM markers, scoped to the checkbox's row

**Choice**: For each checked checkbox, `cb.closest( 'tr' )` is excluded if it contains `.iloveimg__badge__percent`
(compressed) or `button.iloveimg-compress[disabled]` (running). Excluded rows count toward `skipped` and are not
touched.
**Alternatives considered**: Sending everything and relying only on the server; reading a new data attribute.
**Rationale**: It saves one request per compressed row and makes the "only compressed selected" case possible with
zero requests (success criterion). Both markers are only ever emitted by this plugin's status cell (the watermark
plugin uses neither), so the row-scoped query is safe on both `upload.php` and the own page, whose status columns are
named differently. Non-image rows have neither marker, so they are sent and keep failing as "not a valid image", as
the spec requires. A cold page render resets an orphaned status 3 to 0 (`reset_if_stale( …, true )`), so a disabled
button on page load means a running job that the page-load poller is already tracking. Leaving those rows alone
avoids stuck spinners.
**Reversible**: Yes.

### Decision: Empty selection after filtering, with an info notice

**Choice**: If checkboxes were checked but all were filtered out: `preventDefault()`, then
`showAdminNotice( __( 'The selected images are already compressed or being compressed.', 'iloveimg' ), 'info' )`.
If nothing was checked at all, keep the current behaviour (`return` without `preventDefault`).
**Alternatives considered**: Always calling `preventDefault` on an empty selection.
**Rationale**: It fixes the case in scope (spec: "MUST NOT navigate to the JavaScript required fallback") without
changing the behaviour for a selection that was empty to begin with, which is out of scope.
**Reversible**: Yes.

### Decision: Summary messages, keeping the existing strings

**Choice**: `skippedTotal = preFiltered + result.skipped`, with four branches:
- `failed === 0 && skipped === 0`: the existing `'%d image(s) compressed successfully.'` (success)
- `failed === 0 && skipped > 0`: `'%1$d compressed, %2$d skipped (already compressed).'` (success)
- `failed > 0 && skipped === 0`: the existing `'%1$d compressed, %2$d failed.'` (warning)
- `failed > 0 && skipped > 0`: `'%1$d compressed, %2$d skipped, %3$d failed.'` (warning)

Each string has a `translators:` comment and uses the `iloveimg` text domain.
**Alternatives considered**: A single new three-count string for every case.
**Rationale**: Existing translations keep working for the paths that do not change. Only two new strings are added.
**Reversible**: Yes.

### Decision: Minimal change to `compress/index.js` (single button and "Compress all")

**Choice**: In the single-button handler, treat a trigger response that contains the skip marker as a success: the row
gets the fragment, there is no error badge, and the existing success notice is not shown. Use
`isDoneFragment( x ) || isSkippedFragment( x )` at the points where `compress/index.js` classifies a trigger response
(today `isDoneFragment` at lines ~127 and ~274; the worker confirms which ones are trigger responses and which are poll
responses). "Compress all" goes through `runQueue`, so it gets skip handling from `queue.js`. Its summary keeps the
existing strings and counts only `succeeded`/`failed`.
**Alternatives considered**: No change (the original choice); full skipped counts in the "Compress all" summary.
**Rationale** (corrected at orchestrator review): `render_compress_details()` prints `.iloveimg__badge__percent` only
when `$percent > 0` (Resources.php:237-240). A zero-savings image keeps its `Compress` button, so the button and
"Compress all" can reach it, and the server now skips it. Its done fragment has no badge, so `isDoneFragment` alone
would classify the skip as a failure ("Could not compress image"). Accepting the skip marker fixes that without
touching the summary code. Skipped counts in "Compress all" stay out of scope: skips there are rare, and the duplicated
summary code is out of scope.
**Reversible**: Yes.

## Data Flow

Bulk run (list view or own page):

```
User          bulk/index.js             queue.js                 admin-ajax: Plugin handler        Process::compress()
 │ Apply "Compress"│                        │                              │                                │
 │────────────────>│ collect checked rows   │                              │                                │
 │                 │ filter: badge / disabled btn → preSkipped++          │                                │
 │                 │ ids empty? → preventDefault + info notice (stop)     │                                │
 │                 │ preventDefault, banner │                              │                                │
 │                 │──runQueue(ids)────────>│                              │                                │
 │                 │                        │──POST ilove_img_compress_library(id, nonce)──>│                │
 │                 │                        │                              │ nonce → upload_files → edit_post │
 │                 │                        │                              │──compress(id)─────────────────>│
 │                 │                        │                              │                                │ MIME invalid → error
 │                 │                        │                              │                                │ iloveimg_compress set
 │                 │                        │                              │<─{error:false, skipped:true}───│   → return (no writes)
 │                 │                        │<─ done fragment + <span.iloveimg-skipped>    │                │
 │                 │                        │ isSkippedFragment → skipped++│                                │
 │                 │                        │                              │                                │ status 1 & fresh
 │                 │                        │                              │<─{error:true}──────────────────│   → return (no writes)
 │                 │                        │<─ .iloveimg_compressing (status 1 read)       │                │
 │                 │                        │ poll is_compressed: 202 … → done fragment → succeeded++       │
 │                 │                        │                              │                                │ otherwise: existing job
 │                 │                        │<─ done fragment / <p>error</p> / compressing(3) → requeue     │
 │                 │<─{succeeded,skipped,failed}                           │                                │
 │<─ summary notice (compressed / preSkipped+skipped / failed)            │                                │
```

Trigger-body classification order in `queue.js` (trigger response only; the poll endpoint never emits the marker):

```
body empty / request threw ──→ poll loop
isQueuedFragment(body)     ──→ poll loop
isSkippedFragment(body)    ──→ { ok: true, skipped: true }
isDoneFragment(body)       ──→ { ok: true }
otherwise                  ──→ { ok: false }
```

## Contracts

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `compress()` return key `skipped` (`error => false, skipped => true, images => meta`) | func (return shape) | `admin/Ilove_Img_Compress_Process.php` | `admin/Ilove_Img_Compress_Plugin.php`, `tests/manual/verify-bulk-skip.php` |
| `iloveimg-skipped` marker (`<span class="iloveimg-skipped" hidden></span>` after the done fragment, HTTP 200) | endpoint (HTML contract, shared with iloveimg-wp-watermark) | `admin/Ilove_Img_Compress_Plugin.php` | `dev/js/common/rowStatus.js` |
| `isSkippedFragment( html ): boolean` | func | `dev/js/common/rowStatus.js` | `dev/js/bulk/queue.js`, `dev/js/compress/index.js` |
| `runQueue()` result `{ succeeded, skipped, failed }` | func (return shape) | `dev/js/bulk/queue.js` | `dev/js/bulk/index.js`; `dev/js/compress/index.js` reads only `succeeded`/`failed` |

## File Changes

| File | Action | Description |
|------|--------|-------------|
| `admin/Ilove_Img_Compress_Process.php` | Modify | After the MIME check in `compress()`, add the already-compressed early return (`skipped` key, no writes) and the running-job early return (own status 1 with a fresh timestamp). Add a private helper `is_running( int $id ): bool` that compares against `ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT`. Update the docblock `@return`. |
| `admin/Ilove_Img_Compress_Plugin.php` | Modify | In `ilove_img_compress_library()`, add a first branch: `! empty( $images['skipped'] )` emits `render_compress_done_fragment()` followed by the `iloveimg-skipped` span. Guard order and the other branches stay unchanged. |
| `dev/js/common/rowStatus.js` | Modify | Add the exported `isSkippedFragment( data )` (typeof guard plus `indexOf( 'iloveimg-skipped' )`) and a CONTRACT note in the header comment. |
| `dev/js/bulk/queue.js` | Modify | Check `isSkippedFragment` before `isDoneFragment` on the trigger body. `settle()` takes a skipped flag and increments `skipped` (calling `onFileDone( id, true, html )`). Resolve `{ succeeded, skipped, failed }`, including the `total === 0` path. Update the JSDoc. |
| `dev/js/bulk/index.js` | Modify | Pre-filter checked rows (badge or disabled button) into `preSkipped`. Handle a selection that is empty after filtering with `preventDefault` and an info notice. Base the banner totals on the filtered ids. Build the four-branch summary with `preSkipped + result.skipped`. Do not change the `checkboxName` style. |
| `dev/js/compress/index.js` | Modify | Where a trigger response is classified with `isDoneFragment`, also accept `isSkippedFragment` as success (zero-savings rows show the button but are skipped by the server). The summary strings stay unchanged. |
| `tests/manual/verify-bulk-skip.php` | Create | WP-CLI probe in the format of `verify-image-refresh.php`: docblock, `[OK]`/`[FAIL]` helper, exit 1 on failure, temporary GD attachment with auto-compress unhooked, always cleaned up, no API call. |

## New Modules

None.

## Test Strategy

There is no automated test infrastructure. The gates are `vendor/bin/phpstan analyse --memory-limit=-1`,
`vendor/bin/phpcs -s ./` and `npm run build`.

| Component | Test type | Key scenarios | Notes |
|-----------|-----------|---------------|-------|
| `Process::compress()` guard | manual WP-CLI probe (`tests/manual/verify-bulk-skip.php`) | (1) `iloveimg_compress` meta set and status 0: returns `skipped`, `error` false; status, `*_started`, `iloveimg_processed`, meta and file hash unchanged; no backup (`has_backup` false). (2) Status 1 with a fresh start time: returns an error; status and start time unchanged; no processed marker. (3) Status 1 with a stale start time and no meta: not intercepted. (4) Watermark-only (`iloveimg_watermark` set, no compress meta): not skipped. (5) Meta deleted (as Restore does): not skipped. (6) Non-image MIME: "not a valid image", not skipped. | "Not intercepted" is proved without the API: the `ilove_img_compress_num_max_files` filter is forced to 0, so the call ends in the saturation branch (status becomes 3) instead of running a job. Credentials are never needed. |
| AJAX handler fragment | manual WP-CLI probe (same file) | A compressed ID with a valid nonce and an admin user: output contains `iloveimg-skipped` and `iloveimg__badge__percent`. An invalid nonce: output does not contain `iloveimg-skipped`. | Use `wp_set_current_user`, populate `$_POST`, and stop `wp_die` through a `wp_die_ajax_handler` filter that throws a sentinel exception. Capture output with `ob_start`. Restore `$_POST` and remove the filters afterwards. |
| Bulk JS (`bulk/index.js`, `queue.js`) | manual browser check after `npm run build` | Mixed selection (3 uncompressed, 2 compressed) → "3 compressed, 2 skipped"; only compressed → info notice, no request in the Network tab, no redirect; a row compressed in another tab → server skip, the row shows details, counted as skipped; one failure plus one skip → the three-count warning; own submenu page shows the same behaviour; no spinner or disabled button left on skipped rows. | No JS test runner exists. Check the Network tab for zero `ilove_img_compress_library` calls in the only-compressed case. |
| Regression: single button, "Compress all", Restore then compress | manual browser check | An uncompressed image compresses as before; "Compress all" compresses the listed uncompressed images; a restored image compresses again. | Uses real API credits. Keep to 1-2 images. |
