<?php

defined( 'ABSPATH' ) || exit;

/** Read and manage Credit Shop's own product catalog. */
final class CS_Products {
	private const MENU_SLUG = 'cs-products';
	private const MAX_STOCK = 100000;
	private const MAX_CSV_BYTES = 1048576;

	/** Return all active products directly from the database. */
	public static function get_all_active(): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE is_active = 1 ORDER BY id', CS_Database::table( 'products' ) ),
			ARRAY_A
		);
	}

	/** Read one page of active products, including sold-out products. */
	public static function catalog_page( int $limit, int $offset ): array {
		global $wpdb;

		$table = CS_Database::table( 'products' );

		return array(
			'total'    => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_active = 1', $table ) ),
			'products' => $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, name, description, image_url, price_cents, stock, is_active FROM %i WHERE is_active = 1 ORDER BY id LIMIT %d OFFSET %d', $table, $limit, $offset ),
				ARRAY_A
			),
		);
	}

	/** Read a single active product. */
	public static function get( int $id ): ?array {
		return self::find( $id, true );
	}

	/** Lock the active product inside the checkout transaction. */
	public static function get_for_update( int $id ): ?array {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, name, sku, price_cents FROM %i WHERE id = %d AND is_active = 1 FOR UPDATE', CS_Database::table( 'products' ), $id ),
			ARRAY_A
		);
	}

	public static function is_sellable( array $product ): bool {
		return 1 === (int) $product['is_active'] && $product['stock'] > 0;
	}

	private static function find( int $id, bool $active_only ): ?array {
		global $wpdb;

		$sql = 'SELECT * FROM %i WHERE id = %d';

		if ( $active_only ) {
			$sql .= ' AND is_active = 1';
		}

		return $wpdb->get_row( $wpdb->prepare( $sql, CS_Database::table( 'products' ), $id ), ARRAY_A );
	}

	/**
	 * Deduct available units and invalidate older administrator edit forms.
	 *
	 * @return int|false Affected rows, or false on a database error.
	 */
	public static function decrease_stock( int $product_id, int $quantity ) {
		global $wpdb;

		if ( $quantity <= 0 ) {
			return false;
		}

		return $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET stock = stock - %d, updated_at = %s, revision = revision + 1 WHERE id = %d AND is_active = 1 AND stock >= %d',
				CS_Database::table( 'products' ),
				$quantity,
				current_time( 'mysql', true ),
				$product_id,
				$quantity
			)
		);
	}

	/** Register Credit Shop and its Products page. */
	public static function register_page(): void {
		$page_hook = add_menu_page(
			__( 'Credit Shop Products', 'credit-shop' ),
			__( 'Credit Shop', 'credit-shop' ),
			'manage_options',
			self::MENU_SLUG,
			array( self::class, 'render_page' ),
			'dashicons-cart'
		);
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Credit Shop Products', 'credit-shop' ),
			__( 'Products', 'credit-shop' ),
			'manage_options',
			self::MENU_SLUG
		);

		add_action(
			'admin_enqueue_scripts',
			static function ( $hook ) use ( $page_hook ) {
				if ( $hook === $page_hook ) {
					CS_Admin_List::enqueue_assets();
				}
			}
		);
	}

	private static function page_url(): string {
		return admin_url( 'admin.php?page=' . self::MENU_SLUG );
	}

	/** Filter and paginate the full admin catalog in the database. */
	private static function admin_catalog(): array {
		global $wpdb;

		$search  = CS_Admin_List::query_text( 'cs_search' );
		$status  = CS_Admin_List::query_text( 'cs_status' );
		$states  = array(
			'visible'  => 'is_active = 1 AND stock > 0',
			'sold-out' => 'is_active = 1 AND stock = 0',
			'hidden'   => 'is_active = 0',
		);
		$status  = isset( $states[ $status ] ) ? $status : '';
		$args    = array( CS_Database::table( 'products' ) );
		$clauses = array();

		if ( '' !== $search ) {
			$like      = '%' . $wpdb->esc_like( $search ) . '%';
			$clauses[] = '(name LIKE %s OR sku LIKE %s)';
			$args[]    = $like;
			$args[]    = $like;
		}

		if ( $status ) {
			$clauses[] = $states[ $status ];
		}

		$where      = $clauses ? ' WHERE ' . implode( ' AND ', $clauses ) : '';
		$total      = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i' . $where, $args ) );
		$pagination = CS_Admin_List::pagination( $total );
		$products   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, sku, name, image_url, is_active, price_cents, stock FROM %i' . $where . ' ORDER BY name, id LIMIT %d OFFSET %d',
				array_merge( $args, array( $pagination['limit'], $pagination['offset'] ) )
			),
			ARRAY_A
		);

		return compact( 'search', 'status', 'pagination', 'products' );
	}

	/** Render inventory, product editing, and CSV import on the Products screen. */
	public static function render_page(): void {
		global $wpdb;

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$catalog    = self::admin_catalog();
		$product_id = isset( $_GET['product_id'] ) && is_string( $_GET['product_id'] )
			? filter_var( wp_unslash( $_GET['product_id'] ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) )
			: false;
		$editing    = $product_id ? self::find( $product_id, false ) : null;
		$args = array();
		if ( '' !== $catalog['search'] ) {
			$args['cs_search'] = $catalog['search'];
		}
		if ( '' !== $catalog['status'] ) {
			$args['cs_status'] = $catalog['status'];
		}
		if ( $catalog['pagination']['page'] > 1 ) {
			$args['cs_page'] = $catalog['pagination']['page'];
		}
		$catalog_url = add_query_arg( $args, self::page_url() );
		$counts      = $wpdb->get_row(
			$wpdb->prepare( 'SELECT COUNT(*) AS total, SUM(is_active = 1) AS visible, SUM(is_active = 1 AND stock = 0) AS sold_out FROM %i', CS_Database::table( 'products' ) ),
			ARRAY_A
		);

		$metrics = array(
			array( __( 'Total products', 'credit-shop' ), (int) ( $counts['total'] ?? 0 ), 'dashicons-products', 'catalog' ),
			array( __( 'Visible in store', 'credit-shop' ), (int) ( $counts['visible'] ?? 0 ), 'dashicons-visibility', 'visible' ),
			array( __( 'Out of stock', 'credit-shop' ), (int) ( $counts['sold_out'] ?? 0 ), 'dashicons-warning', 'stock' ),
		);
		?>
		<div class="wrap cs-admin-screen">
			<header class="cs-admin-heading">
				<div>
					<p class="cs-admin-brand"><span class="dashicons dashicons-cart" aria-hidden="true"></span> <?php esc_html_e( 'Credit Shop', 'credit-shop' ); ?></p>
					<h1><?php esc_html_e( 'Products', 'credit-shop' ); ?></h1>
				</div>
				<div class="cs-admin-actions">
					<a class="cs-admin-button cs-admin-secondary" href="<?php echo esc_url( admin_url( 'tools.php?page=cs-adjust' ) ); ?>"><?php esc_html_e( 'Adjustments', 'credit-shop' ); ?></a>
					<a class="cs-admin-button cs-admin-secondary" href="#cs-product-import"><span class="dashicons dashicons-upload" aria-hidden="true"></span> <?php esc_html_e( 'Import CSV', 'credit-shop' ); ?></a>
					<a class="cs-admin-button cs-admin-primary" href="<?php echo esc_url( ( $editing ? $catalog_url : '' ) . '#cs-product-editor' ); ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Add product', 'credit-shop' ); ?></a>
				</div>
			</header>

			<?php echo CS_Notices::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice markup is escaped before rendering. ?>

			<dl class="cs-admin-metrics">
				<?php foreach ( $metrics as list( $label, $count, $icon, $tone ) ) : ?>
					<div class="cs-admin-metric cs-admin-metric-<?php echo esc_attr( $tone ); ?>">
						<span class="cs-admin-metric-icon dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
						<div>
							<dt><?php echo esc_html( $label ); ?></dt>
							<dd><?php echo esc_html( number_format_i18n( $count ) ); ?></dd>
						</div>
					</div>
				<?php endforeach; ?>
			</dl>

			<div class="cs-admin-grid">
				<?php self::render_catalog( $catalog, $editing, $catalog_url ); ?>
				<div class="cs-admin-sidebar">
					<?php self::render_editor( $editing, $catalog_url ); ?>
					<?php self::render_import(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/** Show the filtered inventory page and its search form. */
	private static function render_catalog( array $catalog, ?array $editing, string $catalog_url ): void {
		$clear_url = $editing ? add_query_arg( 'product_id', $editing['id'], self::page_url() ) : self::page_url();
		$filtered  = '' !== $catalog['search'] || '' !== $catalog['status'];
		?>
		<section class="cs-admin-card cs-admin-catalog" aria-labelledby="cs-catalog-heading">
			<div class="cs-admin-card-header">
				<h2 id="cs-catalog-heading"><?php esc_html_e( 'Catalog', 'credit-shop' ); ?></h2>
				<form class="cs-admin-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>">
					<?php if ( $editing ) : ?>
						<input type="hidden" name="product_id" value="<?php echo esc_attr( $editing['id'] ); ?>">
					<?php endif; ?>
					<label class="cs-admin-search">
						<span class="screen-reader-text"><?php esc_html_e( 'Search by product name or SKU', 'credit-shop' ); ?></span>
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<input type="search" name="cs_search" value="<?php echo esc_attr( $catalog['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search name or SKU', 'credit-shop' ); ?>">
					</label>
					<label>
						<span class="screen-reader-text"><?php esc_html_e( 'Filter by product status', 'credit-shop' ); ?></span>
						<select name="cs_status">
							<option value=""><?php esc_html_e( 'All statuses', 'credit-shop' ); ?></option>
							<option value="visible" <?php selected( $catalog['status'], 'visible' ); ?>><?php esc_html_e( 'In stock', 'credit-shop' ); ?></option>
							<option value="sold-out" <?php selected( $catalog['status'], 'sold-out' ); ?>><?php esc_html_e( 'Out of stock', 'credit-shop' ); ?></option>
							<option value="hidden" <?php selected( $catalog['status'], 'hidden' ); ?>><?php esc_html_e( 'Hidden', 'credit-shop' ); ?></option>
						</select>
					</label>
					<button class="cs-admin-button cs-admin-secondary" type="submit"><?php esc_html_e( 'Apply', 'credit-shop' ); ?></button>
					<?php if ( $filtered ) : ?>
						<a class="cs-admin-clear" href="<?php echo esc_url( $clear_url ); ?>"><?php esc_html_e( 'Clear', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</form>
			</div>
			<?php if ( ! $catalog['products'] ) : ?>
				<div class="cs-admin-empty">
					<?php if ( $filtered ) : ?>
						<p><?php esc_html_e( 'No products match your filters.', 'credit-shop' ); ?></p>
						<a href="<?php echo esc_url( $clear_url ); ?>"><?php esc_html_e( 'Clear filters', 'credit-shop' ); ?></a>
					<?php else : ?>
						<p><?php esc_html_e( 'Your catalog is empty.', 'credit-shop' ); ?></p>
						<a href="#cs-product-editor"><?php esc_html_e( 'Add your first product', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<div class="cs-admin-table-scroll" tabindex="0" role="region" aria-labelledby="cs-catalog-heading">
					<table class="cs-admin-table cs-admin-product-table">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Product', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Price', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Stock', 'credit-shop' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'credit-shop' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'credit-shop' ); ?></span></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $catalog['products'] as $product ) : ?>
								<?php
								$stock     = (int) $product['stock'];
								$state     = $product['is_active'] ? ( $stock > 0 ? 'visible' : 'sold-out' ) : 'hidden';
								$edit_url  = add_query_arg( 'product_id', $product['id'], $catalog_url ) . '#cs-product-editor';
								$selected  = $editing && $product['id'] === $editing['id'];
								$image_url = esc_url( $product['image_url'] ?? '' );
								?>
								<tr<?php if ( $selected ) : ?> class="cs-admin-selected"<?php endif; ?>>
									<th scope="row">
										<div class="cs-admin-item">
											<span class="cs-admin-item-image" aria-hidden="true">
												<?php if ( $image_url ) : ?>
													<img src="<?php echo esc_url( $image_url ); ?>" alt="" loading="lazy" width="40" height="40">
												<?php else : ?>
													<span class="dashicons dashicons-products"></span>
												<?php endif; ?>
											</span>
											<div>
												<a class="cs-admin-item-name" href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $product['name'] ); ?></a>
												<span class="cs-admin-sku"><?php echo esc_html( $product['sku'] ); ?></span>
											</div>
										</div>
									</th>
									<td class="cs-admin-price"><?php echo esc_html( CS_Balance::format( (int) $product['price_cents'] ) ); ?></td>
									<td class="cs-admin-stock"><?php echo esc_html( number_format_i18n( $stock ) ); ?></td>
									<td>
										<span class="cs-admin-badge cs-admin-badge-<?php echo esc_attr( $state ); ?>">
											<?php
											if ( 'hidden' === $state ) {
												esc_html_e( 'Hidden', 'credit-shop' );
											} elseif ( 'sold-out' === $state ) {
												esc_html_e( 'Out of stock', 'credit-shop' );
											} else {
												esc_html_e( 'Visible', 'credit-shop' );
											}
											?>
										</span>
									</td>
									<td class="cs-admin-edit">
										<a href="<?php echo esc_url( $edit_url ); ?>" aria-label="<?php
											/* translators: %s: product name. */
											echo esc_attr( sprintf( __( 'Edit %s', 'credit-shop' ), $product['name'] ) );
										?>"><?php esc_html_e( 'Edit', 'credit-shop' ); ?></a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php CS_Admin_List::render_pagination( $catalog['pagination'], $editing ? add_query_arg( 'product_id', $editing['id'], $catalog_url ) : $catalog_url ); ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Render the existing product save form. */
	private static function render_editor( ?array $editing, string $catalog_url ): void {
		?>
		<section class="cs-admin-card" id="cs-product-editor" data-cs-editor aria-labelledby="cs-editor-heading">
			<div class="cs-admin-card-header">
				<div>
					<h2 id="cs-editor-heading"><?php echo $editing ? esc_html__( 'Edit product', 'credit-shop' ) : esc_html__( 'Add product', 'credit-shop' ); ?></h2>
					<?php if ( $editing ) : ?>
						<p><?php echo esc_html( $editing['name'] ); ?></p>
					<?php endif; ?>
				</div>
			</div>
			<form class="cs-admin-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cs_save_product">
				<input type="hidden" name="product_id" value="<?php echo esc_attr( $editing['id'] ?? 0 ); ?>">
				<input type="hidden" name="revision" value="<?php echo esc_attr( $editing['revision'] ?? 0 ); ?>">
				<?php wp_nonce_field( 'cs_save_product', 'cs_nonce' ); ?>
				<div class="cs-admin-fields">
					<label><?php esc_html_e( 'Product name', 'credit-shop' ); ?>
						<input name="name" value="<?php echo esc_attr( $editing['name'] ?? '' ); ?>" maxlength="191" required>
					</label>
					<label><?php esc_html_e( 'SKU', 'credit-shop' ); ?>
						<input name="sku" value="<?php echo esc_attr( $editing['sku'] ?? '' ); ?>" minlength="2" maxlength="40" required>
					</label>
					<div class="cs-admin-field-pair">
						<label><?php esc_html_e( 'Price (USD)', 'credit-shop' ); ?>
							<input name="price" inputmode="decimal" value="<?php echo esc_attr( $editing ? str_replace( array( '$', ',' ), '', CS_Balance::format( (int) $editing['price_cents'] ) ) : '' ); ?>" required>
						</label>
						<label><?php esc_html_e( 'Stock', 'credit-shop' ); ?>
							<input type="number" name="stock" value="<?php echo esc_attr( $editing['stock'] ?? 0 ); ?>" min="0" max="<?php echo esc_attr( self::MAX_STOCK ); ?>" step="1" required>
						</label>
					</div>
					<label><?php esc_html_e( 'Description', 'credit-shop' ); ?>
						<textarea name="description" rows="3"><?php echo esc_textarea( $editing['description'] ?? '' ); ?></textarea>
					</label>
					<label><?php esc_html_e( 'Image URL', 'credit-shop' ); ?>
						<input type="url" name="image_url" value="<?php echo esc_attr( $editing['image_url'] ?? '' ); ?>" maxlength="255">
					</label>
					<label class="cs-admin-visibility"><input type="checkbox" name="active" value="1" <?php checked( $editing['is_active'] ?? 1, 1 ); ?>> <?php esc_html_e( 'Visible in storefront', 'credit-shop' ); ?></label>
				</div>
				<div class="cs-admin-form-footer">
					<button class="cs-admin-button cs-admin-primary" type="submit"><?php esc_html_e( 'Save product', 'credit-shop' ); ?></button>
					<?php if ( $editing ) : ?>
						<a href="<?php echo esc_url( $catalog_url ); ?>"><?php esc_html_e( 'Cancel', 'credit-shop' ); ?></a>
					<?php endif; ?>
				</div>
			</form>
		</section>
		<?php
	}

	/** Render the CSV uploader and its accepted format. */
	private static function render_import(): void {
		?>
		<section class="cs-admin-card" id="cs-product-import" aria-labelledby="cs-import-heading">
			<div class="cs-admin-card-header">
				<h2 id="cs-import-heading"><?php esc_html_e( 'Import products', 'credit-shop' ); ?></h2>
			</div>
			<form class="cs-admin-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cs_import_products">
				<?php wp_nonce_field( 'cs_import_products', 'cs_nonce' ); ?>
				<div class="cs-admin-fields">
					<label class="cs-admin-file">
						<span><?php esc_html_e( 'CSV file', 'credit-shop' ); ?></span>
						<input type="file" name="products_csv" accept=".csv,text/csv" aria-describedby="cs-csv-format" required>
					</label>
					<p class="cs-admin-help" id="cs-csv-format"><?php esc_html_e( 'Up to 1 MB. Include SKU, Name, Description, Regular price, and Stock. Enter prices without currency symbols.', 'credit-shop' ); ?></p>
				</div>
				<div class="cs-admin-form-footer">
					<button class="cs-admin-button cs-admin-secondary" type="submit"><?php esc_html_e( 'Import CSV', 'credit-shop' ); ?></button>
				</div>
			</form>
		</section>
		<?php
	}

	public static function handle_post(): void {
		CS_Notices::redirect( self::save_product(), self::page_url() );
	}

	public static function handle_import(): void {
		CS_Notices::redirect( self::import_upload(), self::page_url() );
	}

	/** Check authentication, the form nonce, and the catalog capability. */
	private static function verify_admin_post( string $action ) {
		$verified = CS_Notices::verify_post( $action );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		return current_user_can( 'manage_options' ) ? true : new WP_Error( 'cs_permission_denied', __( 'You cannot manage Credit Shop products.', 'credit-shop' ) );
	}

	/** Validate administrator input and reject stale catalog edits. */
	private static function save_product() {
		global $wpdb;

		$verified = self::verify_admin_post( 'cs_save_product' );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$data = self::validate_product(
			CS_Notices::post_field( 'sku' ),
			CS_Notices::post_field( 'name' ),
			CS_Notices::post_field( 'description' ),
			CS_Notices::post_field( 'price' ),
			CS_Notices::post_field( 'stock' )
		);

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$nonnegative = array( 'options' => array( 'min_range' => 0 ) );
		$product_id  = filter_var( CS_Notices::post_field( 'product_id' ), FILTER_VALIDATE_INT, $nonnegative );
		$revision    = filter_var( CS_Notices::post_field( 'revision' ), FILTER_VALIDATE_INT, $nonnegative );
		$image       = trim( CS_Notices::post_field( 'image_url' ) );
		$image_url   = esc_url_raw( $image, array( 'http', 'https' ) );

		if ( false === $product_id || false === $revision || ( '' !== $image && ( '' === $image_url || strlen( $image_url ) > 255 ) ) ) {
			return new WP_Error( 'cs_invalid_product', __( 'Reload the product form and enter a valid image URL if supplied.', 'credit-shop' ) );
		}

		$table       = CS_Database::table( 'products' );
		$now         = current_time( 'mysql', true );
		$active      = (int) ( '1' === CS_Notices::post_field( 'active' ) );
		$previous    = $product_id ? self::find( $product_id, false ) : null;
		$suppression = $wpdb->suppress_errors();

		try {
			if ( 0 === $product_id ) {
				$saved = $wpdb->insert(
					$table,
					$data + array(
						'image_url'  => '' === $image_url ? null : $image_url,
						'is_active'  => $active,
						'created_at' => $now,
						'updated_at' => $now,
					),
					array( '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
				);
			} else {
				$saved = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET sku = %s, name = %s, description = %s, price_cents = %d, stock = %d, image_url = NULLIF(%s, ''),
						is_active = %d, updated_at = %s, revision = revision + 1 WHERE id = %d AND revision = %d",
						$table, $data['sku'], $data['name'], $data['description'], $data['price_cents'], $data['stock'], $image_url, $active, $now, $product_id, $revision
					)
				);
			}
		} finally {
			$wpdb->suppress_errors( $suppression );
		}

		if ( 0 === $saved ) {
			return new WP_Error( 'cs_stale_product', __( 'This product changed while you were editing it. Reload and review its current stock.', 'credit-shop' ) );
		}

		if ( false === $saved ) {
			return new WP_Error( 'cs_product_save_failed', __( 'Could not save the product. Check that its SKU is unique and try again.', 'credit-shop' ) );
		}

		if ( $previous && ( (int) $previous['stock'] !== $data['stock'] || (int) $previous['price_cents'] !== $data['price_cents'] ) ) {
			return sprintf(
				/* translators: 1: previous stock, 2: new stock, 3: previous price, 4: new price. */
				__( 'Product saved. Stock: %1$d to %2$d. Price: %3$s to %4$s.', 'credit-shop' ),
				$previous['stock'],
				$data['stock'],
				CS_Balance::format( (int) $previous['price_cents'] ),
				CS_Balance::format( $data['price_cents'] )
			);
		}

		return __( 'Product saved.', 'credit-shop' );
	}

	/** Apply the same catalog rules to both form values and CSV cells. */
	private static function validate_product( string $sku, string $name, string $description, string $price, string $stock ) {
		$name        = sanitize_text_field( $name );
		$description = sanitize_textarea_field( $description );
		$price_cents = CS_Balance::parse( $price );
		$units       = ltrim( $stock, '0' );

		if ( ! preg_match( '/\A[A-Za-z0-9_-]{2,40}\z/', $sku ) || ! preg_match( '/\A.{1,191}\z/us', $name )
			|| strlen( $description ) > 65535 || null === $price_cents || $price_cents <= 0
			|| ! preg_match( '/\A[0-9]+\z/', $stock ) || strlen( $units ) > 6 || (int) $units > self::MAX_STOCK ) {
			return new WP_Error( 'cs_invalid_product', __( 'Enter a name, a SKU of 2 to 40 letters, digits, hyphens or underscores, a positive dollar price with up to two decimal places, and whole stock from 0 to 100000.', 'credit-shop' ) );
		}

		return array(
			'sku'         => $sku,
			'name'        => $name,
			'description' => $description,
			'price_cents' => $price_cents,
			'stock'       => (int) $units,
		);
	}

	/** Accept only a bounded HTTP upload after authorization. */
	private static function import_upload() {
		$verified = self::verify_admin_post( 'cs_import_products' );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$file = $_FILES['products_csv'] ?? null;

		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'cs_invalid_csv_upload', __( 'Upload a CSV file no larger than 1 MB.', 'credit-shop' ) );
		}

		$csv = file_get_contents( $file['tmp_name'], false, null, 0, self::MAX_CSV_BYTES + 1 );

		if ( false === $csv || strlen( $csv ) > self::MAX_CSV_BYTES ) {
			return new WP_Error( 'cs_invalid_csv_upload', __( 'Upload a CSV file no larger than 1 MB.', 'credit-shop' ) );
		}

		return self::import_csv( $csv );
	}

	/** Parse CSV records and report their starting physical line numbers. */
	private static function import_csv( string $csv ) {
		global $wpdb;

		// Strip the UTF-8 BOM before parsing so a quoted first heading is recognized.
		if ( 0 === strncmp( $csv, "\xEF\xBB\xBF", 3 ) ) {
			$csv = substr( $csv, 3 );
		}

		$stream = fopen( 'php://memory', 'w+b' );
		fwrite( $stream, $csv );
		rewind( $stream );

		try {
			$header  = fgetcsv( $stream, 0, ',', '"', '' );
			$columns = array( 'sku', 'name', 'description', 'regular price', 'stock' );

			if ( false === $header ) {
				return new WP_Error( 'cs_invalid_csv_header', __( 'The CSV needs a header row.', 'credit-shop' ) );
			}

			$headers = array_map(
				static function ( $value ) {
					return strtolower( trim( (string) $value ) );
				},
				$header
			);
			$indexes = array();

			foreach ( $columns as $column ) {
				$positions = array_keys( $headers, $column, true );

				if ( 1 !== count( $positions ) ) {
					return new WP_Error( 'cs_invalid_csv_header', __( 'Include each required CSV column exactly once: SKU, Name, Description, Regular price, Stock.', 'credit-shop' ) );
				}

				$indexes[] = $positions[0];
			}

			$counts      = array( 0, 0 );
			$skipped     = array();
			$offset      = ftell( $stream );
			$line        = 1 + substr_count( $csv, "\n", 0, $offset );
			$table       = CS_Database::table( 'products' );
			$now         = current_time( 'mysql', true );
			$suppression = $wpdb->suppress_errors();

			try {
				while ( false !== ( $row = fgetcsv( $stream, 0, ',', '"', '' ) ) ) {
					$row_line = $line;
					$next     = ftell( $stream );
					$line    += substr_count( $csv, "\n", $offset, $next - $offset );
					$offset   = $next;

					if ( array( null ) === $row ) {
						continue;
					}

					if ( count( $headers ) !== count( $row ) ) {
						$skipped[] = $row_line;
						continue;
					}

					list( $sku, $name, $description, $price, $stock ) = array_map(
						static function ( $index ) use ( $row ) {
							return (string) $row[ $index ];
						},
						$indexes
					);
					$data = self::validate_product( trim( $sku ), $name, $description, trim( $price ), trim( $stock ) );

					if ( is_wp_error( $data ) ) {
						$skipped[] = $row_line;
						continue;
					}

					$saved = $wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (sku, name, description, price_cents, stock, created_at, updated_at)
							VALUES (%s, %s, %s, %d, %d, %s, %s)
							ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
							price_cents = VALUES(price_cents), stock = VALUES(stock), updated_at = VALUES(updated_at), revision = revision + 1',
							$table, $data['sku'], $data['name'], $data['description'], $data['price_cents'], $data['stock'], $now, $now
						)
					);

					if ( 1 === $saved || 2 === $saved ) {
						++$counts[ $saved - 1 ];
					} else {
						$skipped[] = $row_line;
					}
				}
			} finally {
				$wpdb->suppress_errors( $suppression );
			}
		} finally {
			fclose( $stream );
		}

		$message = sprintf(
			/* translators: 1: products created, 2: products updated, 3: rows skipped. */
			__( 'CSV import: %1$d created, %2$d updated, %3$d skipped.', 'credit-shop' ),
			$counts[0],
			$counts[1],
			count( $skipped )
		);

		if ( $skipped ) {
			$message .= ' ' . sprintf(
				/* translators: %s: line numbers of skipped CSV rows. */
				__( 'Skipped lines: %s.', 'credit-shop' ),
				implode( ', ', $skipped )
			);
		}

		return $message;
	}
}
