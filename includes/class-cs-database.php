<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Install tables and coordinate atomic wallet writes. */
final class CS_Database {
	const SCHEMA_VERSION = '3.2.0';
	const SCHEMA_OPTION  = 'cs_db_version';
	private static $in_transaction = false;

	/**
	 * Resolve a table name such as balances or cs_balances for the current site.
	 */
	public static function table( $name ) {
		global $wpdb;

		return $wpdb->prefix . ( 0 === strpos( $name, 'cs_' ) ? $name : 'cs_' . $name );
	}

	/** Upgrade active installations before registering handlers that use the schema. */
	public static function maybe_upgrade( bool $seed_existing = false ) {
		global $wpdb;

		if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) ) {
			return $seed_existing ? self::seed() : true;
		}

		$lock = 'cs-schema-' . md5( DB_NAME . ':' . $wpdb->prefix );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new WP_Error( 'cs_schema_locked', __( 'Credit Shop is updating its database. Please try again.', 'credit-shop' ) );
		}

		try {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( self::SCHEMA_OPTION, 'options' );

			if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) ) {
				return $seed_existing ? self::seed() : true;
			}

			return self::install();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Run a write or join the transaction owned by the calling module. */
	public static function transaction( callable $write ) {
		global $wpdb;

		if ( self::$in_transaction ) {
			return $write();
		}

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::write_error();
		}

		self::$in_transaction = true;
		$committed            = false;

		try {
			$result = $write();

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( false === $result ) {
				return self::write_error();
			}

			$committed = false !== $wpdb->query( 'COMMIT' );

			return $committed ? $result : self::write_error();
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
			}

			self::$in_transaction = false;
		}
	}

	/** Return the common message for a failed database write. */
	public static function write_error(): WP_Error {
		return new WP_Error( 'cs_write_failed', __( 'Credit Shop could not save the change. Please try again.', 'credit-shop' ) );
	}

	/** Check the engines of the tables used by a transaction. */
	public static function uses_innodb( array $tables ): bool {
		global $wpdb;

		foreach ( $tables as $table ) {
			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$table
				)
			);

			if ( 'InnoDB' !== $engine ) {
				return false;
			}
		}

		return true;
	}

	/** Validate and claim a UUID before changing the wallet or stock. */
	public static function claim_request( string $token, int $customer_id ) {
		global $wpdb;

		if ( 36 !== strlen( $token ) || ! wp_is_uuid( $token, 4 ) ) {
			return new WP_Error( 'cs_invalid_request_token', __( 'The request token is invalid. Reload the page and try again.', 'credit-shop' ) );
		}

		$table       = self::table( 'requests' );
		$suppression = $wpdb->suppress_errors();

		try {
			$claimed = $wpdb->insert(
				$table,
				array(
					'request_token' => $token,
					'customer_id'   => $customer_id,
					'status'        => 'pending',
					'created_at'    => current_time( 'mysql', true ),
				),
				array( '%s', '%d', '%s', '%s' )
			);
		} finally {
			$wpdb->suppress_errors( $suppression );
		}

		if ( 1 === $claimed ) {
			return true;
		}

		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE request_token = %s', $table, $token ) ) ) {
			return new WP_Error( 'cs_request_processed', __( 'This request has already been processed.', 'credit-shop' ) );
		}

		return self::write_error();
	}

	/** Store the final status and the result available to subsequent submissions. */
	public static function complete_request( string $token, array $result, string $status = 'completed' ) {
		global $wpdb;

		$json = wp_json_encode( $result );

		if ( false === $json ) {
			return self::write_error();
		}

		$saved = $wpdb->update(
			self::table( 'requests' ),
			array(
				'status'      => $status,
				'result_json' => $json,
			),
			array(
				'request_token' => $token,
				'status'        => 'pending',
			),
			array( '%s', '%s' ),
			array( '%s', '%s' )
		);

		return 1 === $saved ? true : self::write_error();
	}

	private static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$previous_version = get_option( self::SCHEMA_OPTION );
		$balances     = self::table( 'balances' );
		$transactions = self::table( 'transactions' );
		$requests     = self::table( 'requests' );
		$products     = self::table( 'products' );
		$purchases    = self::table( 'purchases' );
		$collation    = $wpdb->get_charset_collate();

		$migration = self::prepare_existing_tables( $products, $purchases, $transactions );

		if ( is_wp_error( $migration ) ) {
			return $migration;
		}

		$schema = array(
			$balances => "CREATE TABLE %i (
				customer_id bigint unsigned NOT NULL,
				balance_cents bigint unsigned NOT NULL DEFAULT 0,
				points int unsigned NOT NULL DEFAULT 0,
				lifetime_spent_cents bigint unsigned NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (customer_id)
			) ENGINE=InnoDB {$collation};",
			$transactions => "CREATE TABLE %i (
				id bigint NOT NULL AUTO_INCREMENT,
				customer_id bigint unsigned NOT NULL,
				type varchar(20) NOT NULL,
				amount_cents bigint NOT NULL,
				balance_after_cents bigint unsigned NOT NULL,
				reference varchar(191) NOT NULL DEFAULT '',
				note text NULL,
				actor_id bigint unsigned NULL,
				adjustment_id bigint unsigned NULL,
				adjustment_amount_cents bigint NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY adjustment_revision (adjustment_id,id),
				KEY customer_created_at (customer_id,created_at)
			) ENGINE=InnoDB {$collation};",
			$requests => "CREATE TABLE %i (
				request_token char(36) NOT NULL,
				customer_id bigint unsigned NOT NULL,
				status varchar(20) NOT NULL,
				result_json text NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (request_token)
			) ENGINE=InnoDB {$collation};",
			$products => "CREATE TABLE %i (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				sku varchar(40) NOT NULL,
				name varchar(191) NOT NULL,
				description text NULL,
				price_cents bigint unsigned NOT NULL,
				stock int unsigned NOT NULL DEFAULT 0,
				image_url varchar(255) NULL,
				is_active tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				revision bigint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY sku (sku),
				KEY active_id (is_active,id)
			) ENGINE=InnoDB {$collation};",
			$purchases => "CREATE TABLE %i (
				id bigint NOT NULL AUTO_INCREMENT,
				request_token char(36) NOT NULL,
				customer_id bigint unsigned NOT NULL,
				product_id bigint unsigned NOT NULL,
				product_sku varchar(64) NOT NULL,
				product_name varchar(191) NOT NULL,
				quantity int unsigned NOT NULL,
				unit_price_cents bigint unsigned NOT NULL,
				total_cents bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY request_token (request_token),
				KEY customer_created_at (customer_id,created_at)
			) ENGINE=InnoDB {$collation};",
		);

		foreach ( $schema as $table => $sql ) {
			dbDelta( $wpdb->prepare( $sql, $table ) );

			if ( $wpdb->last_error ) {
				return new WP_Error( 'cs_schema_failed', sprintf( 'Could not set up the %s table.', $table ) );
			}

			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$table
				)
			);

			// dbDelta does not change the storage engine of an existing table.
			if ( ! $engine || ( 'InnoDB' !== $engine && false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $table ) ) ) ) {
				return new WP_Error( 'cs_storage_engine_failed', sprintf( 'Could not set up the %s table with InnoDB.', $table ) );
			}
		}

		$amount_type = self::column_type( $transactions, 'amount_cents' );

		if ( ! preg_match( '/^bigint(?:\(\d+\))?$/i', (string) $amount_type ) ) {
			return self::write_error();
		}

		if ( self::column_type( $transactions, 'is_debit' ) && false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN is_debit', $transactions ) ) ) {
			return self::write_error();
		}

		if ( $previous_version && version_compare( $previous_version, '3.2.0', '<' ) ) {
			$points_migrated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET points = LEAST(4294967295, (lifetime_spent_cents DIV 10000) * 10)',
					$balances
				)
			);

			if ( false === $points_migrated ) {
				return new WP_Error( 'cs_rewards_migration_failed', __( 'Could not update existing reward points to the current earning rate.', 'credit-shop' ) );
			}
		}

		$result = self::seed();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION ) && self::SCHEMA_VERSION !== get_option( self::SCHEMA_OPTION ) ) {
			return new WP_Error( 'cs_schema_version_failed', 'Could not save the Credit Shop database schema version.' );
		}

		return true;
	}

	/** Prepare older schemas for changes dbDelta cannot make on its own. */
	private static function prepare_existing_tables( string $products, string $purchases, string $transactions ) {
		global $wpdb;

		if ( self::column_type( $products, 'id' ) ) {
			$oversized = $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE CHAR_LENGTH(sku) > 40 OR CHAR_LENGTH(image_url) > 255 OR stock > 4294967295 LIMIT 1', $products )
			);

			if ( $wpdb->last_error ) {
				return self::write_error();
			}

			if ( null !== $oversized ) {
				return new WP_Error( 'cs_product_schema_limit', __( 'Before upgrading Credit Shop, reduce existing SKUs to 40 characters, image URLs to 255 characters, and stock quantities to at most 4,294,967,295.', 'credit-shop' ) );
			}

			if ( self::column_type( $products, 'active' ) && ! self::column_type( $products, 'is_active' )
				&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE COLUMN active is_active tinyint(1) NOT NULL DEFAULT 1', $products ) ) ) {
				return self::write_error();
			}
		}

		if ( self::column_type( $purchases, 'request_token' ) && ! self::column_type( $purchases, 'id' )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP PRIMARY KEY, ADD COLUMN id bigint NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (id), ADD UNIQUE KEY request_token (request_token)', $purchases ) ) ) {
			return self::write_error();
		}

		return self::restore_signed_amounts( $transactions );
	}

	/** Restore debit signs from the earlier unsigned-magnitude schema. */
	private static function restore_signed_amounts( string $table ) {
		global $wpdb;

		if ( ! self::column_type( $table, 'is_debit' ) ) {
			return $wpdb->last_error ? self::write_error() : true;
		}

		$oversized = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE (is_debit = 0 AND amount_cents > 9223372036854775807) OR (is_debit <> 0 AND amount_cents > 9223372036854775808) LIMIT 1',
				$table
			)
		);

		if ( $wpdb->last_error ) {
			return self::write_error();
		}

		if ( null !== $oversized ) {
			return new WP_Error( 'cs_ledger_schema_limit', __( 'An existing ledger entry exceeds the signed BIGINT range. Its amount was preserved.', 'credit-shop' ) );
		}

		$amount_type = self::column_type( $table, 'amount_cents' );

		// A temporary decimal accommodates both the old unsigned values and signed debits.
		if ( false !== strpos( (string) $amount_type, 'unsigned' )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN amount_cents decimal(20,0) NOT NULL', $table ) ) ) {
			return self::write_error();
		}

		$migrated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET amount_cents = -amount_cents WHERE is_debit <> 0 AND amount_cents > 0', $table ) );

		return false === $migrated ? self::write_error() : true;
	}

	private static function column_type( string $table, string $column ): ?string {
		global $wpdb;

		return $wpdb->get_var(
			$wpdb->prepare( 'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, $column )
		);
	}

	/** Seed the demo wallet and insert only SKUs missing from the catalog. */
	private static function seed() {
		global $wpdb;

		$customer = self::seed_customer();

		if ( is_wp_error( $customer ) ) {
			return $customer;
		}

		$products = array(
			array( 'SHOP-001', 'Wireless Mouse', 2500, 10, 'A compact wireless mouse for everyday navigation.' ),
			array( 'SHOP-002', 'Mechanical Keyboard', 8900, 5, 'A mechanical keyboard with tactile switches for typing and gaming.' ),
			array( 'SHOP-003', 'USB-C Hub 7-in-1', 4500, 20, 'A compact hub that adds seven connections through one USB-C port.' ),
			array( 'SHOP-004', 'Noise Cancelling Headphones', 15000, 3, 'Headphones with active noise cancellation for work and travel.' ),
			array( 'SHOP-005', 'Bluetooth Speaker', 6000, 15, 'A portable Bluetooth speaker for wireless audio.' ),
			array( 'SHOP-006', 'Webcam 1080p', 4000, 8, 'A full HD webcam for video calls and streaming.' ),
			array( 'SHOP-007', 'Laptop Stand', 3500, 12, 'A raised stand that brings a laptop screen closer to eye level.' ),
			array( 'SHOP-008', 'Limited Edition Desk Mat', 3000, 1, 'A limited edition mat for a keyboard and mouse.' ),
			array( 'SHOP-009', '4K Monitor 27-inch', 32000, 4, 'A 27-inch 4K display for work and entertainment.' ),
			array( 'SHOP-010', 'Sold Out Gadget', 5000, 0, 'A compact gadget listed with zero units available.' ),
		);
		$table = self::table( 'products' );
		$now   = current_time( 'mysql', true );

		return self::transaction(
			static function () use ( $wpdb, $products, $table, $now ) {
				foreach ( $products as list( $sku, $name, $price, $stock, $description ) ) {
					$saved = $wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (sku, name, price_cents, stock, description, created_at, updated_at)
							SELECT %s, %s, %d, %d, %s, %s, %s
							WHERE NOT EXISTS (SELECT 1 FROM %i WHERE sku = %s)
							ON DUPLICATE KEY UPDATE sku = sku',
							$table, $sku, $name, $price, $stock, $description, $now, $now, $table, $sku
						)
					);

					if ( false === $saved ) {
						return new WP_Error( 'cs_seed_products_failed', __( 'Could not seed the Credit Shop demo catalog.', 'credit-shop' ) );
					}
				}

				return true;
			}
		);
	}

	/** Drop only this site's Credit Shop tables when uninstall opts in. */
	public static function delete_data(): void {
		global $wpdb;

		$success = true;

		foreach ( array( 'purchases', 'transactions', 'requests', 'products', 'balances' ) as $name ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name ) ) ) ) {
				$success = false;
			}
		}

		if ( $success ) {
			delete_option( self::SCHEMA_OPTION );
		}
	}

	private static function seed_customer() {
		global $wpdb;

		// Serialize the lookup and creation because WordPress logins lack a unique index.
		$lock = 'cs-demo-' . md5( DB_NAME . ':' . $wpdb->users );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new WP_Error( 'cs_seed_locked', 'Could not lock demo customer creation.' );
		}

		try {
			$customer_id = username_exists( 'demo_customer' );

			if ( ! $customer_id ) {
				$customer_id = wp_insert_user(
					array(
						'user_login' => 'demo_customer',
						'user_pass'  => wp_generate_password( 32, true, true ),
						'role'       => get_role( 'customer' ) ? 'customer' : 'subscriber',
					)
				);

				if ( is_wp_error( $customer_id ) ) {
					return $customer_id;
				}
			}

			return self::transaction(
				static function () use ( $wpdb, $customer_id ) {
					$table   = self::table( 'balances' );
					$now     = current_time( 'mysql', true );
					$opening = 50000;
					$saved   = $wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (customer_id, balance_cents, updated_at)
							SELECT %d, %d, %s WHERE NOT EXISTS (SELECT 1 FROM %i WHERE customer_id = %d)',
							$table, $customer_id, $opening, $now, $table, $customer_id
						)
					);

					if ( 0 === $saved ) {
						return true;
					}

					if ( 1 !== $saved ) {
						return new WP_Error( 'cs_seed_balance_failed', __( 'Could not seed the demo customer balance.', 'credit-shop' ) );
					}

					$logged = $wpdb->insert(
						self::table( 'transactions' ),
						array(
							'customer_id'         => $customer_id,
							'type'                => 'credit_add',
							'amount_cents'        => $opening,
							'balance_after_cents' => $opening,
							'reference'           => 'demo-opening-balance',
							'note'                => __( 'Opening demo balance', 'credit-shop' ),
							'created_at'          => $now,
						),
						array( '%d', '%s', '%d', '%d', '%s', '%s', '%s' )
					);

					return 1 === $logged ? true : self::write_error();
				}
			);
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
