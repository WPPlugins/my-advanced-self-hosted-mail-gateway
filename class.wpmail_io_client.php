<?php
/**
 * Core client: settings, queue, API calls.
 *
 * @package WPMail_IO_Client
 */

defined( 'ABSPATH' ) || exit;

/**
 * WPMail.io client runtime.
 */
class wpmail_io_client {

	/**
	 * Option name for per-site settings.
	 *
	 * @var string
	 */
	public static $wp_option_name = 'wpmail_io_settings';

	/**
	 * Log table suffix (prefixed with $wpdb->prefix).
	 *
	 * @var string
	 */
	public static $mail_log_table = 'wpmail_io_log';

	/**
	 * Offline hold message stored in api_response.
	 *
	 * @var string
	 */
	public static $offline_api_response = 'Held offline (local queue)';

	/**
	 * Accepted gateway response label.
	 *
	 * @var string
	 */
	public static $accepted_api_response = 'Accepted by gateway';

	/**
	 * Cached settings array.
	 *
	 * @var array|null
	 */
	public static $settings;

	/**
	 * Default settings for a site.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'key1'                           => '',
			'key2'                           => '',
			'gateway_server'                 => 'api.wpmail.io',
			'gateway_url'                    => 'api.wpmail.io',
			'is_active'                      => 0,
			'keys_valid'                     => 0,
			'delete_dbtable_on_deactivation' => 0,
		);
	}

	/**
	 * Load settings for the current blog.
	 */
	public static function load_settings() {
		$stored = get_option( self::$wp_option_name, false );
		if ( ! is_array( $stored ) ) {
			self::$settings = self::default_settings();
			return;
		}
		self::$settings = array_merge( self::default_settings(), $stored );
	}

	/**
	 * Persist settings for the current blog (do not autoload — contains API keys).
	 */
	public static function save_settings() {
		if ( ! is_array( self::$settings ) ) {
			self::load_settings();
		}
		$option = self::$wp_option_name;
		if ( false === get_option( $option, false ) ) {
			add_option( $option, self::$settings, '', false );
		} else {
			update_option( $option, self::$settings, false );
		}
	}

	/**
	 * Whether a local filesystem path is an allowed wp_mail attachment.
	 * Only regular files under the uploads basedir are accepted.
	 *
	 * @param string $path Candidate path.
	 * @return bool
	 */
	public static function is_allowed_attachment_path( $path ) {
		if ( ! is_string( $path ) || $path === '' ) {
			return false;
		}
		if ( ! file_exists( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return false;
		}

		$base = realpath( $uploads['basedir'] );
		$real = realpath( $path );
		if ( false === $base || false === $real ) {
			return false;
		}

		$base = wp_normalize_path( $base );
		$real = wp_normalize_path( $real );
		$base = untrailingslashit( $base );

		return ( $real === $base || str_starts_with( $real, $base . '/' ) );
	}

	/**
	 * Prefixed log table name for the current blog.
	 *
	 * @return string
	 */
	public static function db_table_name() {
		global $wpdb;
		return $wpdb->prefix . self::$mail_log_table;
	}

	/**
	 * Option name helper.
	 *
	 * @return string
	 */
	public static function wp_option_name() {
		return self::$wp_option_name;
	}

	/**
	 * Get one setting value.
	 *
	 * @param string $opt Option key.
	 * @return mixed
	 */
	public static function get_option( $opt ) {
		if ( ! is_array( self::$settings ) ) {
			self::load_settings();
		}

		if ( isset( self::$settings[ $opt ] ) ) {
			return self::$settings[ $opt ];
		}
		return false;
	}

	/**
	 * Truncate text for DB/display.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max length.
	 * @return string
	 */
	private static function truncate_text( $text, $max ) {
		$text = (string) $text;
		if ( function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $text ) > $max ) {
				return mb_substr( $text, 0, $max );
			}
			return $text;
		}
		if ( strlen( $text ) > $max ) {
			return substr( $text, 0, $max );
		}
		return $text;
	}

	/**
	 * Drop legacy wp_options cache; Last 10 now reads the log table.
	 */
	public static function cleanup_legacy_recent_option() {
		delete_option( 'wpmail_io_recent' );
	}

	/**
	 * Whether the current site is in offline / local-queue mode.
	 *
	 * @return bool
	 */
	public static function is_offline_gateway() {
		$gateway_server = self::get_option( 'gateway_server' );
		return ( $gateway_server === 'offline' || $gateway_server === false || $gateway_server === '' );
	}

	/**
	 * Whether api_response marks an offline hold.
	 *
	 * @param string $api_response Response text.
	 * @return bool
	 */
	public static function is_offline_held_response( $api_response ) {
		$api_response = trim( (string) $api_response );
		return ( $api_response === self::$offline_api_response );
	}

	/**
	 * Whether api_response means the gateway accepted the mail.
	 *
	 * @param string $api_response Response text.
	 * @return bool
	 */
	public static function is_accepted_api_response( $api_response ) {
		$api_response = trim( (string) $api_response );
		if ( $api_response === '' ) {
			return false;
		}
		if ( $api_response === self::$accepted_api_response ) {
			return true;
		}
		// Legacy print_r blobs from older plugin versions.
		if ( stripos( $api_response, 'Array' ) === 0 && stripos( $api_response, '[status] => 1' ) !== false ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a queue row is held offline.
	 *
	 * @param string $status       Status.
	 * @param string $api_response Response text.
	 * @return bool
	 */
	public static function is_offline_held_row( $status, $api_response ) {
		$status       = (string) $status;
		$api_response = trim( (string) $api_response );
		if ( $status !== 'new' ) {
			return false;
		}
		if ( self::is_offline_held_response( $api_response ) ) {
			return true;
		}
		if ( $api_response === '' && self::is_offline_gateway() ) {
			return true;
		}
		return false;
	}

	/**
	 * Repair stuck sending rows so the UI and queue stay consistent.
	 *
	 * @return int Number of rows fixed.
	 */
	public static function recover_stuck_sending() {
		global $wpdb;
		$table = self::db_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT email_id, api_response FROM %i WHERE status = %s',
				$table,
				'sending'
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || count( $rows ) === 0 ) {
			return 0;
		}

		$fixed = 0;
		foreach ( $rows as $row ) {
			$email_id     = (int) $row['email_id'];
			$api_response = isset( $row['api_response'] ) ? $row['api_response'] : '';
			if ( self::is_accepted_api_response( $api_response ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
				$ok = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET status = %s, process_id = %d, api_response = %s WHERE email_id = %d AND status = %s',
						$table,
						'sent',
						0,
						self::$accepted_api_response,
						$email_id,
						'sending'
					)
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
				$ok = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET status = %s, process_id = %d WHERE email_id = %d AND status = %s',
						$table,
						'new',
						0,
						$email_id,
						'sending'
					)
				);
			}
			if ( $ok !== false && (int) $ok > 0 ) {
				++$fixed;
			}
		}
		return $fixed;
	}

	/**
	 * Fetch one email row by ID.
	 *
	 * @param int $email_id Email ID.
	 * @return array|null
	 */
	public static function get_email_by_id( $email_id ) {
		global $wpdb;
		$email_id = (int) $email_id;
		if ( $email_id < 1 ) {
			return null;
		}
		$table = self::db_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE email_id = %d',
				$table,
				$email_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Paginated queue listing.
	 *
	 * @param int $page     Page number.
	 * @param int $per_page Per page.
	 * @return array
	 */
	public static function get_queue_emails( $page = 1, $per_page = 20 ) {
		global $wpdb;
		$page     = max( 1, (int) $page );
		$per_page = max( 1, (int) $per_page );
		$offset   = ( $page - 1 ) * $per_page;
		$table = self::db_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT email_id, `to`, subject, created_datetime, status, api_response, response_datetime, notes
				FROM %i
				ORDER BY email_id DESC
				LIMIT %d OFFSET %d',
				$table,
				$per_page,
				$offset
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		return array(
			'rows'        => $rows,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $total > 0 ? (int) ceil( $total / $per_page ) : 1,
		);
	}

	/**
	 * Count locally pending queue rows (new / sending / retry).
	 *
	 * Local DB only — no remote gateway request.
	 *
	 * @return int
	 */
	public static function get_pending_queue_count() {
		global $wpdb;
		$table = self::db_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read live rows.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status IN ('new', 'sending', 'retry')",
				$table
			)
		);

		return max( 0, $count );
	}

	/**
	 * Delete every row from the current site's mail queue.
	 *
	 * @return int Number of rows deleted.
	 */
	public static function wipe_queue() {
		global $wpdb;
		$table = self::db_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i', $table )
		);
		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Delete queue rows whose status is in the given list.
	 *
	 * @param string[] $statuses Status values to delete.
	 * @return int Number of rows deleted.
	 */
	public static function delete_queue_by_status( $statuses ) {
		global $wpdb;

		if ( ! is_array( $statuses ) || empty( $statuses ) ) {
			return 0;
		}

		$clean = array();
		foreach ( $statuses as $status ) {
			$status = sanitize_key( (string) $status );
			if ( $status !== '' ) {
				$clean[] = $status;
			}
		}
		$clean = array_values( array_unique( $clean ) );
		if ( empty( $clean ) ) {
			return 0;
		}

		$table        = self::db_table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $clean ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom mail queue table; IN() placeholders built from count($clean).
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE status IN ({$placeholders})",
				$table,
				...$clean
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Delete all successfully sent queue rows for the current site.
	 *
	 * @return int Number of rows deleted.
	 */
	public static function delete_sent_emails() {
		return self::delete_queue_by_status( array( 'sent' ) );
	}

	/**
	 * Delete unsent queue rows (everything except sent and error).
	 *
	 * @return int Number of rows deleted.
	 */
	public static function delete_unsent_emails() {
		global $wpdb;
		$table = self::db_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE status NOT IN (%s, %s)',
				$table,
				'sent',
				'error'
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Delete queue rows that failed with an error status.
	 *
	 * @return int Number of rows deleted.
	 */
	public static function delete_error_emails() {
		return self::delete_queue_by_status( array( 'error' ) );
	}

	/**
	 * Queue an existing email for resend.
	 *
	 * @param int $email_id Email ID.
	 * @return array
	 */
	public static function resend_email( $email_id ) {
		global $wpdb;
		$email_id = (int) $email_id;
		if ( $email_id < 1 ) {
			return array(
				'ok'    => false,
				'error' => 'Invalid email.',
			);
		}

		$gateway_server = self::get_option( 'gateway_server' );
		$is_active      = (int) self::get_option( 'is_active' );
		if ( $gateway_server === 'offline' || $gateway_server === false || $gateway_server === '' ) {
			return array(
				'ok'    => false,
				'error' => 'Resend is not available in offline mode.',
			);
		}
		if ( $is_active !== 1 ) {
			return array(
				'ok'    => false,
				'error' => 'Plugin must be active to resend.',
			);
		}

		$email = self::get_email_by_id( $email_id );
		if ( $email === null ) {
			return array(
				'ok'    => false,
				'error' => 'Email not found.',
			);
		}

		$table = self::db_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s, process_id = %d, api_response = %s, response_datetime = NULL
				WHERE email_id = %d',
				$table,
				'new',
				0,
				'',
				$email_id
			)
		);

		if ( $updated === false ) {
			return array(
				'ok'    => false,
				'error' => 'Could not update email.',
			);
		}

		return array( 'ok' => true );
	}

	/**
	 * Clone an existing email into a new queue row for a different recipient.
	 *
	 * @param int    $email_id Source email ID.
	 * @param string $to       New recipient address.
	 * @return array
	 */
	public static function forward_email( $email_id, $to ) {
		global $wpdb;
		$email_id = (int) $email_id;
		$to       = sanitize_email( is_string( $to ) ? $to : '' );

		if ( $email_id < 1 ) {
			return array(
				'ok'    => false,
				'error' => 'Invalid email.',
			);
		}
		if ( $to === '' || ! is_email( $to ) ) {
			return array(
				'ok'    => false,
				'error' => 'Invalid recipient address.',
			);
		}

		$gateway_server = self::get_option( 'gateway_server' );
		$is_active      = (int) self::get_option( 'is_active' );
		if ( $gateway_server === 'offline' || $gateway_server === false || $gateway_server === '' ) {
			return array(
				'ok'    => false,
				'error' => 'Forward is not available in offline mode.',
			);
		}
		if ( $is_active !== 1 ) {
			return array(
				'ok'    => false,
				'error' => 'Plugin must be active to forward.',
			);
		}

		$email = self::get_email_by_id( $email_id );
		if ( $email === null ) {
			return array(
				'ok'    => false,
				'error' => 'Email not found.',
			);
		}

		$table      = self::db_table_name();
		$new_notes  = sprintf( 'Forwarded from #%d', $email_id );
		$insert_row = array(
			'to'               => $to,
			'subject'          => isset( $email['subject'] ) ? $email['subject'] : '',
			'message'          => isset( $email['message'] ) ? $email['message'] : '',
			'headers'          => isset( $email['headers'] ) ? $email['headers'] : '',
			'attachments'      => isset( $email['attachments'] ) ? $email['attachments'] : '',
			'created_datetime' => current_time( 'mysql' ),
			'process_id'       => 0,
			'status'           => 'new',
			'api_response'      => '',
			'notes'            => $new_notes,
			'is_forwarded'     => 1,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom mail queue table; must read/write live rows.
		$inserted = $wpdb->insert( $table, $insert_row );
		if ( $inserted === false ) {
			return array(
				'ok'    => false,
				'error' => 'Could not create forwarded email.',
			);
		}

		$new_email_id = (int) $wpdb->insert_id;
		if ( $new_email_id < 1 ) {
			return array(
				'ok'    => false,
				'error' => 'Could not create forwarded email.',
			);
		}

		$forward_note = sprintf( 'Forwarded to %s (#%d)', $to, $new_email_id );
		$existing     = isset( $email['notes'] ) ? trim( (string) $email['notes'] ) : '';
		$source_notes = $existing === '' ? $forward_note : $existing . '; ' . $forward_note;
		$source_notes = self::truncate_text( $source_notes, 255 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$updated = $wpdb->update(
			$table,
			array( 'notes' => $source_notes ),
			array( 'email_id' => $email_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( $updated === false ) {
			return array(
				'ok'    => false,
				'error' => 'Forwarded email created but could not update source notes.',
			);
		}

		return array(
			'ok'           => true,
			'new_email_id' => $new_email_id,
		);
	}

	/**
	 * Sanitize a gateway hostname (optional :port).
	 *
	 * @param string $host Raw host.
	 * @return string
	 */
	public static function sanitize_gateway_host( $host ) {
		$host = trim( (string) $host );
		$host = preg_replace( '#^https?://#i', '', $host );
		$host = preg_replace( '#/.*$#', '', $host );
		$host = rtrim( $host, '/' );
		$host = strtolower( $host );
		if ( $host === '' || ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]+)?$/i', $host ) ) {
			return '';
		}
		return $host;
	}

	/**
	 * Resolve API hostname for the current site settings.
	 *
	 * @return string
	 */
	public static function resolve_api_host() {
		$gateway_server = self::get_option( 'gateway_server' );
		if ( $gateway_server === 'offline' || $gateway_server === false || $gateway_server === '' ) {
			return '';
		}
		if ( $gateway_server === 'self-hosted' ) {
			return self::sanitize_gateway_host( self::get_option( 'gateway_url' ) );
		}
		if ( $gateway_server === 'api.wpmail.io' ) {
			return 'api.wpmail.io';
		}
		return self::sanitize_gateway_host( $gateway_server );
	}

	/**
	 * Call the remote API.
	 *
	 * @param string $f              API function name.
	 * @param array  $request_params Body params.
	 * @return array|false
	 */
	public static function call_api( $f, $request_params = array() ) {
		$api_gateway = self::get_option( 'gateway_server' );
		$api_key1    = self::get_option( 'key1' );
		$api_key2    = self::get_option( 'key2' );

		if ( $api_key1 === '' || $api_key2 === '' || $api_gateway === 'offline' ) {
			return array( 'status' => 'error' );
		}

		$api_host = self::resolve_api_host();
		if ( $api_host === '' ) {
			return array( 'status' => 'error' );
		}

		$request_params['key1'] = $api_key1;
		$request_params['key2'] = $api_key2;

		$args = array(
			'method'      => 'POST',
			'timeout'     => 45,
			'redirection' => 5,
			'httpversion' => '1.0',
			'blocking'    => true,
			'headers'     => array(),
			'body'        => $request_params,
			'cookies'     => array(),
		);

		$response = wp_remote_post( 'https://' . $api_host . '/api/' . $f, $args );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		if ( isset( $response['response']['code'] ) && (int) $response['response']['code'] === 200 ) {
			return json_decode( $response['body'], true );
		}
		return false;
	}

	/**
	 * Validate API keys against the gateway.
	 *
	 * @return array|false
	 */
	public static function validate_instance() {
		return self::call_api( 'validate' );
	}

	/**
	 * Queue an outbound email locally.
	 *
	 * @param string|array $to          Recipients.
	 * @param string       $subject     Subject.
	 * @param string       $message     Body.
	 * @param string|array $headers     Headers.
	 * @param string|array $attachments Attachments.
	 * @return bool
	 */
	public static function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		if ( get_option( self::$wp_option_name, false ) === false ) {
			wpmail_io_wpadmin::install_for_blog();
			self::load_settings();
		}

		$mail_attachments = array();

		if ( is_array( $attachments ) ) {
			if ( count( $attachments ) > 0 ) {
				foreach ( $attachments as $a ) {
					if ( self::is_allowed_attachment_path( $a ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading allowlisted local attachment from wp_mail.
						$mail_attachments[] = base64_encode( file_get_contents( $a ) );
					}
				}
			}
		} elseif ( is_string( $attachments ) && strlen( $attachments ) > 0 ) {
			if ( self::is_allowed_attachment_path( $attachments ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading allowlisted local attachment from wp_mail.
				$mail_attachments[] = base64_encode( file_get_contents( $attachments ) );
			}
		}

		global $wpdb;
		$to_for_db  = is_array( $to ) ? implode( ', ', $to ) : $to;
		$is_offline = self::is_offline_gateway();
		$insert_row = array(
			'to'               => $to_for_db,
			'subject'          => $subject,
			'message'          => $message,
			'headers'          => is_array( $headers ) ? implode( "\n", $headers ) : $headers,
			'attachments'      => serialize( $mail_attachments ),
			'created_datetime' => current_time( 'mysql' ),
			'status'           => 'new',
		);
		if ( $is_offline ) {
			$insert_row['api_response'] = self::$offline_api_response;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom mail queue table; must read/write live rows.
		$wpdb->insert( self::db_table_name(), $insert_row );
		$inserted_email_id = (int) $wpdb->insert_id;

		return ( $inserted_email_id > 0 );
	}

	/**
	 * Process one pending queue row for the current blog.
	 *
	 * @return bool
	 */
	public static function process_queue() {
		global $wpdb;

		if ( get_option( self::$wp_option_name, false ) === false ) {
			wpmail_io_wpadmin::install_for_blog();
			self::load_settings();
		}

		$gateway_server = self::get_option( 'gateway_server' );
		$is_active      = (int) self::get_option( 'is_active' );
		if ( $gateway_server === 'offline' || $is_active !== 1 ) {
			return true;
		}

		self::recover_stuck_sending();

		$process_key = wp_rand( 100, 100000 );
		$table       = self::db_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET process_id = %d WHERE email_id IN (
					SELECT email_id FROM (
						SELECT email_id FROM %i
						WHERE status = %s AND process_id = %d
						ORDER BY email_id ASC
						LIMIT 1
					) tmp
				)',
				$table,
				$process_key,
				$table,
				'new',
				0
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
		$data = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT email_id FROM %i WHERE process_id = %d',
				$table,
				$process_key
			),
			ARRAY_A
		);
		if ( ! is_array( $data ) || count( $data ) === 0 ) {
			return true;
		}

		foreach ( $data as $sending_email_id ) {
			$email_id = (int) $sending_email_id['email_id'];

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
			$wpdb->update(
				$table,
				array( 'status' => 'sending' ),
				array( 'email_id' => $email_id ),
				array( '%s' ),
				array( '%d' )
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
			$full_email = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE email_id = %d',
					$table,
					$email_id
				),
				ARRAY_A
			);

			$response = self::call_api( 'send', $full_email[0] );
			unset( $full_email );

			$accepted = is_array( $response ) && isset( $response['status'] ) && (int) $response['status'] === 1;
			$queue_status = $accepted ? 'sent' : 'error';
			if ( $accepted ) {
				$api_detail = self::$accepted_api_response;
			} elseif ( $response === false ) {
				$api_detail = 'Could not reach gateway';
			} elseif ( is_array( $response ) && isset( $response['error'] ) ) {
				$api_detail = self::truncate_text( (string) $response['error'], 200 );
			} elseif ( is_array( $response ) && isset( $response['status'] ) && $response['status'] === 'error' ) {
				$api_detail = 'Gateway offline or keys missing';
			} else {
				$api_detail = 'Gateway rejected the email';
			}

			$response_datetime = current_time( 'mysql' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom mail queue table; must read/write live rows.
			$wpdb->update(
				$table,
				array(
					'status'            => $queue_status,
					'api_response'      => self::truncate_text( $api_detail, 255 ),
					'response_datetime' => $response_datetime,
				),
				array( 'email_id' => $email_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		}

		return true;
	}
}
