/**
 * Shared row-status seam for compress fragment detection and in-place DOM swap.
 *
 * Both the single-item compress path (compress/index.js) and the bulk queue
 * runner (bulk/queue.js) use these helpers so the done-detection contract and
 * the fragment-swap logic have exactly one implementation (DRY).
 *
 * CONTRACT: `iloveimg__badge__percent` is the shared completion marker emitted
 * by render_compress_details() on success.  Never rename on one side only.
 *
 * CONTRACT: `iloveimg-skipped` is the hidden marker span the server appends after the done
 * fragment when a trigger found the image already compressed (nothing re-compressed). It is a
 * cross-repo contract shared with iloveimg-wp-watermark. Never rename on one side only.
 *
 * CONTRACT: done fragments carry a hidden `.iloveimg-compress-image-urls` span whose
 * `data-iloveimg-compress-image-urls` attribute is a JSON map of
 * `{ "<url without ?#>": "<url>?iloveimg_v=<mtime>-<size>" }`. applyFragment() uses it
 * to cache-bust the row's thumbnails (see refreshRowImages()).
 */

/**
 * Detect whether an AJAX HTML fragment indicates a completed compression.
 * render_compress_details() always emits iloveimg__badge__percent on success.
 *
 * @param {string} data  Raw HTML string returned by the AJAX endpoint.
 * @returns {boolean}
 */
export function isDoneFragment( data ) {
	// Guard typeof before indexOf to avoid TypeError on non-string values.
	return typeof data === 'string' && data.indexOf( 'iloveimg__badge__percent' ) !== -1;
}

/**
 * Detect whether a trigger response is the already-compressed "skipped" fragment
 * (done fragment followed by the `iloveimg-skipped` marker).
 *
 * @param {string} data  Raw HTML string returned by the AJAX endpoint.
 * @returns {boolean}
 */
export function isSkippedFragment( data ) {
	return typeof data === 'string' && data.indexOf( 'iloveimg-skipped' ) !== -1;
}

/**
 * Swap a row status <td> with the returned HTML fragment in place.
 * Callers are responsible for any poller re-binding after the swap — this
 * function intentionally does only the DOM replacement so it stays usable
 * from both the single-item path (which manages its own setInterval) and
 * the bulk queue path (which has its own poll loop).
 *
 * @param {jQuery} $td   The table-cell jQuery object whose content will be replaced.
 * @param {string} data  Raw HTML fragment to inject.
 */
export function applyFragment( $td, data ) {
	$td.html( data );
	refreshRowImages( $td );
}

/**
 * Rewrite the row's thumbnail URLs to their cache-busted versions.
 *
 * Reads the hidden `.iloveimg-compress-image-urls` span inside the swapped cell.
 * Every <img> in the row whose `src` (or any `srcset` candidate), minus
 * query/hash, is a key of that map is rewritten to the mapped URL. Fragments
 * without the span (failure/poll) are a no-op.
 *
 * @param {jQuery} $td  The status table cell that was just updated.
 */
function refreshRowImages( $td ) {
	var $span = $td.find( '.iloveimg-compress-image-urls' );
	if ( ! $span.length ) {
		return;
	}

	var map;
	try {
		map = JSON.parse( $span.attr( 'data-iloveimg-compress-image-urls' ) );
	} catch ( error ) {
		console.error( 'iloveimg-compress: invalid image URL map', error );
		return;
	}
	if ( ! map || typeof map !== 'object' ) {
		return;
	}

	var rewrite = function ( url ) {
		var key = url.split( /[?#]/ )[0];
		return Object.prototype.hasOwnProperty.call( map, key ) ? map[ key ] : url;
	};

	$td.closest( 'tr' ).find( 'img' ).each( function () {
		var img = this;
		var src = img.getAttribute( 'src' );
		if ( src ) {
			img.setAttribute( 'src', rewrite( src ) );
		}
		var srcset = img.getAttribute( 'srcset' );
		if ( srcset ) {
			var candidates = srcset.split( /,\s+/ ).map( function ( candidate ) {
				var parts = candidate.trim().split( /\s+/ );
				parts[0] = rewrite( parts[0] );
				return parts.join( ' ' );
			} );
			img.setAttribute( 'srcset', candidates.join( ', ' ) );
		}
	} );
}

/**
 * Render an error badge into a row's status-column cell on failure.
 *
 * Clears the cell content (removing the disabled button and spinner),
 * then injects a plain-text error badge.  The original button is NOT
 * re-enabled — the row is permanently marked failed for this page-load.
 *
 * The message is written via textContent (never innerHTML) to prevent
 * XSS from untrusted strings (constitution constraint).
 *
 * @param {jQuery} $cell    The status-column <td> jQuery object.
 * @param {string} message  Plain-text error message (already i18n-translated by the caller).
 */
export function markRowFailed( $cell, message ) {
	var badge = document.createElement( 'p' );
	badge.className = 'iloveimg-status-failed';
	badge.textContent = message;
	// empty() removes the disabled button and spinner; append() injects the badge.
	$cell.empty().append( badge );
}

