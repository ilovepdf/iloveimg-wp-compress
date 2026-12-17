# Verify Report: ia209875-1562-image-cache-busting

## Round 1

**Round 1 Verdict: FAIL**
> FAIL on any CRITICAL/HIGH finding (reviewer or security) OR any failing test/build/lint.
> PASS otherwise.

Every gate passes: phpstan, phpcs, build, the WP-CLI probe (32/32) and area-lint. The review and
the security audit found no CRITICAL or HIGH code issue. The FAIL comes only from **untested
browser-only scenarios** and from **task 4.5** (the manual browser checklist), which is still
open. Running the checklist and recording its results below is what should turn this into a PASS
in Round 2.

Tasks: 16/18 complete. Incomplete:
- 4.5 Manual browser checklist. Core verification task (HIGH): it is the only coverage for the
  JS-only scenarios.
- 5.2 PR description note about release order with watermark. Cleanup task (LOW), done at PR
  time.

Project map: `staleness.status = stale`. Sub-agents were told to verify paths against the
source. Refresh it with `/sdd-map-refresh --incremental`.

---

## Spec Compliance (crombie-reviewer)

`Res` = `admin/Ilove_Img_Compress_Resources.php`, `Plugin` = `admin/Ilove_Img_Compress_Plugin.php`,
`Process` = `admin/Ilove_Img_Compress_Process.php`, `Probe` = `tests/manual/verify-image-refresh.php`
(WP-CLI, 32/32 passed in this round).

| Requirement | Scenario | Evidence (code / test) | Result |
|-------------|----------|------------------------|--------|
| Versioned attachment image URLs in wp-admin | URL changes after compress | `Res` `add_version_to_url` / `get_file_version` (~715-745), `Plugin::register_image_version_filters` (~127) / Probe > "version changes after a rewrite with different bytes" | COMPLIANT |
| | URL changes after Restore | same / Probe > "version changes again after a simulated restore" | COMPLIANT |
| | Restore and compress again | same mechanism, no dedicated assertion | PARTIAL |
| | Stable URL while the file is unchanged | deterministic `<mtime>-<size>`, no render-twice assertion | PARTIAL |
| | Each size has its own version | per-path version, Probe only checks presence on every size | PARTIAL |
| | Auto-compress on upload | same filters, no assertion for the background flow | PARTIAL |
| | srcset stays valid | `Plugin::filter_srcset_version` / Probe > "every srcset candidate carries iloveimg_v" | COMPLIANT |
| | Missing file | `Res::get_file_version` `is_file` guard / Probe > "missing file: URL unchanged" | COMPLIANT |
| | Existing query arguments are preserved | `add_query_arg` / Probe > "other query args kept", "existing iloveimg_v replaced, not duplicated" | COMPLIANT |
| | Front end untouched | filters only in `admin_init` (`Plugin` ~112) / logged-out check only, no theme-render assertion (4.5 item) | PARTIAL |
| | Size URL inserted into post content (accepted) | accepted trade-off, `design.md:116` / Probe > top-level `url` not versioned | COMPLIANT |
| | Users without media access | `current_user_can( 'upload_files' )` gate / Probe > "logged-out admin_init() registers no src/srcset/js filter" (subscriber case not tested) | COMPLIANT |
| | Both iLoveIMG plugins active | arg replacement covered / no interaction test (4.5 item) | PARTIAL |
| Version parameter does not leak information | Version value content | Probe > "version format <mtime>-<size>" | COMPLIANT |
| | Overwrite within the same second | size is part of the version / Probe > "version changes after a rewrite with different bytes" | COMPLIANT |
| Compress accepts versioned source URLs | Compress a previously versioned attachment | `Process::resolve_source_path` → `Res::get_upload_path_from_url` / Probe > "resolve_source_path: versioned URL resolves to an existing file" | COMPLIANT |
| | Watermark plugin active | same / Probe > "path: ?iloveimg_v=", "path: #fragment" | COMPLIANT |
| | URL outside uploads or with traversal | `Res::get_upload_path_from_url` (~671-692) / Probe > `..`, `%2e%2e`, NUL, outside uploads, bare base, schemes | COMPLIANT |
| Thumbnail refresh after compress without reload | Single compress | `rowStatus.js` `applyFragment` → `refreshRowImages`; PHP side: Probe > "fragment URL map: keys without query, values versioned" | UNTESTED |
| | Status poller completes | same path (`compress/index.js` callers) | UNTESTED |
| | Bulk and Compress all | same path (`bulk/index.js:120`) | UNTESTED |
| | Compress fails | failure fragment has no span → early return | UNTESTED |
| | Row without a thumbnail | empty `img` set → no-op | UNTESTED |
| | Malformed URL data | `try/catch` + `console.error` | UNTESTED |
| Restore shows the original image on the first reload | Single Restore | filters re-render after `location.reload()` | PARTIAL |
| | Restore all | same | PARTIAL |
| Restore button on AJAX-updated rows | Restore after an in-page compress | `Res::render_compress_done_fragment` / Probe > "restore button present with backup on…" (click untested) | PARTIAL |
| | No backup | Probe > "restore button absent without a backup" | COMPLIANT |
| | Unauthorized restore | server handler `Plugin::ilove_img_restore` unchanged, no test | PARTIAL |

Compliance summary: 13/29 scenarios compliant (10 PARTIAL, 6 UNTESTED, 0 MISSING)

Findings from the matrix:
- R1-SC1 HIGH — the 6 "Thumbnail refresh after compress without reload" scenarios are UNTESTED
  (JS only, no automated test). Fix: run checklist 4.5 and record the results here.
- R1-SC2 HIGH — the Restore click on an AJAX-updated row is UNTESTED (part of "Restore after an
  in-page compress"; delegated handler in `dev/js/common/backup/restoreFile.js`). Fix: checklist 4.5.
- R1-SC3 MEDIUM — 10 PARTIAL scenarios (listed above). Most are covered by the 4.5 checklist. The
  rest are cheap probe additions (see R1-CR3).

---

## Code Review (crombie-reviewer)

Reviewer verdict: APPROVE_WITH_COMMENTS (`code-scan.js`: 0 findings)

### Critical 🔴 / High 🟠 (blocks merge — introduced by this change)
- None.

### Medium 🟡 / Low 🟢
- R1-CR1 MEDIUM `Res::get_upload_path_from_url` (~675) — no `realpath`/symlink containment check;
  a symlink inside uploads is followed. → Optional hardening: compare `realpath()` against
  `realpath( basedir )`. (Security rates this LOW: only someone with filesystem access can create
  the symlink, and the exposure is limited to mtime/size.)
- R1-CR2 MEDIUM `Res::get_file_version` — `clearstatcache( true, $path )` + `stat` per size on
  every wp-admin render (media grid with many attachments). → Consider clearing the stat cache only
  in the done-fragment path.
- R1-CR3 MEDIUM `Probe` — no assertions for denial to a subscriber, render-twice stability, or
  per-size independence. → Add them if cheap.
- R1-CR4 LOW `dev/js/common/rowStatus.js` — srcset split on `/,\s+/` breaks if a URL contains
  `, `. Very unlikely for upload URLs.
- R1-CR5 LOW `Plugin` — new methods are tagged `@since 3.0.0`. → Confirm it matches the release.

### Pre-existing debt (not introduced by this change — does not block)
- R1-CR6 `Res::render_button_restore` — duplicate `id="_wpnonce"` per row (invalid HTML). The
  delegated handler still works through `.siblings`. Follow-up.
- R1-CR7 Full-repo phpcs: 1,655 violations, none in the touched files. Follow-up.
- R1-CR8 `package.json` has no `"type": "module"`. It only causes a Node warning in the `.claude/*.js` scripts.

---

## Security Audit (crombie-security)

Security verdict: FINDINGS (no CRITICAL/HIGH/MEDIUM introduced)

The path-traversal analysis of `get_upload_path_from_url()` is clean for percent- and
double-encoding, backslashes, NUL, base-URL prefix confusion (`uploads-evil/`), scheme/host
confusion, and encoded `?`/`#`. No request parameter reaches it. XSS is clean: the map goes through
`esc_attr( wp_json_encode() )`, the JS writes with `setAttribute`, and `hasOwnProperty` is used.
The nonce, `upload_files` and `edit_post` checks in the AJAX done branches are intact.

### Critical 🔴 / High 🟠 (blocks deploy — introduced by this change)
- None.

### Medium 🟡 / Low 🟢 / Pre-existing
- R1-SEC1 LOW `Plugin:112-114,127-129` — `admin_init` also fires on `admin-ajax.php` and
  `admin-post.php`, so the classic-editor "Insert into post" can save `?iloveimg_v=` into post
  content. **This is the accepted trade-off in `design.md:116`** (spec scenario "Size URL inserted
  into post content (accepted)"). Optional: strip the arg on `image_send_to_editor` /
  `media_send_to_editor`.
- R1-SEC2 LOW `Res:677` (and `render_image_urls` ~768) — `strtok( $s, '?#' )` skips leading
  delimiters. Not exploitable, because the result must still match the uploads prefix. → Using
  `explode( '?', $s, 2 )[0]` or `wp_parse_url` would be more explicit.
- R1-SEC3 Pre-existing, A01 — `Plugin::ilove_img_restore()` (~676-690) checks only an action-less
  nonce: no `current_user_can` / `edit_post` and no named nonce action (confirmed in source). The
  new fragment renders the button only for `upload_files` users, so there is no new exposure.
  Follow-up ticket recommended.
- R1-SEC4 Pre-existing — `restoreFile.js:54,59` writes `.html( data.data )` /
  `.html( error.responseJSON.data )`. → Use `.text()`. Also, `responseJSON` can be undefined.
- R1-SEC5 Pre-existing — `Res:650` uses `esc_html` for a nonce inside an attribute. →
  `esc_attr` (cosmetic).
- R1-SEC6 Pre-existing (docs) — `project-map.yaml` claims restore_all / clear_backup lack
  nonce/capability checks. The current source has `manage_options` + `check_ajax_referer`. The
  stale map entry should be fixed on refresh.

---

## Test / Build / Lint (crombie-worker)

Result: PASSED (all commands)

| Command | Exit | Result |
|---------|------|--------|
| `vendor/bin/phpstan analyse --memory-limit=1G` | 0 | 17 files, no errors |
| `vendor/bin/phpcs admin/Ilove_Img_Compress_{Resources,Process,Plugin}.php tests/manual/verify-image-refresh.php` | 0 | clean |
| `vendor/bin/phpcs` (full repo, context only) | 2 | 1,655 pre-existing violations (LOW, see R1-CR7) |
| `npm run build` | 0 | build-css + build-js OK; `assets/` unchanged vs. before the build |
| WP-CLI `eval-file tests/manual/verify-image-refresh.php` (Local PHP 8.4) | 0 | 32/32 OK, "All checks passed.", no API calls |
| `node .claude/area-lint.js` | 0 | 0 findings |

No lint script in `package.json`. Coverage: Not configured.

Task findings:
- R1-TST1 HIGH — task 4.5 (manual browser checklist) not executed. Results must be recorded here
  (see the template below).
- R1-TST2 LOW — task 5.2 (PR description note) pending.

### Area context (area-lint)

No findings (0 areas configured; `sdd-batch.js` returned no area context for the changed files).

### Manual browser checklist (task 4.5) — run by the developer on 2026-12-17

| Check | Result |
|-------|--------|
| `upload.php` + the plugin's media page: single compress, poller, bulk, Compress all refresh the thumbnail with no reload; Network tab shows `?iloveimg_v=NEW` | OK |
| Malformed JSON → `console.error`, row still usable | OK (console part): forced with `jQuery.ajaxSetup({ dataFilter })` prefixing `ROTO` to the map. Logged `iloveimg-compress: invalid image URL map SyntaxError: Unexpected token 'R', "ROTO{"http"... is not valid JSON`, caught from the compress success handler, no uncaught error. After the error the compress completed (badge shown) and that row's Restore worked |
| Restore on an AJAX-updated row fires once, reloads to the original; Restore all likewise | OK |
| Watermark `fix/ia209875-1562-image-cache-busting` active: every size compressed, single `iloveimg_v` | OK |
| Theme page renders no `iloveimg_v` | OK |

---

## Deviations from Design (context only — not verdict criteria)

- 3.3: `refreshRowImages()` reads the span from the already-swapped cell instead of re-parsing
  the HTML (watermark re-parses). Same behaviour, `applyFragment()` signature unchanged. The
  reviewer confirmed there is no behavioural impact.

Note: deviations are intentional divergences logged by workers. If reviewer or security flagged
one as a real issue, it appears in their sections above.

---

## Strengths ✅

- Defensive URL → path mapping (scheme, query, fragment, percent-encoding, traversal, NUL) with a
  probe case for each.
- The version includes file size, so an overwrite within the same second still changes the URL.
- The URL map is keyed on the unversioned URL. `add_version_to_url` is idempotent and compatible
  with watermark's identical arg.
- The filters are gated by capability and `admin_init`. Front-end page views and REST are untouched.
- The JS degrades safely: it logs malformed data, does nothing without the span, and leaves the
  failure path unaffected.
- Small, consistent change. Fixing `resolve_source_path` removes the failure on query-string
  source URLs.

---

## Round 2 (no code changes since Round 1 — manual browser evidence added)

**Round 2 Verdict: PASS**

The source has not changed since Round 1 (`git status` matches, and no file under `admin/`, `dev/`,
`tests/` or `readme.txt` is newer than this report). The Round 1 phpstan, phpcs, build, WP-CLI probe
(32/32) and area-lint results still apply and were not re-run.

Tasks: 17/18 complete. Incomplete: 5.2 PR description note (cleanup, LOW, done when the PR is opened).

New evidence: manual browser tests by the developer on 2026-12-17:
- **Task 4.5 checklist:** all 5 items OK (see the table in the Test / Build / Lint section).
- **"Malformed URL data":** forced with `jQuery.ajaxSetup({ dataFilter })` prefixing `ROTO` to the
  map. `console.error` was logged, the compress completed with its badge, and that row's Restore
  worked.
- **"Compress fails":** `dataFilter` replaced the `ilove_img_compress_library` response with a
  failure fragment that has no URL map. The cell showed the error, the "Could not compress image."
  notice appeared, there were no console errors, and the thumbnail was unchanged.
- **"Row without a thumbnail":** the row `<img>` was removed before compressing. The compress
  completed with its badge and there were no console errors.

Updated compliance:
- **Now COMPLIANT (manual test):**
  - all 6 "Thumbnail refresh after compress without reload" scenarios
  - "Front end untouched"
  - "Both iLoveIMG plugins active"
  - "Single Restore"
  - "Restore all"
  - "Restore after an in-page compress"
- **Still PARTIAL:**
  - "Restore and compress again"
  - "Stable URL while the file is unchanged"
  - "Each size has its own version"
  - "Auto-compress on upload"
  - "Unauthorized restore" (server handler unchanged; see pre-existing R1-SEC3)

Compliance summary: 24/29 scenarios compliant (5 PARTIAL, 0 UNTESTED, 0 MISSING)

### Carried findings

| ID | Status |
|----|--------|
| R1-SC1 | RESOLVED (all 6 JS scenarios passed manually) |
| R1-SC2 | RESOLVED (Restore on an AJAX-updated row passed manually) |
| R1-TST1 | RESOLVED (task 4.5 done, results recorded) |
| R1-SC3 | OPEN (5 PARTIAL scenarios left) |
| R1-CR1 | OPEN |
| R1-CR2 | OPEN |
| R1-CR3 | OPEN |
| R1-CR4 | OPEN |
| R1-CR5 | OPEN |
| R1-SEC1 | OPEN (accepted trade-off, `design.md:116`) |
| R1-SEC2 | OPEN |
| R1-TST2 | OPEN |

No new findings.

---

# Final Verdict

**Verdict: PASS**

| ID | Severity | Status |
|----|----------|--------|
| R1-SC3 | MEDIUM | OPEN |
| R1-CR1 | MEDIUM | OPEN |
| R1-CR2 | MEDIUM | OPEN |
| R1-CR3 | MEDIUM | OPEN |
| R1-CR4 | LOW | OPEN |
| R1-CR5 | LOW | OPEN |
| R1-SEC1 | LOW | OPEN |
| R1-SEC2 | LOW | OPEN |
| R1-TST2 | LOW | OPEN |
