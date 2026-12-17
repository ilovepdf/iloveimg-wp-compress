# Image Refresh Specification

Jira: IA209875-1562 (ticket filed for watermark; same root cause in compress)

## Purpose

Defines how wp-admin shows the current version of an attachment's image files after the plugin
overwrites them (compress, re-compress, auto-compress on upload, Restore, Restore all). The plugin
overwrites files at the same path, so any URL shown for them must change whenever the file content
changes; otherwise the browser may reuse a stale cached copy.

Mirrors the `image-refresh` spec of `iloveimg-wp-watermark` (same change name). Both plugins MUST
use the same version parameter name and value format so they can be active together.

Scope: wp-admin pages and admin-ajax responses only. Front-end (theme) image URLs are out of scope.

## Requirements

### Requirement: Versioned attachment image URLs in wp-admin

When rendered in wp-admin or in an admin-ajax response for a user who can manage media
(`upload_files` capability), every URL that points to an image file of
an attachment (full size and each intermediate size) MUST include a version parameter derived from
that specific file's last modification. The version MUST change whenever that file is overwritten,
and MUST stay the same while the file is unchanged.

This applies to: the image `src`, every `srcset` candidate, list-table thumbnails (core Media
Library and the plugin's media screens), and the per-size URLs in the Media Library grid and modal
data. The attachment's top-level "File URL" (`url` in the modal data) MUST stay unversioned.

#### Scenario: URL changes after compress

- GIVEN an attachment whose image URLs are rendered in wp-admin with version V1
- WHEN it is compressed and its files are overwritten
- THEN the next wp-admin render of those URLs carries a version different from V1

#### Scenario: URL changes after Restore

- GIVEN a compressed attachment whose image URLs carry version V2
- WHEN the attachment is restored (single Restore or Restore all)
- THEN the next wp-admin render of those URLs carries a version different from V2

#### Scenario: Restore and compress again

- GIVEN an attachment that was compressed and then restored
- WHEN it is compressed again
- THEN the rendered URLs carry a version different from the restored version

#### Scenario: Stable URL while the file is unchanged

- GIVEN an attachment that has not been modified
- WHEN wp-admin renders its image URLs twice
- THEN both renders carry the same version, so the browser can keep using its cache

#### Scenario: Each size has its own version

- GIVEN an attachment where only some sizes were selected for compression
- WHEN wp-admin renders the URLs of each size
- THEN the compressed sizes carry a new version and the untouched sizes keep their previous version

#### Scenario: Auto-compress on upload

- GIVEN auto-compress on upload is enabled
- WHEN an image is uploaded and compressed in the background
- THEN the URLs rendered after the compress finishes carry a version different from those
  rendered before it

#### Scenario: srcset stays valid

- GIVEN an image rendered in wp-admin with a versioned `src`
- WHEN its `srcset` is generated
- THEN the `srcset` is still produced (not dropped) and every candidate carries its own file's version

#### Scenario: Missing file

- GIVEN an attachment whose file for a size does not exist on disk
- WHEN wp-admin renders that size's URL
- THEN the URL is rendered without a version parameter and no error or warning is emitted

#### Scenario: Existing query arguments are preserved

- GIVEN an attachment URL that already contains query arguments (e.g. added by another plugin or a CDN)
- WHEN the version parameter is added
- THEN the existing query arguments are kept

#### Scenario: Front end untouched

- GIVEN a public (non-admin) page that renders an attachment
- WHEN the page is generated
- THEN the attachment URLs that WordPress renders at request time do not include the plugin's
  version parameter

#### Scenario: Size URL inserted into post content (accepted)

- GIVEN a user inserts an image at a specific size from the media modal into a post
- WHEN the post is saved
- THEN the stored URL MAY include the version parameter current at insert time
- AND that URL still resolves to the same image file

#### Scenario: Users without media access

- GIVEN a request from a user without the `upload_files` capability, or a logged-out request
- WHEN attachment image URLs are rendered in wp-admin or admin-ajax
- THEN the URLs do not include the plugin's version parameter

#### Scenario: Both iLoveIMG plugins active

- GIVEN iLoveIMG Compress and iLoveIMG Watermark are both active
- WHEN wp-admin renders an attachment's image URLs
- THEN each URL carries exactly one version parameter, with the same value whichever plugin added it last

### Requirement: Version parameter does not leak information

The version parameter MUST NOT expose filesystem paths or any data other than a value derived from
the file's modification time and size.

#### Scenario: Version value content

- GIVEN any versioned attachment URL rendered by wp-admin
- WHEN the version parameter is inspected
- THEN it has the form `<digits>-<digits>` and contains no path or server information

#### Scenario: Overwrite within the same second

- GIVEN a size file that is overwritten with different content within the same second as its
  previous write (e.g. Restore immediately after a compress)
- WHEN wp-admin renders that size's URL
- THEN the version differs from the previous one whenever the file size differs

### Requirement: Compress accepts versioned source URLs

Compression MUST process every selected size when the attachment's size URLs include a query
string (this plugin's version parameter, the watermark plugin's, or any other). Mapping a URL to a
file MUST only resolve files inside the uploads folder.

#### Scenario: Compress a previously versioned attachment

- GIVEN an attachment whose size URLs carry a version parameter
- WHEN it is compressed (single, bulk, compress all, or auto-compress)
- THEN every selected size is compressed and its sizes are recorded, exactly as without the parameter

#### Scenario: Watermark plugin active

- GIVEN the watermark plugin is active and adds its version parameter to attachment URLs
- WHEN an attachment is compressed
- THEN no size is skipped because of the query string

#### Scenario: URL outside uploads or with traversal

- GIVEN a size URL that is outside the uploads base URL, or whose decoded path contains a `..`
  segment or a NUL byte
- WHEN it is mapped to a file
- THEN no file path is returned and that size is skipped, as for a missing file

### Requirement: Thumbnail refresh after compress without reload

On the plugin's media screens, when a compress finishes for an attachment, its row thumbnail MUST
be updated in place to the new image without reloading the page. This MUST hold for every compress
entry point: single click, status polling, bulk form and "Compress all". Finished rows MUST still
be detected as done exactly as before.

#### Scenario: Single compress

- GIVEN the plugin's media list showing an uncompressed attachment
- WHEN the user clicks Compress on that row and the operation finishes successfully
- THEN the row thumbnail shows the compressed image without a page reload
- AND the row shows the same compress details as before this change

#### Scenario: Status poller completes

- GIVEN a row whose compress is in progress and being polled
- WHEN polling reports that the compress finished
- THEN the row thumbnail shows the compressed image without a page reload

#### Scenario: Bulk and Compress all

- GIVEN several rows compressed through the bulk form or "Compress all"
- WHEN each row finishes
- THEN each finished row's thumbnail shows its compressed image without a page reload
- AND the bulk progress counts finished rows exactly as before

#### Scenario: Compress fails

- GIVEN a row being compressed
- WHEN the operation fails
- THEN the row thumbnail is left unchanged and the existing error display is shown

#### Scenario: Row without a thumbnail

- GIVEN a finished row that has no thumbnail element on screen
- WHEN the compress completes
- THEN the status update proceeds normally and no script error occurs

#### Scenario: Malformed URL data

- GIVEN a done response whose URL data cannot be parsed
- WHEN the row is updated
- THEN the status cell is still updated, the thumbnail is left unchanged, and the error is logged
  to the browser console

### Requirement: Restore shows the original image on the first reload

After Restore or Restore all completes, the page reload that follows MUST show the restored
(original) image on the first load, without further manual reloads.

#### Scenario: Single Restore

- GIVEN a compressed attachment displayed in wp-admin
- WHEN the user runs Restore and the page reloads
- THEN the restored image is displayed on that first reload

#### Scenario: Restore all

- GIVEN several compressed attachments displayed in wp-admin
- WHEN the user runs Restore all and the page reloads
- THEN every restored attachment is displayed with its original image on that first reload

### Requirement: Restore button on AJAX-updated rows

When a compress finishes in-page and a backup of the original exists, the row MUST show the Restore
button, as it does for a done row rendered at page load. The Restore button MUST respond to clicks
on rows updated by AJAX, without a page reload, while preserving the existing nonce and capability
checks.

#### Scenario: Restore after an in-page compress

- GIVEN backups are enabled and a row was compressed in-page
- WHEN the compress finishes
- THEN the row shows a Restore button
- AND clicking it sends and handles the restore request exactly as for a button present at page load

#### Scenario: No backup

- GIVEN backups are disabled, so no backup exists for the attachment
- WHEN a compress finishes in-page
- THEN no Restore button is shown, as on page load

#### Scenario: Unauthorized restore

- GIVEN a user without the required capability or with an invalid nonce
- WHEN a restore request is sent
- THEN it is rejected exactly as before this change
