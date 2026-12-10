<?php
/**
 * Plugin Name: Credit Shop
 * Description: A standalone shop for direct purchases with prepaid credits.
 * Version: 3.2.0
 * Requires PHP: 7.4
 * Requires at least: 6.5
 * License: GPL-2.0-or-later
 * Text Domain: credit-shop
 */

defined( 'ABSPATH' ) || exit;

define( 'CREDIT_SHOP_PLUGIN_FILE', __FILE__ );

/** Load Credit Shop modules and make sure their database schema is ready. */
function cs_load_modules( bool $activating = false ) {
	static $loaded = false;
	static $modules_included = false;

	if ( $loaded ) {
		return $activating ? CS_Database::maybe_upgrade( true ) : true;
	}

	if ( class_exists( 'CS_Database', false ) && ! $modules_included ) {
		return new WP_Error( 'cs_legacy_active', __( 'Deactivate the Credit Shop plugin in the prepaid-wallet directory before activating this copy.', 'credit-shop' ) );
	}

	require_once __DIR__ . '/includes/class-cs-database.php';
	require_once __DIR__ . '/includes/class-cs-ledger.php';
	require_once __DIR__ . '/includes/class-cs-notices.php';
	require_once __DIR__ . '/includes/class-cs-balance.php';
	require_once __DIR__ . '/includes/class-cs-add-credits.php';
	require_once __DIR__ . '/includes/class-cs-admin-list.php';
	require_once __DIR__ . '/includes/class-cs-products.php';
	require_once __DIR__ . '/includes/class-cs-shop.php';
	require_once __DIR__ . '/includes/class-cs-purchase.php';
	require_once __DIR__ . '/includes/class-cs-admin-adjust.php';
	require_once __DIR__ . '/includes/class-cs-rewards.php';

	$modules_included = true;

	$schema = CS_Database::maybe_upgrade( $activating );

	if ( is_wp_error( $schema ) ) {
		return $schema;
	}

	add_action(
		'init',
		static function () {
			wp_register_script( 'credit-shop', plugins_url( 'assets/js/cs.js', CREDIT_SHOP_PLUGIN_FILE ), array(), '1.0.2', true );
		}
	);
	add_action( 'init', array( 'CS_Balance', 'register_shortcodes' ) );
	add_action( 'init', array( 'CS_Add_Credits', 'register_shortcode' ) );
	add_action( 'template_redirect', array( 'CS_Add_Credits', 'protect_page' ), 1 );
	add_filter( 'wp_nav_menu_objects', array( 'CS_Add_Credits', 'filter_menu_items' ) );
	add_filter( 'wp_list_pages_excludes', array( 'CS_Add_Credits', 'exclude_top_up_pages' ) );
	add_action( 'init', array( 'CS_Shop', 'register_shortcode' ) );
	add_action( 'init', array( 'CS_Ledger', 'register_shortcode' ) );
	add_action( 'init', array( 'CS_Rewards', 'register_shortcode' ) );
	add_action( 'wp_enqueue_scripts', array( 'CS_Balance', 'maybe_enqueue_styles' ) );
	add_action( 'admin_menu', array( 'CS_Admin_Adjust', 'register_page' ) );
	add_action( 'admin_menu', array( 'CS_Products', 'register_page' ) );
	add_action( 'admin_notices', array( 'CS_Purchase', 'show_storage_notice' ) );

	$handlers = array(
		'cs_add_credits' => CS_Add_Credits::class,
		'cs_purchase'    => CS_Purchase::class,
		'cs_admin_adjust' => CS_Admin_Adjust::class,
		'cs_save_product' => CS_Products::class,
	);

	foreach ( $handlers as $action => $class ) {
		add_action( 'admin_post_' . $action, array( $class, 'handle_post' ) );
		add_action( 'admin_post_nopriv_' . $action, array( $class, 'handle_post' ) );
	}
	add_action( 'admin_post_cs_import_products', array( 'CS_Products', 'handle_import' ) );
	add_action( 'admin_post_nopriv_cs_import_products', array( 'CS_Products', 'handle_import' ) );
	add_action( 'admin_post_cs_edit_adjustment', array( 'CS_Admin_Adjust', 'handle_edit_post' ) );
	add_action( 'admin_post_nopriv_cs_edit_adjustment', array( 'CS_Admin_Adjust', 'handle_edit_post' ) );

	$loaded = true;

	return true;
}

register_activation_hook(
	__FILE__,
	static function () {
		$result = cs_load_modules( true );

		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		$result = cs_load_modules();

		if ( is_wp_error( $result ) ) {
			add_action(
				'admin_notices',
				static function () use ( $result ) {
					echo '<div class="notice notice-error"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
				}
			);
		}
	},
	20
);
