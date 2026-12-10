<?php

defined( 'ABSPATH' ) || exit;

/** List the native catalog and render direct purchase forms. */
final class CS_Shop {
	private const PAGE_SIZE = 24;

	public static function register_shortcode(): void {
		add_shortcode( 'cs_shop', array( self::class, 'render' ) );
		add_action( 'template_redirect', array( self::class, 'prevent_page_cache' ) );
	}

	/** Keep shop pages with live stock, form tokens, and wallet hints out of page caches. */
	public static function prevent_page_cache(): void {
		$post = get_queried_object();

		if ( $post instanceof WP_Post && ( has_shortcode( $post->post_content, 'cs_shop' ) || has_shortcode( $post->post_content, 'cs_dashboard' ) ) ) {
			self::send_no_cache_headers();
		}
	}

	private static function send_no_cache_headers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		nocache_headers();
	}

	public static function render(): string {
		self::send_no_cache_headers();

		$current_page = isset( $_GET['cs_page'] ) && is_string( $_GET['cs_page'] )
			? filter_var( wp_unslash( $_GET['cs_page'] ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => intdiv( PHP_INT_MAX, self::PAGE_SIZE ) ) ) )
			: false;
		$current_page = $current_page ?: 1;

		$catalog   = CS_Products::catalog_page( self::PAGE_SIZE, ( $current_page - 1 ) * self::PAGE_SIZE );
		$max_pages = (int) ceil( $catalog['total'] / self::PAGE_SIZE );
		$products  = $catalog['products'];
		$user_id   = get_current_user_id();
		$wallet    = $user_id ? CS_Balance::get( $user_id ) : null;

		CS_Balance::enqueue_styles();
		wp_enqueue_script( 'credit-shop' );
		ob_start();
		?>
		<div class="cs-shop">
			<?php echo CS_Notices::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice markup is escaped before rendering. ?>
			<header class="cs-shop-header">
				<div>
					<p class="cs-eyebrow"><?php esc_html_e( 'THE CREDIT SHOP', 'credit-shop' ); ?></p>
					<h2><?php esc_html_e( 'Shop with your credits', 'credit-shop' ); ?></h2>
					<p><?php esc_html_e( 'Choose an item and pay instantly from your available balance.', 'credit-shop' ); ?></p>
					<p class="cs-shop-rewards"><?php esc_html_e( 'Earn 10 reward points for every $100 spent.', 'credit-shop' ); ?></p>
				</div>
				<?php if ( null !== $wallet ) : ?>
					<div class="cs-shop-balance">
						<span><?php esc_html_e( 'Available balance', 'credit-shop' ); ?></span>
						<strong><?php echo esc_html( CS_Balance::format( $wallet['balance_cents'] ) ); ?></strong>
					</div>
				<?php endif; ?>
			</header>
			<?php if ( ! $products ) : ?>
				<div class="cs-empty-state"><p><?php esc_html_e( 'No products are available right now.', 'credit-shop' ); ?></p></div>
			<?php else : ?>
				<ul class="cs-products">
					<?php foreach ( $products as $product ) : ?>
						<?php $stock = max( 0, (int) $product['stock'] ); ?>
						<li class="cs-product-card">
							<?php if ( ! empty( $product['image_url'] ) ) : ?>
								<div class="cs-product-image"><img src="<?php echo esc_url( $product['image_url'] ); ?>" alt="<?php echo esc_attr( $product['name'] ); ?>" loading="lazy"></div>
							<?php else : ?>
								<div class="cs-product-image cs-product-placeholder" aria-hidden="true"><span><?php esc_html_e( 'Image coming soon', 'credit-shop' ); ?></span></div>
							<?php endif; ?>
							<h3 class="cs-product-title"><?php echo esc_html( $product['name'] ); ?></h3>
							<?php if ( ! empty( $product['description'] ) ) : ?>
								<p><?php echo esc_html( $product['description'] ); ?></p>
							<?php endif; ?>
							<p class="cs-product-price"><?php echo esc_html( CS_Balance::format( (int) $product['price_cents'] ) ); ?></p>
							<p class="cs-product-stock<?php echo $stock <= 3 ? ' cs-stock-low' : ''; ?>">
								<?php
								printf(
									/* translators: %s: number of units currently in stock. */
									esc_html__( 'Remaining stock: %s', 'credit-shop' ),
									esc_html( number_format_i18n( $stock ) )
								);
								?>
							</p>
							<?php self::render_purchase_form( $product, $stock, $wallet['balance_cents'] ?? null ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $max_pages > 1 ) : ?>
				<nav class="cs-pagination" aria-label="<?php esc_attr_e( 'Product pages', 'credit-shop' ); ?>">
					<?php if ( $current_page > 1 ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'cs_page', $current_page - 1, remove_query_arg( 'cs_notice' ) ) ); ?>"><?php esc_html_e( 'Previous', 'credit-shop' ); ?></a>
					<?php endif; ?>
					<?php if ( $current_page < $max_pages ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'cs_page', $current_page + 1, remove_query_arg( 'cs_notice' ) ) ); ?>"><?php esc_html_e( 'Next', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Post the selected quantity and product to the Credit Shop handler. */
	private static function render_purchase_form( array $product, int $stock, ?int $balance_cents ): void {
		if ( ! CS_Products::is_sellable( $product ) ) {
			echo '<p class="cs-out-of-stock">' . esc_html__( 'Out of stock', 'credit-shop' ) . '</p>';
			return;
		}

		if ( null === $balance_cents ) {
			printf( '<p><a class="cs-button" href="%s">%s</a></p>', esc_url( wp_login_url( get_permalink() ) ), esc_html__( 'Log in to buy', 'credit-shop' ) );
			return;
		}

		$product_id   = $product['id'];
		$max_quantity = min( CS_Purchase::MAX_QUANTITY, $stock );

		if ( $balance_cents < $product['price_cents'] ) {
			echo '<p class="cs-low-balance">' . esc_html__( 'Low balance', 'credit-shop' ) . '</p>';
		}

		?>
		<form class="cs-purchase-form" data-cs-submit-once method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cs_purchase">
			<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>">
			<input type="hidden" name="price_cents" value="<?php echo esc_attr( $product['price_cents'] ); ?>">
			<input type="hidden" name="request_token" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<?php wp_nonce_field( 'cs_purchase', 'cs_nonce' ); ?>
			<label>
				<?php esc_html_e( 'Quantity', 'credit-shop' ); ?>
				<input name="quantity" type="number" min="1" max="<?php echo esc_attr( $max_quantity ); ?>" step="1" value="1" required>
			</label>
			<button type="submit"><?php esc_html_e( 'Buy with credits', 'credit-shop' ); ?></button>
		</form>
		<?php
	}
}
