import './checkout.scss';
import blockUI from 'jquery-blockui';

( function ( $, document ) {
	class giftyGiftCards {
		// Constructor
		constructor() {
			document.addEventListener( 'DOMContentLoaded', () => {
				this.init();
			} );
		}

		// Initialize
		init() {
			// Bind (form) events
			this.bindEvents();
		}

		/**
		 * Bind events
		 * Note that we actually bind to the document. This is on purpose, as certain plugins and
		 * WooCommerce replace entire dom sections on certain events. This would cause our event
		 * listeners to be removed, and thus not work anymore.
		 */
		bindEvents() {
			// Bind to #gifty_cart_code field
			$( document ).on(
				'input',
				'#gifty_cart_code',
				this.handleGiftCardCodeInput.bind( this )
			);
			$( document ).on(
				'keypress',
				'#gifty_cart_code',
				this.handleGiftCardCodeInput.bind( this )
			);

			// Bind to #gifty_cart_submit button
			$( document ).on(
				'click',
				'#gifty_cart_submit',
				this.handleGiftCardSubmit.bind( this )
			);

			// Bind to .gifty-gift-card-remove button
			$( document ).on(
				'click',
				'.gifty-gift-card-remove',
				this.handleGiftCardRemove.bind( this )
			);
		}

		// Display a notice in the cart
		displayCartNotice( message, type ) {
			// Get the notices container (fallback to .woocommerce-notices-wrapper)
			const noticesContainer =
				document.getElementById( 'gifty_gift_card_notices_wrapper' ) ||
				document.querySelector( '.woocommerce-notices-wrapper' );

			// A theme can leave it out
			if ( ! noticesContainer ) {
				return;
			}

			const noticeElement = document.createElement( 'div' );
			noticeElement.classList.add( 'woocommerce-' + type );
			noticeElement.textContent = message;

			// Replace existing notices
			noticesContainer.replaceChildren( noticeElement );
			noticesContainer.scrollIntoView();

			// Hide the notice after 8 seconds
			setTimeout( () => noticeElement.remove(), 8000 );
		}

		// Get the code without the characters that a customer can type in between, like dashes
		getCode() {
			return document
				.getElementById( 'gifty_cart_code' )
				.value.replace( /[^a-zA-Z0-9]/g, '' );
		}

		updateSubmitButton() {
			document.getElementById( 'gifty_cart_submit' ).disabled =
				this.getCode().length < 16;
		}

		handleGiftCardCodeInput( event ) {
			this.updateSubmitButton();

			// Handle form submission
			if ( event.which === 13 ) {
				event.preventDefault(); // Prevent the default form submit action

				// Trigger the click event on the submit button
				$( '#gifty_cart_submit' ).click();
			}
		}

		// Handle gift card submit
		handleGiftCardSubmit( event ) {
			event.preventDefault();

			this.sendRequest(
				{
					action: 'gifty_apply_gift_card',
					security: gifty_checkout_params.apply_gift_card_nonce,
					card_code: this.getCode(),
				},
				() => {
					document.getElementById( 'gifty_cart_code' ).value = '';
					this.updateSubmitButton();
				}
			);
		}

		// Handle gift card remove
		handleGiftCardRemove( event ) {
			event.preventDefault();

			this.sendRequest( {
				action: 'gifty_remove_gift_card',
				security: gifty_checkout_params.remove_gift_card_nonce,
				card_id: event.currentTarget.dataset.giftCardId,
			} );
		}

		// Send a request to the AJAX handler, and show the result
		sendRequest( data, onSuccess = () => {} ) {
			const totals = [
				$( 'div.cart_totals' ),
				$( 'div.woocommerce-checkout-review-order' ),
			];
			const form = new FormData();
			const request = new XMLHttpRequest();

			Object.entries( data ).forEach( ( [ name, value ] ) =>
				form.append( name, value )
			);
			totals.forEach( ( $node ) => this.block( $node ) );

			// This also comes after an error of the network, without a response
			request.onloadend = () => {
				totals.forEach( ( $node ) => this.unblock( $node ) );

				if ( request.response?.success === true ) {
					onSuccess();
				}

				this.handleResponse( request );
			};

			request.open( 'POST', gifty_checkout_params.ajax_url );
			request.responseType = 'json';
			request.send( form );
		}

		handleResponse( request ) {
			const isSuccessful = request.response?.success === true;

			// An answer that can't be read, for example because PHP printed a message of another plugin before it, can also be
			// about a gift card that is applied. The totals show that.
			if ( isSuccessful || ! request.response ) {
				// Refresh the totals on the cart page
				$( document.body ).trigger( 'wc_update_cart' );

				// Refresh the totals on the checkout page
				$( document.body ).trigger( 'update_checkout', {
					update_shipping_method: false,
				} );
			}

			this.displayCartNotice(
				request.response?.data || gifty_checkout_params.error_message,
				isSuccessful ? 'message' : 'error'
			);
		}

		/*
        The blocked functions are derived from the WooCommerce cart.js file to mimic the same behaviour.
         */

		// Check if a node is blocked
		is_blocked( $node ) {
			return (
				$node.is( '.processing' ) ||
				$node.parents( '.processing' ).length
			);
		}

		// Block a node
		block( $node ) {
			if ( ! this.is_blocked( $node ) ) {
				$node.addClass( 'processing' ).block( {
					message: null,
					overlayCSS: {
						background: '#fff',
						opacity: 0.6,
					},
				} );
			}
		}

		// Unblock a node
		unblock( $node ) {
			$node.removeClass( 'processing' ).unblock();
		}
	}

	// Initialize giftyGiftCards
	new giftyGiftCards();
} )( jQuery, document, blockUI );
