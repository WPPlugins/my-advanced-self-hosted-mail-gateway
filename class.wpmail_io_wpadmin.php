<?php
/**
 * Admin UI, install lifecycle, privacy helpers.
 *
 * @package WPMail_IO_Client
 */

defined( 'ABSPATH' ) || exit;

/**
 * WPMail.io admin and Multisite install helpers.
 */
class wpmail_io_wpadmin {

	/**
	 * Bootstrap admin hooks (site + network).
	 */
	public static function bootstrap() {
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_privacy_policy' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_admin_post_actions' ) );
		add_action( 'wp_initialize_site', array( __CLASS__, 'on_initialize_site' ), 10, 1 );
		add_filter(
			'network_admin_plugin_action_links_' . plugin_basename( WPMAIL_IO_CLIENT_FILE ),
			array( __CLASS__, 'add_network_plugin_list_links' )
		);
		add_filter(
			'plugin_action_links_' . plugin_basename( WPMAIL_IO_CLIENT_FILE ),
			array( __CLASS__, 'add_plugin_list_links' )
		);
	}

	/**
	 * Network / single activation.
	 *
	 * @param bool $network_wide Whether network-activated.
	 */
	public static function plugin_activation( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install_for_blog();
				restore_current_blog();
			}
			return;
		}
		self::install_for_blog();
	}

	/**
	 * Network / single deactivation.
	 *
	 * @param bool $network_wide Whether network-deactivated.
	 */
	public static function plugin_deactivation( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::deactivate_for_blog();
				restore_current_blog();
			}
			return;
		}
		self::deactivate_for_blog();
	}

	/**
	 * When a new Multisite blog is created, install per-site schema.
	 *
	 * @param WP_Site $new_site New site object.
	 */
	public static function on_initialize_site( $new_site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( WPMAIL_IO_CLIENT_FILE ) ) ) {
			return;
		}
		$blog_id = is_object( $new_site ) && isset( $new_site->blog_id ) ? (int) $new_site->blog_id : 0;
		if ( $blog_id < 1 ) {
			return;
		}
		switch_to_blog( $blog_id );
		self::install_for_blog();
		restore_current_blog();
	}

	/**
	 * Create/upgrade table and seed defaults for the current blog.
	 */
	public static function install_for_blog() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = wpmail_io_client::db_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			email_id int(10) unsigned NOT NULL AUTO_INCREMENT,
			`to` varchar(255) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			message mediumtext,
			headers mediumtext,
			attachments longtext DEFAULT NULL,
			created_datetime datetime NOT NULL,
			process_id int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'new',
			api_response varchar(255) DEFAULT '',
			response_datetime datetime NULL DEFAULT NULL,
			notes varchar(255) DEFAULT '',
			is_forwarded tinyint(3) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (email_id),
			KEY status (status)
		) {$charset_collate};";

		dbDelta( $sql );
		self::ensure_log_notes_column( $table );
		self::ensure_log_is_forwarded_column( $table );

		$existing = get_option( wpmail_io_client::wp_option_name(), false );
		if ( ! is_array( $existing ) ) {
			add_option( wpmail_io_client::wp_option_name(), wpmail_io_client::default_settings(), '', false );
		}
	}

	/**
	 * Ensure the notes column exists on the local mail log table.
	 *
	 * dbDelta alone can miss ALTER on some existing installs; verify explicitly.
	 *
	 * @param string $table Table name.
	 */
	private static function ensure_log_notes_column( $table ) {
		global $wpdb;

		$table = (string) $table;
		if ( $table === '' ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ), 0 );
		if ( ! is_array( $columns ) || in_array( 'notes', $columns, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom mail queue table schema upgrade.
		$wpdb->query(
			$wpdb->prepare(
				'ALTER TABLE %i ADD COLUMN notes varchar(255) DEFAULT \'\' AFTER response_datetime',
				$table
			)
		);
	}

	/**
	 * Ensure the is_forwarded column exists on the local mail log table.
	 *
	 * @param string $table Table name.
	 */
	private static function ensure_log_is_forwarded_column( $table ) {
		global $wpdb;

		$table = (string) $table;
		if ( $table === '' ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ), 0 );
		if ( ! is_array( $columns ) || in_array( 'is_forwarded', $columns, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom mail queue table schema upgrade.
		$wpdb->query(
			$wpdb->prepare(
				'ALTER TABLE %i ADD COLUMN is_forwarded tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER notes',
				$table
			)
		);
	}

	/**
	 * Deactivate for the current blog (optionally drop table).
	 */
	public static function deactivate_for_blog() {
		global $wpdb;

		wpmail_io_client::load_settings();
		$settings = is_array( wpmail_io_client::$settings )
			? wpmail_io_client::$settings
			: wpmail_io_client::default_settings();

		$settings['is_active'] = 0;
		wpmail_io_client::$settings = $settings;
		wpmail_io_client::save_settings();

		if ( ! empty( $settings['delete_dbtable_on_deactivation'] ) ) {
			$table = wpmail_io_client::db_table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom mail queue table drop on deactivation.
			$wpdb->query(
				$wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table )
			);
		}
	}

	/**
	 * Register Tools menu on each site.
	 */
	public static function add_admin_menu() {
		add_management_page(
			__( 'My advanced self hosted mail gateway', 'my-advanced-self-hosted-mail-gateway' ),
			__( 'Email API settings', 'my-advanced-self-hosted-mail-gateway' ),
			'manage_options',
			'wpmail_io_wpadmin',
			array( __CLASS__, 'plugin_settings_page' )
		);
	}

	/**
	 * Enqueue CSS/JS only on plugin admin screens.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function enqueue_admin_assets( $hook_suffix ) {
		if ( $hook_suffix !== 'tools_page_wpmail_io_wpadmin' ) {
			return;
		}
		wp_enqueue_style(
			'wpmail-io-client-admin',
			WPMAIL_IO_CLIENT_URL . 'admin.css',
			array(),
			WPMAIL_IO_CLIENT_VERSION
		);
		wp_enqueue_script(
			'wpmail-io-client-admin',
			WPMAIL_IO_CLIENT_URL . 'admin.js',
			array( 'jquery' ),
			WPMAIL_IO_CLIENT_VERSION,
			true
		);
	}

	/**
	 * Privacy policy suggested text.
	 */
	public static function register_privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = sprintf(
			/* translators: 1: privacy policy URL, 2: terms URL */
			__(
				'When My advanced self hosted mail gateway is active and not in offline mode, email content (recipients, subject, body, headers, and attachments) is sent over HTTPS to the configured gateway (api.wpmail.io or a self-hosted host you choose), using the API keys entered in the site settings. Saving settings or activating may call the gateway validate API with those keys. Offline mode stores mail only in this site\'s WordPress database and does not send it to a remote gateway. See the %1$s and %2$s.',
				'my-advanced-self-hosted-mail-gateway'
			),
			'<a href="' . esc_url( 'https://wpmail.io/privacy.html' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'WPMail.io Privacy Policy', 'my-advanced-self-hosted-mail-gateway' ) . '</a>',
			'<a href="' . esc_url( 'https://wpmail.io/terms.html' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Terms of Use', 'my-advanced-self-hosted-mail-gateway' ) . '</a>'
		);
		wp_add_privacy_policy_content(
			__( 'My advanced self hosted mail gateway', 'my-advanced-self-hosted-mail-gateway' ),
			wp_kses_post( wpautop( $content, true ) )
		);
	}

	/**
	 * Network Plugins row links.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function add_network_plugin_list_links( $links ) {
		$links[] = '<a href="' . esc_url( network_admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Network-activated — configure each site under Tools → Email API settings', 'my-advanced-self-hosted-mail-gateway' ) . '</a>';
		return $links;
	}

	/**
	 * Site Plugins row links (rarely shown with Network:true).
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function add_plugin_list_links( $links ) {
		$links[] = '<a href="' . esc_url( self::get_admin_url() ) . '"><strong>' . esc_html__( 'Settings', 'my-advanced-self-hosted-mail-gateway' ) . '</strong></a>';
		return $links;
	}

	/**
	 * Settings page URL for the current site.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function get_admin_url( $args = array() ) {
		$url = admin_url( 'tools.php?page=wpmail_io_wpadmin' );
		if ( ! empty( $args ) && is_array( $args ) ) {
			$url = add_query_arg( $args, $url );
		}
		return $url;
	}

	/**
	 * Redirect URL after a queue clear action.
	 *
	 * @param string $cleared Cleared type key (wipe|sent|unsent|errors).
	 * @param int    $deleted Rows deleted.
	 * @return string
	 */
	private static function get_queue_clear_redirect_url( $cleared, $deleted ) {
		$args = array(
			'queue_cleared' => sanitize_key( $cleared ),
			'deleted'      => (int) $deleted,
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller already verified the action nonce.
		if ( isset( $_POST['from'] ) && sanitize_key( wp_unslash( $_POST['from'] ) ) === 'queue' ) {
			$args['view'] = 'queue';
		}
		return self::get_admin_url( $args );
	}

	/**
	 * Success notice HTML after queue clear redirect.
	 *
	 * @return string
	 */
	private static function get_queue_cleared_notice_html() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag after redirect.
		if ( ! isset( $_GET['queue_cleared'] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cleared = sanitize_key( wp_unslash( $_GET['queue_cleared'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$deleted_count = isset( $_GET['deleted'] ) ? max( 0, (int) $_GET['deleted'] ) : 0;
		$messages = array(
			/* translators: %d: number of emails deleted */
			'wipe'   => __( 'Mail queue wiped. %d email(s) deleted.', 'my-advanced-self-hosted-mail-gateway' ),
			/* translators: %d: number of emails deleted */
			'sent'   => __( 'Sent emails deleted. %d email(s) removed.', 'my-advanced-self-hosted-mail-gateway' ),
			/* translators: %d: number of emails deleted */
			'unsent' => __( 'Unsent emails deleted. %d email(s) removed.', 'my-advanced-self-hosted-mail-gateway' ),
			/* translators: %d: number of emails deleted */
			'errors' => __( 'Error emails deleted. %d email(s) removed.', 'my-advanced-self-hosted-mail-gateway' ),
		);
		if ( ! isset( $messages[ $cleared ] ) ) {
			return '';
		}
		return '<div class="wpio-notice wpio-notice-success">' . esc_html( sprintf( $messages[ $cleared ], $deleted_count ) ) . '</div>';
	}

	/**
	 * Queue wipe / delete action buttons (right-aligned group).
	 *
	 * @param string $from Optional context: '' for settings home, 'queue' for full queue page.
	 * @return string
	 */
	private static function render_queue_action_buttons( $from = '' ) {
		$from = ( $from === 'queue' ) ? 'queue' : '';
		ob_start();
		?>
		<div class="wpio-queue-footer-actions" style="display:flex;flex-wrap:nowrap;align-items:center;justify-content:flex-end;gap:8px;margin-left:auto;">
			<form method="post" action="" class="wpio-queue-action-form" style="display:inline-flex;margin:0;" data-confirm="<?php echo esc_attr( __( 'Delete all sent emails from this site\'s queue? Unsent and error emails will remain.', 'my-advanced-self-hosted-mail-gateway' ) ); ?>">
				<input type="hidden" name="wpmail_io_action" value="delete_sent">
				<?php if ( $from !== '' ) : ?>
					<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
				<?php endif; ?>
				<?php wp_nonce_field( 'wp-mail-io-delete-sent' ); ?>
				<button type="submit" class="wpio-btn wpio-btn-secondary" style="background:#fff;border:1px solid #2271b1;color:#2271b1;"><?php esc_html_e( 'Delete all sent emails', 'my-advanced-self-hosted-mail-gateway' ); ?></button>
			</form>
			<form method="post" action="" class="wpio-queue-action-form" style="display:inline-flex;margin:0;" data-confirm="<?php echo esc_attr( __( 'Delete all unsent emails from this site\'s queue? Sent and error emails will remain.', 'my-advanced-self-hosted-mail-gateway' ) ); ?>">
				<input type="hidden" name="wpmail_io_action" value="delete_unsent">
				<?php if ( $from !== '' ) : ?>
					<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
				<?php endif; ?>
				<?php wp_nonce_field( 'wp-mail-io-delete-unsent' ); ?>
				<button type="submit" class="wpio-btn wpio-btn-secondary" style="background:#fff;border:1px solid #2271b1;color:#2271b1;"><?php esc_html_e( 'Delete unsent emails', 'my-advanced-self-hosted-mail-gateway' ); ?></button>
			</form>
			<form method="post" action="" class="wpio-queue-action-form" style="display:inline-flex;margin:0;" data-confirm="<?php echo esc_attr( __( 'Delete all emails with errors from this site\'s queue?', 'my-advanced-self-hosted-mail-gateway' ) ); ?>">
				<input type="hidden" name="wpmail_io_action" value="delete_errors">
				<?php if ( $from !== '' ) : ?>
					<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
				<?php endif; ?>
				<?php wp_nonce_field( 'wp-mail-io-delete-errors' ); ?>
				<button type="submit" class="wpio-btn wpio-btn-secondary" style="background:#fff;border:1px solid #2271b1;color:#2271b1;"><?php esc_html_e( 'Delete emails with errors', 'my-advanced-self-hosted-mail-gateway' ); ?></button>
			</form>
			<form method="post" action="" class="wpio-queue-action-form" style="display:inline-flex;margin:0;" data-confirm="<?php echo esc_attr( __( 'Are you sure you want to completely wipe the mail queue for this site? This cannot be undone.', 'my-advanced-self-hosted-mail-gateway' ) ); ?>">
				<input type="hidden" name="wpmail_io_action" value="wipe_queue">
				<?php if ( $from !== '' ) : ?>
					<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
				<?php endif; ?>
				<?php wp_nonce_field( 'wp-mail-io-wipe-queue' ); ?>
				<button type="submit" class="wpio-btn wpio-btn-danger" style="background:#fff;border:1px solid #b32d2e;color:#b32d2e;"><?php esc_html_e( 'Completely wipe the queue', 'my-advanced-self-hosted-mail-gateway' ); ?></button>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Save settings from POST.
	 */
	public static function action_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'wp-mail-io-save-settings' );

		wpmail_io_client::load_settings();

		if ( isset( $_POST['email_gateway_server'] ) ) {
			$gateway = sanitize_text_field( wp_unslash( $_POST['email_gateway_server'] ) );
			$allowed = array( 'api.wpmail.io', 'offline', 'self-hosted' );
			if ( in_array( $gateway, $allowed, true ) ) {
				wpmail_io_client::$settings['gateway_server'] = $gateway;
			}
		}
		if ( isset( $_POST['api_key_1'] ) ) {
			wpmail_io_client::$settings['key1'] = sanitize_text_field( wp_unslash( $_POST['api_key_1'] ) );
		}
		if ( isset( $_POST['api_key_2'] ) ) {
			wpmail_io_client::$settings['key2'] = sanitize_text_field( wp_unslash( $_POST['api_key_2'] ) );
		}
		if ( isset( $_POST['gateway_url'] ) ) {
			wpmail_io_client::$settings['gateway_url'] = wpmail_io_client::sanitize_gateway_host(
				sanitize_text_field( wp_unslash( $_POST['gateway_url'] ) )
			);
		}

		self::refresh_keys_valid_flag();
		wpmail_io_client::save_settings();
	}

	/**
	 * Validate keys against the gateway (or mark offline) and update keys_valid.
	 */
	private static function refresh_keys_valid_flag() {
		$gateway = wpmail_io_client::get_option( 'gateway_server' );
		if ( $gateway === 'offline' ) {
			wpmail_io_client::$settings['keys_valid'] = 1;
			return;
		}
		$valid_instance = wpmail_io_client::validate_instance();
		$ok             = is_array( $valid_instance )
			&& isset( $valid_instance['is_valid'] )
			&& (int) $valid_instance['is_valid'] === 1;
		wpmail_io_client::$settings['keys_valid'] = $ok ? 1 : 0;
		if ( ! $ok ) {
			wpmail_io_client::$settings['is_active'] = 0;
		}
	}

	/**
	 * Activate relay for this site.
	 */
	public static function action_activate_wpmailio() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wpmail_io_client::load_settings();
		if ( wpmail_io_client::get_option( 'gateway_server' ) === 'offline' ) {
			wpmail_io_client::$settings['keys_valid'] = 1;
			wpmail_io_client::$settings['is_active']  = 1;
			wpmail_io_client::save_settings();
			return;
		}
		self::refresh_keys_valid_flag();
		if ( (int) wpmail_io_client::$settings['keys_valid'] === 1 ) {
			wpmail_io_client::$settings['is_active'] = 1;
		}
		wpmail_io_client::save_settings();
	}

	/**
	 * Deactivate relay for this site.
	 */
	public static function action_deactivate_wpmailio() {
		wpmail_io_client::load_settings();
		wpmail_io_client::$settings['is_active'] = 0;
		wpmail_io_client::save_settings();
	}

	/**
	 * Process settings POST actions before admin HTML is sent.
	 *
	 * Must run on admin_init: the menu page callback runs after admin-header.php
	 * has already started output, so wp_safe_redirect() there triggers
	 * "headers already sent" warnings (template.php → pluggable.php).
	 */
	public static function handle_admin_post_actions() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- action selects nonce; check_admin_referer runs before other POST use / side effects.
		if ( ! isset( $_POST['wpmail_io_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Ensure schema is current (e.g. notes column for Forward) before POST handlers.
		self::install_for_blog();
		wpmail_io_client::load_settings();

		$action       = sanitize_text_field( wp_unslash( $_POST['wpmail_io_action'] ) );
		$redirect_url = self::get_admin_url();

		switch ( $action ) {
			case 'save_settings':
				self::action_save_settings();
				break;

			case 'activate_wpmailio':
				check_admin_referer( 'wp-mail-io-activate' );
				self::action_activate_wpmailio();
				break;

			case 'deactivate_wpmailio':
				check_admin_referer( 'wp-mail-io-deactivate' );
				self::action_deactivate_wpmailio();
				break;

			case 'resend_email':
				check_admin_referer( 'wp-mail-io-resend' );
				$email_id = isset( $_POST['email_id'] ) ? (int) $_POST['email_id'] : 0;
				$result   = wpmail_io_client::resend_email( $email_id );
				$from     = ( isset( $_POST['from'] ) && sanitize_key( wp_unslash( $_POST['from'] ) ) === 'queue' ) ? 'queue' : '';
				$redirect_args = array(
					'view'     => 'email',
					'email_id' => $email_id,
				);
				if ( $from === 'queue' ) {
					$redirect_args['from'] = 'queue';
					if ( isset( $_POST['paged'] ) ) {
						$redirect_args['paged'] = max( 1, (int) $_POST['paged'] );
					}
				}
				if ( ! empty( $result['ok'] ) ) {
					$redirect_args['resent'] = '1';
				} else {
					$redirect_args['resend_error'] = '1';
				}
				$redirect_url = self::get_admin_url( $redirect_args );
				break;

			case 'forward_email':
				check_admin_referer( 'wp-mail-io-forward' );
				$email_id = isset( $_POST['email_id'] ) ? (int) $_POST['email_id'] : 0;
				$to       = isset( $_POST['forward_to'] ) ? sanitize_email( wp_unslash( $_POST['forward_to'] ) ) : '';
				$result   = wpmail_io_client::forward_email( $email_id, $to );
				$from     = ( isset( $_POST['from'] ) && sanitize_key( wp_unslash( $_POST['from'] ) ) === 'queue' ) ? 'queue' : '';
				$redirect_args = array(
					'view'     => 'email',
					'email_id' => $email_id,
				);
				if ( $from === 'queue' ) {
					$redirect_args['from'] = 'queue';
					if ( isset( $_POST['paged'] ) ) {
						$redirect_args['paged'] = max( 1, (int) $_POST['paged'] );
					}
				}
				if ( ! empty( $result['ok'] ) ) {
					$redirect_args['forwarded'] = '1';
				} else {
					$redirect_args['forward_error'] = '1';
				}
				$redirect_url = self::get_admin_url( $redirect_args );
				break;

			case 'wipe_queue':
				check_admin_referer( 'wp-mail-io-wipe-queue' );
				$deleted      = wpmail_io_client::wipe_queue();
				$redirect_url = self::get_queue_clear_redirect_url( 'wipe', $deleted );
				break;

			case 'delete_sent':
				check_admin_referer( 'wp-mail-io-delete-sent' );
				$deleted      = wpmail_io_client::delete_sent_emails();
				$redirect_url = self::get_queue_clear_redirect_url( 'sent', $deleted );
				break;

			case 'delete_unsent':
				check_admin_referer( 'wp-mail-io-delete-unsent' );
				$deleted      = wpmail_io_client::delete_unsent_emails();
				$redirect_url = self::get_queue_clear_redirect_url( 'unsent', $deleted );
				break;

			case 'delete_errors':
				check_admin_referer( 'wp-mail-io-delete-errors' );
				$deleted      = wpmail_io_client::delete_error_emails();
				$redirect_url = self::get_queue_clear_redirect_url( 'errors', $deleted );
				break;

			default:
				return;
		}

		wp_safe_redirect( $redirect_url );
		exit;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Render settings / queue / email detail UI (GET only; POST is handled on admin_init).
	 */
	public static function plugin_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'my-advanced-self-hosted-mail-gateway' ) );
		}

		// Ensure schema is current before reading the queue (adds notes column on upgrade).
		self::install_for_blog();
		wpmail_io_client::load_settings();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin navigation (view switch).
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		if ( $view === 'queue' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render methods escape internally.
			echo self::render_full_queue_page();
			return;
		}
		if ( $view === 'email' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render methods escape internally.
			echo self::render_email_detail_page();
			return;
		}

		self::render_settings_home();
	}

	/**
	 * Main settings screen.
	 */
	private static function render_settings_home() {
		$current_gateway = wpmail_io_client::get_option( 'gateway_server' );
		if ( $current_gateway === false || $current_gateway === '' ) {
			$current_gateway = 'api.wpmail.io';
		}
		$gateway_url = wpmail_io_client::get_option( 'gateway_url' );
		if ( $gateway_url === false ) {
			$gateway_url = '';
		}
		$is_offline  = ( $current_gateway === 'offline' );
		$keys_valid  = ( (int) wpmail_io_client::get_option( 'keys_valid' ) === 1 );

		$api_key_validation_html = '';
		if ( $is_offline ) {
			$api_key_validation_html = '';
		} elseif ( $keys_valid ) {
			$api_key_validation_html = '<div class="wpio-row wpio-settings-status-row"><div class="wpio-col-3">&nbsp;</div><div class="wpio-col-7 wpio-settings-status wpio-settings-status-ok">' . esc_html__( 'Your API keys were valid on last Save / Activate.', 'my-advanced-self-hosted-mail-gateway' ) . '</div></div>';
		} else {
			$api_key_validation_html = '<div class="wpio-row wpio-settings-status-row"><div class="wpio-col-3">&nbsp;</div><div class="wpio-col-7 wpio-settings-status wpio-settings-status-warn">' . esc_html__( 'Save settings to validate API keys with the gateway (no remote call until then).', 'my-advanced-self-hosted-mail-gateway' ) . '</div></div>';
		}

		$plugin_extra_forms   = '';
		$plugin_status_html   = '';
		$plugin_activate_btn  = '';

		$show_activate_ui = $is_offline || $keys_valid;

		if ( $show_activate_ui ) {
			if ( (int) wpmail_io_client::get_option( 'is_active' ) === 1 ) {
				if ( $is_offline ) {
					$status_text = __( 'Plugin is ACTIVE — queuing locally (not sending to any gateway).', 'my-advanced-self-hosted-mail-gateway' );
				} else {
					$status_text = __( 'Plugin is ACTIVE', 'my-advanced-self-hosted-mail-gateway' );
				}
				$plugin_status_html = '<div class="wpio-row wpio-settings-status-row"><div class="wpio-col-3">&nbsp;</div><div class="wpio-col-7 wpio-settings-status wpio-settings-status-ok">' . esc_html( $status_text ) . '</div></div>';

				$plugin_activate_btn = '<button type="button" class="wpio-btn wpio-btn-lg wpio-btn-warning" id="deactivate_wpmailio_button" onClick="submit_deactivate_wpmailio_form();"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span> ' . esc_html__( 'Deactivate', 'my-advanced-self-hosted-mail-gateway' ) . '</button>';

				$plugin_extra_forms .= '<form action="" method="post" id="wpio_deactivate_wpmail_form" onSubmit="deactivate_wpmailio_form();"><input type="hidden" name="wpmail_io_action" value="deactivate_wpmailio"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'wp-mail-io-deactivate' ) ) . '"></form>';
			} else {
				$plugin_status_html = '<div class="wpio-row wpio-settings-status-row"><div class="wpio-col-3">&nbsp;</div><div class="wpio-col-7 wpio-settings-status wpio-settings-status-warn">' . esc_html__( 'You should activate the plugin now.', 'my-advanced-self-hosted-mail-gateway' ) . '</div></div>';

				$plugin_activate_btn = '<button type="button" class="wpio-btn wpio-btn-lg wpio-btn-success" id="activate_wpmailio_button" onClick="submit_activate_wpmailio_form();"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html__( 'Activate', 'my-advanced-self-hosted-mail-gateway' ) . '</button>';

				$plugin_extra_forms .= '<form action="" method="post" id="wpio_activate_wpmail_form" onSubmit="activate_wpmailio_form();"><input type="hidden" name="wpmail_io_action" value="activate_wpmailio"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'wp-mail-io-activate' ) ) . '"></form>';
			}
		}

		$self_hosted_row_style = ( $current_gateway === 'self-hosted' ) ? '' : 'display:none;';
		$api_keys_row_style    = ( $current_gateway === 'offline' ) ? 'display:none;' : '';

		?>
		<h1><?php esc_html_e( 'My advanced self hosted mail gateway', 'my-advanced-self-hosted-mail-gateway' ); ?></h1>
		<?php echo self::get_queue_cleared_notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper. ?>
		<p class="wpio-disclosure"><?php esc_html_e( 'When a live gateway is selected and the plugin is active, email content leaves this site over HTTPS to that gateway. Offline mode keeps mail only in this site\'s database. API keys are checked with the gateway when you Save or Activate — not on every page view.', 'my-advanced-self-hosted-mail-gateway' ); ?>
			<a href="<?php echo esc_url( 'https://wpmail.io/privacy.html' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy', 'my-advanced-self-hosted-mail-gateway' ); ?></a>
			·
			<a href="<?php echo esc_url( 'https://wpmail.io/terms.html' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'my-advanced-self-hosted-mail-gateway' ); ?></a>
		</p>
		<hr>
		<?php if ( is_multisite() ) : ?>
			<p class="wpio-network-note"><?php esc_html_e( 'This plugin is network-activated. API keys, queue, and settings on this screen apply only to this site.', 'my-advanced-self-hosted-mail-gateway' ); ?></p>
		<?php endif; ?>

		<div class="wpio-row">
			<div class="wpio-col-5">
				<div class="wpio-panel" style="width:98%;">
					<div class="wpio-panel-title"><?php esc_html_e( 'Plugin settings', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
					<div class="wpio-panel-body">
						<?php echo $plugin_extra_forms; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr/esc_html. ?>

						<form action="" method="post" id="wpio_settings_form" onSubmit="save_admin_settings();">
							<input type="hidden" name="wpmail_io_action" value="save_settings">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wp-mail-io-save-settings' ) ); ?>">

							<div class="wpio-row wpio-settings-field-row">
								<div class="wpio-col-3 wpio-settings-label">
									<strong><?php esc_html_e( 'Email Gateway server', 'my-advanced-self-hosted-mail-gateway' ); ?></strong>
								</div>
								<div class="wpio-col-7">
									<select name="email_gateway_server" id="email_gateway_server" class="wpio-input">
										<option value="api.wpmail.io" <?php selected( $current_gateway, 'api.wpmail.io' ); ?>><?php esc_html_e( 'api.wpmail.io', 'my-advanced-self-hosted-mail-gateway' ); ?></option>
										<option value="offline" <?php selected( $current_gateway, 'offline' ); ?>><?php esc_html_e( 'Offline Mode / Local Queue', 'my-advanced-self-hosted-mail-gateway' ); ?></option>
										<option value="self-hosted" <?php selected( $current_gateway, 'self-hosted' ); ?>><?php esc_html_e( 'Self hosted email gateway', 'my-advanced-self-hosted-mail-gateway' ); ?></option>
									</select>
								</div>
							</div>

							<div class="wpio-row wpio-settings-field-row" id="wpio_gateway_url_row" style="<?php echo esc_attr( $self_hosted_row_style ); ?>">
								<div class="wpio-col-3 wpio-settings-label"><strong><?php esc_html_e( 'API host', 'my-advanced-self-hosted-mail-gateway' ); ?></strong></div>
								<div class="wpio-col-7">
									<input type="text" class="wpio-input" name="gateway_url" id="gateway_url" value="<?php echo esc_attr( $gateway_url ); ?>" placeholder="api.wpmail.io" autocomplete="off">
									<div class="wpio-gateway-hint"><?php esc_html_e( 'Hostname only, same format as api.wpmail.io (no https://).', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								</div>
							</div>

							<div class="wpio-row wpio-settings-field-row wpio-api-keys-row" style="<?php echo esc_attr( $api_keys_row_style ); ?>">
								<div class="wpio-col-3 wpio-settings-label"><strong><?php esc_html_e( 'API key 1', 'my-advanced-self-hosted-mail-gateway' ); ?></strong></div>
								<div class="wpio-col-7"><input type="password" class="wpio-input" name="api_key_1" value="<?php echo esc_attr( (string) wpmail_io_client::get_option( 'key1' ) ); ?>" autocomplete="off"></div>
							</div>

							<div class="wpio-row wpio-settings-field-row wpio-api-keys-row" style="<?php echo esc_attr( $api_keys_row_style ); ?>">
								<div class="wpio-col-3 wpio-settings-label"><strong><?php esc_html_e( 'API key 2', 'my-advanced-self-hosted-mail-gateway' ); ?></strong></div>
								<div class="wpio-col-7"><input type="password" class="wpio-input" name="api_key_2" value="<?php echo esc_attr( (string) wpmail_io_client::get_option( 'key2' ) ); ?>" autocomplete="off"></div>
							</div>

							<?php echo $api_key_validation_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php echo $plugin_status_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

							<div class="wpio-row wpio-settings-actions-row">
								<div class="wpio-col-3">&nbsp;</div>
								<div class="wpio-col-7 wpio-settings-actions">
									<?php echo $plugin_activate_btn; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<button id="save_settings_button" class="wpio-btn wpio-btn-lg wpio-btn-primary" type="submit"><span class="dashicons dashicons-saved" aria-hidden="true"></span> <?php esc_html_e( 'Save settings', 'my-advanced-self-hosted-mail-gateway' ); ?></button>
								</div>
							</div>
						</form>
					</div>
				</div>
			</div>
			<div class="wpio-col-4">
				<?php echo self::render_plugin_description(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
		</div>

		<?php echo self::render_recent_emails_panel(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php
	}

	/**
	 * About panel HTML.
	 *
	 * @return string
	 */
	public static function render_plugin_description() {
		ob_start();
		?>
		<div class="wpio-panel wpio-about-panel">
			<div class="wpio-panel-title"><?php esc_html_e( 'What this client does', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
			<div class="wpio-panel-body wpio-about-body">
				<p class="wpio-about-lead">
					<?php esc_html_e( 'WPMail.io sits between WordPress and the outside world. When active, it replaces wp_mail() so every message lands in a durable local queue first — then rides HTTPS to your gateway instead of relying on SMTP from the web server.', 'my-advanced-self-hosted-mail-gateway' ); ?>
				</p>
				<p class="wpio-about-lead">
					<?php esc_html_e( 'Data leaves this site only when a live gateway is selected and the plugin is activated. Save or Activate may call the gateway validate API; queued mail is POSTed to /api/send.', 'my-advanced-self-hosted-mail-gateway' ); ?>
					<a href="<?php echo esc_url( 'https://wpmail.io/privacy.html' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy', 'my-advanced-self-hosted-mail-gateway' ); ?></a>
					·
					<a href="<?php echo esc_url( 'https://wpmail.io/terms.html' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'my-advanced-self-hosted-mail-gateway' ); ?></a>
				</p>
				<?php if ( is_multisite() ) : ?>
					<p class="wpio-about-lead">
						<?php esc_html_e( 'On Multisite this plugin is network-activated. Each site has its own API keys, local mail queue, and Tools settings screen.', 'my-advanced-self-hosted-mail-gateway' ); ?>
					</p>
				<?php endif; ?>
				<ol class="wpio-about-steps">
					<li><strong><?php esc_html_e( 'Intercept', 'my-advanced-self-hosted-mail-gateway' ); ?></strong> — <?php esc_html_e( 'WordPress hands off to the plugin; the full payload is stored in the site\'s wpmail_io_log table.', 'my-advanced-self-hosted-mail-gateway' ); ?></li>
					<li><strong><?php esc_html_e( 'Queue', 'my-advanced-self-hosted-mail-gateway' ); ?></strong> — <?php esc_html_e( 'On shutdown, one pending row is locked and POSTed to /api/send with your site keys.', 'my-advanced-self-hosted-mail-gateway' ); ?></li>
					<li><strong><?php esc_html_e( 'Relay', 'my-advanced-self-hosted-mail-gateway' ); ?></strong> — <?php esc_html_e( 'The gateway accepts the mail into its own queue; outbound delivery is the gateway worker\'s job.', 'my-advanced-self-hosted-mail-gateway' ); ?></li>
				</ol>
				<div class="wpio-about-modes">
					<div class="wpio-about-mode">
						<span class="wpio-about-mode-label"><?php esc_html_e( 'Hosted', 'my-advanced-self-hosted-mail-gateway' ); ?></span>
						<span><?php esc_html_e( 'Point at api.wpmail.io and enter key1 / key2 from the panel.', 'my-advanced-self-hosted-mail-gateway' ); ?></span>
					</div>
					<div class="wpio-about-mode">
						<span class="wpio-about-mode-label"><?php esc_html_e( 'Self-hosted', 'my-advanced-self-hosted-mail-gateway' ); ?></span>
						<span><?php esc_html_e( 'Same protocol, your hostname — full control of keys, DB, and delivery gateways.', 'my-advanced-self-hosted-mail-gateway' ); ?></span>
					</div>
					<div class="wpio-about-mode">
						<span class="wpio-about-mode-label"><?php esc_html_e( 'Offline', 'my-advanced-self-hosted-mail-gateway' ); ?></span>
						<span><?php esc_html_e( 'Local queue only. Capture real mail on staging; send nothing until you flip the switch.', 'my-advanced-self-hosted-mail-gateway' ); ?></span>
					</div>
				</div>
				<p class="wpio-about-foot">
					<?php esc_html_e( 'Inspect the last ten messages below, open any row for headers and body, or browse the full queue. Resend resets a row to new so the next request pushes it again — disabled while offline.', 'my-advanced-self-hosted-mail-gateway' ); ?>
				</p>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Recent emails panel.
	 *
	 * @return string
	 */
	public static function render_recent_emails_panel() {
		wpmail_io_client::cleanup_legacy_recent_option();

		$data = wpmail_io_client::get_queue_emails( 1, 10 );
		$rows = $data['rows'];

		ob_start();
		?>
		<div class="wpio-row" style="margin-top:20px;">
			<div class="wpio-col-10">
				<div class="wpio-panel wpio-recent-panel">
					<div class="wpio-panel-title"><?php esc_html_e( 'Last 10 emails relayed through', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
					<div class="wpio-panel-body">
						<table class="wpio-table wpio-recent-table" width="100%">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Date', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Subject', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Recipient', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Status', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Gateway', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php if ( count( $rows ) === 0 ) : ?>
								<tr><td colspan="6" class="wpio-recent-empty"><?php esc_html_e( 'No emails have been sent through the plugin yet.', 'my-advanced-self-hosted-mail-gateway' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $rows as $row ) : ?>
									<?php
									$email_id     = (int) $row['email_id'];
									$date_display = ! empty( $row['created_datetime'] ) ? mysql2date( 'H:i:s d.m.Y', $row['created_datetime'] ) : '—';
									$row_status   = isset( $row['status'] ) ? $row['status'] : '';
									$row_api      = isset( $row['api_response'] ) ? $row['api_response'] : '';
									$row_notes    = isset( $row['notes'] ) ? trim( (string) $row['notes'] ) : '';
									$status_info  = self::format_queue_status( $row_status, $row_api );
									$gateway_text = self::format_api_response_display( $row_api, $row_status );
									$view_url     = self::get_admin_url(
										array(
											'view'     => 'email',
											'email_id' => $email_id,
										)
									);
									?>
									<tr>
										<td><?php echo esc_html( $date_display ); ?></td>
										<td><?php echo esc_html( isset( $row['subject'] ) ? $row['subject'] : '' ); ?></td>
										<td>
											<?php echo esc_html( isset( $row['to'] ) ? $row['to'] : '' ); ?>
											<?php if ( $row_notes !== '' ) : ?>
												<div class="wpio-queue-notes"><?php echo esc_html( $row_notes ); ?></div>
											<?php endif; ?>
										</td>
										<td><span class="<?php echo esc_attr( $status_info['class'] ); ?>"><?php echo esc_html( $status_info['label'] ); ?></span></td>
										<td><?php echo esc_html( $gateway_text ); ?></td>
										<td class="wpio-actions-cell"><a href="<?php echo esc_url( $view_url ); ?>"><?php esc_html_e( 'View', 'my-advanced-self-hosted-mail-gateway' ); ?></a></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
							</tbody>
						</table>
						<div class="wpio-queue-footer" style="display:flex;flex-wrap:nowrap;align-items:center;justify-content:space-between;gap:12px;">
							<a class="wpio-btn wpio-btn-lg wpio-btn-primary" href="<?php echo esc_url( self::get_admin_url( array( 'view' => 'queue' ) ) ); ?>"><?php esc_html_e( 'View full mail queue', 'my-advanced-self-hosted-mail-gateway' ); ?></a>
							<?php echo self::render_queue_action_buttons( '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper. ?>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Format status label/class.
	 *
	 * @param string $status       Status.
	 * @param string $api_response Response.
	 * @return array
	 */
	private static function format_queue_status( $status, $api_response = '' ) {
		$status       = (string) $status;
		$api_response = trim( (string) $api_response );

		if ( wpmail_io_client::is_offline_held_row( $status, $api_response ) ) {
			return array(
				'label' => __( 'Offline', 'my-advanced-self-hosted-mail-gateway' ),
				'class' => 'wpio-text-warning',
			);
		}

		$map = array(
			'new'     => array(
				'label' => __( 'New', 'my-advanced-self-hosted-mail-gateway' ),
				'class' => 'wpio-text-warning',
			),
			'sending' => array(
				'label' => __( 'Sending', 'my-advanced-self-hosted-mail-gateway' ),
				'class' => 'wpio-text-warning',
			),
			'sent'    => array(
				'label' => __( 'Sent', 'my-advanced-self-hosted-mail-gateway' ),
				'class' => 'wpio-text-success',
			),
			'retry'   => array(
				'label' => __( 'Retry', 'my-advanced-self-hosted-mail-gateway' ),
				'class' => 'wpio-text-warning',
			),
			'error'   => array(
				'label' => __( 'Error', 'my-advanced-self-hosted-mail-gateway' ),
				'class' => 'wpio-text-danger',
			),
		);
		if ( isset( $map[ $status ] ) ) {
			return $map[ $status ];
		}
		return array(
			'label' => $status !== '' ? $status : '—',
			'class' => '',
		);
	}

	/**
	 * Format gateway column text.
	 *
	 * @param string $api_response Response.
	 * @param string $status       Status.
	 * @return string
	 */
	private static function format_api_response_display( $api_response, $status = '' ) {
		$api_response = trim( (string) $api_response );
		$status       = (string) $status;

		if ( wpmail_io_client::is_offline_held_row( $status, $api_response )
			|| wpmail_io_client::is_offline_held_response( $api_response ) ) {
			return __( 'Offline', 'my-advanced-self-hosted-mail-gateway' );
		}
		if ( $api_response === '' ) {
			return '—';
		}
		if ( wpmail_io_client::is_accepted_api_response( $api_response ) ) {
			return wpmail_io_client::$accepted_api_response;
		}
		if ( strlen( $api_response ) > 120 ) {
			return substr( $api_response, 0, 120 ) . '…';
		}
		return $api_response;
	}

	/**
	 * Count serialized attachments.
	 *
	 * @param string $attachments_raw Raw DB value.
	 * @return int
	 */
	private static function count_attachments( $attachments_raw ) {
		if ( $attachments_raw === null || $attachments_raw === '' ) {
			return 0;
		}
		$attachments = maybe_unserialize( $attachments_raw );
		if ( ! is_array( $attachments ) ) {
			return 0;
		}
		return count( $attachments );
	}

	/**
	 * Full queue page.
	 *
	 * @return string
	 */
	public static function render_full_queue_page() {
		wpmail_io_client::recover_stuck_sending();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin GET navigation.
		$page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$data = wpmail_io_client::get_queue_emails( $page, 20 );
		$rows = $data['rows'];
		$total = $data['total'];
		$total_pages = $data['total_pages'];
		$back_url = self::get_admin_url();

		ob_start();
		?>
		<h1><?php esc_html_e( 'Mail queue', 'my-advanced-self-hosted-mail-gateway' ); ?></h1>
		<?php echo self::get_queue_cleared_notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper. ?>
		<p class="wpio-back-link"><a href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( '← Back to Email API settings', 'my-advanced-self-hosted-mail-gateway' ); ?></a></p>
		<hr>
		<div class="wpio-row">
			<div class="wpio-col-10">
				<div class="wpio-panel wpio-recent-panel">
					<div class="wpio-panel-title"><?php esc_html_e( 'Full local mail queue', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
					<div class="wpio-panel-body">
						<table class="wpio-table wpio-recent-table" width="100%">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Date', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Subject', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Recipient', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Status', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Gateway', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'my-advanced-self-hosted-mail-gateway' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php if ( count( $rows ) === 0 ) : ?>
								<tr><td colspan="6" class="wpio-recent-empty"><?php esc_html_e( 'The local mail queue is empty.', 'my-advanced-self-hosted-mail-gateway' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $rows as $row ) : ?>
									<?php
									$email_id     = (int) $row['email_id'];
									$date_display = ! empty( $row['created_datetime'] ) ? mysql2date( 'H:i:s d.m.Y', $row['created_datetime'] ) : '—';
									$row_status   = isset( $row['status'] ) ? $row['status'] : '';
									$row_api      = isset( $row['api_response'] ) ? $row['api_response'] : '';
									$row_notes    = isset( $row['notes'] ) ? trim( (string) $row['notes'] ) : '';
									$status_info  = self::format_queue_status( $row_status, $row_api );
									$gateway_text = self::format_api_response_display( $row_api, $row_status );
									$view_url     = self::get_admin_url(
										array(
											'view'     => 'email',
											'email_id' => $email_id,
											'from'     => 'queue',
											'paged'    => $page,
										)
									);
									?>
									<tr>
										<td><?php echo esc_html( $date_display ); ?></td>
										<td><?php echo esc_html( isset( $row['subject'] ) ? $row['subject'] : '' ); ?></td>
										<td>
											<?php echo esc_html( isset( $row['to'] ) ? $row['to'] : '' ); ?>
											<?php if ( $row_notes !== '' ) : ?>
												<div class="wpio-queue-notes"><?php echo esc_html( $row_notes ); ?></div>
											<?php endif; ?>
										</td>
										<td><span class="<?php echo esc_attr( $status_info['class'] ); ?>"><?php echo esc_html( $status_info['label'] ); ?></span></td>
										<td><?php echo esc_html( $gateway_text ); ?></td>
										<td class="wpio-actions-cell"><a href="<?php echo esc_url( $view_url ); ?>"><?php esc_html_e( 'View', 'my-advanced-self-hosted-mail-gateway' ); ?></a></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
							</tbody>
						</table>
						<div class="wpio-queue-footer" style="display:flex;flex-wrap:nowrap;align-items:center;justify-content:space-between;gap:12px;margin-top:16px;padding-top:12px;border-top:1px solid #e7e7e7;">
							<div class="wpio-queue-footer-left">
								<?php if ( $total_pages > 1 ) : ?>
									<div class="wpio-pagination" style="margin-top:0;padding-top:0;border-top:none;">
										<?php if ( $page > 1 ) : ?>
											<a class="wpio-page-link" href="<?php echo esc_url( self::get_admin_url( array( 'view' => 'queue', 'paged' => $page - 1 ) ) ); ?>"><?php esc_html_e( '« Previous', 'my-advanced-self-hosted-mail-gateway' ); ?></a>
										<?php endif; ?>
										<span class="wpio-page-info">
											<?php
											printf(
												/* translators: 1: current page, 2: total pages, 3: total emails */
												esc_html__( 'Page %1$s of %2$s (%3$s emails)', 'my-advanced-self-hosted-mail-gateway' ),
												esc_html( (string) $page ),
												esc_html( (string) $total_pages ),
												esc_html( (string) $total )
											);
											?>
										</span>
										<?php if ( $page < $total_pages ) : ?>
											<a class="wpio-page-link" href="<?php echo esc_url( self::get_admin_url( array( 'view' => 'queue', 'paged' => $page + 1 ) ) ); ?>"><?php esc_html_e( 'Next »', 'my-advanced-self-hosted-mail-gateway' ); ?></a>
										<?php endif; ?>
									</div>
								<?php elseif ( $total > 0 ) : ?>
									<div class="wpio-pagination" style="margin-top:0;padding-top:0;border-top:none;"><span class="wpio-page-info"><?php echo esc_html( sprintf( /* translators: %s: email count */ __( '%s emails', 'my-advanced-self-hosted-mail-gateway' ), (string) $total ) ); ?></span></div>
								<?php endif; ?>
							</div>
							<?php echo self::render_queue_action_buttons( 'queue' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper. ?>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Email detail page.
	 *
	 * @return string
	 */
	public static function render_email_detail_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin GET navigation.
		$email_id = isset( $_GET['email_id'] ) ? (int) $_GET['email_id'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from_queue = ( isset( $_GET['from'] ) && sanitize_key( wp_unslash( $_GET['from'] ) ) === 'queue' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$queue_page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$back_url   = $from_queue
			? self::get_admin_url(
				array(
					'view'  => 'queue',
					'paged' => $queue_page,
				)
			)
			: self::get_admin_url();
		$back_label = $from_queue
			? __( '← Back to mail queue', 'my-advanced-self-hosted-mail-gateway' )
			: __( '← Back to Email API settings', 'my-advanced-self-hosted-mail-gateway' );

		$notice_html = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['resent'] ) && sanitize_text_field( wp_unslash( $_GET['resent'] ) ) === '1' ) {
			$notice_html = '<div class="wpio-notice wpio-notice-success">' . esc_html__( 'Email queued for resend. It will be sent on the next request.', 'my-advanced-self-hosted-mail-gateway' ) . '</div>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( isset( $_GET['resend_error'] ) && sanitize_text_field( wp_unslash( $_GET['resend_error'] ) ) === '1' ) {
			$notice_html = '<div class="wpio-notice wpio-notice-error">' . esc_html__( 'Could not resend this email. Check that the plugin is active and not in offline mode.', 'my-advanced-self-hosted-mail-gateway' ) . '</div>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( isset( $_GET['forwarded'] ) && sanitize_text_field( wp_unslash( $_GET['forwarded'] ) ) === '1' ) {
			$notice_html = '<div class="wpio-notice wpio-notice-success">' . esc_html__( 'Email queued for forward. It will be sent on the next request.', 'my-advanced-self-hosted-mail-gateway' ) . '</div>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( isset( $_GET['forward_error'] ) && sanitize_text_field( wp_unslash( $_GET['forward_error'] ) ) === '1' ) {
			$notice_html = '<div class="wpio-notice wpio-notice-error">' . esc_html__( 'Could not forward this email. Check the recipient address and that the plugin is active and not in offline mode.', 'my-advanced-self-hosted-mail-gateway' ) . '</div>';
		}

		wpmail_io_client::recover_stuck_sending();

		$email = wpmail_io_client::get_email_by_id( $email_id );
		if ( $email === null ) {
			ob_start();
			?>
			<h1><?php esc_html_e( 'Email detail', 'my-advanced-self-hosted-mail-gateway' ); ?></h1>
			<p class="wpio-back-link"><a href="<?php echo esc_url( $back_url ); ?>"><?php echo esc_html( $back_label ); ?></a></p>
			<hr>
			<?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<div class="wpio-notice wpio-notice-error"><?php esc_html_e( 'Email not found.', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
			<?php
			return ob_get_clean();
		}

		$date_display = ! empty( $email['created_datetime'] )
			? mysql2date( 'H:i:s d.m.Y', $email['created_datetime'] )
			: '—';
		$row_status   = isset( $email['status'] ) ? $email['status'] : '';
		$row_api      = isset( $email['api_response'] ) ? $email['api_response'] : '';
		$status_info  = self::format_queue_status( $row_status, $row_api );
		$headers      = isset( $email['headers'] ) ? (string) $email['headers'] : '';
		$message      = isset( $email['message'] ) ? (string) $email['message'] : '';
		$attachment_count = self::count_attachments( isset( $email['attachments'] ) ? $email['attachments'] : '' );
		$gateway_text = self::format_api_response_display( $row_api, $row_status );
		$response_at  = ! empty( $email['response_datetime'] )
			? mysql2date( 'H:i:s d.m.Y', $email['response_datetime'] )
			: '—';
		$email_notes  = isset( $email['notes'] ) ? trim( (string) $email['notes'] ) : '';

		$looks_like_html = ( stripos( $message, '<html' ) !== false )
			|| ( stripos( $message, '<body' ) !== false )
			|| ( preg_match( '/<(p|div|br|table|h[1-6])\b/i', $message ) === 1 );
		$message_label = $looks_like_html
			? __( 'Message (source)', 'my-advanced-self-hosted-mail-gateway' )
			: __( 'Message', 'my-advanced-self-hosted-mail-gateway' );

		$current_gateway = wpmail_io_client::get_option( 'gateway_server' );
		$is_offline      = ( $current_gateway === 'offline' || $current_gateway === false || $current_gateway === '' );
		$is_active       = ( (int) wpmail_io_client::get_option( 'is_active' ) === 1 );
		$can_resend      = ( ! $is_offline && $is_active );

		ob_start();
		?>
		<h1><?php echo esc_html( sprintf( /* translators: %s: email id */ __( 'Email #%s', 'my-advanced-self-hosted-mail-gateway' ), (string) $email_id ) ); ?></h1>
		<p class="wpio-back-link"><a href="<?php echo esc_url( $back_url ); ?>"><?php echo esc_html( $back_label ); ?></a></p>
		<hr>
		<?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<div class="wpio-row">
			<div class="wpio-col-10">
				<div class="wpio-panel wpio-recent-panel">
					<div class="wpio-panel-title"><?php esc_html_e( 'Email detail', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
					<div class="wpio-panel-body wpio-email-detail">
						<div class="wpio-detail-grid">
							<div class="wpio-detail-item">
								<div class="wpio-detail-label"><?php esc_html_e( 'Date', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								<div><?php echo esc_html( $date_display ); ?></div>
							</div>
							<div class="wpio-detail-item">
								<div class="wpio-detail-label"><?php esc_html_e( 'Status', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								<div><span class="<?php echo esc_attr( $status_info['class'] ); ?>"><?php echo esc_html( $status_info['label'] ); ?></span></div>
							</div>
							<div class="wpio-detail-item">
								<div class="wpio-detail-label"><?php esc_html_e( 'Recipient', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								<div><?php echo esc_html( isset( $email['to'] ) ? $email['to'] : '' ); ?></div>
							</div>
							<div class="wpio-detail-item">
								<div class="wpio-detail-label"><?php esc_html_e( 'Subject', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								<div><?php echo esc_html( isset( $email['subject'] ) ? $email['subject'] : '' ); ?></div>
							</div>
							<div class="wpio-detail-item">
								<div class="wpio-detail-label"><?php esc_html_e( 'Gateway response', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								<div><?php echo esc_html( $gateway_text ); ?></div>
							</div>
							<div class="wpio-detail-item">
								<div class="wpio-detail-label"><?php esc_html_e( 'Response time', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								<div><?php echo esc_html( $response_at ); ?></div>
							</div>
							<div class="wpio-detail-item">
								<div class="wpio-detail-label"><?php esc_html_e( 'Attachments', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
								<div><?php echo esc_html( (string) $attachment_count ); ?></div>
							</div>
							<?php if ( $email_notes !== '' ) : ?>
								<div class="wpio-detail-item wpio-detail-item-wide">
									<div class="wpio-detail-label"><?php esc_html_e( 'Notes', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
									<div><?php echo esc_html( $email_notes ); ?></div>
								</div>
							<?php endif; ?>
						</div>

						<div class="wpio-detail-section">
							<div class="wpio-detail-label"><?php esc_html_e( 'Headers', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
							<pre class="wpio-email-pre"><?php echo esc_html( $headers !== '' ? $headers : '(none)' ); ?></pre>
						</div>

						<div class="wpio-detail-section">
							<div class="wpio-detail-label"><?php echo esc_html( $message_label ); ?></div>
							<pre class="wpio-email-pre"><?php echo esc_html( $message ); ?></pre>
						</div>

						<div class="wpio-detail-actions">
							<a class="wpio-btn wpio-btn-lg wpio-btn-back-icon" href="<?php echo esc_url( $back_url ); ?>" title="<?php echo esc_attr( $back_label ); ?>" aria-label="<?php echo esc_attr( $back_label ); ?>">←</a>
							<?php if ( $can_resend ) : ?>
								<form method="post" action="" class="wpio-resend-form">
									<input type="hidden" name="wpmail_io_action" value="resend_email">
									<input type="hidden" name="email_id" value="<?php echo esc_attr( (string) $email_id ); ?>">
									<input type="hidden" name="from" value="<?php echo esc_attr( $from_queue ? 'queue' : '' ); ?>">
									<input type="hidden" name="paged" value="<?php echo esc_attr( (string) $queue_page ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wp-mail-io-resend' ) ); ?>">
									<button type="submit" class="wpio-btn wpio-btn-lg wpio-btn-primary"><?php esc_html_e( 'Resend', 'my-advanced-self-hosted-mail-gateway' ); ?></button>
								</form>
								<span class="wpio-detail-actions-sep" aria-hidden="true"></span>
								<form method="post" action="" class="wpio-forward-form">
									<input type="hidden" name="wpmail_io_action" value="forward_email">
									<input type="hidden" name="email_id" value="<?php echo esc_attr( (string) $email_id ); ?>">
									<input type="hidden" name="from" value="<?php echo esc_attr( $from_queue ? 'queue' : '' ); ?>">
									<input type="hidden" name="paged" value="<?php echo esc_attr( (string) $queue_page ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wp-mail-io-forward' ) ); ?>">
									<label class="screen-reader-text" for="wpio-forward-to"><?php esc_html_e( 'Forward to email address', 'my-advanced-self-hosted-mail-gateway' ); ?></label>
									<input type="email" name="forward_to" id="wpio-forward-to" class="wpio-forward-input" value="" placeholder="<?php esc_attr_e( 'Forward to…', 'my-advanced-self-hosted-mail-gateway' ); ?>" required>
									<button type="submit" class="wpio-btn wpio-btn-lg wpio-btn-secondary"><?php esc_html_e( 'Forward', 'my-advanced-self-hosted-mail-gateway' ); ?></button>
								</form>
							<?php elseif ( $is_offline ) : ?>
								<div class="wpio-notice wpio-notice-warning wpio-detail-actions-notice"><?php esc_html_e( 'Resend and Forward are unavailable while the plugin is in offline mode.', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
							<?php else : ?>
								<div class="wpio-notice wpio-notice-warning wpio-detail-actions-notice"><?php esc_html_e( 'Resend and Forward are unavailable while the plugin is inactive.', 'my-advanced-self-hosted-mail-gateway' ); ?></div>
							<?php endif; ?>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}
