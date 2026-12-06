<?php
/**
 * Plugin Name: My advanced self hosted mail gateway
 * Description: Send emails from WordPress through an HTTPS API email gateway, with a durable local queue and delivery history.
 * Text Domain: my-advanced-self-hosted-mail-gateway
 * Version: 0.1.9
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Network: true
 * Author: Anton Aleksandrov
 * Author URI: https://wpmail.io
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package WPMail_IO_Client
 */

defined( 'ABSPATH' ) || exit;

define( 'WPMAIL_IO_CLIENT_VERSION', '0.1.11' );
define( 'WPMAIL_IO_CLIENT_FILE', __FILE__ );
define( 'WPMAIL_IO_CLIENT_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPMAIL_IO_CLIENT_URL', plugin_dir_url( __FILE__ ) );

require_once WPMAIL_IO_CLIENT_DIR . 'class.wpmail_io_client.php';
require_once WPMAIL_IO_CLIENT_DIR . 'class.wpmail_io_wpadmin.php';

register_activation_hook( __FILE__, array( 'wpmail_io_wpadmin', 'plugin_activation' ) );
register_deactivation_hook( __FILE__, array( 'wpmail_io_wpadmin', 'plugin_deactivation' ) );

add_action( 'plugins_loaded', array( 'wpmail_io_wpadmin', 'bootstrap' ) );

wpmail_io_client::load_settings();

if ( (int) wpmail_io_client::get_option( 'is_active' ) === 1 ) {
	if ( ! function_exists( 'wp_mail' ) ) {
		/**
		 * Drop-in replacement for core wp_mail() when the plugin is active.
		 *
		 * @param string|array $to          Recipients.
		 * @param string       $subject     Subject.
		 * @param string       $message     Message body.
		 * @param string|array $headers     Optional headers.
		 * @param string|array $attachments Optional attachments.
		 * @return bool
		 */
		function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- mirrors core wp_mail() drop-in filter.
			$atts = apply_filters( 'wp_mail', compact( 'to', 'subject', 'message', 'headers', 'attachments' ) );

			if ( isset( $atts['to'] ) ) {
				$to = $atts['to'];
			}
			if ( isset( $atts['subject'] ) ) {
				$subject = $atts['subject'];
			}
			if ( isset( $atts['message'] ) ) {
				$message = $atts['message'];
			}
			if ( isset( $atts['headers'] ) ) {
				$headers = $atts['headers'];
			}
			if ( isset( $atts['attachments'] ) ) {
				$attachments = $atts['attachments'];
			}

			return wpmail_io_client::wp_mail( $to, $subject, $message, $headers, $attachments );
		}
	}
}

if ( ! defined( 'WPMAIL_IO_SHUTDOWN_ACTION_ADDED' ) ) {
	add_action( 'shutdown', array( 'wpmail_io_client', 'process_queue' ), 100 );
	define( 'WPMAIL_IO_SHUTDOWN_ACTION_ADDED', '1' );
}
