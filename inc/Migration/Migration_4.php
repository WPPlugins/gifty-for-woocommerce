<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Migration;

use Gifty\WooCommerce\Ledger\LedgerDatabase;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Masks full gift card codes written into order notes by v1 of the plugin so anyone with read access
 * to historical orders can no longer see or redeem the original bearer codes.
 */
class Migration_4 extends LedgerDatabase implements MigrationInterface {
    private const BATCH_SIZE = 250;

    /**
     * Anchored to the exact v1 order note templates (English and Dutch) so ordinary text is never matched:
     * - "Reserved/Redeemed/Released €10 on gift card <CODE> with transaction tr_123"
     * - "The used gift card (<CODE>) on order (123) cannot be retrieved from the API."
     *
     * Matches any formatting (contiguous, hyphenated, or spaced) between the fixed phrases and preserves the last 4 chars.
     */
    private const CODE_PATTERN = '/((?:gift card|cadeaubon) \(?).+?(\w{4})(\)? (?:with transaction|on order|met transactie|voor bestelling))/';

    public function migrate( int $position ): ?int {
        global $wpdb;

        $notes = array_column( $this->get_rows(
            "SELECT comment_ID, comment_content FROM {$wpdb->comments}
            WHERE comment_type = 'order_note' AND comment_content LIKE %s AND comment_ID > %d
            ORDER BY comment_ID LIMIT %d",
            'Gifty: %',
            $position,
            self::BATCH_SIZE
        ), 'comment_content', 'comment_ID' );

        foreach ( $notes as $note_id => $content ) {
            $this->mask_note( $note_id, $content );
        }

        return array_key_last( $notes );
    }

    private function mask_note( int $note_id, string $content ): void {
        global $wpdb;

        $masked_content = preg_replace_callback(
            self::CODE_PATTERN,
            fn( array $matches ): string => $matches[1] . 'XXXX - XXXX - XXXX - ' . strtoupper( $matches[2] ) . $matches[3],
            $content
        );

        if ( $masked_content === null || $masked_content === $content ) {
            return;
        }

        // Update the table directly to avoid triggering WordPress comment-edit hooks on historical order notes.
        $this->execute( "UPDATE {$wpdb->comments} SET comment_content = %s WHERE comment_ID = %d", $masked_content, $note_id );
        clean_comment_cache( $note_id );
    }
}
