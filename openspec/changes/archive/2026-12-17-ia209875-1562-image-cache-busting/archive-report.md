# Archive Report: ia209875-1562-image-cache-busting

**Archived**: 2026-12-17 | **Branch**: fix/ia209875-1562-image-cache-busting | **Final verdict**: PASS

## Shipped
- wp-admin attachment image URLs (src, srcset, media modal sizes) carry `iloveimg_v=<mtime>-<size>`
  for users with `upload_files`, so the thumbnail refreshes after a compress or Restore.
- The compress done fragment carries a URL map, and `rowStatus.js` rewrites the row's thumbnails
  in place with no reload.
- `resolve_source_path()` accepts versioned, query, fragment and percent-encoded URLs, and rejects
  traversal and URLs outside uploads (works with watermark's versioned URLs).
- The Restore button is rendered on rows updated by AJAX, and its click handler is delegated, so it
  works without a reload.
- WP-CLI probe `tests/manual/verify-image-refresh.php` (32 checks) and a readme changelog entry.

## Specs synced
| Domain | Action | Details |
|--------|--------|---------|
| image-refresh | Created | 6 requirements, 29 scenarios (new main spec) |

## Retro
Signals recorded: 7 | baseline-excluded: 0 | malformed: 0

Metrics: verify rounds 2 | outliers 0

| Lesson | Scope | Area | Hits | Status | Pitfall | Check |
|--------|-------|------|------|--------|---------|-------|
| review-gap.manual-checklist-misses-spec-scenarios | project | — | 1 | candidate | Manual browser checklist in tasks omitted some JS only spec scenarios (failure path, row without image), forcing an extra verify round | When writing a manual checklist task, map every JS only spec scenario to one checklist line before apply |

### Pending promotion
None (no lesson has reached 2 hits)

## Follow-ups
- Task 5.2: add the release-order note to the PR description. Compress must ship before or together
  with watermark's `fix/ia209875-1562-image-cache-busting`, and watermark should adopt the same
  `upload_files` gate.
- MEDIUM, open in verify-report:
  - R1-CR1: realpath/symlink containment check
  - R1-CR2: `clearstatcache` + `stat` per size on every admin render
  - R1-CR3 / R1-SC3: probe assertions for a subscriber, render-twice stability, per-size
    independence, and re-compress after Restore
- LOW, open in verify-report:
  - R1-CR4: srcset split
  - R1-CR5: `@since 3.0.0`
  - R1-SEC1: the version arg can be saved into post content (accepted trade-off)
  - R1-SEC2: `strtok` leading delimiter
- Pre-existing, separate ticket recommended:
  - R1-SEC3: `ilove_img_restore()` has no capability check and uses an action-less nonce
  - R1-SEC4: `.html()` used on server messages in `restoreFile.js`
  - R1-CR6: duplicate `id="_wpnonce"` per row
- Project map stale, and it wrongly says restore_all / clear_backup have no auth checks. Run
  `/sdd-map-refresh --incremental`.
