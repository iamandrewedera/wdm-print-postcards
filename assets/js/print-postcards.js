/* global wdmPrintPostcards, wdmPrintItemIds, jQuery */
( function ( $ ) {
	'use strict';

	// -------------------------------------------------------------------------
	// Card scale (scales cards for screen readability; reset to none on print)
	// -------------------------------------------------------------------------

	var $scaleInput = $( '#wdm-print-scale' );

	function applyScale( pct ) {
		var scale = pct / 100;
		$( '.wdm-pcard' ).css( {
			transform       : 'scale(' + scale + ')',
			transformOrigin : 'top left',
		} );
	}

	$scaleInput.on( 'input change', function () {
		applyScale( parseInt( $( this ).val(), 10 ) || 100 );
	} );

	// Apply default scale on load.
	applyScale( parseInt( $scaleInput.val(), 10 ) || 100 );

	// -------------------------------------------------------------------------
	// Show / hide order range inputs based on selected mode
	// -------------------------------------------------------------------------

	var $modeSelect = $( '#wdm-print-mode' );
	var $rangeWrap  = $( '#wdm-range-wrap' );

	function syncRangeVisibility() {
		if ( $modeSelect.val() === 'order_range' ) {
			$rangeWrap.addClass( 'is-visible' );
		} else {
			$rangeWrap.removeClass( 'is-visible' );
		}
	}

	$modeSelect.on( 'change', syncRangeVisibility );
	syncRangeVisibility(); // run on page load in case PHP already set is-visible

	// -------------------------------------------------------------------------
	// Font-size adjustment per card
	// -------------------------------------------------------------------------

	$( document ).on( 'click', '.wdm-pcard__font-plus', function () {
		changeFont( $( this ).closest( '.wdm-pcard' ), 1 );
	} );

	$( document ).on( 'click', '.wdm-pcard__font-minus', function () {
		changeFont( $( this ).closest( '.wdm-pcard' ), -1 );
	} );

	function changeFont( $card, delta ) {
		var current = parseInt( $card.data( 'font-size' ), 10 ) || 14;
		var next    = Math.max( 8, Math.min( 32, current + delta ) );
		$card.data( 'font-size', next );
		$card.find( '.wdm-pcard__text' ).css( 'font-size', next + 'px' );
	}

	// -------------------------------------------------------------------------
	// Print — opens a minimal new window with just the cards so that
	// WordPress admin chrome, body margins and hidden-but-space-occupying
	// elements can never cause a trailing blank page.
	// -------------------------------------------------------------------------

	$( '#wdm-btn-print' ).on( 'click', function () {
		var wrapEl = document.getElementById( 'wdm-print-wrap' );
		if ( ! wrapEl ) {
			return;
		}

		// Grab the inline <style> block that contains the per-product px sizes.
		var inlineStyles = '';
		document.querySelectorAll( 'style' ).forEach( function ( el ) {
			if ( el.textContent.indexOf( 'wdm-pcard' ) !== -1 ) {
				inlineStyles += '<style>' + el.textContent + '</style>';
			}
		} );

		var printWin = window.open( '', '_blank', 'width=1024,height=768' );
		if ( ! printWin ) {
			alert( 'Please allow pop-ups for this page to use the print function.' );
			return;
		}

		printWin.document.write(
			'<!DOCTYPE html><html><head>' +
			'<meta charset="UTF-8">' +
			'<title>Print Cards</title>' +
			'<link rel="stylesheet" href="' + wdmPrintPostcards.cssUrl + '">' +
			inlineStyles +
			'</head><body>' +
			'<div class="wdm-print-wrap">' + wrapEl.innerHTML + '</div>' +
			'</body></html>'
		);
		printWin.document.close();
		printWin.focus();

		// Give the external stylesheet time to load before opening the print dialog.
		setTimeout( function () {
			printWin.print();
			// Do not auto-close — let the user dismiss the dialog first.
		}, 400 );
	} );

	// -------------------------------------------------------------------------
	// Save postcard message override
	// -------------------------------------------------------------------------

	// Show "Save message" button when text is edited.
	$( document ).on( 'input', '.wdm-pcard__text', function () {
		var $btn = $( this ).closest( '.wdm-pcard' ).find( '.wdm-pcard__save-msg' );
		$btn.show().removeClass( 'is-saved is-error' ).text( 'Save message' ).prop( 'disabled', false );
	} );

	$( document ).on( 'click', '.wdm-pcard__save-msg', function () {
		var $btn    = $( this );
		var $card   = $btn.closest( '.wdm-pcard' );
		var itemId  = $card.attr( 'data-item-id' );
		var message = $card.find( '.wdm-pcard__text' ).get( 0 ).innerText.trim();

		$btn.prop( 'disabled', true ).text( '…' );

		$.post(
			wdmPrintPostcards.ajaxUrl,
			{
				action  : 'wdm_save_postcard_message',
				nonce   : wdmPrintPostcards.nonce,
				item_id : itemId,
				message : message,
			},
			function ( response ) {
				if ( response.success ) {
					$btn.addClass( 'is-saved' ).text( '✓ Saved' );
					setTimeout( function () {
						$btn.hide().removeClass( 'is-saved' ).text( 'Save message' );
					}, 2000 );
				} else {
					$btn.addClass( 'is-error' ).text( '✗ Error' ).prop( 'disabled', false );
				}
			},
			'json'
		).fail( function () {
			$btn.addClass( 'is-error' ).text( '✗ Failed' ).prop( 'disabled', false );
		} );
	} );

	// -------------------------------------------------------------------------
	// Mark as printed
	// -------------------------------------------------------------------------

	$( '#wdm-btn-mark-printed' ).on( 'click', function () {
		if ( ! confirm( wdmPrintPostcards.confirmMark ) ) {
			return;
		}

		var $btn = $( this );
		$btn.prop( 'disabled', true ).text( '…' );

		$.post(
			wdmPrintPostcards.ajaxUrl,
			{
				action : 'wdm_mark_postcards_printed',
				nonce  : wdmPrintPostcards.nonce,
				items  : wdmPrintItemIds,
			},
			function ( response ) {
				if ( response.success ) {
					$( '.wdm-pcard' ).attr( 'data-printed', '1' );
					$btn.text( response.data.message );
					setTimeout( function () {
						window.location.reload();
					}, 1500 );
				} else {
					var msg = response.data && response.data.message ? response.data.message : 'Error';
					alert( msg );
					$btn.prop( 'disabled', false ).text(
						wdmPrintPostcards.markedMsg || 'Mark all on this page as printed'
					);
				}
			},
			'json'
		).fail( function () {
			alert( 'Request failed. Please try again.' );
			$btn.prop( 'disabled', false );
		} );
	} );

} )( jQuery );
