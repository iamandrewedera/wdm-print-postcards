/* global wdmPrintPostcards, wdmPrintItemIds, jQuery */
( function ( $ ) {
	'use strict';

	// -------------------------------------------------------------------------
	// Card scale (mm-sized cards scaled for screen readability)
	// -------------------------------------------------------------------------

	var $scaleInput = $( '#wdm-print-scale' );

	function applyScale( pct ) {
		var scale = pct / 100;
		$( '.wdm-pcard' ).css( {
			transform: 'scale(' + scale + ')',
			transformOrigin: 'top left',
		} );
	}

	$scaleInput.on( 'input change', function () {
		applyScale( parseInt( $( this ).val(), 10 ) || 100 );
	} );

	// Apply default scale on load so cards fit the screen comfortably.
	applyScale( parseInt( $scaleInput.val(), 10 ) || 100 );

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
	// Print
	// -------------------------------------------------------------------------

	$( '#wdm-btn-print' ).on( 'click', function () {
		// Reset scale so cards print at true mm dimensions.
		$( '.wdm-pcard' ).css( { transform: 'none', transformOrigin: '' } );
		window.print();
		// Restore scale after print dialog closes.
		setTimeout( function () {
			applyScale( parseInt( $scaleInput.val(), 10 ) || 100 );
		}, 500 );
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
				action: 'wdm_mark_postcards_printed',
				nonce:  wdmPrintPostcards.nonce,
				items:  wdmPrintItemIds,
			},
			function ( response ) {
				if ( response.success ) {
					// Visually mark cards as done.
					$( '.wdm-pcard' ).attr( 'data-printed', '1' );
					$btn.text( response.data.message );
					// Auto-reload to refresh the list after a moment.
					setTimeout( function () {
						window.location.reload();
					}, 1500 );
				} else {
					alert( response.data && response.data.message ? response.data.message : 'Error' );
					$btn.prop( 'disabled', false ).text( wdmPrintPostcards.markBtnLabel );
				}
			},
			'json'
		).fail( function () {
			alert( 'Request failed. Please try again.' );
			$btn.prop( 'disabled', false );
		} );
	} );

} )( jQuery );
