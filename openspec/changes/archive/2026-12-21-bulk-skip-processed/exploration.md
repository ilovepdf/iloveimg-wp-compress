# Exploration: bulk-skip-processed (compress)

Sibling change: `iloveimg-wp-watermark/openspec/changes/bulk-skip-processed/` (same bug, mirrored code).
Base branch: `fix/backup-registry-race` (per-attachment backup registry, commits ee3d3e48 + 7293e89a).

## Bug

The native media-library bulk action "Compress" re-processes images that are already compressed. The
single-row action cannot, because the row hides its button. Reported consequence: double processing and,
for images without a backup yet, the processed file stored as the "original".

## Root cause (verified)

1. **No "already processed" guard anywhere on the server.** `Ilove_Img_Compress_Plugin::ilove_img_compress_library()`
   (admin/Ilove_Img_Compress_Plugin.php:292-305) checks only nonce, `upload_files` and `edit_post`, then calls
   `Ilove_Img_Compress_Process::compress()`, which checks MIME, the site-wide count of status=1 rows and the
   same-id watermark status, then writes status=1 and runs the API job (admin/Ilove_Img_Compress_Process.php:78-84).
   The single action only avoids it because the button is hidden in the DOM.
2. **The client sends every checked ID.** `dev/js/bulk/index.js:48-55` collects all `media[]` / `image[]`
   checkboxes with no state filter, and in-flight rows (disabled button) are included too.
3. **"Processed copy saved as original" is a `master` bug, already fixed by the base branch.** On `master`,
   compress copies the file to the backup folder whenever the ID is not in `iloveimg_images_to_restore`, with no
   processed check (`git show master:admin/Ilove_Img_Compress_Process.php`:93-97). On this branch
   `Ilove_Img_Compress_Backup::ensure_backup()` returns `exists` / `skipped_processed` and never backs up a
   processed file (admin/Ilove_Img_Compress_Backup.php:135-153, 473-485; marker written before any byte changes,
   Process.php:107). Remaining effect on this branch: double compression of the current file. The "no restore"
   case is an image first compressed with backups disabled, which stays without an original (accepted
   trade-off in the backup-registry-race design).

## Other relevant findings

- **"Already compressed" has three definitions** (conflict, verified):
  - status meta `iloveimg_status_compress == 2`: own-page list SQL (Media_List_Table.php:249).
  - `Backup::is_processed()`: shared marker `iloveimg_processed` OR `iloveimg_watermark` OR `iloveimg_compress`
    (Backup.php:188-192). It is cross-plugin, so it is true for an image that is only watermarked.
  - `iloveimg_compress` meta with saved sizes: decides the single button (Resources.php:357-368).
- **Status is unreliable as a skip predicate.** It is overwritten to 1/0/3 on any re-run (Process.php:83, 97,
  168, 186, 197) and reset to 0 by `process_attachment()` on every metadata regeneration (Plugin.php:441).
  The `iloveimg_compress` result meta is deleted only by Restore (Backup.php:267-285).
- **Restore clears all state**, so a restored image can be compressed again (Backup.php:267-285).
- **No per-attachment lock on the job.** Two concurrent requests for the same ID can both start
  (Process.php:78-84). The only atomic primitive is the backup claim (`INSERT IGNORE`, Backup.php:582-637).
- **Entry points that process:** only the per-ID AJAX action (driven by bulk JS, "Compress all", single button,
  and the auto-compress loopback from `process_attachment`, Plugin.php:420-450). `handle_bulk_compression_action`
  and `Submenu::handle_bulk_compress_action` only redirect for no-JS (Plugin.php:813-822, Submenu.php:107-146).
- **Client contract:** the trigger returns the done fragment (marker `.iloveimg__badge__percent`), an in-progress
  fragment (`.iloveimg_compressing`), or `<p>error</p>`, all HTTP 200. The poll endpoint returns 202 while in flight.
  `runQueue` (dev/js/bulk/queue.js) resolves only `{ succeeded, failed }`, with no "skipped" outcome.
- **DOM markers (native list):** compressed rows have `.iloveimg__badge__percent` and no `button.iloveimg-compress`.
  In-flight rows have a disabled button. Non-image rows have neither, so "no button" is not "compressed".
  The own submenu never lists status-2 rows.
- **Empty selection after filtering:** if the interceptor returns without `preventDefault`, WP submits natively
  and lands on the no-JS redirect notice.
- **Summary notice is duplicated** in `dev/js/bulk/index.js:143-155` and `dev/js/compress/index.js:433-443`.
- **Build:** `npm run build` (gulp + rollup) to `assets/js/main.min.js`, which is gitignored (CI builds it).
  No JS lint or tests. Manual tests are WP-CLI PHP probes under `tests/manual/` (format: `verify-image-refresh.php`).

## Out-of-scope observations (recorded, not addressed)

- Own-page bulk "Delete" is a no-op (`Media_List_Table.php:177-183`).
- A restore racing with a starting compress can leave a processed file with no original (Backup.php:253-285).
- `project-map.yaml` is stale (it says restore_all and clear_backup have no auth, but they do now).
