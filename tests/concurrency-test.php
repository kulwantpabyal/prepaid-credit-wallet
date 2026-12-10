<?php
/**
 * Race two seven-unit purchases and two submissions of one request token.
 *
 * Run from a shell: php tests/concurrency-test.php [path-to-wp-load.php]
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

final class CS_Test_Redirect extends RuntimeException {}

final class CS_Concurrency_Test {
	/** Submit through the plugin's registered WordPress handler and capture the notice. */
	private static function submit_purchase( array $request ): string {
		wp_set_current_user( $request['customer_id'] );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-admin/admin-post.php';
		$_POST = $_REQUEST         = array(
			'action'        => 'cs_purchase',
			'product_id'    => (string) $request['product_id'],
			'quantity'      => (string) $request['quantity'],
			'request_token' => $request['token'],
			'cs_nonce'      => wp_create_nonce( 'cs_purchase' ),
		);

		$capture_redirect = static function ( $url, $status ) {
			throw new CS_Test_Redirect( $url, $status );
		};
		add_filter( 'wp_redirect', $capture_redirect, 10, 2 );

		try {
			do_action( 'admin_post_cs_purchase' );
		} catch ( CS_Test_Redirect $redirect ) {
			$query = wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY );
			parse_str( (string) $query, $_GET );
			$notice = CS_Notices::render();

			if ( 303 === $redirect->getCode() && '' !== $notice ) {
				return $notice;
			}
		} finally {
			remove_filter( 'wp_redirect', $capture_redirect, 10 );
		}

		throw new RuntimeException( 'Checkout did not redirect with a notice.' );
	}

	/** Read the persisted outcome for a test request. */
	private static function purchase_result( string $token ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT status, result_json FROM %i WHERE request_token = %s', CS_Database::table( 'requests' ), $token ),
			ARRAY_A
		);

		if ( ! $row ) {
			throw new RuntimeException( 'Checkout did not save its result.' );
		}

		return array( 'status' => $row['status'], 'result' => json_decode( $row['result_json'], true ) );
	}

	/** Start separate WordPress processes and release them together. */
	private static function parallel_submit( array $requests, string $bootstrap ): array {
		$jobs     = array();
		$notices  = array();

		try {
			foreach ( $requests as $request ) {
				$process = proc_open(
					array( PHP_BINARY, __FILE__, $bootstrap, '--worker' ),
					array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ),
					$pipes
				);

				if ( ! is_resource( $process ) ) {
					throw new RuntimeException( 'Could not start a checkout worker.' );
				}

				$jobs[] = array( 'process' => $process, 'pipes' => $pipes );
				fwrite( $pipes[0], wp_json_encode( $request ) . "\n" );
			}

			foreach ( $jobs as $job ) {
				if ( "ready\n" !== str_replace( "\r", '', (string) fgets( $job['pipes'][1] ) ) ) {
					throw new RuntimeException( 'A checkout worker failed to initialize.' );
				}
			}

			foreach ( $jobs as $job ) {
				fwrite( $job['pipes'][0], "go\n" );
				fclose( $job['pipes'][0] );
			}

			foreach ( $jobs as $job ) {
				$notice = stream_get_contents( $job['pipes'][1] );
				$errors = stream_get_contents( $job['pipes'][2] );
				fclose( $job['pipes'][1] );
				fclose( $job['pipes'][2] );

				if ( 0 !== proc_close( $job['process'] ) || '' === trim( $notice ) ) {
					throw new RuntimeException( 'Checkout worker failed. ' . trim( $errors ) );
				}

				$notices[] = $notice;
			}
		} finally {
			foreach ( $jobs as $job ) {
				if ( is_resource( $job['process'] ) ) {
					proc_terminate( $job['process'] );

					foreach ( $job['pipes'] as $pipe ) {
						if ( is_resource( $pipe ) ) {
							fclose( $pipe );
						}
					}

					proc_close( $job['process'] );
				}
			}
		}

		return $notices;
	}

	/** Run both races against the seeded Wireless Mouse on a test site. */
	private static function race_purchases( string $bootstrap ): void {
		global $wpdb;

		$product_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE sku = %s', CS_Database::table( 'products' ), 'SHOP-001' )
		);
		$product    = CS_Products::get( $product_id );

		if ( ! $product || 10 !== (int) $product['stock'] || 2500 !== (int) $product['price_cents'] ) {
			throw new RuntimeException( 'Run on a test site with the active SHOP-001 seed at $25.00 and stock of 10.' );
		}

		$users    = array();
		$requests = array();
		$suffix   = substr( wp_generate_uuid4(), 0, 8 );

		try {
			foreach ( array( 1, 2 ) as $buyer ) {
				$user = wp_insert_user(
					array(
						'user_login' => "cs-race-{$suffix}-{$buyer}",
						'user_pass'  => wp_generate_password( 24 ),
						'role'       => get_role( 'customer' ) ? 'customer' : 'subscriber',
					)
				);

				if ( is_wp_error( $user ) ) {
					throw new RuntimeException( $user->get_error_message() );
				}

				$users[]  = $user;
				$credited = CS_Ledger::credit( $user, 50000, 'credit_add', 'concurrency-test' );

				if ( is_wp_error( $credited ) ) {
					throw new RuntimeException( $credited->get_error_message() );
				}

				$requests[] = array(
					'customer_id' => $user,
					'product_id'  => $product_id,
					'quantity'    => 7,
					'token'       => wp_generate_uuid4(),
				);
			}

			$notices = self::parallel_submit( $requests, $bootstrap );
			$results = array_map( array( self::class, 'purchase_result' ), array_column( $requests, 'token' ) );
			$records = array_column( $results, 'status' );
			$wins    = count( array_keys( $records, 'completed', true ) );
			$stock   = (int) CS_Products::get( $product_id )['stock'];
			$wallets = array_map( array( 'CS_Balance', 'get' ), $users );
			$totals  = array_column( $wallets, 'balance_cents' );

			printf( "SHOP-001 stock race\nSuccessful purchases: %d of 2\nFinal stock: %d\nFinal balances: %s and %s\n", $wins, $stock, CS_Balance::format( $totals[0] ), CS_Balance::format( $totals[1] ) );

			if ( 1 !== $wins || 3 !== $stock || ! in_array( 'failed', $records, true ) ) {
				throw new RuntimeException( 'Expected one seven-unit purchase and three units remaining.' );
			}

			foreach ( $results as $index => $record ) {
				$result = $record['result'];
				$won    = 'completed' === $record['status'];

				if ( ( $won ? 32500 : 50000 ) !== $totals[ $index ] || ( $won ? 10 : 0 ) !== $wallets[ $index ]['points']
					|| ( ! $won && 'cs_insufficient_stock' !== ( $result['code'] ?? '' ) )
					|| false === strpos( $notices[ $index ], esc_html( $result['message'] ) ) ) {
					throw new RuntimeException( 'The race did not produce one charge and one out-of-stock notice.' );
				}
			}

			$winner = $users[ array_search( 'completed', $records, true ) ];
			$repeat = array(
				'customer_id' => $winner,
				'product_id'  => $product_id,
				'quantity'    => 2,
				'token'       => wp_generate_uuid4(),
			);
			$requests[] = $repeat;
			self::race_duplicate_token( $repeat, $bootstrap );
		} finally {
			self::cleanup( $product, $requests, $users );
		}
	}

	/** Send the same purchase token twice in parallel and count actual charges. */
	private static function race_duplicate_token( array $request, string $bootstrap ): void {
		global $wpdb;

		$before  = CS_Balance::get( $request['customer_id'] );
		$notices = self::parallel_submit( array( $request, $request ), $bootstrap );
		$record  = self::purchase_result( $request['token'] );
		$wallet  = CS_Balance::get( $request['customer_id'] );
		$stock   = (int) CS_Products::get( $request['product_id'] )['stock'];
		$charges = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT amount_cents FROM %i WHERE customer_id = %d AND type = %s AND reference = %s',
				CS_Database::table( 'transactions' ), $request['customer_id'], 'purchase', $request['token']
			)
		);
		$purchases = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE request_token = %s', CS_Database::table( 'purchases' ), $request['token'] )
		);

		printf( "\nDuplicate token race\nCharges recorded: %d of 2 requests\nFinal stock: %d\nFinal balance: %s\n", count( $charges ), $stock, CS_Balance::format( $wallet['balance_cents'] ) );

		if ( 'completed' !== $record['status'] || 1 !== $purchases || array( -5000 ) !== array_map( 'intval', $charges )
			|| 1 !== $stock || $before['balance_cents'] - 5000 !== $wallet['balance_cents'] || $before['points'] + 10 !== $wallet['points']
			|| 2 !== substr_count( implode( $notices ), esc_html( $record['result']['message'] ) )
			|| 1 !== substr_count( implode( $notices ), esc_html__( 'This request has already been processed.', 'credit-shop' ) ) ) {
			throw new RuntimeException( 'Replaying one token must return the same result with exactly one charge.' );
		}
	}

	/** Remove test records and restore stock if no unrelated edits intervened. */
	private static function cleanup( array $product, array $requests, array $users ): void {
		global $wpdb;

		$units   = 0;
		$changes = 0;

		foreach ( $requests as $request ) {
			$quantity = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT quantity FROM %i WHERE request_token = %s', CS_Database::table( 'purchases' ), $request['token'] )
			);

			if ( $quantity > 0 ) {
				$units += $quantity;
				++$changes;
			}

			$wpdb->delete( CS_Database::table( 'purchases' ), array( 'request_token' => $request['token'] ), array( '%s' ) );
			$wpdb->delete( CS_Database::table( 'requests' ), array( 'request_token' => $request['token'] ), array( '%s' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';

		foreach ( $users as $user ) {
			$wpdb->delete( CS_Database::table( 'transactions' ), array( 'customer_id' => $user ), array( '%d' ) );
			$wpdb->delete( CS_Database::table( 'balances' ), array( 'customer_id' => $user ), array( '%d' ) );
			wp_delete_user( $user );
		}

		if ( $changes && 1 !== $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET stock = %d, updated_at = %s, revision = revision + 1 WHERE id = %d AND stock = %d AND revision = %d',
				CS_Database::table( 'products' ),
				$product['stock'],
				current_time( 'mysql', true ),
				$product['id'],
				(int) $product['stock'] - $units,
				(int) $product['revision'] + $changes
			)
		) ) {
			throw new RuntimeException( 'SHOP-001 changed during the test. Its stock was left as-is.' );
		}
	}

	public static function run( array $argv ): void {
		try {
			$bootstrap = realpath( $argv[1] ?? dirname( __DIR__, 4 ) . '/wp-load.php' );

			if ( ! $bootstrap || ! is_readable( $bootstrap ) ) {
				throw new RuntimeException( 'Pass the path to wp-load.php for the test WordPress installation.' );
			}

			require_once $bootstrap;

			if ( ! has_action( 'admin_post_cs_purchase' ) ) {
				throw new RuntimeException( 'Activate Credit Shop on the test site before running this test.' );
			}

			if ( '--worker' === ( $argv[2] ?? '' ) ) {
				$request = json_decode( (string) fgets( STDIN ), true );
				fwrite( STDOUT, "ready\n" );
				fflush( STDOUT );
				if ( 'go' !== trim( (string) fgets( STDIN ) ) ) {
					throw new RuntimeException( 'The checkout worker did not receive a start signal.' );
				}
				fwrite( STDOUT, self::submit_purchase( $request ) );
			} else {
				self::race_purchases( $bootstrap );
			}
		} catch ( Throwable $error ) {
			fwrite( STDERR, $error->getMessage() . "\n" );
			exit( 1 );
		}
	}
}

CS_Concurrency_Test::run( $argv );
