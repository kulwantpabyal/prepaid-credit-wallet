<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Read and display customer wallet balances. */
final class CS_Balance {
	public static function get( int $customer_id ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT balance_cents, points FROM %i WHERE customer_id = %d', CS_Database::table( 'balances' ), $customer_id ),
			ARRAY_A
		);

		return array(
			'balance_cents' => (int) ( $row['balance_cents'] ?? 0 ),
			'points'        => (int) ( $row['points'] ?? 0 ),
		);
	}

	public static function format( int $cents ): string {
		$dollars = (string) abs( intdiv( $cents, 100 ) );
		$dollars = preg_replace( '/\B(?=(\d{3})+$)/', ',', $dollars );

		return sprintf( '%s$%s.%02d', $cents < 0 ? '-' : '', $dollars, abs( $cents % 100 ) );
	}

	/** Convert an unsigned dollar string to cents without rounding or overflow. */
	public static function parse( string $amount ): ?int {
		if ( ! preg_match( '/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $amount, $parts ) ) {
			return null;
		}

		$cents   = ltrim( $parts[1] . str_pad( $parts[2] ?? '', 2, '0' ), '0' );
		$maximum = (string) PHP_INT_MAX;

		if ( strlen( $cents ) > strlen( $maximum ) || ( strlen( $cents ) === strlen( $maximum ) && strcmp( $cents, $maximum ) > 0 ) ) {
			return null;
		}

		return (int) $cents;
	}

	public static function register_shortcodes(): void {
		add_shortcode( 'cs_balance', array( self::class, 'render_balance' ) );
		add_shortcode( 'cs_dashboard', array( self::class, 'render_dashboard' ) );
	}

	public static function maybe_enqueue_styles(): void {
		$post = get_queried_object();

		if ( $post instanceof WP_Post && (
			has_shortcode( $post->post_content, 'cs_balance' )
			|| has_shortcode( $post->post_content, 'cs_dashboard' )
			|| has_shortcode( $post->post_content, 'cs_add_credits' )
			|| has_shortcode( $post->post_content, 'cs_shop' )
			|| has_shortcode( $post->post_content, 'cs_history' )
			|| has_shortcode( $post->post_content, 'cs_rewards' )
		) ) {
			self::enqueue_styles();
		}
	}

	public static function enqueue_styles(): void {
		wp_enqueue_style( 'credit-shop', plugins_url( 'assets/css/cs.css', CREDIT_SHOP_PLUGIN_FILE ), array(), '1.0.8' );
	}

	public static function render_balance(): string {
		self::enqueue_styles();

		$customer_id = get_current_user_id();

		if ( ! $customer_id ) {
			return sprintf(
				'<section class="cs-panel cs-balance"><div class="cs-balance-main"><span class="cs-eyebrow">%1$s</span><a class="cs-button" href="%2$s">%3$s</a></div></section>',
				esc_html__( 'Your wallet', 'credit-shop' ),
				esc_url( wp_login_url( get_permalink() ) ),
				esc_html__( 'Log in to view your balance', 'credit-shop' )
			);
		}

		$wallet = self::get( $customer_id );

		return sprintf(
			'<section class="cs-panel cs-balance" aria-label="%1$s"><div class="cs-balance-main"><span class="cs-eyebrow">%2$s</span><strong class="cs-balance-amount">%3$s</strong></div><div class="cs-reward-points"><span>%4$s</span><strong>%5$s</strong></div></section>',
			esc_attr__( 'Your wallet balance and reward points', 'credit-shop' ),
			esc_html__( 'Available credit', 'credit-shop' ),
			esc_html( self::format( $wallet['balance_cents'] ) ),
			esc_html__( 'Reward points', 'credit-shop' ),
			esc_html( number_format_i18n( $wallet['points'] ) )
		);
	}

	public static function render_dashboard(): string {
		self::enqueue_styles();

		// The component shortcode handlers escape their own HTML, including any forms.
		return '<div class="cs-dashboard"><header class="cs-dashboard-header"><p class="cs-eyebrow">'
			. esc_html__( 'CREDIT SHOP', 'credit-shop' )
			. '</p><p class="cs-dashboard-intro">'
			. esc_html__( 'Your credits, purchases, and recent activity in one place.', 'credit-shop' )
			. '</p></header>' . CS_Notices::render()
			. do_shortcode( '[cs_balance][cs_add_credits][cs_shop][cs_history]' )
			. '</div>';
	}
}
