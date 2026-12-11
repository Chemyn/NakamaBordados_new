/* global jQuery, NakamaGC */
( function ( $ ) {
	'use strict';

	if ( typeof NakamaGC === 'undefined' ) {
		return;
	}

	var messages = NakamaGC.messages || {};

	/* ---------------------------------------------------------------
	 * Datos del destinatario (compra de tarjetas)
	 * ------------------------------------------------------------- */
	function syncRecipient() {
		var $section = $( '.nk-gc-delivery' );
		if ( ! $section.length ) {
			return;
		}
		var other = $section.find( 'input[name="nakama_gc_delivery"]:checked' ).val() === 'other';
		$section.find( '.nk-gc-recipient' ).prop( 'hidden', ! other );
	}

	function syncCounter() {
		var $field = $( '#nakama_gc_message' );
		if ( ! $field.length ) {
			return;
		}
		var max = parseInt( NakamaGC.max_message, 10 ) || 200;
		var length = Array.from( $field.val() || '' ).length;
		$( '#nk-gc-message-count' ).text( length + '/' + max );
	}

	$( document.body ).on( 'change', 'input[name="nakama_gc_delivery"]', syncRecipient );
	$( document.body ).on( 'input', '#nakama_gc_message', syncCounter );

	/* ---------------------------------------------------------------
	 * Canje
	 * ------------------------------------------------------------- */
	function feedback( text, isError ) {
		var $box = $( '#nk-gc-feedback' );
		$box.text( text || '' ).toggleClass( 'is-error', !! isError ).toggleClass( 'is-success', ! isError && !! text );
	}

	function busy( $button, on, label ) {
		if ( on ) {
			$button.data( 'nk-label', $button.text() ).prop( 'disabled', true ).text( label );
		} else {
			$button.prop( 'disabled', false ).text( $button.data( 'nk-label' ) || $button.text() );
		}
	}

	function request( action, data, $button, label ) {
		busy( $button, true, label );
		return $.post( NakamaGC.ajax_url, $.extend( { action: action, nonce: NakamaGC.nonce }, data ) )
			.done( function ( response ) {
				var payload = response && response.data ? response.data : {};
				$( '[data-nk-gc-applied]' ).html( payload.html || '' );
				feedback( payload.message, ! response.success );
				if ( response.success ) {
					$( '#nk-gc-code' ).val( '' );
				}
				$( document.body ).trigger( 'update_checkout' );
			} )
			.fail( function ( xhr ) {
				var payload = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : {};
				if ( typeof payload.html === 'string' ) {
					$( '[data-nk-gc-applied]' ).html( payload.html );
				}
				feedback( payload.message || messages.error, true );
			} )
			.always( function () {
				busy( $button, false );
				$( '#nk-gc-feedback' ).trigger( 'focus' );
			} );
	}

	$( document.body ).on( 'submit', '.nk-gc-redeem-form', function ( event ) {
		event.preventDefault();
		var code = $.trim( $( '#nk-gc-code' ).val() );
		if ( ! code ) {
			feedback( messages.required, true );
			$( '#nk-gc-code' ).trigger( 'focus' );
			return;
		}
		request( 'nakama_gc_apply', { code: code }, $( this ).find( '.nk-gc-submit' ), messages.applying );
	} );

	$( document.body ).on( 'click', '.nk-gc-remove', function () {
		request( 'nakama_gc_remove', { card: $( this ).data( 'card' ) }, $( this ), messages.removing );
	} );

	$( function () {
		syncRecipient();
		syncCounter();
	} );
}( jQuery ) );
