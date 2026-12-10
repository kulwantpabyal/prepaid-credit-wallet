<?php

defined( 'ABSPATH' ) || exit;

/** Update wallet totals and write their corresponding ledger entries. */
final class CS_Ledger {
	private const HISTORY_PAGE_SIZE = 50;

	/** Add credits and return the resulting balance in cents. */
	public static function credit( int $customer_id, int $cents, string $type, string $reference, ?int $actor_id = null ) {
		if ( $cents <= 0 || ! in_array( $type, array( 'credit_add', 'reward' ), true ) ) {
			return self::invalid_amount();
		}

		return self::record( $customer_id, $cents, $type, $reference, null, $actor_id );
	}

	/** Record a purchase debit already applied by the checkout transaction. */
	public static function log_purchase( int $customer_id, int $cents, int $balance, string $reference, string $product_name ) {
		return self::append( $customer_id, 'purchase', -$cents, $balance, $reference, $product_name, null );
	}

	/** Record an adjustment and the administrator who made it. */
	public static function adjust( int $customer_id, int $cents, string $reference, string $note, int $actor_id ) {
		if ( 0 === $cents || $cents === PHP_INT_MIN || $actor_id <= 0 ) {
			return self::invalid_amount();
		}

		return self::record( $customer_id, $cents, 'admin_adjust', $reference, $note, $actor_id );
	}

	/** Apply only the difference while keeping each version in the ledger. */
	public static function revise_adjustment( object $original, int $revision, int $new_cents, string $reference, string $note, int $actor_id ) {
		global $wpdb;

		$customer_id = (int) $original->customer_id;
		$wallet      = self::lock_wallet( $customer_id );

		if ( is_wp_error( $wallet ) ) {
			return $wallet;
		}

		$previous = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, adjustment_amount_cents, note FROM %i WHERE adjustment_id = %d ORDER BY id DESC LIMIT 1 FOR UPDATE',
				CS_Database::table( 'transactions' ),
				$original->id
			)
		);

		if ( $wpdb->last_error ) {
			return CS_Database::write_error();
		}

		if ( (int) ( $previous->id ?? 0 ) !== $revision ) {
			return new WP_Error( 'cs_stale_adjustment', __( 'This adjustment changed while you were editing it. Reload the page and review the latest version.', 'credit-shop' ) );
		}

		$old_cents = (int) ( $previous->adjustment_amount_cents ?? $original->amount_cents );

		if ( $new_cents === $old_cents && $note === ( $previous->note ?? $original->note ) ) {
			return $wallet['balance_cents'];
		}

		if ( ( $old_cents > 0 && $new_cents < PHP_INT_MIN + $old_cents ) || ( $old_cents < 0 && $new_cents > PHP_INT_MAX + $old_cents ) ) {
			return self::invalid_amount();
		}

		$delta   = $new_cents - $old_cents;
		$balance = self::change_balance( $customer_id, $wallet['balance_cents'], $delta );

		if ( is_wp_error( $balance ) ) {
			return $balance;
		}

		$logged = self::append( $customer_id, 'admin_adjust_edit', $delta, $balance, $reference, $note, $actor_id, (int) $original->id, $new_cents );

		return is_wp_error( $logged ) ? $logged : $balance;
	}

	private static function invalid_amount(): WP_Error {
		return new WP_Error( 'cs_invalid_ledger_amount', __( 'The transaction amount is invalid.', 'credit-shop' ) );
	}

	/** Ensure the wallet exists and lock it for the caller's transaction. */
	public static function lock_wallet( int $customer_id ) {
		global $wpdb;

		$table = CS_Database::table( 'balances' );
		$saved = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (customer_id, updated_at) VALUES (%d, %s) ON DUPLICATE KEY UPDATE customer_id = customer_id',
				$table,
				$customer_id,
				current_time( 'mysql', true )
			)
		);

		if ( false === $saved ) {
			return CS_Database::write_error();
		}

		$wallet = $wpdb->get_row(
			$wpdb->prepare( 'SELECT balance_cents, points, lifetime_spent_cents FROM %i WHERE customer_id = %d FOR UPDATE', $table, $customer_id ),
			ARRAY_A
		);

		if ( ! $wallet ) {
			return CS_Database::write_error();
		}

		foreach ( $wallet as $column => $value ) {
			$wallet[ $column ] = filter_var( $value, FILTER_VALIDATE_INT );

			if ( false === $wallet[ $column ] ) {
				return new WP_Error( 'cs_wallet_limit', __( 'The wallet has reached its maximum value.', 'credit-shop' ) );
			}
		}

		return $wallet;
	}

	private static function record( int $customer_id, int $delta, string $type, string $reference, ?string $note = null, ?int $actor_id = null ) {
		return CS_Database::transaction(
			static function () use ( $customer_id, $delta, $type, $reference, $note, $actor_id ) {
				$wallet = self::lock_wallet( $customer_id );

				if ( is_wp_error( $wallet ) ) {
					return $wallet;
				}

				$balance = self::change_balance( $customer_id, $wallet['balance_cents'], $delta );

				if ( is_wp_error( $balance ) ) {
					return $balance;
				}

				$logged = self::append( $customer_id, $type, $delta, $balance, $reference, $note, $actor_id );

				return is_wp_error( $logged ) ? $logged : $balance;
			}
		);
	}

	/** Change a wallet balance after its row has been locked. */
	private static function change_balance( int $customer_id, int $balance, int $delta ) {
		global $wpdb;

		if ( $delta > PHP_INT_MAX - $balance ) {
			return new WP_Error( 'cs_wallet_limit', __( 'The wallet has reached its maximum value.', 'credit-shop' ) );
		}

		if ( $delta < -$balance ) {
			return new WP_Error( 'cs_insufficient_balance', __( 'There are not enough credits for this transaction.', 'credit-shop' ) );
		}

		if ( 0 === $delta ) {
			return $balance;
		}

		$balance += $delta;
		$updated = $wpdb->update(
			CS_Database::table( 'balances' ),
			array(
				'balance_cents' => $balance,
				'updated_at'    => current_time( 'mysql', true ),
			),
			array( 'customer_id' => $customer_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		return 1 === $updated ? $balance : CS_Database::write_error();
	}

	/** Append the ledger entry using the caller's transaction. */
	private static function append( int $customer_id, string $type, int $delta, int $balance, string $reference, ?string $note, ?int $actor_id, ?int $adjustment_id = null, ?int $adjustment_amount = null ) {
		global $wpdb;

		$logged = $wpdb->insert(
			CS_Database::table( 'transactions' ),
			array(
				'customer_id'             => $customer_id,
				'type'                    => $type,
				'amount_cents'            => $delta,
				'balance_after_cents'     => $balance,
				'reference'               => $reference,
				'note'                    => $note,
				'actor_id'                => $actor_id,
				'adjustment_id'           => $adjustment_id,
				'adjustment_amount_cents' => $adjustment_amount,
				'created_at'              => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s' )
		);

		return 1 === $logged ? true : CS_Database::write_error();
	}

	public static function register_shortcode(): void {
		add_shortcode( 'cs_history', array( self::class, 'render_history' ) );
	}

	/** Show the signed amounts of the customer's latest ledger entries. */
	public static function render_history(): string {
		global $wpdb;

		$customer_id = get_current_user_id();

		if ( ! $customer_id ) {
			return sprintf(
				'<section class="cs-panel cs-history-panel"><h2>%1$s</h2><p>%2$s</p><a class="cs-button" href="%3$s">%4$s</a></section>',
				esc_html__( 'Transaction history', 'credit-shop' ),
				esc_html__( 'Log in to view your credit activity.', 'credit-shop' ),
				esc_url( wp_login_url( get_permalink() ) ),
				esc_html__( 'Log in', 'credit-shop' )
			);
		}

		$total_entries = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE customer_id = %d',
				CS_Database::table( 'transactions' ),
				$customer_id
			)
		);
		$requested_page = isset( $_GET['cs_history_page'] ) && is_string( $_GET['cs_history_page'] )
			? filter_var( wp_unslash( $_GET['cs_history_page'] ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) )
			: false;
		$page_count     = max( 1, (int) ceil( $total_entries / self::HISTORY_PAGE_SIZE ) );
		$current_page   = min( $requested_page ?: 1, $page_count );
		$offset         = ( $current_page - 1 ) * self::HISTORY_PAGE_SIZE;
		$entries        = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT type, amount_cents, balance_after_cents, created_at FROM %i WHERE customer_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
				CS_Database::table( 'transactions' ),
				$customer_id,
				self::HISTORY_PAGE_SIZE,
				$offset
			)
		);

		if ( ! $entries ) {
			return '<section class="cs-panel cs-history-panel"><div class="cs-section-heading"><div><p class="cs-eyebrow">'
				. esc_html__( 'YOUR WALLET', 'credit-shop' )
				. '</p><h2>'
				. esc_html__( 'Transaction history', 'credit-shop' )
				. '</h2></div></div><div class="cs-empty-state"><p>'
				. esc_html__( 'No credit transactions yet. Your activity will appear here.', 'credit-shop' )
				. '</p></div></section>';
		}

		$labels = array(
			'credit_add'        => __( 'Credits added', 'credit-shop' ),
			'purchase'          => __( 'Purchase', 'credit-shop' ),
			'admin_adjust'      => __( 'Admin adjustment', 'credit-shop' ),
			'admin_adjust_edit' => __( 'Adjustment correction', 'credit-shop' ),
			'reward'            => __( 'Reward', 'credit-shop' ),
		);

		ob_start();
		?>
		<section class="cs-panel cs-history-panel" aria-labelledby="cs-history-heading">
			<header class="cs-section-heading">
				<div>
					<p class="cs-eyebrow"><?php esc_html_e( 'YOUR WALLET', 'credit-shop' ); ?></p>
					<h2 id="cs-history-heading"><?php esc_html_e( 'Transaction history', 'credit-shop' ); ?></h2>
				</div>
				<p>
					<?php
					printf(
						/* translators: 1: first row, 2: last row, 3: total transactions. */
						esc_html__( 'Showing %1$s–%2$s of %3$s transactions.', 'credit-shop' ),
						esc_html( number_format_i18n( $offset + 1 ) ),
						esc_html( number_format_i18n( min( $offset + self::HISTORY_PAGE_SIZE, $total_entries ) ) ),
						esc_html( number_format_i18n( $total_entries ) )
					);
					?>
				</p>
			</header>
			<div class="cs-history-scroll" role="region" aria-label="<?php esc_attr_e( 'Transaction history table', 'credit-shop' ); ?>" tabindex="0">
				<table class="cs-history">
					<caption class="screen-reader-text"><?php esc_html_e( 'Credit history', 'credit-shop' ); ?></caption>
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Date', 'credit-shop' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Transaction', 'credit-shop' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Amount', 'credit-shop' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Balance after', 'credit-shop' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $entries as $entry ) : ?>
							<?php
							$amount = (int) $entry->amount_cents;
							$class  = $amount > 0 ? 'cs-history-credit' : ( $amount < 0 ? 'cs-history-debit' : 'cs-history-neutral' );
							?>
							<tr>
								<td><?php echo esc_html( get_date_from_gmt( $entry->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
								<td><?php echo esc_html( $labels[ $entry->type ] ?? $entry->type ); ?></td>
								<td class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( ( $amount > 0 ? '+' : '' ) . CS_Balance::format( $amount ) ); ?></td>
								<td><?php echo esc_html( CS_Balance::format( (int) $entry->balance_after_cents ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ( $page_count > 1 ) : ?>
				<nav class="cs-pagination" aria-label="<?php esc_attr_e( 'Transaction history pages', 'credit-shop' ); ?>">
					<?php if ( $current_page > 1 ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'cs_history_page', $current_page - 1, remove_query_arg( 'cs_notice' ) ) ); ?>"><?php esc_html_e( 'Newer transactions', 'credit-shop' ); ?></a>
					<?php endif; ?>
					<?php if ( $current_page < $page_count ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'cs_history_page', $current_page + 1, remove_query_arg( 'cs_notice' ) ) ); ?>"><?php esc_html_e( 'Older transactions', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}
}
