# Bulk Processing Specification (compress)

## Purpose

Defines how the plugin decides whether an image is already compressed, and how compression requests, especially the
media-library bulk action, behave for images that are already compressed or currently being compressed. Mirrored by
`iloveimg-wp-watermark` → `openspec/changes/bulk-skip-processed/specs/bulk-processing/spec.md`.

Definitions used below:
- **Compressed image**: an attachment whose stored compression result (`iloveimg_compress` meta) records at least one
  size processed by the API, whatever its current status value and whether or not that size saved bytes. A result
  where no size was processed does not count.
- **In-flight image**: an attachment whose compression job is running (not merely queued for retry) and has not
  exceeded the existing processing timeout.

## Requirements

### Requirement: Server refuses to re-compress a compressed image

The system MUST NOT start a compression job for a compressed image, whatever entry point requested it (bulk action,
"Compress all", single-row action, auto-compress on upload, or a direct AJAX request). When it refuses, the system MUST
NOT modify the image files, the backup or its record, the compression status, or the compression result.

#### Scenario: Direct request for a compressed image

- GIVEN an attachment that is a compressed image
- WHEN an authorized user sends the compress request for that attachment
- THEN no compression job MUST be sent to the iLoveIMG API
- AND the attachment's files, backup, status and compression result MUST be unchanged
- AND the response MUST identify the attachment as skipped because it is already compressed

#### Scenario: Compressed image whose status was reset

- GIVEN a compressed image whose status value is no longer "compressed" (for example, after its metadata was regenerated)
- WHEN a compress request is sent for it
- THEN the system MUST treat it as a compressed image and skip it

#### Scenario: Image only watermarked by the sibling plugin

- GIVEN an attachment that has a watermark result but no compression result
- WHEN a compress request is sent for it
- THEN the system MUST compress it normally

#### Scenario: Restored image can be compressed again

- GIVEN a compressed image that the user restored to its original
- WHEN a compress request is sent for it
- THEN the system MUST compress it normally

### Requirement: Server refuses to start a second job for an in-flight image

The system MUST NOT start a new compression job for an in-flight image. It SHOULD respond with the in-progress state so
that the client keeps tracking the running job. An image whose job exceeded the processing timeout MUST NOT be treated
as in flight.

#### Scenario: Bulk selection includes an image being compressed

- GIVEN an attachment whose compression job is running and within the timeout
- WHEN a compress request is sent for it
- THEN no additional compression job MUST be started
- AND the response MUST indicate that the image is still being processed

#### Scenario: Queued image is retried

- GIVEN an attachment queued for retry because the processing limit was reached, with no compression result
- WHEN a compress request is sent for it
- THEN the system MUST attempt to compress it under the normal queue rules

#### Scenario: Compressed image with no savings

- GIVEN a compressed image where no size saved bytes, so its row still shows the "Compress" button
- WHEN the user clicks "Compress" or includes it in a bulk action
- THEN the system MUST skip it and MUST NOT compress the file again
- AND the row MUST show the compressed details with no spinner

#### Scenario: Stale in-flight image

- GIVEN an attachment marked as in progress whose job exceeded the processing timeout and that has no compression result
- WHEN a compress request is sent for it
- THEN the system MUST compress it normally

### Requirement: Authorization is unchanged

The skip and in-flight checks MUST run only after the existing nonce, `upload_files` and per-attachment `edit_post`
checks. A skipped response MUST NOT be returned to a caller that fails those checks.

#### Scenario: Unauthorized request for a compressed image

- GIVEN a compressed image
- WHEN a request with an invalid nonce, or from a user without permission to edit the attachment, is sent
- THEN the system MUST reject it with the existing authorization error
- AND MUST NOT reveal whether the image is compressed

### Requirement: Bulk action skips compressed images

When the user runs the "Compress" bulk action from the media library list view or from the plugin's own media page,
the system MUST compress only the selected images that are neither compressed nor in flight, and MUST skip the rest.
The bulk action MUST remain available in the bulk-actions menu.

#### Scenario: Mixed selection

- GIVEN the user selects 3 uncompressed images and 2 compressed images in the list view
- WHEN the user applies the "Compress" bulk action
- THEN only the 3 uncompressed images MUST be compressed
- AND the 2 compressed images MUST NOT be modified
- AND one summary notice MUST report 3 compressed and 2 skipped

#### Scenario: Only compressed images selected

- GIVEN the user selects only compressed images
- WHEN the user applies the "Compress" bulk action
- THEN no compression request MUST be processed for them
- AND the page MUST NOT navigate to the "JavaScript required" fallback
- AND an informational notice MUST say that the selected images are already compressed

#### Scenario: Selection includes an image changed after the page loaded

- GIVEN the list view shows an image as uncompressed, but it was compressed elsewhere (another tab or auto-compress)
  after the page loaded
- WHEN the user applies the "Compress" bulk action including that image
- THEN the server MUST skip it
- AND the summary MUST count it as skipped, not as compressed or failed
- AND its row SHOULD show the compressed details

#### Scenario: Selection includes failures

- GIVEN a selection where one uncompressed image fails to compress and one compressed image is skipped
- WHEN the bulk action finishes
- THEN the summary notice MUST report the compressed, skipped and failed counts

#### Scenario: Non-image attachments in the selection

- GIVEN the selection includes an attachment that is not a supported image type
- WHEN the user applies the "Compress" bulk action
- THEN it MUST NOT be counted as skipped because it is already compressed

#### Scenario: Plugin's own media page

- GIVEN the user is on the plugin's own media page and selects images
- WHEN the user applies the "Compress" bulk action
- THEN the same skip rules and summary MUST apply

### Requirement: Bulk UI leaves no stuck rows

After a bulk run, no selected row MUST be left with a disabled action button or a visible spinner because it was
skipped.

#### Scenario: Skipped row after a bulk run

- GIVEN a bulk run that skipped a compressed image
- WHEN the run finishes
- THEN that row MUST show its compressed details or its previous state, with no spinner

### Requirement: Existing single and "Compress all" actions do not regress

The single-row "Compress" action and "Compress all" MUST keep compressing uncompressed images as before.

#### Scenario: Single action on an uncompressed image

- GIVEN an uncompressed image
- WHEN the user clicks its "Compress" button
- THEN it MUST be compressed and its row MUST show the compressed details

#### Scenario: Compress all

- GIVEN the plugin's media page lists uncompressed images
- WHEN the user clicks "Compress all"
- THEN every listed uncompressed image MUST be compressed
- AND no compressed image MUST be compressed again
