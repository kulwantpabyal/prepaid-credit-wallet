<?php
/**
 * Verify reward points accrue at each cumulative $100 spending threshold.
 *
 * Run from a shell: php tests/rewards-test.php [path-to-wp-load.php]
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/** Run focused reward threshold assertions against the active plugin. */
final class CS_Rewards_Test {
	public static function run( array $argv ): void {
		$bootstrap = realpath( $argv[1] ?? dirname( __DIR__, 4 ) . '/wp-load.php' );

		if ( ! $bootstrap || ! is_readable( $bootstrap ) ) {
			fwrite( STDERR, "Pass the path to wp-load.php for the test WordPress installation.\n" );
			exit( 1 );
		}

		require_once $bootstrap;

		if ( ! class_exists( 'CS_Rewards' ) ) {
			fwrite( STDERR, "Activate Credit Shop before running the rewards test.\n" );
			exit( 1 );
		}

		$cases = array(
			array( 0, 9999, 0 ),
			array( 0, 10000, 10 ),
			array( 9999, 10000, 10 ),
			array( 10000, 19999, 0 ),
			array( 10000, 20000, 10 ),
			array( 0, 25000, 20 ),
		);

		foreach ( $cases as $case ) {
			list( $previous, $current, $expected ) = $case;
			$actual = CS_Rewards::earned( $previous, $current );

			if ( $expected !== $actual ) {
				fwrite( STDERR, sprintf( "Expected %d points from %d to %d cents; received %d.\n", $expected, $previous, $current, $actual ) );
				exit( 1 );
			}
		}

		fwrite( STDOUT, "Reward threshold tests passed.\n" );
	}
}

CS_Rewards_Test::run( $argv );
