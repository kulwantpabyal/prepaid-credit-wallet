<?php

defined( 'ABSPATH' ) || exit;

/** Let administrators audit and adjust a customer's wallet balance. */
final class CS_Admin_Adjust {
	private const MENU_SLUG = 'cs-adjust';

	public static function register_page(): void {
		$hook = add_management_page(
			__( 'Credit Shop Adjustments', 'credit-shop' ),
			__( 'Credit Shop Adjustments', 'credit-shop' ),
			'manage_options',
			self::MENU_SLUG,
			array( self::class, 'render' )
		);

		add_action(
			'admin_enqueue_scripts',
			static function ( $screen ) use ( $hook ) {
				if ( $screen === $hook ) {
					CS_Admin_List::enqueue_assets();
				}
			}
		);
	}

	private static function page_url(): string {
		return admin_url( 'tools.php?page=' . self::MENU_SLUG );
	}

	/** Read the original adjustment, excluding purchases and correction rows. */
	private static function original( int $id ): ?object {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, customer_id, amount_cents, note FROM %i WHERE id = %d AND type = %s',
				CS_Database::table( 'transactions' ),
				$id,
				'admin_adjust'
			)
		);
	}

	private static function edit_details( int $id ): ?object {
		global $wpdb;

		$original = self::original( $id );

		if ( ! $original ) {
			return null;
		}

		$latest = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, adjustment_amount_cents, note FROM %i WHERE adjustment_id = %d ORDER BY id DESC LIMIT 1',
				CS_Database::table( 'transactions' ),
				$id
			)
		);

		$original->revision     = (int) ( $latest->id ?? 0 );
		$original->amount_cents = (int) ( $latest->adjustment_amount_cents ?? $original->amount_cents );
		$original->note         = $latest->note ?? $original->note;

		return $original;
	}

	/** Read manual adjustment entries from the ledger, including deleted accounts. */
	private static function history(): array {
		global $wpdb;

		$search = CS_Admin_List::query_text( 'cs_search' );
		$type   = CS_Admin_List::query_text( 'cs_type' );
		$type   = in_array( $type, array( 'added', 'deducted', 'reversed' ), true ) ? $type : '';
		$table  = CS_Database::table( 'transactions' );
		$args   = array( $table, $table, $table, $wpdb->users, $wpdb->users, 'admin_adjust' );
		$from   = ' FROM %i AS t
			LEFT JOIN %i AS revision ON revision.id = (SELECT id FROM %i WHERE adjustment_id = t.id ORDER BY id DESC LIMIT 1)
			LEFT JOIN %i AS customer ON customer.ID = t.customer_id
			LEFT JOIN %i AS operator ON operator.ID = COALESCE(revision.actor_id, t.actor_id)
			WHERE t.type = %s';

		if ( 'added' === $type ) {
			$from .= ' AND COALESCE(revision.adjustment_amount_cents, t.amount_cents) > 0';
		} elseif ( 'deducted' === $type ) {
			$from .= ' AND COALESCE(revision.adjustment_amount_cents, t.amount_cents) < 0';
		} elseif ( 'reversed' === $type ) {
			$from .= ' AND revision.adjustment_amount_cents = 0';
		}

		if ( '' !== $search ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$from .= ' AND (customer.display_name LIKE %s OR customer.user_login LIKE %s OR operator.display_name LIKE %s OR operator.user_login LIKE %s
				OR COALESCE(revision.note, t.note) LIKE %s OR t.reference LIKE %s OR revision.reference LIKE %s';
			$args  = array_merge( $args, array_fill( 0, 7, $like ) );
			$id    = filter_var( $search, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );

			if ( false !== $id ) {
				$from .= ' OR t.customer_id = %d OR COALESCE(revision.actor_id, t.actor_id) = %d';
				$args[] = $id;
				$args[] = $id;
			}

			$from .= ')';
		}

		$pagination = CS_Admin_List::pagination( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*)' . $from, $args ) ) );
		$entries    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.id, t.customer_id, t.created_at, t.amount_cents AS original_cents, t.note AS original_note,
					revision.id AS revision_id, revision.created_at AS edited_at,
					COALESCE(revision.actor_id, t.actor_id) AS actor_id, COALESCE(revision.adjustment_amount_cents, t.amount_cents) AS amount_cents,
					COALESCE(revision.balance_after_cents, t.balance_after_cents) AS balance_after_cents, COALESCE(revision.note, t.note) AS note,
					customer.display_name AS customer_name, operator.display_name AS actor_name'
					. $from . ' ORDER BY t.created_at DESC, t.id DESC LIMIT %d OFFSET %d',
				array_merge( $args, array( $pagination['limit'], $pagination['offset'] ) )
			)
		);

		return compact( 'search', 'type', 'pagination', 'entries' );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$history  = self::history();
		$id       = filter_var( CS_Admin_List::query_text( 'adjustment_id' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$editing  = $id ? self::edit_details( $id ) : null;
		$list_url = self::history_url( $history );
		?>
		<div class="wrap cs-admin-screen">
			<header class="cs-admin-heading">
				<div>
					<p class="cs-admin-brand"><span class="dashicons dashicons-cart" aria-hidden="true"></span> <?php esc_html_e( 'Credit Shop', 'credit-shop' ); ?></p>
					<h1><?php esc_html_e( 'Adjustments', 'credit-shop' ); ?></h1>
				</div>
				<div class="cs-admin-actions">
					<a class="cs-admin-button cs-admin-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=cs-products' ) ); ?>"><?php esc_html_e( 'Products', 'credit-shop' ); ?></a>
					<a class="cs-admin-button cs-admin-primary" href="<?php echo esc_url( ( $id ? $list_url : '' ) . '#cs-adjustment-editor' ); ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> <?php esc_html_e( 'New adjustment', 'credit-shop' ); ?></a>
				</div>
			</header>
			<?php echo CS_Notices::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice markup is escaped before rendering. ?>
			<?php if ( $id && ! $editing ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The selected adjustment is unavailable.', 'credit-shop' ); ?></p></div>
			<?php endif; ?>
			<div class="cs-admin-grid">
				<?php self::render_history( $history, $editing, $list_url ); ?>
				<div class="cs-admin-sidebar">
					<?php self::render_editor( $editing, $list_url ); ?>
				</div>
			</div>
		</div>
		<?php
	}

	private static function history_url( array $history ): string {
		$args = array_filter(
			array( 'cs_search' => $history['search'], 'cs_type' => $history['type'], 'cs_page' => $history['pagination']['page'] ),
			static function ( $value ) {
				return '' !== $value;
			}
		);
		return add_query_arg( $args, self::page_url() );
	}

	/** Render filters and adjustment entries with a stable descending order. */
	private static function render_history( array $history, ?object $editing, string $url ): void {
		$filtered = '' !== $history['search'] || '' !== $history['type'];
		?>
		<section class="cs-admin-card" aria-labelledby="cs-adjust-history-heading">
			<div class="cs-admin-card-header">
				<h2 id="cs-adjust-history-heading"><?php esc_html_e( 'Adjustment history', 'credit-shop' ); ?></h2>
				<form class="cs-admin-filters" method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>">
					<label class="cs-admin-search">
						<span class="screen-reader-text"><?php esc_html_e( 'Search by customer, administrator, reason, or reference', 'credit-shop' ); ?></span>
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<input type="search" name="cs_search" value="<?php echo esc_attr( $history['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search customer or reason', 'credit-shop' ); ?>">
					</label>
					<label>
						<span class="screen-reader-text"><?php esc_html_e( 'Filter by adjustment type', 'credit-shop' ); ?></span>
						<select name="cs_type">
							<option value=""><?php esc_html_e( 'All types', 'credit-shop' ); ?></option>
							<option value="added" <?php selected( $history['type'], 'added' ); ?>><?php esc_html_e( 'Credits added', 'credit-shop' ); ?></option>
							<option value="deducted" <?php selected( $history['type'], 'deducted' ); ?>><?php esc_html_e( 'Credits deducted', 'credit-shop' ); ?></option>
							<option value="reversed" <?php selected( $history['type'], 'reversed' ); ?>><?php esc_html_e( 'Reversed', 'credit-shop' ); ?></option>
						</select>
					</label>
					<button class="cs-admin-button cs-admin-secondary" type="submit"><?php esc_html_e( 'Apply', 'credit-shop' ); ?></button>
					<?php if ( $filtered ) : ?>
						<a class="cs-admin-clear" href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Clear', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</form>
			</div>
			<?php if ( ! $history['entries'] ) : ?>
				<div class="cs-admin-empty">
					<?php if ( $filtered ) : ?>
						<p><?php esc_html_e( 'No adjustments match your filters.', 'credit-shop' ); ?></p>
						<a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Clear filters', 'credit-shop' ); ?></a>
					<?php else : ?>
						<p><?php esc_html_e( 'No credit adjustments yet.', 'credit-shop' ); ?></p>
						<a href="#cs-adjustment-editor"><?php esc_html_e( 'Record an adjustment', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<div class="cs-admin-table-scroll" tabindex="0" role="region" aria-labelledby="cs-adjust-history-heading">
					<table class="cs-admin-table cs-admin-adjust-table">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Customer', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Adjustment', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Balance after', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Reason', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Adjusted by', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Date', 'credit-shop' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'credit-shop' ); ?></span></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $history['entries'] as $entry ) : ?>
								<?php
								$amount   = (int) $entry->amount_cents;
								$selected = $editing && $editing->id === $entry->id;
								$edit_url = add_query_arg( 'adjustment_id', $entry->id, $url ) . '#cs-adjustment-editor';
								?>
								<tr<?php if ( $selected ) : ?> class="cs-admin-selected"<?php endif; ?>>
									<th scope="row"><?php self::render_account( (int) $entry->customer_id, $entry->customer_name ); ?></th>
									<td class="cs-admin-price <?php echo $amount > 0 ? 'cs-admin-credit' : ( $amount < 0 ? 'cs-admin-debit' : '' ); ?>">
										<?php echo esc_html( ( $amount > 0 ? '+' : '' ) . CS_Balance::format( $amount ) ); ?>
										<?php if ( 0 === $amount && $entry->revision_id ) : ?>
											<span class="cs-admin-account-id"><?php esc_html_e( 'Reversed', 'credit-shop' ); ?></span>
										<?php endif; ?>
									</td>
									<td class="cs-admin-price"><?php echo esc_html( CS_Balance::format( (int) $entry->balance_after_cents ) ); ?></td>
									<td class="cs-admin-reason">
										<span class="cs-admin-note"><?php echo esc_html( $entry->note ?? '' ); ?></span>
										<?php if ( $entry->revision_id ) : ?>
											<details class="cs-admin-original">
												<summary><?php esc_html_e( 'Original adjustment', 'credit-shop' ); ?></summary>
												<strong><?php echo esc_html( CS_Balance::format( (int) $entry->original_cents ) ); ?></strong>
												<?php echo esc_html( $entry->original_note ?? '' ); ?>
											</details>
										<?php endif; ?>
									</td>
									<td><?php self::render_account( (int) $entry->actor_id, $entry->actor_name ); ?></td>
									<td class="cs-admin-date">
										<?php echo esc_html( get_date_from_gmt( $entry->created_at, get_option( 'date_format' ) ) ); ?>
										<span class="cs-admin-account-id"><?php echo esc_html( get_date_from_gmt( $entry->created_at, get_option( 'time_format' ) ) ); ?></span>
										<?php if ( $entry->edited_at ) : ?>
											<span class="cs-admin-account-id">
												<?php
												/* translators: %s: date of the most recent adjustment edit. */
												echo esc_html( sprintf( __( 'Edited %s', 'credit-shop' ), get_date_from_gmt( $entry->edited_at, get_option( 'date_format' ) ) ) );
												?>
											</span>
										<?php endif; ?>
									</td>
									<td class="cs-admin-edit"><a href="<?php echo esc_url( $edit_url ); ?>" aria-label="<?php
										/* translators: %d: adjustment ID. */
										echo esc_attr( sprintf( __( 'Edit adjustment #%d', 'credit-shop' ), $entry->id ) );
									?>"><?php esc_html_e( 'Edit', 'credit-shop' ); ?></a></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php CS_Admin_List::render_pagination( $history['pagination'], $url ); ?>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function render_account( int $id, ?string $name ): void {
		if ( $name ) {
			echo esc_html( $name );
		}
		if ( $id ) {
			/* translators: %d: WordPress user ID. */
			printf( '<span class="cs-admin-account-id">%s</span>', esc_html( sprintf( __( 'User #%d', 'credit-shop' ), $id ) ) );
		} else {
			esc_html_e( 'Unavailable', 'credit-shop' );
		}
	}

	/** Render the existing secured balance-adjustment form. */
	private static function render_editor( ?object $editing, string $list_url ): void {
		$action       = $editing ? 'cs_edit_adjustment' : 'cs_admin_adjust';
		$nonce_action = $editing ? $action . '_' . $editing->id : $action;
		$customer     = $editing ? get_userdata( (int) $editing->customer_id ) : null;
		?>
		<section class="cs-admin-card" id="cs-adjustment-editor" data-cs-editor aria-labelledby="cs-adjust-editor-heading">
			<div class="cs-admin-card-header">
				<h2 id="cs-adjust-editor-heading"><?php echo $editing ? esc_html__( 'Edit adjustment', 'credit-shop' ) : esc_html__( 'New adjustment', 'credit-shop' ); ?></h2>
			</div>
			<form class="cs-admin-form" data-cs-submit-once method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
				<input type="hidden" name="request_token" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( $nonce_action, 'cs_nonce' ); ?>
				<?php if ( $editing ) : ?>
					<input type="hidden" name="adjustment_id" value="<?php echo esc_attr( $editing->id ); ?>">
					<input type="hidden" name="revision" value="<?php echo esc_attr( $editing->revision ); ?>">
				<?php endif; ?>
				<div class="cs-admin-fields">
					<?php if ( $editing ) : ?>
						<div><?php self::render_account( (int) $editing->customer_id, $customer ? $customer->display_name : null ); ?></div>
					<?php else : ?>
						<label><?php esc_html_e( 'WordPress user ID', 'credit-shop' ); ?>
							<input name="customer_id" type="number" min="1" required>
						</label>
					<?php endif; ?>
					<label><?php esc_html_e( 'Amount (USD)', 'credit-shop' ); ?>
						<input name="amount" type="text" inputmode="text" aria-describedby="cs-adjust-amount-help" value="<?php echo esc_attr( $editing ? str_replace( array( '$', ',' ), '', CS_Balance::format( $editing->amount_cents ) ) : '' ); ?>" required>
					</label>
					<p class="cs-admin-help" id="cs-adjust-amount-help">
						<?php echo $editing
							? esc_html__( 'Enter the revised total, or 0 to reverse the adjustment. The wallet changes by the difference.', 'credit-shop' )
							: esc_html__( 'Enter a negative amount to deduct credits.', 'credit-shop' ); ?>
					</p>
					<label><?php esc_html_e( 'Reason for adjustment', 'credit-shop' ); ?>
						<textarea name="note" rows="4" maxlength="500" required><?php echo esc_textarea( $editing->note ?? '' ); ?></textarea>
					</label>
				</div>
				<div class="cs-admin-form-footer">
					<button type="submit" class="cs-admin-button cs-admin-primary"><?php echo $editing ? esc_html__( 'Save changes', 'credit-shop' ) : esc_html__( 'Save adjustment', 'credit-shop' ); ?></button>
					<?php if ( $editing ) : ?>
						<a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'Cancel', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</div>
			</form>
		</section>
		<?php
	}

	public static function handle_post(): void {
		CS_Notices::redirect( self::process_request(), self::page_url() );
	}

	public static function handle_edit_post(): void {
		CS_Notices::redirect( self::process_request( true ), self::page_url() );
	}

	private static function process_request( bool $editing = false ) {
		$adjustment_id = $editing ? filter_var( CS_Notices::post_field( 'adjustment_id' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : null;
		$verified      = CS_Notices::verify_post( $editing ? 'cs_edit_adjustment_' . $adjustment_id : 'cs_admin_adjust' );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'cs_permission_denied', __( 'You cannot adjust customer credits.', 'credit-shop' ) );
		}

		$original = $adjustment_id ? self::original( $adjustment_id ) : null;
		$revision = $editing ? filter_var( CS_Notices::post_field( 'revision' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) ) : 0;

		if ( $editing && ( ! $original || false === $revision ) ) {
			return new WP_Error( 'cs_invalid_adjustment', __( 'The selected adjustment is unavailable. Reload the page and try again.', 'credit-shop' ) );
		}

		$customer_id = $original ? (int) $original->customer_id : filter_var( CS_Notices::post_field( 'customer_id' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$amount      = CS_Notices::post_field( 'amount' );
		$negative    = '-' === substr( $amount, 0, 1 );
		$cents       = CS_Balance::parse( $negative ? substr( $amount, 1 ) : $amount );
		$note        = sanitize_textarea_field( CS_Notices::post_field( 'note' ) );

		if ( ! $customer_id || ! get_userdata( $customer_id ) || null === $cents || ( ! $editing && 0 === $cents ) || ! preg_match( '/\A.{1,500}\z/us', $note ) ) {
			return new WP_Error(
				'cs_invalid_adjustment',
				$editing
					? __( 'Enter an amount with up to two decimal places and a reason of up to 500 characters for an existing customer.', 'credit-shop' )
					: __( 'Enter a valid user ID, a nonzero amount with up to two decimal places, and a reason of up to 500 characters.', 'credit-shop' )
			);
		}

		$tables = array_map( array( 'CS_Database', 'table' ), array( 'balances', 'transactions', 'requests' ) );

		if ( ! CS_Database::uses_innodb( $tables ) ) {
			return new WP_Error( 'cs_adjust_storage', __( 'Credit Shop adjustments require transactional database tables.', 'credit-shop' ) );
		}

		$delta   = $negative ? -$cents : $cents;
		$token   = CS_Notices::post_field( 'request_token' );
		$actor   = get_current_user_id();
		$balance = CS_Database::transaction(
			static function () use ( $customer_id, $delta, $token, $note, $actor, $original, $revision ) {
				$claimed = CS_Database::claim_request( $token, $customer_id );

				if ( is_wp_error( $claimed ) ) {
					return $claimed;
				}

				$balance = $original
					? CS_Ledger::revise_adjustment( $original, $revision, $delta, $token, $note, $actor )
					: CS_Ledger::adjust( $customer_id, $delta, $token, $note, $actor );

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
			/* translators: %s: updated wallet balance. */
			__( 'Adjustment saved. New balance: %s', 'credit-shop' ),
			CS_Balance::format( $balance )
		);
	}
}
