<?php
/**
 * Plugin Name: Gifty for WooCommerce
 * Plugin URI: https://gifty.nl/en/integrations/woocommerce-gift-card-plugin
 * Description: WordPress plugin for accepting Gifty gift cards in your WooCommerce shop.
 * Text Domain: gifty-woocommerce
 * Domain Path: /languages
 * Version: 2.2.0
 * Author: Gifty B.V.
 * Author URI: https://gifty.nl
 * License: GPLv2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 8.1
 * Requires at least: 6.2
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2.0
 * WC tested up to: 11.4.2
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Gifty\WooCommerce\Hooks;
use Gifty\WooCommerce\Scheduler;
use Gifty\WooCommerce\WC_Integration_Gifty;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/*
 * Bootstrap file: deliberately restricted to PHP 7.2 syntax so outdated PHP environments
 * display an admin notice instead of crashing with a parse error.
 */
if ( ! class_exists( 'Gifty_WooCommerce' ) ) {
    final class Gifty_WooCommerce {
        // Must match the plugin header values (verified by tests/test-isolation.php).
        const MIN_PHP_VERSION = '8.1';
        const MIN_WC_VERSION = '8.2.0';

        /** @var self|null */
        private static $_instance = null;

        /** @var string|null */
        private $version = null;

        /** @var bool Whether PHP meets MIN_PHP_VERSION and the Composer autoloader was loaded. */
        private $is_loaded;

        public function __construct() {
            $this->is_loaded = $this->load();

            add_action( 'plugins_loaded', [ $this, 'init' ] );

            if ( $this->is_loaded ) {
                // Keep ledger tables on deactivation/uninstall because they are part of the store's accounting records.
                register_deactivation_hook( __FILE__, Hooks::guard( [ Scheduler::class, 'pause' ] ) );
                register_activation_hook( __FILE__, Hooks::guard( [ Scheduler::class, 'resume' ] ) );
            }
        }

        public static function instance(): self {
            if ( is_null( self::$_instance ) ) {
                self::$_instance = new self();
            }

            return self::$_instance;
        }

        /**
         * Load the Composer autoloader if the PHP version is supported and the vendor directory is intact.
         */
        private function load(): bool {
            $autoloader = __DIR__ . '/vendor/autoload.php';

            if ( version_compare( PHP_VERSION, self::MIN_PHP_VERSION, '<' ) || ! is_readable( $autoloader ) ) {
                return false;
            }

            require $autoloader;

            return true;
        }

        public function init(): void {
            // WordPress only finds the translations itself when the text domain is the same as the folder of the plugin
            // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions
            load_plugin_textdomain( 'gifty-woocommerce', false, basename( dirname( __FILE__ ) ) . '/languages/' );

            if ( $this->get_problem() !== '' ) {
                add_action( 'admin_notices', [ $this, 'display_problem' ] );

                return;
            }

            // Register the settings integration, which also boots the plugin via Plugin::start().
            Hooks::add_filter( 'woocommerce_integrations', [ $this, 'add_integration' ] );

            Hooks::add_action( 'wp_enqueue_scripts', [ $this, 'register_front_styles' ] );
            Hooks::add_action( 'admin_enqueue_scripts', [ $this, 'register_admin_styles' ] );

            // Declare HPOS compatibility.
            Hooks::add_action( 'before_woocommerce_init', function () {
                if ( class_exists( FeaturesUtil::class ) ) {
                    FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
                }
            } );

            Hooks::add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ $this, 'plugin_action_links' ] );
        }

        /**
         * Return an escaped HTML error message if environment requirements are not met, or an empty string when ready.
         */
        private function get_problem(): string {
            if ( ! class_exists( 'WooCommerce' ) ) {
                return sprintf(
                    /* translators: %s: link to WooCommerce */
                    esc_html__(
                        'Gifty for WooCommerce requires WooCommerce to be installed and active. You can download %s here.',
                        'gifty-woocommerce'
                    ),
                    '<a href="https://woocommerce.com/" target="_blank">WooCommerce</a>'
                );
            }

            if ( version_compare( PHP_VERSION, self::MIN_PHP_VERSION, '<' ) || version_compare( WC_VERSION, self::MIN_WC_VERSION, '<' ) ) {
                return sprintf(
                    /* translators: 1: PHP version, 2: WooCommerce version */
                    esc_html__(
                        'Gifty for WooCommerce requires at least PHP %1$s and WooCommerce %2$s. Gift cards will not work until you update.',
                        'gifty-woocommerce'
                    ),
                    self::MIN_PHP_VERSION,
                    self::MIN_WC_VERSION
                );
            }

            if ( ! $this->is_loaded ) {
                return esc_html__(
                    'Gifty for WooCommerce is not completely installed. Gift cards will not work until you reinstall the plugin.',
                    'gifty-woocommerce'
                );
            }

            return '';
        }

        public function display_problem(): void {
            // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in get_problem()
            echo '<div class="error"><p><strong>' . $this->get_problem() . '</strong></p></div>';
        }

        public function add_integration( array $integrations ): array {
            // Trigger autoloading inside this guarded hook so a fatal/parse error stays isolated from WooCommerce.
            if ( class_exists( WC_Integration_Gifty::class ) ) {
                $integrations[] = WC_Integration_Gifty::class;
            }

            return $integrations;
        }

        public function register_front_styles(): void {
            // Front JS and CSS for the cart and checkout page
            if ( is_checkout() || is_cart() ) {
                $asset_file = include( $this->get_plugin_root_path() . 'build/checkout.asset.php' );

                wp_register_script(
                    'gifty-checkout',
                    plugins_url( 'build/checkout.js', __FILE__ ),
                    $asset_file['dependencies'],
                    $asset_file['version'],
                    true
                );

                wp_register_style(
                    'gifty-checkout',
                    WC_Gifty()->get_plugin_root_url() . 'build/checkout.css',
                    [],
                    $asset_file['version']
                );

                wp_enqueue_script( 'gifty-checkout' );
                wp_enqueue_style( 'gifty-checkout' );

                // Create nonce and pass it to the checkout script
                wp_localize_script( 'gifty-checkout', 'gifty_checkout_params', [
                    'ajax_url' => admin_url( 'admin-ajax.php' ),
                    'apply_gift_card_nonce' => wp_create_nonce( 'gifty_apply_gift_card' ),
                    'remove_gift_card_nonce' => wp_create_nonce( 'gifty_remove_gift_card' ),
                    'error_message' => __( 'We couldn\'t check your gift card right now. Please try again shortly.', 'gifty-woocommerce' ),
                ] );
            }
        }

        public function register_admin_styles( string $hook ): void {
            // The order screen of the order tables, and the one of the classic order storage
            if ( 'woocommerce_page_wc-orders' !== $hook && ! ( 'post.php' === $hook && 'shop_order' === get_post_type() ) ) {
                return;
            }

            $asset_file = include( WC_Gifty()->get_plugin_root_path() . 'build/admin.asset.php' );

            wp_register_script(
                'gifty-admin',
                plugins_url( 'build/admin.js', __FILE__ ),
                $asset_file['dependencies'],
                $asset_file['version'],
                true
            );

            wp_enqueue_script( 'gifty-admin' );
        }

        public function plugin_action_links( array $links ): array {
            $links[] = sprintf(
                '<a href="admin.php?page=wc-settings&tab=integration&section=gifty-woocommerce">%s</a>',
                esc_html__( 'Settings', 'gifty-woocommerce' )
            );

            return $links;
        }

        /**
         * The version in the header of this file, which is the one that WordPress uses for updates
         */
        public function get_plugin_version(): string {
            if ( $this->version === null ) {
                $this->version = get_file_data( __FILE__, [ 'version' => 'Version' ] )['version'];
            }

            return $this->version;
        }

        public function get_plugin_file(): string {
            return __FILE__;
        }

        public function get_plugin_root_path(): string {
            return plugin_dir_path( __FILE__ );
        }

        public function get_plugin_root_url(): string {
            return plugin_dir_url( __FILE__ );
        }
    }

    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Other plugins can use this function
    function WC_Gifty(): Gifty_WooCommerce {
        return Gifty_WooCommerce::instance();
    }

    WC_Gifty();
}
