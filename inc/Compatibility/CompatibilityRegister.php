<?php

declare( strict_types=1 );

namespace Gifty\WooCommerce\Compatibility;

use Gifty\WooCommerce\GiftCardApplier;

class CompatibilityRegister {

    private GiftCardApplier $gift_card_applier;

    public function __construct( GiftCardApplier $gift_card_applier ) {
        $this->gift_card_applier = $gift_card_applier;

        foreach ( $this->available_plugins() as $plugin ) {
            if ( $plugin->fix_should_be_activated() === false ) {
                continue;
            }

            $plugin->register_fix();
        }
    }

    private function available_plugins(): array {
        return [
            new WC_Gift_Cards( $this->gift_card_applier ),
        ];
    }

}
