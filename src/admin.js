( function ( $, document ) {
	class giftyAdminOrder {
		constructor() {
			this.pendingRefund = null;

			$( () => this.init() );
		}

		// Initialize
		init() {
			this.render();

			// WooCommerce replaces the items and the refund form after some actions, for example after a refund that failed
			$( document ).on( 'ajaxComplete', () => this.render() );

			// These elements stay when WooCommerce replaces the form
			$( '#woocommerce-order-items' )
				.on(
					'click',
					'.wc-gifty-refund-button',
					this.handle_refund_event.bind( this )
				)
				// Used to filter the data sent to the server
				.on(
					'woocommerce_order_meta_box_do_refund_ajax_data',
					this.filter_refund_data.bind( this )
				);

			$( document ).on( 'click', '[data-gifty-confirm]', ( event ) => {
				const question = $( event.currentTarget ).data(
					'gifty-confirm'
				);

				// eslint-disable-next-line no-alert -- WooCommerce does the same on this page
				if ( question && ! window.confirm( question ) ) {
					event.preventDefault();
				}
			} );
		}

		render() {
			// If .gifty-order-totals is available, render the payments
			if ( $( '.gifty-order-totals' ).length > 0 ) {
				this.renderPaymentsOnOrderPage();
			}

			// If we are on the order page, render refund options
			if (
				$( '.wc-order-refund-items' ).length > 0 &&
				$( '.wc-gifty-refund-available' ).length > 0
			) {
				this.renderRefundOptionsOnOrderPage();
			}
		}

		renderPaymentsOnOrderPage() {
			// Hide the total without gift card payment
			$( '.gifty-order-totals' ).next( 'tr' ).hide();
		}

		renderRefundOptionsOnOrderPage() {
			// Find <label for="refund_amount"> in table wc-order-totals
			const baseRow = $( '.wc-order-totals' )
				.find( 'label[for="refund_amount"]' )
				.closest( 'tr' );

			// Move the rows above the base row
			$( '.wc-gifty-refund-applied' ).insertBefore( baseRow ).show();
			$( '.wc-gifty-refund-available' ).insertBefore( baseRow ).show();

			// Prepend the .wc-gifty-refund-button button to the .refund-actions div
			$( '.wc-gifty-refund-button' ).prependTo( '.refund-actions' ).show();
		}

		handle_refund_event( event ) {
			// This is the click below, which is meant for WooCommerce
			if ( this.pendingRefund !== null ) {
				return;
			}

			const button = $( event.currentTarget );

			// Set the refund to be picked up in filter_refund_data()
			this.pendingRefund = {
				gifty_refund: true,
				gifty_operation_id: button.data( 'operation-id' ),
				gifty_operation_signature: button.data( 'operation-signature' ),
			};

			try {
				// WooCommerce handles a click on a button with this class. It asks for a confirmation and sends the request
				// before this returns.
				button.addClass( 'do-api-refund' ).trigger( 'click' );
			} finally {
				// Without a confirmation there is no request, and then the next refund can be one of the payment provider
				button.removeClass( 'do-api-refund' );
				this.pendingRefund = null;
			}
		}

		filter_refund_data( event, data ) {
			if ( this.pendingRefund === null ) {
				return data;
			}

			// WooCommerce only knows the part of the payment provider, and that part does not change
			return Object.assign( data, this.pendingRefund, {
				gifty_refund_amount: data.refund_amount,
				refund_amount: 0,
			} );
		}
	}

	new giftyAdminOrder();
} )( jQuery, document );
