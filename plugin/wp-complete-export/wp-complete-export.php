<?php
/**
 * Plugin Name:       WP Complete Export
 * Description:       Move any post types between sites with their images, terms, ACF fields and links intact. Every ID and URL is remapped to the receiving site.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Joel Wilson
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-complete-export
 */

namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.2.0';
const FILE    = __FILE__;

spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 === strpos( $class, __NAMESPACE__ . '\\' ) ) {
			$file = __DIR__ . '/src/' . substr( $class, strlen( __NAMESPACE__ ) + 1 ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

// Late, so a theme or plugin that registers the same type always wins.
add_action( 'init', array( Types::class, 'register_imported' ), 99 );
add_action( 'wpce_cleanup', array( Job::class, 'cleanup' ) );
add_action(
	'init',
	static function (): void {
		if ( ! wp_next_scheduled( 'wpce_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'wpce_cleanup' );
		}
	}
);
register_deactivation_hook(
	__FILE__,
	static function ( $network ): void {
		Job::each_site(
			(bool) $network,
			static function (): void {
				wp_clear_scheduled_hook( 'wpce_cleanup' );
				Job::cleanup( 0 ); // Nothing would delete these exports later.
			}
		);
	}
);

if ( is_admin() ) {
	( new Admin() )->hooks();
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'complete-export', Cli::class );
}
