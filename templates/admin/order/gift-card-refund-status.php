<?php

use Gifty\WooCommerce\Admin\OrderActions;
use Gifty\WooCommerce\Ledger\RefundOperation;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * A refund to gift cards that is not finished yet. It has the same three columns as the other totals of WooCommerce.
 *
 * @var $order WC_Order
 * @var $operation RefundOperation
 * @var $gift_cards array
 * @var $can_manage bool
 */
?>
<tr class="gifty-refund-status">
    <td colspan="3"><div style="border-top: 1px solid #999; margin: 12px 0;"></div></td>
</tr>
<tr class="gifty-refund-status">
    <td class="label label-highlight"><?php esc_html_e( 'Refund not finished', 'gifty-woocommerce' ); ?>:</td>
    <td width="1%"></td>
    <td class="total"><?php echo wp_kses_post( wc_price( $operation->requested_cents / 100, [ 'currency' => $operation->currency ] ) ); ?></td>
</tr>
<?php foreach ( $gift_cards as $gift_card ) : ?>
    <tr class="gifty-refund-status">
        <td class="label">
            <?php esc_html_e( 'Gift Card', 'gifty-woocommerce' ); ?>
            <small>(<?php echo esc_html( $gift_card['masked_code'] ); ?>)</small>:
        </td>
        <td width="1%"></td>
        <td class="total"><?php echo wp_kses_post( wc_price( $gift_card['refund']->amount_cents / 100, [ 'currency' => $operation->currency ] ) ); ?></td>
    </tr>
    <tr class="gifty-refund-status">
        <td><span class="description"><?php echo esc_html( ucfirst( $gift_card['status'] ) ); ?></span></td>
        <td colspan="2"></td>
    </tr>
<?php endforeach; ?>
<?php if ( $can_manage ) : ?>
    <tr class="gifty-refund-status">
        <td colspan="3" style="padding: 4px 0 8px;">
            <a class="button" href="<?php echo esc_url( OrderActions::get_url( OrderActions::RETRY_REFUND, $order->get_id(), $operation->operation_id ) ); ?>"><?php
                esc_html_e( 'Try again', 'gifty-woocommerce' ); ?></a>
        </td>
    </tr>
<?php endif; ?>
