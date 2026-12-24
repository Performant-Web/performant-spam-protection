<?php
/**
 * Uninstall: removes the log table, options, transients and events from every site that did not
 * tick "Keep data" (SPEC §10). The work is in Lifecycle::uninstall(), where it is tested.
 *
 * @package Performant\SpamProtection
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// On a PHP or WordPress too old to run the plugin, its classes can't load either: leave the data.
if ( ! Performant\SpamProtection\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\SpamProtection\Autoloader::register( __DIR__ . '/src' );

Performant\SpamProtection\Lifecycle::uninstall();
