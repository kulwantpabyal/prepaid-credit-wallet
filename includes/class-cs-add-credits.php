<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Render and handle the credit top-up form. */
final class CS_Add_Credits {
	public static function register_shortcode(): void {
		add_shortcode( 'cs_add_credits', array( self::class, 'render_form' ) );
	}

	/** Protect the standalone top-up page before the theme renders it. */
	public static function protect_page(): void {
		if ( ! is_page() || ! self::is_top_up_page( get_queried_object_id() ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		nocache_headers();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'Only an administrator can access the Add Credits page.', 'credit-shop' ),
				esc_html__( 'Access denied', 'credit-shop' ),
				array( 'response' => 403 )
			);
		}
	}

	/** Hide restricted page links in custom WordPress menus. */
	public static function filter_menu_items( array $items ): array {
		if ( current_user_can( 'manage_options' ) ) {
			return $items;
		}

		$removed = array();

		foreach ( $items as $key => $item ) {
			$page_id = 0;

			if ( 'post_type' === $item->type && 'page' === $item->object ) {
				$page_id = (int) $item->object_id;
			} elseif ( 'custom' === $item->type && ! empty( $item->url ) && '#' !== substr( $item->url, 0, 1 ) ) {
				$page_id = url_to_postid( $item->url );
			}

			if ( self::is_top_up_page( $page_id ) ) {
				$removed[ (int) $item->ID ] = (int) $item->menu_item_parent;
				unset( $items[ $key ] );
			}
		}

		// Preserve unrelated links nested below a hidden menu item.
		foreach ( $items as $key => $item ) {
			$parent = (int) $item->menu_item_parent;

			if ( isset( $removed[ $parent ] ) ) {
				$visited = array();

				while ( isset( $removed[ $parent ] ) && ! isset( $visited[ $parent ] ) ) {
					$visited[ $parent ] = true;
					$parent             = $removed[ $parent ];
				}

				$items[ $key ]                   = clone $item;
				$items[ $key ]->menu_item_parent = isset( $visited[ $parent ] ) ? '0' : (string) $parent;
			}
		}

		return $items;
	}

	/** Exclude standalone top-up pages from automatic Page menus such as Astra's fallback. */
	public static function exclude_top_up_pages( array $excluded ): array {
		global $wpdb;

		if ( current_user_can( 'manage_options' ) ) {
			return $excluded;
		}

		static $restricted_ids = null;

		if ( null === $restricted_ids ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT ID FROM %i WHERE post_type = %s AND post_content LIKE %s',
					$wpdb->posts,
					'page',
					'%' . $wpdb->esc_like( '[cs_add_credits' ) . '%'
				)
			);
			$restricted_ids = array_filter( array_map( 'intval', $ids ), array( self::class, 'is_top_up_page' ) );
		}

		return array_values( array_unique( array_merge( $excluded, $restricted_ids ) ) );
	}

	/** Recognize the dedicated page while leaving combined dashboard pages accessible. */
	private static function is_top_up_page( int $page_id ): bool {
		$page = $page_id > 0 ? get_post( $page_id ) : null;

		if ( ! $page || 'page' !== $page->post_type || ! has_shortcode( $page->post_content, 'cs_add_credits' ) ) {
			return false;
		}

		foreach ( array( 'cs_dashboard', 'cs_balance', 'cs_shop', 'cs_history', 'cs_rewards' ) as $shortcode ) {
			if ( has_shortcode( $page->post_content, $shortcode ) ) {
				return false;
			}
		}

		if ( in_array( $page->post_name, array( 'add-credit', 'add-credits' ), true ) ) {
			return true;
		}

		$content = preg_replace( '/' . get_shortcode_regex( array( 'cs_add_credits' ) ) . '/', '', $page->post_content );

		return '' === trim( wp_strip_all_tags( $content ) );
	}

	public static function render_form(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return CS_Notices::render();
		}

		wp_enqueue_script( 'credit-shop' );

		ob_start();
		echo CS_Notices::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice markup is escaped before rendering.
		?>
		<section class="cs-panel cs-add-credits-panel" aria-labelledby="cs-add-credits-heading">
			<header class="cs-section-heading">
				<div>
					<p class="cs-eyebrow"><?php esc_html_e( 'TOP UP YOUR WALLET', 'credit-shop' ); ?></p>
					<h2 id="cs-add-credits-heading"><?php esc_html_e( 'Add credits', 'credit-shop' ); ?></h2>
				</div>
				<p><?php esc_html_e( 'This demo top-up adds credits directly. No payment is taken.', 'credit-shop' ); ?></p>
			</header>
			<form class="cs-add-credits" data-cs-submit-once method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cs_add_credits">
				<input type="hidden" name="request_token" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'cs_add_credits', 'cs_nonce' ); ?>
				<label for="cs-credit-amount"><?php esc_html_e( 'Amount in dollars', 'credit-shop' ); ?></label>
				<div class="cs-add-credits-controls">
					<span aria-hidden="true">$</span>
					<input id="cs-credit-amount" type="text" name="amount" inputmode="decimal" aria-describedby="cs-credit-amount-help" placeholder="25.00" required>
					<button class="cs-button" type="submit"><?php esc_html_e( 'Add credits', 'credit-shop' ); ?></button>
				</div>
				<p class="cs-form-help" id="cs-credit-amount-help"><?php esc_html_e( 'Enter $1.00 to $1,000.00. Up to two decimal places.', 'credit-shop' ); ?></p>
			</form>
		</section>
		<?php
		return ob_get_clean();
	}

	public static function handle_post(): void {
		CS_Notices::redirect( self::process_request() );
	}

	private static function process_request() {
		$verified = CS_Notices::verify_post( 'cs_add_credits' );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'cs_permission_denied', __( 'Only an administrator can add credits.', 'credit-shop' ) );
		}

		$cents = self::parse_amount( CS_Notices::post_field( 'amount' ) );

		if ( is_wp_error( $cents ) ) {
			return $cents;
		}

		$tables = array_map( array( 'CS_Database', 'table' ), array( 'balances', 'transactions', 'requests' ) );

		if ( ! CS_Database::uses_innodb( $tables ) ) {
			return new WP_Error( 'cs_credit_storage', __( 'Credits cannot be added while the wallet tables do not support transactions.', 'credit-shop' ) );
		}

		$token       = CS_Notices::post_field( 'request_token' );
		$customer_id = get_current_user_id();
		$balance     = CS_Database::transaction(
			static function () use ( $customer_id, $cents, $token ) {
				$claimed = CS_Database::claim_request( $token, $customer_id );

				if ( is_wp_error( $claimed ) ) {
					return $claimed;
				}

				$balance = CS_Ledger::credit( $customer_id, $cents, 'credit_add', $token, $customer_id );

				if ( is_wp_error( $balance ) ) {
					return $balance;
				}

				$saved = CS_Database::complete_request( $token, array( 'balance_cents' => $balance ) );

				return is_wp_error( $saved ) ? $saved : $balance;
			}
		);

		if ( is_wp_error( $balance ) ) {
			return $balance;
		}

		return sprintf(
			/* translators: 1: credits added, 2: updated wallet balance. */
			__( '%1$s credits added. New balance: %2$s', 'credit-shop' ),
			CS_Balance::format( $cents ),
			CS_Balance::format( $balance )
		);
	}

	private static function parse_amount( string $amount ) {
		if ( ! preg_match( '/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $amount ) ) {
			return new WP_Error( 'cs_invalid_amount', __( 'Enter a dollar amount with up to two decimal places.', 'credit-shop' ) );
		}

		$cents = CS_Balance::parse( $amount );

		if ( null === $cents || $cents > 100000 ) {
			return new WP_Error( 'cs_amount_over_limit', __( 'You can add up to $1,000.00 per request.', 'credit-shop' ) );
		}

		if ( $cents < 100 ) {
			return new WP_Error( 'cs_amount_too_low', __( 'Enter an amount of at least $1.00.', 'credit-shop' ) );
		}

		return $cents;
	}
}
