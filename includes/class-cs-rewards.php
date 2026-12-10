<?php

defined( 'ABSPATH' ) || exit;

/** Award ten points for each whole $100 of cumulative spending. */
final class CS_Rewards {
	public static function earned( int $previous_cents, int $new_cents ): int {
		return 10 * ( intdiv( $new_cents, 10000 ) - intdiv( $previous_cents, 10000 ) );
	}

	/** Accumulate spending and award points while checkout holds the wallet lock. */
	public static function award( int $customer_id, int $cents, array $wallet ) {
		global $wpdb;

		$previous = $wallet['lifetime_spent_cents'];

		if ( $cents > PHP_INT_MAX - $previous ) {
			return new WP_Error( 'cs_wallet_limit', __( 'The wallet has reached its maximum value.', 'credit-shop' ) );
		}

		$spent  = $previous + $cents;
		$points = $wallet['points'] + self::earned( $previous, $spent );

		if ( $points > 4294967295 ) {
			return new WP_Error( 'cs_points_limit', __( 'The wallet has reached its reward points limit.', 'credit-shop' ) );
		}

		$saved = $wpdb->update(
			CS_Database::table( 'balances' ),
			array(
				'points'               => $points,
				'lifetime_spent_cents' => $spent,
			),
			array( 'customer_id' => $customer_id ),
			array( '%d', '%d' ),
			array( '%d' )
		);

		return false === $saved ? CS_Database::write_error() : true;
	}

	public static function register_shortcode(): void {
		add_shortcode( 'cs_rewards', array( self::class, 'render' ) );
	}

	public static function render(): string {
		$customer_id = get_current_user_id();

		if ( ! $customer_id ) {
			return '<p>' . esc_html__( 'Please log in to see your reward points.', 'credit-shop' ) . '</p>';
		}

		$wallet = CS_Balance::get( $customer_id );

		return sprintf(
			'<p>%s</p>',
			sprintf(
				/* translators: %s: reward points total. */
				esc_html__( 'Reward points: %s', 'credit-shop' ),
				esc_html( number_format_i18n( $wallet['points'] ) )
			)
		);
	}
}
