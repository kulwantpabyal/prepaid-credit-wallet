<?php

defined( 'ABSPATH' ) || exit;

/** Shared assets and navigation for Credit Shop admin lists. */
final class CS_Admin_List {
	private const PAGE_SIZE = 10;

	public static function enqueue_assets(): void {
		wp_enqueue_style( 'credit-shop-admin', plugins_url( 'assets/css/cs-admin.css', CREDIT_SHOP_PLUGIN_FILE ), array( 'dashicons' ), '1.0.1' );
		wp_enqueue_script( 'credit-shop' );
	}

	public static function query_text( string $key ): string {
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/** Clamp the requested page to the number of filtered results. */
	public static function pagination( int $total ): array {
		$requested = filter_var( self::query_text( 'cs_page' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$pages     = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
		$page      = min( $requested ?: 1, $pages );

		return array(
			'page'   => $page,
			'pages'  => $pages,
			'limit'  => self::PAGE_SIZE,
			'offset' => ( $page - 1 ) * self::PAGE_SIZE,
			'total'  => $total,
		);
	}

	/** Show the result range and preserve filter values in page links. */
	public static function render_pagination( array $pagination, string $url ): void {
		if ( ! $pagination['total'] ) {
			return;
		}

		$page  = $pagination['page'];
		$pages = $pagination['pages'];
		?>
		<div class="cs-admin-pagination">
			<p>
				<?php
				printf(
					/* translators: %1$s: first result, %2$s: last result, %3$s: total results. */
					esc_html__( 'Showing %1$s–%2$s of %3$s', 'credit-shop' ),
					esc_html( number_format_i18n( $pagination['offset'] + 1 ) ),
					esc_html( number_format_i18n( min( $pagination['offset'] + $pagination['limit'], $pagination['total'] ) ) ),
					esc_html( number_format_i18n( $pagination['total'] ) )
				);
				?>
			</p>
			<?php if ( $pages > 1 ) : ?>
				<nav aria-label="<?php esc_attr_e( 'Result pages', 'credit-shop' ); ?>">
					<?php if ( $page > 1 ) : ?>
						<a class="cs-admin-button cs-admin-secondary" href="<?php echo esc_url( add_query_arg( 'cs_page', $page - 1, $url ) ); ?>"><?php esc_html_e( 'Previous', 'credit-shop' ); ?></a>
					<?php endif; ?>
					<span>
						<?php
						printf(
							/* translators: %1$s: current page, %2$s: total pages. */
							esc_html__( 'Page %1$s of %2$s', 'credit-shop' ),
							esc_html( number_format_i18n( $page ) ),
							esc_html( number_format_i18n( $pages ) )
						);
						?>
					</span>
					<?php if ( $page < $pages ) : ?>
						<a class="cs-admin-button cs-admin-secondary" href="<?php echo esc_url( add_query_arg( 'cs_page', $page + 1, $url ) ); ?>"><?php esc_html_e( 'Next', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
		</div>
		<?php
	}
}
