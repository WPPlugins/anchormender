<?php
/**
 * Plugin Name:       Anchormender – Internal Link Suggestions, Orphan Post Finder & Bulk Internal Linking
 * Plugin URI:        https://emtiazzahid.github.io/plugins/anchormender/
 * Description:       Get internal link suggestions as you write, find orphan posts, and add links in bulk. Runs on your server with no usage caps or paid tiers; optional AI rerank with your own key.
 * Version:           1.1.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Emtiaz Zahid
 * Author URI:        https://github.com/emtiazzahid
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       anchormender
 * Domain Path:       /languages
 *
 * @package Anchormender
 */

defined( 'ABSPATH' ) || exit;

define( 'ANCHORMENDER_VERSION', '1.1.0' );
define( 'ANCHORMENDER_FILE', __FILE__ );
define( 'ANCHORMENDER_DIR', plugin_dir_path( __FILE__ ) );
define( 'ANCHORMENDER_URL', plugin_dir_url( __FILE__ ) );
define( 'ANCHORMENDER_BASENAME', plugin_basename( __FILE__ ) );

require_once ANCHORMENDER_DIR . 'src/Autoloader.php';
Anchormender\Autoloader::register();

if ( file_exists( ANCHORMENDER_DIR . 'lib/action-scheduler/action-scheduler.php' ) ) {
	require_once ANCHORMENDER_DIR . 'lib/action-scheduler/action-scheduler.php';
}

register_activation_hook( __FILE__, array( 'Anchormender\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Anchormender\Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		Anchormender\Plugin::instance();
	}
);
