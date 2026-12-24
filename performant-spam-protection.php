<?php
/**
 * Plugin Name:       Performant Spam Protection
 * Description:       Stops form and comment spam without captchas or outside services. Every blocked message is kept and can be recovered.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-spam-protection
 *
 * @package Performant\SpamProtection
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFSPAM_VERSION', '0.1.0' );
define( 'PERFSPAM_FILE', __FILE__ );
define( 'PERFSPAM_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\SpamProtection\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\SpamProtection\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\SpamProtection\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\SpamProtection\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\SpamProtection\Lifecycle::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\SpamProtection\Plugin::class, 'boot' ) );
