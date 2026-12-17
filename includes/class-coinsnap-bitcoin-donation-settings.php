<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Coinsnap_Bitcoin_Donation_Settings {

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
        // Populate the Transactions page "Source" column/filter with donation forms.
        add_filter( 'coinsnap_core_transaction_sources', array( $this, 'transaction_sources' ), 10, 2 );
        add_filter( 'coinsnap_core_transaction_source_label', array( $this, 'transaction_source_label' ), 10, 3 );
    }

    /**
     * Whether the filter is running for this plugin's own transactions page.
     */
    private function is_our_instance( $instance ): bool {
        $core = coinsnap_bitcoin_donation_get_core();
        return is_object( $instance )
            && method_exists( $instance, 'option_key' )
            && $instance->option_key() === $core->option_key();
    }

    /**
     * Provide the list of donation forms for the "Source" filter dropdown.
     *
     * @param array  $sources  Existing sources.
     * @param object $instance Plugin instance.
     * @return array
     */
    public function transaction_sources( $sources, $instance ) {
        if ( ! $this->is_our_instance( $instance ) ) {
            return $sources;
        }
        $forms = get_posts( array(
            'post_type'      => 'donation-form',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ) );
        foreach ( $forms as $form ) {
            $sources[] = array( 'id' => $form->ID, 'title' => $form->post_title );
        }
        return $sources;
    }

    /**
     * Resolve a source_id to its donation form title for the "Source" column.
     *
     * @param string $label      Current label.
     * @param mixed  $source_val The row's source_id.
     * @param object $instance   Plugin instance.
     * @return string
     */
    public function transaction_source_label( $label, $source_val, $instance ) {
        if ( ! $this->is_our_instance( $instance ) ) {
            return $label;
        }
        $id = absint( $source_val );
        if ( $id <= 0 ) {
            return $label;
        }
        $title = get_the_title( $id );
        return '' !== $title ? $title : $label;
    }

    /**
     * The core's pages are not shown while an older Coinsnap core (loaded first by another plugin) is the
     * one that runs: before 1.1.0 its settings page printed the saved API keys into the page.
     *
     * @return bool True when the notice was printed and the page must not be rendered.
     */
    private function old_core_notice() {
        if ( coinsnap_bitcoin_donation_core_ok() ) {
            return false;
        }
        echo '<div class="wrap"><div class="notice notice-error inline"><p>'
            . esc_html__( 'This page is not available: another plugin loaded an older Coinsnap core. Update all Coinsnap plugins, then open this page again.', 'coinsnap-bitcoin-donation' )
            . '</p></div></div>';
        return true;
    }

    public function register_admin_menu() {
        $core = coinsnap_bitcoin_donation_get_core();

        $render_settings = function () use ( $core ) {
            if ( $this->old_core_notice() ) {
                return;
            }
            \CoinsnapCore\Admin\SettingsPage::render_page_for( $core );
        };

        $cpt_url = 'edit.php?post_type=donation-form';

        // Parent menu opens CPT list directly
        // Menu icon, source in assets/images/menu-icon.svg. WordPress recolours a menu icon by rewriting
        // double-quoted fill attributes only, so the outline sits in a mask and the painted rect takes the colour.
        $menu_icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCIgdmlld0JveD0iMCAwIDI0IDI0Ij48bWFzayBpZD0ibSI+PGcgZmlsbD0nbm9uZScgc3Ryb2tlPScjZmZmJyBzdHJva2Utd2lkdGg9JzEuOScgc3Ryb2tlLWxpbmVjYXA9J3JvdW5kJyBzdHJva2UtbGluZWpvaW49J3JvdW5kJz48cGF0aCBkPSJNMTIgMjAgNC43IDEyLjhDLS4xIDguMSA2LjcgMi42IDEyIDhjNS4zLTUuNCAxMi4xLjEgNy4zIDQuOFoiLz48L2c+PC9tYXNrPjxyZWN0IHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCIgZmlsbD0iI2E3YWFhZCIgbWFzaz0idXJsKCNtKSIvPjwvc3ZnPg==';
        add_menu_page(
            __( 'Coinsnap Donation', 'coinsnap-bitcoin-donation' ),
            __( 'Coinsnap Donation', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            $cpt_url,
            '',
            $menu_icon,
            100.02 // One block for all Coinsnap plugins: Paywall .01, Donation .02, Invoice Form .03, Crowdfunding .04, Booking Form .05, Pay-per-comment .06, Voting .07.
        );

        // --- Plugin-specific pages first ---

        // First submenu replaces auto-generated parent label
        add_submenu_page(
            $cpt_url,
            __( 'Donation Forms', 'coinsnap-bitcoin-donation' ),
            __( 'Donation Forms', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            $cpt_url
        );

        add_submenu_page(
            $cpt_url,
            __( 'Add New Form', 'coinsnap-bitcoin-donation' ),
            __( 'Add New Form', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            'post-new.php?post_type=donation-form'
        );

        add_submenu_page(
            $cpt_url,
            __( 'Shoutouts', 'coinsnap-bitcoin-donation' ),
            __( 'Shoutouts', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            'edit.php?post_type=bitcoin-shoutouts'
        );

        add_submenu_page(
            $cpt_url,
            __( 'Donor Information', 'coinsnap-bitcoin-donation' ),
            __( 'Donor Information', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            'edit.php?post_type=bitcoin-pds'
        );

        // --- Core pages ---

        add_submenu_page(
            $cpt_url,
            __( 'Transactions', 'coinsnap-bitcoin-donation' ),
            __( 'Transactions', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            'coinsnap-bitcoin-donation-transactions',
            function () use ( $core ) {
                if ( $this->old_core_notice() ) {
                    return;
                }
                \CoinsnapCore\Admin\TransactionsPage::render_page_for( $core );
            }
        );

        add_submenu_page(
            $cpt_url,
            __( 'Settings', 'coinsnap-bitcoin-donation' ),
            __( 'Settings', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            'coinsnap-bitcoin-donation-settings',
            $render_settings
        );

        add_submenu_page(
            $cpt_url,
            __( 'Logs', 'coinsnap-bitcoin-donation' ),
            __( 'Logs', 'coinsnap-bitcoin-donation' ),
            'manage_options',
            'coinsnap-bitcoin-donation-logs',
            function () use ( $core ) {
                if ( $this->old_core_notice() ) {
                    return;
                }
                $logger = new \CoinsnapCore\Util\Logger(
                    'donation-logs',
                    'donation.log',
                    \CoinsnapCore\Admin\SettingsPage::get_settings_for( $core )['log_level'] ?? 'error'
                );
                \CoinsnapCore\Admin\LogsPage::render_page_for( $core, $logger );
            }
        );

        // Hidden page for old URL — redirects to CPT list
        // WordPress checks page exists before admin_init, so we must register it.
        // Parent '' (not null): null makes WordPress log Deprecated notices on every admin page (PHP 8.1+).
        $redirect = function () {
            wp_safe_redirect( admin_url( 'edit.php?post_type=donation-form' ) );
            exit;
        };
        $hook = add_submenu_page(
            '',
            '',
            '',
            'manage_options',
            'coinsnap-bitcoin-donation',
            $redirect
        );
        // Redirect on load-, before the admin header is sent; the page callback runs too late to redirect.
        if ( $hook ) {
            add_action( 'load-' . $hook, $redirect );
        }
    }
}

new Coinsnap_Bitcoin_Donation_Settings();
