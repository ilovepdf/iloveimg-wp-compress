# Proposal: Bulk compress skips already-compressed images

## Intent

The native media-library bulk action "Compress" re-compresses images that are already compressed. The single-row
action cannot, but only because the UI hides its button: nothing on the server refuses to process an image twice.
The bulk action must skip already-compressed images and process only the rest. The menu option stays, because it is
a native WordPress section.

The "processed copy saved as original" consequence from the report is a `master` bug, already fixed by the base
branch `fix/backup-registry-race` (backups are never taken of a processed file). This change removes the remaining
double processing.

## Scope

### In Scope
- Server-side guard in the compress job: an attachment that is already compressed is not processed again, and an
  attachment with a fresh in-flight job does not get a second one. The guard sits before any status write, so it
  covers every entry point (bulk, "Compress all", single button, auto-compress loopback).
- An explicit "skipped (already compressed)" response from the trigger AJAX action, distinguishable from success and
  failure, inside the existing HTML-fragment contract.
- Client bulk flow (`upload.php` and own submenu):
  - pre-filter rows already compressed or in flight;
  - handle a selection that is empty after filtering (no fall-through to the native no-JS redirect);
  - count skipped items in the single summary notice;
  - leave no stuck spinners or disabled buttons.
- Manual WP-CLI probe in `tests/manual/` covering the server guard.

### Out of Scope
- An atomic per-attachment job lock (same-ID concurrent race). The guard narrows the race but does not close it.
  Separate change.
- Images first compressed with backups disabled stay without an original. This is the accepted trade-off of the
  backup-registry design.
- Partially failed jobs (marker set, no result meta) are still retryable. No change.
- Deduplicating the summary-notice code in `compress/index.js` ("Compress all"), the no-op own-page "Delete" bulk
  action, and the restore/compress race.

## Approach

1. **One "already compressed" predicate for skipping:** the `iloveimg_compress` result meta is present.
   - It is plugin-specific. The shared `iloveimg_processed` marker / `Backup::is_processed()` is also true for
     images that are only watermarked, so it would wrongly block compression.
   - It is deleted only by Restore.
   - It survives the status resets that make `iloveimg_status_compress == 2` unreliable (re-runs,
     `process_attachment` on metadata regeneration).
2. **Guard at the top of `Ilove_Img_Compress_Process::compress()`**, after MIME validation and before any
   `update_post_meta` of status:
   - already compressed: return a skip result without touching files, status or backup;
   - fresh in flight (existing `is_in_flight` / `reset_if_stale` semantics): return without starting a job.
3. **AJAX trigger handler.** On skip, emit the existing done fragment plus a minimal, explicit skip marker that the
   queue can detect. On in flight, keep emitting the in-progress fragment so the poller attaches. Nonce and
   capability checks stay first and unchanged. The exact marker is decided in design.
4. **Client.**
   - `dev/js/bulk/index.js` excludes rows showing the done marker (`.iloveimg__badge__percent`) or a disabled
     button. Non-image rows are not treated as compressed.
   - `queue.js` gains a `skipped` outcome for server-reported skips. The DOM snapshot can be stale (another tab,
     auto-compress), so the server stays authoritative.
   - The summary notice reports compressed, skipped and failed counts.
5. Rebuild the bundle locally with `npm run build` for testing. The bundle is gitignored and CI builds it.

Mirrored in `iloveimg-wp-watermark` → `openspec/changes/bulk-skip-processed/` (same approach, with
`iloveimg_watermark` as the predicate). Keep both implementations aligned.

## Constraints

- Keep the AJAX guard order (nonce → `upload_files` → `edit_post`) and the HTTP contract the client relies on
  (202 while polling, HTML fragments, `.iloveimg__badge__percent` as the done contract).
- No new status values (`reset_if_stale` and `is_in_flight` assume 0–3).
- No new dependencies. Follow existing patterns. Translatable strings use the `iloveimg` text domain with
  translators comments.
- Behaviour must stay mirrored with the watermark plugin.

## Affected Areas

| Area / Module | Impact | Description |
|---------------|--------|-------------|
| Compress job (`admin` Process) | Modified | Early skip / in-flight guard before status writes |
| AJAX trigger handler (`admin` Plugin) | Modified | Skip response alongside done / in-progress / error |
| Bulk JS (`dev/js/bulk`) | Modified | Pre-filter, `skipped` outcome, empty-selection handling, summary counts |
| Manual tests (`tests/manual`) | New | WP-CLI probe for the guard |

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| A legitimately re-generated image (WP image editor, regenerate thumbnails) is skipped because the result meta survives | Med | Matches the single-action behaviour today (button hidden). Restore clears the meta to allow re-compression. Document in the spec. |
| Rows with zero savings show the single button but the server now skips them | Low | The single click gets the done fragment and the row shows details. Covered by a scenario. |
| Same-ID concurrent requests can still both start | Low | The in-flight check narrows the window. A full lock is deferred (out of scope). |
| Compress and watermark implementations drift | Med | Sibling changes with the same spec scenarios, reviewed together. |

## Rollback Plan

Revert the change's commits on `fix/bulk-skip-processed` in this repo (and the sibling repo, if reverting both). There
is no data migration and no new meta or option. The guard only reads existing meta, so reverting restores the
previous behaviour with no cleanup.

## Dependencies

- Base branch `fix/backup-registry-race` (backup registry, `is_in_flight`, processed marker) must land first, or
  together with this change.

## Success Criteria

- [ ] A bulk compress on a mix of compressed and uncompressed images processes only the uncompressed ones. The
      summary shows the compressed and skipped counts.
- [ ] A bulk compress on only-compressed images sends no compression job, modifies no file and shows an info notice.
- [ ] A direct AJAX trigger for an already-compressed ID does not call the API (server guard, verified by the probe).
- [ ] A selected in-flight image does not get a second job.
- [ ] Restore followed by compress still works. The single action and "Compress all" do not regress.
