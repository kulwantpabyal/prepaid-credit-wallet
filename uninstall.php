<?php
/**
 * Preserve Credit Shop data unless the site explicitly opts in to removal.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'CS_DELETE_DATA_ON_UNINSTALL' ) ) {
	define( 'CS_DELETE_DATA_ON_UNINSTALL', false );
}

if ( true === CS_DELETE_DATA_ON_UNINSTALL ) {
	require_once __DIR__ . '/includes/class-cs-database.php';
	CS_Database::delete_data();
}
