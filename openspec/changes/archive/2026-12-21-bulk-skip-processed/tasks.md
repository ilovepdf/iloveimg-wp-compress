# Tasks: Bulk compress skips already-compressed images

Spec ↔ design reconciled, no divergences. Spec definitions were narrowed at review: "compressed" means at least one
size processed by the API, and "in flight" means status 1 within the timeout. Mirrored by
`iloveimg-wp-watermark/openspec/changes/bulk-skip-processed/tasks.md`. Keep the marker, the return key and the queue
result shape identical in both repos.

## Phase 1: Infrastructure (server contract)

- [x] 1.1 In `admin/Ilove_Img_Compress_Process.php`, add two early returns to `compress()`, after the MIME check and
  before credentials are read or anything is written.
  - Already compressed: the `iloveimg_compress` meta has at least one size with a non-null `compressed` value > 0.
    Return `array( 'error' => false, 'skipped' => true, 'images' => $meta )`.
  - Running: own status is 1 and `iloveimg_compress_started` is newer than `ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT`.
    Return the error `'This image is already being compressed.'`.
  - Add the private helper `is_running( int $id ): bool`.
  - Neither branch writes anything.
  - Update the `@return` docblock.
  - `[declares:CompressSkipResult]`
- [x] 1.2 In `admin/Ilove_Img_Compress_Plugin.php` `ilove_img_compress_library()`, add a first branch on
  `! empty( $images['skipped'] )`.
  - Echo `render_compress_done_fragment( $id )` followed by `<span class="iloveimg-skipped" hidden></span>`, then
    `wp_die()`.
  - Keep the guard order (nonce → `upload_files` → `edit_post`) and the other branches unchanged.
  - `[consumes:CompressSkipResult] [declares:SkipMarker]`

## Phase 2: Core Implementation (client)

- [x] 2.1 In `dev/js/common/rowStatus.js`, export `isSkippedFragment( data )`: a typeof-string guard plus
  `indexOf( 'iloveimg-skipped' ) !== -1`. Add a CONTRACT note in the header next to `isDoneFragment`.
  `[consumes:SkipMarker] [declares:isSkippedFragment]`
- [x] 2.2 In `dev/js/bulk/queue.js`, update the trigger-body classification and the result.
  - Check `isSkippedFragment` before `isDoneFragment`. A skip calls `onFileDone( id, true, html )` and increments a
    new `skipped` counter.
  - Resolve `{ succeeded, skipped, failed }` on every path, including `total === 0`.
  - Update the JSDoc.
  - `[consumes:isSkippedFragment] [declares:QueueResult]`
- [x] 2.3 In `dev/js/bulk/index.js` `attachBulkInterceptor`, pre-filter and report skips.
  - For each checked checkbox, use `cb.closest( 'tr' )`. A row containing `.iloveimg__badge__percent` or
    `button.iloveimg-compress[disabled]` adds to `preSkipped` and is not sent.
  - If something was checked but nothing is left after filtering, call `preventDefault()` and show an `info` notice
    (`'The selected images are already compressed or being compressed.'`). If nothing was checked, keep today's
    behaviour.
  - Base the banner total on the IDs actually sent.
  - Build the summary from `skippedTotal = preSkipped + result.skipped`:
    - no skips: keep the two existing strings;
    - skips, no failures: `'%1$d compressed, %2$d skipped (already compressed).'`, type `success`, or `info` when
      `succeeded === 0`;
    - skips and failures: `'%1$d compressed, %2$d skipped, %3$d failed.'`, type `warning`.
  - `translators:` comments, `iloveimg` text domain.
  - Do not change the `checkboxName` style.
  - `[consumes:QueueResult]`
- [x] 2.4 In `dev/js/compress/index.js`, treat skipped trigger responses as success.
  - Where a trigger response (not a poll response) is classified with `isDoneFragment` (around lines 127 and 274;
    confirm which ones are trigger responses), use `isDoneFragment( x ) || isSkippedFragment( x )`. A zero-savings
    skip must then update the row instead of showing "Could not compress image".
  - Leave the "Compress all" summary strings unchanged.
  - `[consumes:isSkippedFragment] [consumes:QueueResult]`

## Phase 3: Testing

- [x] 3.1 Create `tests/manual/verify-bulk-skip.php`: a WP-CLI probe in the format of
  `tests/manual/verify-image-refresh.php`.
  - Docblock and usage.
  - `[OK]`/`[FAIL]` helper with exit 1 on failure.
  - A temporary GD attachment with auto-compress unhooked, always cleaned up in `finally`.
  - No API call: force the `ilove_img_compress_num_max_files` filter to 0 to prove "not intercepted" through status 3.
  - Labelled checks mapped to the spec:
    - (a) "Direct request for a compressed image": the meta has a size with `compressed > 0`, status 0. Result has
      `skipped` and `error` false. Status, `iloveimg_compress_started`, `iloveimg_processed`, meta, file hash and
      `has_backup` are unchanged.
    - (b) "Compressed image whose status was reset": same as (a) with status 0 after a reset. Skipped.
    - (c) "Compressed image with no savings": `compressed >= initial`. Skipped.
    - (d) Meta where every size has `compressed` null: not skipped.
    - (e) "Bulk selection includes an image being compressed": status 1, fresh start. Error result, status and start
      time unchanged.
    - (f) "Stale in-flight image": status 1, stale start, no meta. Not intercepted.
    - (g) "Queued image is retried": status 3, no meta. Not intercepted.
    - (h) "Image only watermarked by the sibling plugin": `iloveimg_watermark` set, no compress meta. Not skipped.
    - (i) "Restored image can be compressed again": meta deleted. Not skipped.
    - (j) "Non-image attachments in the selection": non-image MIME. "Not a valid image", not skipped.
  - `[consumes:CompressSkipResult]`
- [x] 3.2 In `tests/manual/verify-bulk-skip.php`, add the handler checks for "Unauthorized request for a compressed
  image" and the skip marker.
  - Use `wp_set_current_user` with `$_POST` id and imgnonce, and stop `wp_die` through a `wp_die_ajax_handler` filter
    that throws a sentinel. Capture output with `ob_start`.
  - Compressed ID with a valid nonce: the output contains `iloveimg-skipped`.
  - Invalid nonce: the output does not contain `iloveimg-skipped`.
  - Restore `$_POST` and remove the filters afterwards.
  - `[consumes:SkipMarker]`
- [x] 3.3 Run the quality gates: `vendor/bin/phpstan analyse --memory-limit=-1`, `vendor/bin/phpcs -s ./`,
  `php -l` on the changed PHP files and `npm run build`. Run `wp eval-file tests/manual/verify-bulk-skip.php`
  against the local site if WP-CLI is available, and report the output.
- [x] 3.4 Manual browser checklist (user, after `npm run build`). Each line maps to a spec scenario:
  - [x] "Mixed selection": 3 uncompressed and 2 compressed → "3 compressed, 2 skipped (already compressed)."
  - [x] "Only compressed images selected": info notice, no `ilove_img_compress_library` request in the Network tab, no
    "JavaScript required" redirect.
  - [x] "Selection includes an image changed after the page loaded": compress in tab B, bulk in tab A → the row shows
    details and is counted as skipped.
  - [x] "Selection includes failures": the three-count warning notice.
  - [x] "Non-image attachments in the selection": a PDF in the selection is not counted as skipped.
  - [x] "Plugin's own media page": same behaviour on `upload.php?page=iloveimg-media-page`.
  - [x] "Skipped row after a bulk run": no spinner or disabled button left.
  - [x] "Compressed image with no savings": clicking "Compress" shows the details, not "Could not compress image".
  - [x] "Single action on an uncompressed image", "Compress all", and "Restored image can be compressed again" still
    work (uses API credits; keep to 1-2 images).
