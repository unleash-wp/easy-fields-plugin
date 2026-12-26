<?php
/**
 * Plugin Name:       Easy Fields
 * Description:       Create custom fields for posts and pages without code. Built on WordPress core, quick to set up and easy to adapt.
 * Version:           1.1.0
 * Requires at least: 7.2
 * Requires PHP:      8.1
 * Author:            UnleashWP
 * Author URI:        https://www.unleash-wp.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       easy-fields
 * Domain Path:       /languages
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Another plugin may bundle this code and load it first; then that copy runs and this one stays out.
// A closure, so a second copy of this file (must-use and active) is no fatal.
add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! defined( 'EASY_FIELDS_VERSION' ) ) {
			define( 'EASY_FIELDS_FILE', __FILE__ );
			require_once __DIR__ . '/core.php';
		}
	},
	PHP_INT_MIN
);
