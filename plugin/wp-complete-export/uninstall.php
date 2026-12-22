<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Job.php';
\WPCompleteExport\Job::each_site(
	true,
	static function (): void {
		\WPCompleteExport\Job::cleanup( 0 );
		delete_option( 'wpce_registered' );
		delete_option( 'wpce_meta_keys' );
		// _wpce_source markers stay: they are what stops duplicates if the plugin is reinstalled.
	}
);
