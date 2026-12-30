<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * The amounts and the button in the refund form. The script of this plugin moves them to the right place in the form.
 *
 * @var $order WC_Order
 * @var $already_refunded float
 * @var $available_to_refund float
 * @var $can_refund bool
 * @var $operation_id string
 * @var $operation_signature string
 */

$refund_amount = '<span class="wc-order-refund-amount">' . wc_price( 0, array( 'currency' => $order->get_currency() ) ) . '</span>';

?>
<tr class="wc-gifty-refund-applied" data-amount="<?php echo esc_attr( $already_refunded ); ?>" style="display: none;">
    <td class="label"><?php esc_html_e( 'Amount already refunded to Gifty gift cards', 'gifty-woocommerce' ); ?>:</td>
    <td class="total"><?php echo wp_kses_post( wc_price( $already_refunded * -1, [ 'currency' => $order->get_currency() ] ) ); ?></td>
</tr>
<tr class="wc-gifty-refund-available" data-amount="<?php echo esc_attr( $available_to_refund ); ?>" style="display: none;">
    <td class="label"><?php esc_html_e( 'Amount available to refund to Gifty gift cards', 'gifty-woocommerce' ); ?>:</td>
    <td class="total">
        <?php echo wp_kses_post( wc_price( $available_to_refund, [ 'currency' => $order->get_currency() ] ) ); ?>
        <?php if ( $can_refund ) : ?>
            <button type="button" class="button button-primary wc-gifty-refund-button" style="display: none;"
                    data-operation-id="<?php echo esc_attr( $operation_id ); ?>"
                    data-operation-signature="<?php echo esc_attr( $operation_signature ); ?>"><?php
                /* translators: 1: amount, 2: Gifty */
                echo sprintf( esc_html__( 'Refund %1$s via %2$s', 'woocommerce' ), wp_kses_post( $refund_amount ), 'Gifty' ); ?></button>
        <?php endif; ?>
    </td>
</tr>
