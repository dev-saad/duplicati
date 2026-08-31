<?php
/**
 * Plugin Name: Duplicate Order Blocker Pro for WooCommerce
 * Description: Restricts the number of orders a customer can place within a specific timeframe with IP, Phone, and Email tracking.
 * Version: 1.0.0
 * Author: Saad Karim
 * Text Domain: duplicate-order-blocker
 * 
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class Duplicate_Order_Blocker_Pro {

	/**
	 * Instance of this class.
	 *
	 * @var Duplicate_Order_Blocker_Pro
	 */
	private static $instance = null;

	/**
	 * Return an instance of this class.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	public function __construct() {
		// 1. ADMIN SETTINGS PANEL
		add_action( 'admin_menu', array( $this, 'add_settings_page' ), 99 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// Plugin action links
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_plugin_action_links' ) );

		// 3. CHECKOUT VALIDATION & BLOCKING
		add_action( 'woocommerce_checkout_process', array( $this, 'prevent_duplicates_process' ) );

		// 4. ORDER PROCESSED (RECORD / INCREMENT LOCKS)
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'increment_order_locks' ), 10, 1 );
	}

	public function add_settings_page() {
		add_submenu_page(
			'woocommerce',
			'Order Blocker Settings',
			'Order Blocker',
			'manage_woocommerce',
			'dob-settings',
			array( $this, 'settings_page_html' )
		);
	}

	public function register_settings() {
		register_setting( 'dob_plugin_options', 'dob_tracking_methods' );
		register_setting( 'dob_plugin_options', 'dob_order_limit', array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'default'           => 1,
		) );
		register_setting( 'dob_plugin_options', 'dob_timeframe', array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'default'           => 12,
		) );
		register_setting( 'dob_plugin_options', 'dob_role_exclusion' );
		register_setting( 'dob_plugin_options', 'dob_blacklist_ips', 'sanitize_textarea_field' );
		register_setting( 'dob_plugin_options', 'dob_blacklist_phones', 'sanitize_textarea_field' );
		register_setting( 'dob_plugin_options', 'dob_blacklist_emails', 'sanitize_textarea_field' );
		register_setting( 'dob_plugin_options', 'dob_notice_message', 'wp_kses_post' );
		register_setting( 'dob_plugin_options', 'dob_per_product_message', 'sanitize_text_field' );
		register_setting( 'dob_plugin_options', 'dob_blocking_scope', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'global',
		) );
		register_setting( 'dob_plugin_options', 'dob_bd_phone_normalize', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		) );
	}

	public function settings_page_html() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		global $wpdb;
		$cleared_count = 0;

		// 1. Handle Deletion Logic
		if ( isset( $_POST['dob_clear_locks_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dob_clear_locks_nonce'] ) ), 'dob_clear_locks' ) ) {
			if ( isset( $_POST['clear_all'] ) ) {
				// Clear ALL locks using custom query
				$keys = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_dbl\_%' OR option_name LIKE '\_transient\_order\_limit\_%'" );
				foreach ( $keys as $key ) {
					$transient_name = str_replace( '_transient_', '', $key );
					delete_transient( $transient_name );
					$cleared_count++;
				}
				update_option( 'dob_active_logs', array() );
			} elseif ( isset( $_POST['clear_selected'] ) && ! empty( $_POST['lock_keys'] ) && is_array( $_POST['lock_keys'] ) ) {
				// Clear Selected locks (Updated for consolidated logs)
				$active_logs   = get_option( 'dob_active_logs', array() );
				$updated_logs  = array();
				$selected_indexes = array_map( 'intval', wp_unslash( $_POST['lock_keys'] ) );
				
				if ( is_array( $active_logs ) ) {
					foreach ( $active_logs as $index => $log ) {
						if ( in_array( $index, $selected_indexes, true ) ) {
							// This log was selected for deletion, remove its transients
							if ( isset( $log['lock_keys'] ) && is_array( $log['lock_keys'] ) ) {
								foreach ( $log['lock_keys'] as $key_to_delete ) {
									$transient_name = str_replace( '_transient_', '', $key_to_delete );
									delete_transient( $transient_name );
									$cleared_count++;
								}
							}
						} else {
							// Keep this log
							$updated_logs[] = $log;
						}
					}
				}
				update_option( 'dob_active_logs', $updated_logs );
			}
		}

		$current_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'settings';

		$tracking_methods = get_option( 'dob_tracking_methods', array( 'phone' ) );
		if ( ! is_array( $tracking_methods ) ) {
			$tracking_methods = array();
		}

		$order_limit = get_option( 'dob_order_limit', 1 );
		$timeframe   = get_option( 'dob_timeframe', 12 );

		$excluded_roles = get_option( 'dob_role_exclusion', array() );
		if ( ! is_array( $excluded_roles ) ) {
			$excluded_roles = array();
		}

		$blacklist_ips    = get_option( 'dob_blacklist_ips', '' );
		$blacklist_phones = get_option( 'dob_blacklist_phones', '' );
		$blacklist_emails = get_option( 'dob_blacklist_emails', '' );
		$notice_message   = get_option( 'dob_notice_message', '⚠️আপনার অর্ডারটি ইতিমধ্যে সাবমিট হয়েছে, অতি শীঘ্রই আপনার সাথে যোগাযোগ করা হবে।' );
		$per_product_msg  = get_option( 'dob_per_product_message', '⚠️ You have reached the order limit for {product_name} and cannot order it again at this time.' );
		$blocking_scope   = get_option( 'dob_blocking_scope', 'global' );

		// Fetch all WP roles for the exclusions multi-select
		$roles = wp_roles()->get_names();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php if ( $cleared_count > 0 ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php printf( esc_html__( 'Successfully cleared %d locks.', 'duplicate-order-blocker' ), $cleared_count ); ?></p>
				</div>
			<?php endif; ?>

			<h2 class="nav-tab-wrapper">
				<a href="?page=dob-settings&tab=settings" class="nav-tab <?php echo $current_tab === 'settings' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'duplicate-order-blocker' ); ?></a>
				<a href="?page=dob-settings&tab=logs" class="nav-tab <?php echo $current_tab === 'logs' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Active Locks (Logs)', 'duplicate-order-blocker' ); ?></a>
			</h2>

			<?php if ( $current_tab === 'settings' ) : ?>
				<form action="options.php" method="post">
					<?php
					settings_fields( 'dob_plugin_options' );
					do_settings_sections( 'dob_plugin_options' );
					?>
					<table class="form-table">
						<tr valign="top">
							<th scope="row">Tracking Methods</th>
							<td>
								<label>
									<input type="checkbox" name="dob_tracking_methods[]" value="phone" <?php checked( in_array( 'phone', $tracking_methods, true ) ); ?> /> 
									Phone Number
								</label><br>
								<label>
									<input type="checkbox" name="dob_tracking_methods[]" value="email" <?php checked( in_array( 'email', $tracking_methods, true ) ); ?> /> 
									Email Address
								</label><br>
								<label>
									<input type="checkbox" name="dob_tracking_methods[]" value="ip" <?php checked( in_array( 'ip', $tracking_methods, true ) ); ?> /> 
									IP Address
								</label>
								<p class="description">Select the methods used to track and block duplicate orders across the timeframe.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Bangladeshi Phone Normalization</th>
							<td>
								<label>
									<input type="checkbox" name="dob_bd_phone_normalize" value="yes" <?php checked( get_option( 'dob_bd_phone_normalize' ), 'yes' ); ?> />
									<strong>Enable Bangladeshi Number Normalization</strong>
								</label>
								<p class="description">
									When enabled, all of the following formats are treated as the same number before duplicate-checking:<br>
									<code>+8801XXXXXXXXX</code>, <code>8801XXXXXXXXX</code>, <code>01XXXXXXXXX</code>,
									<code>88001XXXXXXXXX</code>, <code>+88001XXXXXXXXX</code>, <code>001XXXXXXXXX</code>
								</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Blocking Scope</th>
							<td>
								<label>
									<input type="radio" name="dob_blocking_scope" value="global" <?php checked( $blocking_scope, 'global' ); ?> />
									<strong>Global Block:</strong> Block the user from placing ANY new orders if they reach the limit.
								</label><br>
								<label>
									<input type="radio" name="dob_blocking_scope" value="per-product" <?php checked( $blocking_scope, 'per-product' ); ?> />
									<strong>Per-Product Block:</strong> Only block the user from re-ordering the specific products they have already purchased. They can still buy other items.
								</label>
								<p class="description">Choose whether the limit applies to all orders or specific products only.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Allowed Orders (Limit)</th>
							<td>
								<input type="number" name="dob_order_limit" value="<?php echo esc_attr( $order_limit ); ?>" min="1" step="1" />
								<p class="description">How many orders a user is allowed to place using the tracked methods above.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Timeframe (Hours)</th>
							<td>
								<input type="number" name="dob_timeframe" value="<?php echo esc_attr( $timeframe ); ?>" min="1" step="1" />
								<p class="description">Duration in hours for the limit counter to reset.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Global Block Message</th>
							<td>
								<textarea name="dob_notice_message" rows="3" cols="50" class="large-text"><?php echo esc_textarea( $notice_message ); ?></textarea>
								<p class="description">Message displayed to the user when their duplicate order limit is reached.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Per-Product Block Message</th>
							<td>
								<textarea name="dob_per_product_message" rows="3" cols="50" class="large-text"><?php echo esc_textarea( $per_product_msg ); ?></textarea>
								<p class="description">Use the variable {product_name} to automatically display the restricted product's name.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Role Exclusion</th>
							<td>
								<select name="dob_role_exclusion[]" multiple="multiple" style="width: 300px; height: 150px;">
									<?php foreach ( $roles as $role_key => $role_name ) : ?>
										<option value="<?php echo esc_attr( $role_key ); ?>" <?php selected( in_array( $role_key, $excluded_roles, true ) ); ?>>
											<?php echo esc_html( $role_name ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description">Hold CTRL/CMD to select multiple roles. Selected roles will entirely bypass all limits and blacklists.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Manual Blacklist: IP Addresses</th>
							<td>
								<textarea name="dob_blacklist_ips" rows="5" cols="50" class="large-text code"><?php echo esc_textarea( $blacklist_ips ); ?></textarea>
								<p class="description">Comma or newline separated list of IP addresses to automatically block.</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Manual Blacklist: Phone Numbers</th>
							<td>
								<textarea name="dob_blacklist_phones" rows="5" cols="50" class="large-text code"><?php echo esc_textarea( $blacklist_phones ); ?></textarea>
								<p class="description">Comma or newline separated list of Phone numbers to automatically block (symbols/spaces are ignored during checks).</p>
							</td>
						</tr>

						<tr valign="top">
							<th scope="row">Manual Blacklist: Email Addresses</th>
							<td>
								<textarea name="dob_blacklist_emails" rows="5" cols="50" class="large-text code"><?php echo esc_textarea( $blacklist_emails ); ?></textarea>
								<p class="description">Comma or newline separated list of Email addresses to automatically block.</p>
							</td>
						</tr>
			
					</table>
					<?php submit_button( 'Save Configuration' ); ?>
				</form>
			<?php elseif ( $current_tab === 'logs' ) : ?>
				<?php
				$active_logs  = get_option( 'dob_active_logs', array() );
				if ( ! is_array( $active_logs ) ) {
					$active_logs = array();
				}
				
				$cleaned_logs = array();
				$logs_changed = false;
				$current_time = time();

				// Garbage Collection
				foreach ( $active_logs as $log ) {
					if ( isset( $log['expires'] ) && $log['expires'] < $current_time ) {
						$logs_changed = true;
					} else {
						$cleaned_logs[] = $log;
					}
				}

				if ( $logs_changed ) {
					$active_logs = $cleaned_logs;
					update_option( 'dob_active_logs', $active_logs );
				}

				// Pagination Logic Setup
				$total_logs    = count( $active_logs );
				$logs_per_page = 50;
				$total_pages   = ceil( $total_logs / $logs_per_page );
				$current_page  = isset( $_GET['paged'] ) ? max( 1, intval( wp_unslash( $_GET['paged'] ) ) ) : 1;
				
				if ( $current_page > $total_pages && $total_pages > 0 ) {
					$current_page = $total_pages;
				}

				// Slice array for the current page
				$offset         = ( $current_page - 1 ) * $logs_per_page;
				$paginated_logs = array_slice( $active_logs, $offset, $logs_per_page, true ); // preserve keys!
				
				// Generate Pagination Links
				$pagination_links = paginate_links( array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
					'total'   => $total_pages,
					'current' => $current_page,
				) );
				?>
				<form method="post">
					<?php wp_nonce_field( 'dob_clear_locks', 'dob_clear_locks_nonce' ); ?>

					<?php if ( $pagination_links ) : ?>
						<div class="tablenav top">
							<div class="tablenav-pages">
								<span class="displaying-num"><?php printf( _n( '%s item', '%s items', $total_logs, 'duplicate-order-blocker' ), number_format_i18n( $total_logs ) ); ?></span>
								<span class="pagination-links"><?php echo wp_kses_post( $pagination_links ); ?></span>
							</div>
						</div>
					<?php endif; ?>

					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<td id="cb" class="manage-column column-cb check-column"><input type="checkbox" id="cb-select-all-1"></td>
								<th scope="col" class="manage-column">Order ID</th>
								<th scope="col" class="manage-column">Customer Details (Phone/Email/IP)</th>
								<th scope="col" class="manage-column">Lock Key</th>
								<th scope="col" class="manage-column">Expires In</th>
								<th scope="col" class="manage-column">Action</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( ! empty( $paginated_logs ) ) : ?>
								<?php foreach ( $paginated_logs as $index => $log ) : ?>
									<?php 
									$display_keys = array();
									if ( isset( $log['lock_keys'] ) && is_array( $log['lock_keys'] ) ) {
										foreach ( $log['lock_keys'] as $key ) {
											$display_keys[] = str_replace( '_transient_', '', $key );
										}
									}
									$display_key_html = implode( '<br>', $display_keys );
									
									$edit_link = get_edit_post_link( $log['order_id'] );
									if ( empty( $edit_link ) ) {
										// Fallback for WooCommerce HPOS if get_edit_post_link is empty
										$edit_link = admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $log['order_id'] );
									}
									$expires_text = human_time_diff( $current_time, $log['expires'] );
									?>
									<tr>
										<th scope="row" class="check-column">
											<!-- Use the array index as the value for precise deletion -->
											<input type="checkbox" name="lock_keys[]" value="<?php echo esc_attr( $index ); ?>">
										</th>
										<td>
											<a href="<?php echo esc_url( $edit_link ); ?>"><strong>#<?php echo esc_html( $log['order_id'] ); ?></strong></a>
										</td>
										<td>
											<?php if ( ! empty( $log['phone'] ) ) echo '📞 ' . esc_html( $log['phone'] ) . '<br>'; ?>
											<?php if ( ! empty( $log['email'] ) ) echo '📧 ' . esc_html( $log['email'] ) . '<br>'; ?>
											<?php if ( ! empty( $log['ip'] ) ) echo '🌐 ' . esc_html( $log['ip'] ); ?>
										</td>
										<td><code><?php echo wp_kses_post( $display_key_html ); ?></code></td>
										<td><?php echo esc_html( $expires_text ); ?></td>
										<td>
											<button type="submit" name="clear_selected" value="1" class="button button-small" onclick="document.querySelectorAll('input[name=\'lock_keys[]\']').forEach(cb => cb.checked = false); this.parentElement.parentElement.querySelector('input[type=\'checkbox\']').checked = true;">Clear</button>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php else : ?>
								<tr>
									<td colspan="6">No active locks found.</td>
								</tr>
							<?php endif; ?>
						</tbody>
					</table>

					<?php if ( $pagination_links ) : ?>
						<div class="tablenav bottom">
							<div class="tablenav-pages">
								<span class="displaying-num"><?php printf( _n( '%s item', '%s items', $total_logs, 'duplicate-order-blocker' ), number_format_i18n( $total_logs ) ); ?></span>
								<span class="pagination-links"><?php echo wp_kses_post( $pagination_links ); ?></span>
							</div>
						</div>
					<?php endif; ?>
					
					<p class="submit" style="display: flex; gap: 10px;">
						<?php submit_button( 'Clear Selected Locks', 'primary', 'clear_selected', false ); ?>
						<?php submit_button( 'Clear ALL Locks', 'delete', 'clear_all', false, array( 'onclick' => 'return confirm("Are you sure you want to clear all active order locks?");' ) ); ?>
					</p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public function add_plugin_action_links( $links ) {
		// Create the link pointing to our specific settings page slug
		$settings_url = admin_url( 'admin.php?page=dob-settings' );
		$settings_link = '<a href="' . esc_url( $settings_url ) . '">' . __( 'Settings', 'duplicate-order-blocker' ) . '</a>';
		
		// Add the settings link to the beginning of the links array
		array_unshift( $links, $settings_link );
		
		return $links;
	}

	/**
	 * Strips all non-numeric characters from a phone number string.
	 */
	public function clean_phone( $phone ) {
		return preg_replace( '/[^0-9]/', '', $phone );
	}

	/**
	 * Normalizes a Bangladeshi phone number to its 11-digit local form (01XXXXXXXXX).
	 *
	 * Handles all common formats:
	 *   +8801XXXXXXXXX  -> 01XXXXXXXXX
	 *    8801XXXXXXXXX  -> 01XXXXXXXXX
	 *     01XXXXXXXXX   -> 01XXXXXXXXX  (already local)
	 *   88001XXXXXXXXX  -> 01XXXXXXXXX
	 *  +88001XXXXXXXXX  -> 01XXXXXXXXX
	 *    001XXXXXXXXX   -> 01XXXXXXXXX
	 *
	 * Returns the original cleaned number unchanged if it does not match any BD pattern.
	 *
	 * @param string $phone Already cleaned (digits-only) phone string.
	 * @return string
	 */
	public function normalize_bd_phone( $phone ) {
		// Strip '+' and leading spaces — clean_phone already does this, but be safe.
		$digits = preg_replace( '/[^0-9]/', '', $phone );

		// Pattern 1: 8801XXXXXXXXX (13 digits, starts with 8801)
		if ( preg_match( '/^8801([3-9]\d{8})$/', $digits, $m ) ) {
			return '01' . $m[1];
		}

		// Pattern 2: 88001XXXXXXXXX (14 digits, starts with 88001)
		if ( preg_match( '/^88001([3-9]\d{8})$/', $digits, $m ) ) {
			return '01' . $m[1];
		}

		// Pattern 3: 001XXXXXXXXX (13 digits starting with 001 – international IDD prefix)
		if ( preg_match( '/^001([3-9]\d{8})$/', $digits, $m ) ) {
			return '01' . $m[1];
		}

		// Pattern 4: 01XXXXXXXXX (11 digits, already local)
		if ( preg_match( '/^01[3-9]\d{8}$/', $digits ) ) {
			return $digits;
		}

		// No BD pattern matched — return as-is so non-BD numbers are not mangled.
		return $digits;
	}

	/**
	 * Parses a comma or newline separated string into an array of sanitized items.
	 */
	public function get_blacklisted_items( $textarea_content, $is_phone = false ) {
		$items = array();
		$lines = preg_split( '/[\s,]+/', $textarea_content );
		foreach ( $lines as $line ) {
			$item = trim( $line );
			if ( ! empty( $item ) ) {
				if ( $is_phone ) {
					$item = $this->clean_phone( $item );
				} else {
					$item = strtolower( $item );
				}
				if ( ! empty( $item ) ) {
					$items[] = $item;
				}
			}
		}
		return $items;
	}

	/**
	 * Checks if the current user has a role that is excluded from blocking logic.
	 */
	public function is_user_excluded() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user           = wp_get_current_user();
		$excluded_roles = get_option( 'dob_role_exclusion', array() );
		if ( ! is_array( $excluded_roles ) || empty( $excluded_roles ) ) {
			return false;
		}
		foreach ( $user->roles as $role ) {
			if ( in_array( $role, $excluded_roles, true ) ) {
				return true;
			}
		}
		return false;
	}

public function prevent_duplicates_process() {
		// 3.1 Role Check & Bypass
		if ( $this->is_user_excluded() ) {
			return;
		}

		// Prepare Current Request Data
		$current_ip    = class_exists( 'WC_Geolocation' ) ? WC_Geolocation::get_ip_address() : '';
		$current_phone = isset( $_POST['billing_phone'] ) ? $this->clean_phone( wp_unslash( $_POST['billing_phone'] ) ) : '';
		if ( ! empty( $current_phone ) && get_option( 'dob_bd_phone_normalize' ) === 'yes' ) {
			$current_phone = $this->normalize_bd_phone( $current_phone );
		}
		$current_email = isset( $_POST['billing_email'] ) ? strtolower( sanitize_email( wp_unslash( $_POST['billing_email'] ) ) ) : '';

		// ==========================================
		// NEW: ANTI-HAMMER / DOUBLE SUBMIT PROTECTION
		// ==========================================
		$session_id = ( isset( WC()->session ) && WC()->session instanceof \WC_Session ) ? WC()->session->get_customer_id() : '';
		$hammer_fingerprint = md5( $current_ip . '_' . $current_phone . '_' . $current_email . '_' . $session_id );
		$hammer_key = 'dob_hammer_' . $hammer_fingerprint;

		// Check if a request from this user is already processing right now
		if ( get_transient( $hammer_key ) ) {
			wc_add_notice( __( '⚠️ Please wait a moment while we process your request. Do not double-click the place order button.', 'duplicate-order-blocker' ), 'error' );
			return;
		}

		// Set a temporary 15-second lock. This instantly blocks rapid concurrent clicks.
		set_transient( $hammer_key, 'processing', 15 );
		// ==========================================

		// 3.2 Manual Blacklist Checks (Immediate Blocking)
		$blacklist_ips    = $this->get_blacklisted_items( get_option( 'dob_blacklist_ips', '' ) );
		$blacklist_phones = $this->get_blacklisted_items( get_option( 'dob_blacklist_phones', '' ), true );
		$blacklist_emails = $this->get_blacklisted_items( get_option( 'dob_blacklist_emails', '' ) );

		if ( ! empty( $current_ip ) && in_array( $current_ip, $blacklist_ips, true ) ) {
			wc_add_notice( __( '⚠️ Your order cannot be processed. (IP Blocked)', 'duplicate-order-blocker' ), 'error' );
			return;
		}
		if ( ! empty( $current_phone ) && in_array( $current_phone, $blacklist_phones, true ) ) {
			wc_add_notice( __( '⚠️ Your order cannot be processed. (Phone Number Blocked)', 'duplicate-order-blocker' ), 'error' );
			return;
		}
		if ( ! empty( $current_email ) && in_array( $current_email, $blacklist_emails, true ) ) {
			wc_add_notice( __( '⚠️ Your order cannot be processed. (Email Address Blocked)', 'duplicate-order-blocker' ), 'error' );
			return;
		}

		// 3.3 Dynamic Transients: Checking Order Limits
		$tracking_methods = get_option( 'dob_tracking_methods', array( 'phone' ) );
		if ( ! is_array( $tracking_methods ) || empty( $tracking_methods ) ) {
			return; // No methods selected in settings
		}

		$order_limit    = (int) get_option( 'dob_order_limit', 1 );
		$blocking_scope = get_option( 'dob_blocking_scope', 'global' );

		if ( $blocking_scope === 'per-product' ) {
			if ( ! WC()->cart->is_empty() ) {
				foreach ( WC()->cart->get_cart() as $cart_item ) {
					$product_id = ! empty( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : $cart_item['product_id'];

					foreach ( $tracking_methods as $method ) {
						$lock_key = '';

						if ( $method === 'phone' && ! empty( $current_phone ) ) {
							$lock_key = 'dbl_p_' . substr( md5( $current_phone ), 0, 16 ) . '_' . $product_id;
						} elseif ( $method === 'email' && ! empty( $current_email ) ) {
							$lock_key = 'dbl_e_' . substr( md5( $current_email ), 0, 16 ) . '_' . $product_id;
						} elseif ( $method === 'ip' && ! empty( $current_ip ) ) {
							$lock_key = 'dbl_i_' . substr( md5( $current_ip ), 0, 16 ) . '_' . $product_id;
						}

						if ( ! empty( $lock_key ) ) {
							// Retrieve transient and force integer cast (Bypasses unserialize overhead)
							$transient_value = get_transient( $lock_key );
							$current_count   = $transient_value ? (int) $transient_value : 0;
							
							if ( $current_count >= $order_limit ) {
								$custom_msg = get_option( 'dob_per_product_message', '⚠️ You have reached the order limit for {product_name} and cannot order it again at this time.' );
								$product_name = $cart_item['data']->get_name();
								$parsed_msg = str_replace( '{product_name}', '<strong>' . esc_html( $product_name ) . '</strong>', $custom_msg );
								wc_add_notice( wp_kses_post( $parsed_msg ), 'error' );
								return;
							}
						}
					}
				}
			}
			return; // Done checking per-product
		}

		// Global Scope
		$limit_reached = false;
		foreach ( $tracking_methods as $method ) {
			$lock_key = '';

			if ( $method === 'phone' && ! empty( $current_phone ) ) {
				$lock_key = 'order_limit_phone_' . md5( $current_phone );
			} elseif ( $method === 'email' && ! empty( $current_email ) ) {
				$lock_key = 'order_limit_email_' . md5( $current_email );
			} elseif ( $method === 'ip' && ! empty( $current_ip ) ) {
				$lock_key = 'order_limit_ip_' . md5( $current_ip );
			}

			if ( ! empty( $lock_key ) ) {
				// Retrieve transient and force integer cast (Bypasses unserialize overhead)
				$transient_value = get_transient( $lock_key );
				$current_count   = $transient_value ? (int) $transient_value : 0;
				
				if ( $current_count >= $order_limit ) {
					$limit_reached = true;
					break; // Hit a limit, no need to check other methods
				}
			}
		}

		if ( $limit_reached ) {
			// Display user-friendly block message natively within WooCommerce flow
			$notice_message = get_option( 'dob_notice_message', 'You have reached the order limit and cannot place any more orders at this time.' );
			wc_add_notice( wp_kses_post( $notice_message ), 'error' );
		}
	}

	public function increment_order_locks( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// 4.1 Role Check & Bypass
		if ( $this->is_user_excluded() ) {
			return;
		}

		$tracking_methods = get_option( 'dob_tracking_methods', array( 'phone' ) );
		if ( ! is_array( $tracking_methods ) || empty( $tracking_methods ) ) {
			return;
		}

		$timeframe_hours = (int) get_option( 'dob_timeframe', 12 );
		if ( $timeframe_hours <= 0 ) {
			$timeframe_hours = 12; // Fallback precaution
		}
		$timeframe_seconds = $timeframe_hours * 3600;

		// Gather values from the generated order
		$current_phone = $this->clean_phone( $order->get_billing_phone() );
		if ( ! empty( $current_phone ) && get_option( 'dob_bd_phone_normalize' ) === 'yes' ) {
			$current_phone = $this->normalize_bd_phone( $current_phone );
		}
		$current_email = strtolower( $order->get_billing_email() );
		// WC getter for Customer IP from order metadata
		$current_ip    = $order->get_customer_ip_address();

		$blocking_scope = get_option( 'dob_blocking_scope', 'global' );

		if ( $blocking_scope === 'per-product' ) {
			foreach ( $order->get_items() as $item ) {
				$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
				$generated_keys = array();

				foreach ( $tracking_methods as $method ) {
					$lock_key = '';

					if ( $method === 'phone' && ! empty( $current_phone ) ) {
						$lock_key = 'dbl_p_' . substr( md5( $current_phone ), 0, 16 ) . '_' . $product_id;
					} elseif ( $method === 'email' && ! empty( $current_email ) ) {
						$lock_key = 'dbl_e_' . substr( md5( $current_email ), 0, 16 ) . '_' . $product_id;
					} elseif ( $method === 'ip' && ! empty( $current_ip ) ) {
						$lock_key = 'dbl_i_' . substr( md5( $current_ip ), 0, 16 ) . '_' . $product_id;
					}

					if ( ! empty( $lock_key ) ) {
						// Get the current count
						$transient_value = get_transient( $lock_key );
						$current_count   = $transient_value ? (int) $transient_value : 0;
						
						// Save as STRING to prevent aggressive server caches from dropping integers.
						// This sets a sliding expiration window (resets the clock on their latest attempt).
						set_transient( $lock_key, (string) ( $current_count + 1 ), $timeframe_seconds );
						
						$generated_keys[] = $lock_key;
					}
				}

				// 3. OUTSIDE THE LOOP: Save ONE log entry containing ALL keys for this product block
				if ( ! empty( $generated_keys ) ) {
					$active_logs = get_option( 'dob_active_logs', array() );
					if ( ! is_array( $active_logs ) ) {
						$active_logs = array();
					}
					
					$active_logs[] = array(
						'lock_keys' => $generated_keys,
						'order_id'  => $order_id,
						'phone'     => $current_phone,
						'email'     => $current_email,
						'ip'        => $current_ip,
						'expires'   => time() + $timeframe_seconds,
					);
			
					update_option( 'dob_active_logs', $active_logs );
				}
			}
		} else {
			// Global Scope
			$generated_keys = array();
			foreach ( $tracking_methods as $method ) {
				$lock_key = '';

				if ( $method === 'phone' && ! empty( $current_phone ) ) {
					$lock_key = 'order_limit_phone_' . md5( $current_phone );
				} elseif ( $method === 'email' && ! empty( $current_email ) ) {
					$lock_key = 'order_limit_email_' . md5( $current_email );
				} elseif ( $method === 'ip' && ! empty( $current_ip ) ) {
					$lock_key = 'order_limit_ip_' . md5( $current_ip );
				}

				if ( ! empty( $lock_key ) ) {
					// Get the current count
					$transient_value = get_transient( $lock_key );
					$current_count   = $transient_value ? (int) $transient_value : 0;
					
					// Save as STRING to prevent aggressive server caches from dropping integers.
					// This sets a sliding expiration window (resets the clock on their latest attempt).
					set_transient( $lock_key, (string) ( $current_count + 1 ), $timeframe_seconds );
					
					$generated_keys[] = $lock_key;
				}
			}

			// 3. OUTSIDE THE LOOP: Save ONE log entry containing ALL keys
			if ( ! empty( $generated_keys ) ) {
				$active_logs = get_option( 'dob_active_logs', array() );
				if ( ! is_array( $active_logs ) ) {
					$active_logs = array();
				}
				
				$active_logs[] = array(
					'lock_keys' => $generated_keys,
					'order_id'  => $order_id,
					'phone'     => $current_phone,
					'email'     => $current_email,
					'ip'        => $current_ip,
					'expires'   => time() + $timeframe_seconds,
				);
		
				update_option( 'dob_active_logs', $active_logs );
			}
		}
	}
}

// Initialize the plugin instance
Duplicate_Order_Blocker_Pro::get_instance();
