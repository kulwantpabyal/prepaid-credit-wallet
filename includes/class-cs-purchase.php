<?php

defined( 'ABSPATH' ) || exit;

/** Process an idempotent stock and wallet checkout. */
final class CS_Purchase {
	const MAX_QUANTITY = 10;

	public static function handle_post(): void {
		CS_Notices::redirect( self::process_request() );
	}

	/** Warn administrators when checkout cannot take transactional row locks. */
	public static function show_storage_notice(): void {
		if ( current_user_can( 'manage_options' ) && ! self::storage_is_transactional() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Credit Shop checkout is unavailable. All five Credit Shop tables must exist and use InnoDB for stock and balance locking.', 'credit-shop' ) . '</p></div>';
		}
	}

	private static function storage_is_transactional(): bool {
		$tables = array_map( array( 'CS_Database', 'table' ), array( 'balances', 'transactions', 'requests', 'products', 'purchases' ) );

		return CS_Database::uses_innodb( $tables );
	}

	private static function process_request() {
		$verified = CS_Notices::verify_post( 'cs_purchase' );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$product_id = filter_var( CS_Notices::post_field( 'product_id' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$price      = CS_Notices::post_field( 'price_cents' );
		$expected   = '' === $price ? null : filter_var( $price, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		$quantity   = filter_var(
			CS_Notices::post_field( 'quantity' ),
			FILTER_VALIDATE_INT,
			array( 'options' => array( 'min_range' => 1, 'max_range' => self::MAX_QUANTITY ) )
		);

		if ( ! $product_id || false === $expected ) {
			return new WP_Error( 'cs_invalid_product', __( 'The product selection is invalid. Reload the shop and try again.', 'credit-shop' ) );
		}

		if ( false === $quantity ) {
			return new WP_Error(
				'cs_invalid_quantity',
				sprintf(
					/* translators: %d: maximum quantity per purchase. */
					__( 'Choose a whole quantity from 1 to %d.', 'credit-shop' ),
					self::MAX_QUANTITY
				)
			);
		}

		if ( ! self::storage_is_transactional() ) {
			return new WP_Error( 'cs_stock_storage', __( 'Purchases are unavailable because the checkout tables do not support transactions.', 'credit-shop' ) );
		}

		$token       = CS_Notices::post_field( 'request_token' );
		$customer_id = get_current_user_id();

		try {
			$result = CS_Database::transaction(
				static function () use ( $token, $customer_id, $product_id, $expected, $quantity ) {
					return self::settle_request( $token, $customer_id, $product_id, $quantity, $expected );
				}
			);
		} catch ( Throwable $error ) {
			$result = CS_Database::write_error();
		}

		return is_array( $result ) ? $result['notice'] : $result;
	}

	/** Claim the token and commit a result only after the checkout has settled. */
	private static function settle_request( string $token, int $customer_id, int $product_id, int $quantity, ?int $expected ) {
		global $wpdb;

		$claimed = CS_Database::claim_request( $token, $customer_id );

		if ( is_wp_error( $claimed ) ) {
			return 'cs_request_processed' === $claimed->get_error_code() ? self::replay_result( $token, $customer_id ) : $claimed;
		}

		if ( false === $wpdb->query( 'SAVEPOINT cs_checkout' ) ) {
			return CS_Database::write_error();
		}

		try {
			$outcome = self::checkout( $customer_id, $product_id, $quantity, $expected, $token );
		} catch ( Throwable $error ) {
			$outcome = CS_Database::write_error();
		}

		if ( is_wp_error( $outcome ) ) {
			// Roll back checkout changes while retaining the token and its failure result.
			if ( false === $wpdb->query( 'ROLLBACK TO SAVEPOINT cs_checkout' ) ) {
				return CS_Database::write_error();
			}

			$saved = CS_Database::complete_request(
				$token,
				array(
					'product_id' => $product_id,
					'quantity'   => $quantity,
					'code'       => $outcome->get_error_code(),
					'message'    => $outcome->get_error_message(),
				),
				'failed'
			);

			// Pass the notice through after the request row commits.
			return is_wp_error( $saved ) ? $saved : array( 'notice' => $outcome );
		}

		$saved = CS_Database::complete_request( $token, $outcome );

		return is_wp_error( $saved ) ? $saved : array( 'notice' => $outcome['message'] );
	}

	/** Apply the stock and wallet changes under their row locks. */
	private static function checkout( int $customer_id, int $product_id, int $quantity, ?int $expected, string $token ) {
		global $wpdb;

		$wallet = CS_Ledger::lock_wallet( $customer_id );

		if ( is_wp_error( $wallet ) ) {
			return $wallet;
		}

		$product = CS_Products::get_for_update( $product_id );

		if ( null === $product ) {
			return new WP_Error( 'cs_invalid_product', __( 'This product is no longer available. Reload the shop and choose an available product.', 'credit-shop' ) );
		}

		$stock_changed = CS_Products::decrease_stock( $product_id, $quantity );

		if ( 0 === $stock_changed ) {
			return new WP_Error( 'cs_insufficient_stock', __( 'This product is out of stock for the selected quantity.', 'credit-shop' ) );
		}

		if ( 1 !== $stock_changed ) {
			return CS_Database::write_error();
		}

		$unit_cents = filter_var( $product['price_cents'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );

		if ( false === $unit_cents || $unit_cents > intdiv( PHP_INT_MAX, $quantity ) ) {
			return new WP_Error( 'cs_purchase_limit', __( 'The purchase total is too large. Choose a smaller quantity.', 'credit-shop' ) );
		}

		if ( null !== $expected && $expected !== $unit_cents ) {
			return new WP_Error( 'cs_price_changed', __( 'The product price changed. Review the new price before buying.', 'credit-shop' ) );
		}

		$cents = $unit_cents * $quantity;

		if ( $cents > $wallet['balance_cents'] ) {
			return new WP_Error( 'cs_insufficient_balance', __( 'There are not enough credits for this transaction.', 'credit-shop' ) );
		}

		// A free product has no balance debit.
		if ( $cents > 0 ) {
			$charged = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET balance_cents = balance_cents - %d, updated_at = %s WHERE customer_id = %d AND balance_cents >= %d',
					CS_Database::table( 'balances' ),
					$cents,
					current_time( 'mysql', true ),
					$customer_id,
					$cents
				)
			);

			if ( 1 !== $charged ) {
				return CS_Database::write_error();
			}
		}

		$saved = $wpdb->insert(
			CS_Database::table( 'purchases' ),
			array(
				'request_token'    => $token,
				'customer_id'      => $customer_id,
				'product_id'       => $product_id,
				'product_sku'      => $product['sku'],
				'product_name'     => $product['name'],
				'quantity'         => $quantity,
				'unit_price_cents' => $unit_cents,
				'total_cents'      => $cents,
				'created_at'       => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s' )
		);

		if ( 1 !== $saved ) {
			return CS_Database::write_error();
		}

		$balance = $wallet['balance_cents'] - $cents;
		$logged  = CS_Ledger::log_purchase( $customer_id, $cents, $balance, $token, $product['name'] );

		if ( is_wp_error( $logged ) ) {
			return $logged;
		}

		if ( class_exists( CS_Rewards::class ) ) {
			$awarded = CS_Rewards::award( $customer_id, $cents, $wallet );

			if ( is_wp_error( $awarded ) ) {
				return $awarded;
			}
		}

		return array(
			'product_id'    => $product_id,
			'quantity'      => $quantity,
			'amount_cents'  => $cents,
			'balance_cents' => $balance,
			'message'       => sprintf(
				/* translators: 1: quantity purchased, 2: product name, 3: formatted purchase total. */
				__( 'Purchased %1$d x %2$s for %3$s', 'credit-shop' ),
				$quantity,
				$product['name'],
				CS_Balance::format( $cents )
			),
		);
	}

	/** Replay stored results only for the customer who owns the token. */
	private static function replay_result( string $token, int $customer_id ) {
		global $wpdb;

		$request = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT status, result_json FROM %i WHERE request_token = %s AND customer_id = %d',
				CS_Database::table( 'requests' ),
				$token,
				$customer_id
			)
		);
		$notice  = __( 'This request has already been processed.', 'credit-shop' );
		$result  = $request ? json_decode( (string) $request->result_json, true ) : null;

		if ( isset( $result['product_id'], $result['message'] ) && is_string( $result['message'] ) ) {
			$notice .= ' ' . $result['message'];
		} elseif ( isset( $result['product_id'], $result['balance_cents'] ) && 'completed' === $request->status ) {
			// Older completed purchases stored the balance without the notice text.
			$notice .= ' ' . sprintf(
				/* translators: %s: wallet balance after the original purchase. */
				__( 'Balance after purchase: %s', 'credit-shop' ),
				CS_Balance::format( (int) $result['balance_cents'] )
			);
		} else {
			return new WP_Error( 'cs_request_processed', $notice );
		}

		return 'completed' === $request->status ? $notice : new WP_Error( 'cs_request_processed', $notice );
	}
}
