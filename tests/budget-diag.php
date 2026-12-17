<?php
// phpcs:ignoreFile -- Temporary diagnostic for #37, removed before merge.
define( 'SAVEQUERIES', true );
register_shutdown_function(
	function () {
		global $wpdb;
		$file = '/tmp/perfspam-q-' . ( defined( 'PERFSPAM_VERSION' ) ? 'on' : 'off' );
		$out  = array();
		foreach ( (array) $wpdb->queries as $q ) {
			$out[] = preg_replace( '/\s+/', ' ', substr( $q[0], 0, 160 ) ) . ' <= ' . substr( $q[2], -120 );
		}
		file_put_contents( $file, implode( "\n", $out ) . "\n" );
	}
);
