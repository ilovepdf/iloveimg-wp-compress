# Exploration: summary-processed-sizes-count

Source: internal bug report written for iLoveIMG Watermark (summary says "5 sizes processed", detail shows only 3 applied; skipped/failed sizes must be reported). The team asked to fix both plugins. Sibling change: `iloveimg-wp-watermark/openspec/changes/summary-processed-sizes-count/`.

## Findings

- **Summary count** — `get_sizes_compressed()` counts entries with `compressed` not null and `0 < compressed < initial` (`admin/Ilove_Img_Compress_Resources.php:162-175`); label "%d sizes compressed" (`:259-265`). Same predicate in `get_saving`, `get_files_compressed`, `get_files_sizes` (`:87`, `:418`, `:479`).
- **Detail** — `render_compress_details()` prints one row per stored size (`:225-253`); "Not compressed" when `compressed` is falsy or the rounded percent is 0, with no reason.
- **Conflict** — count uses byte comparison, detail uses rounded percent: a size 1 byte smaller is counted but shown "Not compressed" (`:170` vs `:234-237`). Otherwise the summary never exceeds the real count; the ticket's inflated-count symptom does not reproduce as described.
- **Writer** — `admin/Ilove_Img_Compress_Process.php:112-209`: sizes with no URL or missing file are skipped by `continue` before any entry (invisible, `:137-148`); not-selected sizes get `compressed = null`; selected sizes sent to `CompressImageTask`. `$images` only initialised in the loop (undefined if all skipped).
- **Failures** — a falsy result for any size returns a generic error ("Compression API returned no result."), status 0, meta not written; earlier sizes already overwritten on disk (`:182-200`).
- **Bulk/overview** — count images, not sizes (`dev/js/bulk/index.js:163-181`, `Resources.php:402-427`); unaffected.
- **Latent** — possible division by zero when `initial` is 0 (`:233-234`); stray `</tr>` (`:217`, `:255`).
- **Tests** — none automated; `tests/manual/verify-bulk-skip.php` seeds `iloveimg_compress` meta (pattern for a new probe).
- No "too small" skip rule exists.
