# Proposal: Per-image size summary matches the detail and reports skipped/failed sizes

## Intent

The ticket was raised for iLoveIMG Watermark; the team asked to fix iLoveIMG Compress too. Here the summary ("N sizes compressed") never inflates the count, but:
- The count (byte comparison) and the detail (rounded percent) disagree for sizes that shrink by less than 0.5%: counted, but shown "Not compressed".
- The detail lists every size, and sizes not compressed show "Not compressed" with no reason (not selected, not reduced by the API).
- Sizes with no URL or a missing file are dropped silently; one API failure aborts the whole job and discards the record of sizes already compressed on disk.

See `exploration.md`.

## Scope

### In Scope
- One "compressed" predicate shared by the summary count and the detail rows.
- A per-size outcome recorded in the existing `iloveimg_compress` meta: **applied**, **skipped** (reason: not selected in settings, file missing, not reduced by the API) or **failed** (API error).
- Per-size failure handling: a failing size is marked failed and the job continues (user decision).
- Summary shows "compressed X of Y sizes" where Y is the number of detail rows, plus the skipped and failed counts when non-zero; each detail row shows its outcome and reason.
- Backward-compatible reading of meta written by previous versions.
- Guard the detail percent against `initial = 0` (division by zero) while touching that code.
- Manual WP-CLI probe in `tests/manual/` covering the scenarios.

### Out of Scope
- A "too small" skip rule (user decision: not added).
- Retrying only failed sizes.
- Bulk/overview counters (they count images, not sizes), beyond keeping them consistent with the shared predicate.
- Adding PHPUnit (new dev dependency; no test infrastructure today).

## Approach

Extend each per-size meta entry with an outcome (status + reason) while keeping `initial` / `compressed`, so overview counters (`get_files_sizes`, `get_files_compressed`, `get_saving`) keep working and must tolerate entries without `initial`. The writer records every size it considers and handles each size's API call independently. One read helper derives the outcome for new and legacy entries; the summary count and detail rows use it. The summary markup keeps its existing CSS class/thickbox contract used by the JS fragments.

Job outcome: at least one size applied, or nothing failed → job completes (status done) with the summary. No size applied and at least one failed → error naming the failed sizes; the image stays eligible for a new attempt.

## Constraints

- Mirror in `iloveimg-wp-watermark` (sibling change `iloveimg-wp-watermark/openspec/changes/summary-processed-sizes-count/`); identical outcome vocabulary.
- Existing `bulk-processing` spec ("Server refuses to re-compress a compressed image", "Bulk action skips compressed images") must not regress.
- PHP 8.3/8.4, WordPress coding standards; phpstan + phpcs pass; output escaped; new strings in the `iloveimg` text domain.
- Edit `dev/` sources only if JS changes; rebuild with `npm run build`.

## Affected Areas

| Area / Module | Impact | Description |
|---------------|--------|-------------|
| `admin/` compress process | Modified | Per-size outcome recording, per-size failure handling, job outcome |
| `admin/` resources (rendering/counters) | Modified | Shared predicate, summary text, detail reasons, counters tolerate new entries |
| `tests/manual` | New | Probe for summary/detail consistency |
| `languages/` | Modified | New strings |

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| Overview counters read `initial` on new skipped entries | Med | Counters skip entries without `initial`; probe covers it |
| Continuing after a failure consumes API credits for remaining sizes | Med | Accepted by the user |
| Bulk "already compressed" detection regresses | Low | Keep its predicate; verify against `bulk-processing` spec |

## Rollback Plan

Revert the branch commits. New meta keeps `initial` / `compressed` with the same meaning; previous versions ignore the extra keys. Skipped entries with no `initial` must not break the previous version's counters — the design must confirm this, or store `initial = 0` for them.

## Dependencies

- None (no new packages).

## Success Criteria

- [ ] The summary's compressed count equals the number of detail rows marked compressed, and its total equals the number of rows.
- [ ] Skipped and failed sizes are visible to the user with a reason.
- [ ] One failing size no longer discards the other sizes' results.
- [ ] phpstan and phpcs pass; the manual probe passes all scenarios.
