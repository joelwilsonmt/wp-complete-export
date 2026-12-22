<?php
/** Helpers for the edge-case scripts. */
class T {
	public static int $n    = 0;
	public static int $fail = 0;
	public static function ok( string $name, $cond, $info = null ): void {
		++self::$n;
		if ( ! $cond ) {
			++self::$fail;
			echo "FAIL $name " . wp_json_encode( $info, 320 ) . "\n";
		}
	}
	public static function is( string $name, $got, $want ): void {
		self::ok( $name, $got === $want, array( 'got' => $got, 'want' => $want ) );
	}
	public static function done(): void {
		echo self::$fail ? self::$fail . ' of ' . self::$n . " failed\n" : 'OK, ' . self::$n . " checks\n";
		exit( self::$fail ? 1 : 0 );
	}
	/** The post with this title, or null. */
	public static function post( string $title, string $type = '' ): ?WP_Post {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_title = %s AND post_type <> 'revision' AND post_type LIKE %s ORDER BY ID DESC LIMIT 1", $title, $type ? $type : '%' ) );
		return $id ? get_post( (int) $id ) : null;
	}
	public static function id( string $title, string $type = '' ): int {
		$p = self::post( $title, $type );
		return $p ? $p->ID : 0;
	}
}
