<?php
/**
 * Support Access Manager
 *
 * Creates temporary WordPress admin accounts with expiration and access limits.
 *
 * @package   Support_Access_Manager
 * @author    Derek Ashauer
 * @copyright Copyright (c) 2024, Derek Ashauer
 * @license   MIT
 * @link      https://github.com/derekashauer/support-access-manager
 * @version   1.1.0
 *
 * @wordpress-plugin
 * Requires at least: 5.0
 * Requires PHP:      7.4
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA
 */

if ( ! class_exists( 'Support_Access_Manager' ) ) {

	class Support_Access_Manager {
		private static $instance = null;
		private $menu_slug;
		private $menu_label;
		private $parent_slug;
		private $textdomain;
		private $default_settings;

		/**
		 * Resolved anonymization settings for the current support session,
		 * or null when anonymization is not active for this request.
		 *
		 * @var array|null
		 */
		private $anonymize_settings = null;

		/**
		 * Get the singleton instance of Support_Access_Manager.
		 *
		 * @param array $args Optional. Configuration arguments for the instance.
		 *                    Only used when creating a new instance.
		 * @return Support_Access_Manager
		 */
		public static function instance( $args = array() ) {
			if ( null === self::$instance ) {
				self::$instance = new self( $args );
			}
			return self::$instance;
		}

		/**
		 * Protected constructor to prevent creating a new instance of the
		 * Singleton via the `new` operator from outside of this class.
		 */
		protected function __construct( $args = array() ) {
			$args = wp_parse_args(
				$args,
				array(
					'menu_slug'   => 'support-access',
					'menu_label'  => __( 'Support Access', $this->textdomain ),
					'parent_slug' => 'users.php',
					'textdomain'  => 'support-access',
					'defaults'    => array(),
				)
			);

			$this->menu_slug   = $args['menu_slug'];
			$this->menu_label  = $args['menu_label'];
			$this->parent_slug = $args['parent_slug'];
			$this->textdomain  = $args['textdomain'];

			// Set default settings with fallbacks
			$this->default_settings = wp_parse_args(
				$args['defaults'],
				array(
					'duration'        => 1,
					'duration_unit'   => 'weeks',
					'usage_limit'     => '',
					'role'            => 'administrator',
					'locale'          => '',
					// Default masking level pre-selected on the create form:
					// off | low | medium | high | custom.
					'anonymize_level' => 'off',
					// Optional host-plugin config so an embedding plugin can declare
					// its own PII fields. Keys: user_meta_keys, post_meta_keys,
					// options, extra_terms, exclude_keys (all arrays).
					'anonymize'       => array(),
				)
			);

			// Schedule cron job on plugin activation.
			register_activation_hook( __FILE__, array( $this, 'schedule_access_expiration_check' ) );

			// Clear the scheduled cron job on plugin deactivation.
			register_deactivation_hook( __FILE__, array( $this, 'clear_access_expiration_check' ) );

			// Schedule the cron event to check for expired admins.
			add_action( 'check_access_expiration_event', array( $this, 'check_access_expiration' ) );

			// Handle temp admin login by checking the URL parameters.
			add_action( 'init', array( $this, 'check_access_login' ) );

			// Enable PII masking early when the current user is a flagged support user.
			add_action( 'init', array( $this, 'maybe_enable_anonymization' ), 1 );

			// Add admin menu page.
			add_action( 'admin_menu', array( $this, 'add_support_access_menu' ) );

			// Handle form submission to create temp admin users.
			add_action( 'admin_post_create_access_user', array( $this, 'handle_access_form_submission' ) );

			// Handle deletion of temporary admins.
			add_action( 'admin_post_delete_access_user', array( $this, 'handle_access_deletion' ) );

			// Handle generating new access URLs.
			add_action( 'admin_init', array( $this, 'handle_url_generation' ) );
		}

		/**
		 * Prevent cloning of the instance
		 */
		protected function __clone() {}

		/**
		 * Prevent unserializing of the instance
		 */
		public function __wakeup() {
			throw new \Exception( 'Cannot unserialize singleton' );
		}

		/**
		 * Schedule the cron job when the plugin is activated.
		 */
		public function schedule_access_expiration_check() {
			if ( ! wp_next_scheduled( 'check_access_expiration_event' ) ) {
				wp_schedule_event( time(), 'hourly', 'check_access_expiration_event' );
			}
		}

		/**
		 * Clear the scheduled cron job on plugin deactivation.
		 */
		public function clear_access_expiration_check() {
			$timestamp = wp_next_scheduled( 'check_access_expiration_event' );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, 'check_access_expiration_event' );
			}
		}

		/**
		 * Check for expired admins.
		 */
		public function check_access_expiration() {
			$args = array(
				'meta_key'   => 'support_access_token',
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => 'support_access_expiration',
						'compare' => 'EXISTS',
					),
				),
			);

			$user_query = new WP_User_Query( $args );

			if ( ! empty( $user_query->results ) ) {
				foreach ( $user_query->results as $user ) {
					$expiration_time = get_user_meta( $user->ID, 'support_access_expiration', true );
					if ( $expiration_time && time() > $expiration_time ) {
						wp_delete_user( $user->ID );
					}
				}
			}
		}

		/**
		 * Add a menu item to the specified parent menu (default: Users).
		 */
		public function add_support_access_menu() {
			add_submenu_page(
				$this->parent_slug,       // Parent menu slug.
				$this->menu_label,        // Page title.
				$this->menu_label,        // Menu title.
				'manage_options',         // Capability.
				$this->menu_slug,         // Menu slug.
				array( $this, 'support_access_page' ) // Callback function for the page content.
			);
		}

		/**
		 * Admin page content for Support Access.
		 */
		public function support_access_page() {
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Support Access', $this->textdomain ); ?></h1>
				<?php
				// Check for success message.
				if ( isset( $_GET['message'] ) && 'success' === $_GET['message'] ) {
					$access_url = false;
					if ( isset( $_GET['user_id'], $_GET['token'] ) ) {
						$user_id = absint( $_GET['user_id'] );
						$token   = sanitize_text_field( wp_unslash( $_GET['token'] ) );

						$access_url = add_query_arg(
							array(
								'support_access' => $user_id . '|' . $token,
							),
							home_url()
						);
					}

					?>
					<script>
					function copyToClipboard(text) {
						navigator.clipboard.writeText(text).then(function() {
							const button = document.querySelector('.copy-button');
							const originalText = button.innerHTML;
							
							// Add checkmark with fade
							button.innerHTML = '<span class="dashicons dashicons-yes" style="color: #46b450;"></span> <?php esc_html_e( 'Copied!', $this->textdomain ); ?>';
							button.style.transition = 'opacity 0.2s';
							
							// Fade back to original after delay
							setTimeout(() => {
								button.style.opacity = '0';
								setTimeout(() => {
									button.innerHTML = originalText;
									button.style.opacity = '1';
								}, 200);
							}, 1500);
						});
					}
					</script>
					<?php

					printf(
						'<div class="notice notice-warning is-dismissible"><p>%s</p>%s<p><strong>%s</strong></p></div>',
						esc_html__( 'Support user access created successfully', $this->textdomain ),
						$access_url ? sprintf(
							'<p><strong>%s:</strong> <code>%s</code> <button onclick="copyToClipboard(\'%s\')" class="button copy-button">%s</button></p>',
							esc_html__( 'Access URL', $this->textdomain ),
							esc_url( $access_url ),
							esc_js( $access_url ),
							esc_html__( 'Copy URL', $this->textdomain )
						) : '',
						esc_html__( 'Important: Copy this URL now. For security reasons it cannot be displayed again.', $this->textdomain )
					);
				}
				?>
				
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="support-access-form">
					<input type="hidden" name="action" value="create_access_user">
					<?php wp_nonce_field( 'create_access_user' ); ?>
					<table class="form-table">
						<tbody>

							<tr>
								<th scope="row">
									<label for="access_duration"><?php esc_html_e( 'Access Duration:', $this->textdomain ); ?></label>
								</th>
								<td>
									<input type="number" 
										   name="access_duration" 
										   id="access_duration" 
										   value="<?php echo esc_attr( $this->default_settings['duration'] ); ?>" 
										   min="1" 
										   class="small-text" 
										   required>
									<select name="access_duration_unit" id="access_duration_unit">
										<option value="hours" <?php selected( $this->default_settings['duration_unit'], 'hours' ); ?>>
											<?php esc_html_e( 'Hours', $this->textdomain ); ?>
										</option>
										<option value="days" <?php selected( $this->default_settings['duration_unit'], 'days' ); ?>>
											<?php esc_html_e( 'Days', $this->textdomain ); ?>
										</option>
										<option value="weeks" <?php selected( $this->default_settings['duration_unit'], 'weeks' ); ?>>
											<?php esc_html_e( 'Weeks', $this->textdomain ); ?>
										</option>
										<option value="months" <?php selected( $this->default_settings['duration_unit'], 'months' ); ?>>
											<?php esc_html_e( 'Months', $this->textdomain ); ?>
										</option>
									</select>
									<p class="description">
										<?php esc_html_e( 'How long the temporary user account will exist before being automatically deleted.', $this->textdomain ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="access_limit"><?php esc_html_e( 'Usage Limit:', $this->textdomain ); ?></label>
								</th>
								<td>
									<input type="number" 
										   name="access_limit" 
										   id="access_limit" 
										   value="<?php echo esc_attr( $this->default_settings['usage_limit'] ); ?>" 
										   min="0" 
										   class="small-text">
									<p class="description">
										<?php esc_html_e( 'Maximum number of times the login link can be used. Enter 0 or leave empty for unlimited uses.', $this->textdomain ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="user_role"><?php esc_html_e( 'User Role:', $this->textdomain ); ?></label>
								</th>
								<td>
									<select name="user_role" id="user_role">
										<?php
										$roles = wp_roles()->get_names();
										foreach ( $roles as $role_id => $role_name ) {
											printf(
												'<option value="%s" %s>%s</option>',
												esc_attr( $role_id ),
												selected( $role_id, $this->default_settings['role'], false ),
												esc_html( $role_name )
											);
										}
										?>
									</select>
									<p class="description">
										<?php esc_html_e( 'The WordPress role assigned to the temporary user. Choose the minimum role needed for the support task.', $this->textdomain ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="user_locale"><?php esc_html_e( 'User Language:', $this->textdomain ); ?></label>
								</th>
								<td>
									<?php
									require_once ABSPATH . 'wp-admin/includes/translation-install.php';
									$translations = wp_get_available_translations();
									$languages    = array(
										'' => sprintf(
											/* translators: %s: Current site language name */
											__( 'Site Default - %s', $this->textdomain ),
											$translations[ get_locale() ]['native_name'] ?? 'English (United States)'
										),
									);

									// Add installed languages
									$installed_languages = get_available_languages();
									foreach ( $installed_languages as $locale ) {
										if ( isset( $translations[ $locale ] ) ) {
											$languages[ $locale ] = $translations[ $locale ]['native_name'];
										}
									}

									// Always include English (US) if not already added
									if ( ! isset( $languages['en_US'] ) ) {
										$languages['en_US'] = 'English (United States)';
									}

									$current_locale = get_locale();
									?>
									<select name="user_locale" id="user_locale">
										<?php
										foreach ( $languages as $locale => $native_name ) {
											printf(
												'<option value="%s" %s>%s</option>',
												esc_attr( $locale ),
												selected( $locale, $this->default_settings['locale'], false ),
												esc_html( $native_name )
											);
										}
										?>
									</select>
									<p class="description">
										<?php esc_html_e( 'The WordPress admin interface language for this temporary user. Choose "Site Default" to use the site\'s language setting.', $this->textdomain ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="anonymize_level"><?php esc_html_e( 'Anonymize PII:', $this->textdomain ); ?></label>
								</th>
								<td>
									<select name="anonymize_level" id="anonymize_level">
										<?php
										$levels = array(
											'off'    => __( 'Off - show all data', $this->textdomain ),
											'low'    => __( 'Low - mask obvious PII fields only', $this->textdomain ),
											'medium' => __( 'Medium - fields + value scanning (recommended)', $this->textdomain ),
											'high'   => __( 'High - aggressive masking', $this->textdomain ),
											'custom' => __( 'Custom - define your own rules', $this->textdomain ),
										);
										foreach ( $levels as $level_id => $level_label ) {
											printf(
												'<option value="%s" %s>%s</option>',
												esc_attr( $level_id ),
												selected( $level_id, $this->default_settings['anonymize_level'], false ),
												esc_html( $level_label )
											);
										}
										?>
									</select>
									<p class="description">
										<?php esc_html_e( 'Masks sensitive data (emails, names, phone numbers, addresses, etc.) from this support user for their session only. Detection is automatic and best-effort - your real data is never changed.', $this->textdomain ); ?>
									</p>

									<div id="anonymize_custom_fields" style="display:none; margin-top:12px;">
										<p>
											<label for="anonymize_match_terms"><strong><?php esc_html_e( 'Match terms', $this->textdomain ); ?></strong></label><br>
											<textarea name="anonymize_match_terms" id="anonymize_match_terms" rows="4" class="large-text code"><?php echo esc_textarea( implode( "\n", $this->get_pii_key_terms() ) ); ?></textarea>
											<span class="description"><?php esc_html_e( 'One term per line (or comma-separated). A meta/option field is masked when its key contains any of these terms.', $this->textdomain ); ?></span>
										</p>
										<p>
											<label for="anonymize_skip_terms"><strong><?php esc_html_e( 'Skip terms', $this->textdomain ); ?></strong></label><br>
											<textarea name="anonymize_skip_terms" id="anonymize_skip_terms" rows="4" class="large-text code"><?php echo esc_textarea( implode( "\n", $this->get_pii_skip_terms() ) ); ?></textarea>
											<span class="description"><?php esc_html_e( 'Fields whose key contains any of these terms are never masked, even if they also match above (e.g. "template", "label").', $this->textdomain ); ?></span>
										</p>
										<p>
											<label><input type="checkbox" name="anonymize_value_scan" value="1" checked> <?php esc_html_e( 'Also scan field values for anything that looks like an email / phone / IP address', $this->textdomain ); ?></label><br>
											<label><input type="checkbox" name="anonymize_mask_core" value="1" checked> <?php esc_html_e( 'Also mask core display names in author/comment listings (best-effort)', $this->textdomain ); ?></label>
										</p>
									</div>

									<script>
									( function() {
										var sel = document.getElementById( 'anonymize_level' );
										var box = document.getElementById( 'anonymize_custom_fields' );
										if ( ! sel || ! box ) { return; }
										function toggle() {
											box.style.display = ( 'custom' === sel.value ) ? 'block' : 'none';
										}
										sel.addEventListener( 'change', toggle );
										toggle();
									} )();
									</script>
								</td>
							</tr>

						</tbody>
					</table>

					<?php submit_button( __( 'Create User', $this->textdomain ) ); ?>
				</form>

				<?php $this->list_access_users(); ?>
			</div>

			<style>
			.action-icon {
				color: #50575e;
				cursor: pointer;
				padding: 4px;
				text-decoration: none;
				vertical-align: middle;
			}
			.action-icon:hover {
				color: #135e96;
			}
			.action-icon.delete {
				color: #b32d2e;
			}
			.action-icon.delete:hover {
				color: #991b1c;
			}
			.button.copy-button span {
				vertical-align: middle;
			}			
			</style>
			<?php
		}

		/**
		 * Handle form submission and create the temp admin user.
		 */
		public function handle_access_form_submission() {
			if ( ! isset( $_POST['access_duration'] ) || ! current_user_can( 'create_users' ) ) {
				return;
			}

			if ( ! wp_verify_nonce( $_POST['_wpnonce'], 'create_access_user' ) ) {
				wp_die( 'Invalid nonce' );
			}

			// Calculate expiration time based on duration and unit
			$duration = absint( $_POST['access_duration'] );
			$unit     = sanitize_text_field( wp_unslash( $_POST['access_duration_unit'] ) );

			switch ( $unit ) {
				case 'hours':
					$expiration_time = time() + ( $duration * HOUR_IN_SECONDS );
					break;
				case 'days':
					$expiration_time = time() + ( $duration * DAY_IN_SECONDS );
					break;
				case 'weeks':
					$expiration_time = time() + ( $duration * WEEK_IN_SECONDS );
					break;
				case 'months':
					$expiration_time = time() + ( $duration * MONTH_IN_SECONDS );
					break;
				default:
					$expiration_time = time() + WEEK_IN_SECONDS; // Default to 1 week.
			}

			$limit  = isset( $_POST['access_limit'] ) ? absint( $_POST['access_limit'] ) : 0;
			$role   = sanitize_text_field( wp_unslash( $_POST['user_role'] ) );
			$locale = sanitize_text_field( wp_unslash( $_POST['user_locale'] ) );

			// Create temporary user and get access token.
			$result = $this->create_access_user( $role );

			// Store user metadata.
			update_user_meta( $result['user_id'], 'support_access_login_count', 0 );
			update_user_meta( $result['user_id'], 'support_access_expiration', $expiration_time );
			update_user_meta( $result['user_id'], 'support_access_limit', $limit );

			if ( ! empty( $locale ) ) {
				update_user_meta( $result['user_id'], 'locale', $locale );
			}

			// Store the PII masking preference.
			$level           = isset( $_POST['anonymize_level'] ) ? sanitize_text_field( wp_unslash( $_POST['anonymize_level'] ) ) : 'off';
			$allowed_levels  = array( 'off', 'low', 'medium', 'high', 'custom' );
			if ( ! in_array( $level, $allowed_levels, true ) ) {
				$level = 'off';
			}

			if ( 'off' !== $level ) {
				update_user_meta( $result['user_id'], 'support_access_anonymize_level', $level );

				if ( 'custom' === $level ) {
					$custom = array(
						'match_terms' => isset( $_POST['anonymize_match_terms'] ) ? $this->parse_terms_input( wp_unslash( $_POST['anonymize_match_terms'] ) ) : array(),
						'skip_terms'  => isset( $_POST['anonymize_skip_terms'] ) ? $this->parse_terms_input( wp_unslash( $_POST['anonymize_skip_terms'] ) ) : array(),
						'value_scan'  => ! empty( $_POST['anonymize_value_scan'] ),
						'mask_core'   => ! empty( $_POST['anonymize_mask_core'] ),
					);
					update_user_meta( $result['user_id'], 'support_access_anonymize_custom', $custom );
				}
			}

			// Redirect with success message and access token.
			wp_redirect(
				add_query_arg(
					array(
						'page'    => 'support-access',
						'message' => 'success',
						'user_id' => $result['user_id'],
						'token'   => $result['access_token'],
					),
					admin_url( 'users.php' )
				)
			);
			exit;
		}

		/**
		 * Create a temporary admin user.
		 *
		 * @param string $role The role to assign to the user.
		 * @return array Array containing user ID and access token.
		 */
		private function create_access_user( $role = 'administrator' ) {
			$username = 'support_user_' . uniqid();
			$password = wp_generate_password();
			$email    = $username . '@example.com';

			$user_id = wp_create_user( $username, $password, $email );
			$user    = new WP_User( $user_id );
			$user->set_role( $role );

			// Generate random token and store its hash for verification
			$access_token = wp_generate_password( 32, false );
			$token_hash   = hash( 'sha256', $access_token );
			update_user_meta( $user_id, 'support_access_token_hash', $token_hash );

			return array(
				'user_id'      => $user_id,
				'access_token' => $access_token,
			);
		}

		/**
		 * Check if the access token is valid and log in the user.
		 */
		public function check_access_login() {
			if ( ! isset( $_GET['support_access'] ) ) {
				return;
			}

			$parts = explode( '|', sanitize_text_field( wp_unslash( $_GET['support_access'] ) ) );
			if ( count( $parts ) !== 2 ) {
				wp_safe_redirect( home_url() );
				exit;
			}

			list( $user_id, $received_token ) = $parts;
			$user_id                          = absint( $user_id );

			// Get stored hash.
			$stored_hash = get_user_meta( $user_id, 'support_access_token_hash', true );
			if ( empty( $stored_hash ) ) {
				wp_safe_redirect( home_url() );
				exit;
			}

			// Verify token.
			if ( ! hash_equals( $stored_hash, hash( 'sha256', $received_token ) ) ) {
				wp_safe_redirect( home_url() );
				exit;
			}

			// Check expiration and limits.
			$expiration  = get_user_meta( $user_id, 'support_access_expiration', true );
			$limit       = get_user_meta( $user_id, 'support_access_limit', true );
			$login_count = get_user_meta( $user_id, 'support_access_login_count', true );

			if ( time() > $expiration ) {
				wp_delete_user( $user_id );
				wp_safe_redirect( home_url() );
				exit;
			}

			if ( $limit > 0 && $login_count >= $limit ) {
				wp_safe_redirect( home_url() );
				exit;
			}

			// Log the user in.
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id );
			update_user_meta( $user_id, 'support_access_login_count', intval( $login_count ) + 1 );

			wp_safe_redirect( admin_url() );
			exit;
		}

		/**
		 * List temporary admins with login count, expiration date, and delete option.
		 */
		private function list_access_users() {
			$args = array(
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => 'support_access_token_hash',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => 'support_access_expiration',
						'compare' => 'EXISTS',
					),
				),
			);

			$user_query = new WP_User_Query( $args );
			if ( ! empty( $user_query->results ) ) {
				echo '<h2>' . esc_html__( 'Temporary Users', $this->textdomain ) . '</h2>';
				echo '<table class="wp-list-table widefat fixed striped users">';
				echo '<thead>';
				echo '<tr>';
				echo '<th>' . esc_html__( 'Username', $this->textdomain ) . '</th>';
				echo '<th>' . esc_html__( 'Role', $this->textdomain ) . '</th>';
				echo '<th>' . esc_html__( 'Login Count', $this->textdomain ) . '</th>';
				echo '<th>' . esc_html__( 'Expiration Date', $this->textdomain ) . '</th>';
				echo '<th>' . esc_html__( 'Access URL', $this->textdomain ) . '</th>';
				echo '<th>' . esc_html__( 'Actions', $this->textdomain ) . '</th>';
				echo '</tr>';
				echo '</thead>';
				echo '<tbody>';

				foreach ( $user_query->results as $user ) {
					$login_count      = get_user_meta( $user->ID, 'support_access_login_count', true );
					$user_profile_url = get_edit_user_link( $user->ID );
					$expiration_time  = get_user_meta( $user->ID, 'support_access_expiration', true );
					$expiration_date  = $expiration_time ?
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expiration_time ) : '';

					$limit      = get_user_meta( $user->ID, 'support_access_limit', true );
					$login_info = ( empty( $limit ) || '0' === $limit ) ? $login_count . ' / ∞' : $login_count . ' / ' . $limit;

					// Get user's role
					$user_roles = array_map(
						function( $role ) {
							return translate_user_role( wp_roles()->get_names()[ $role ] );
						},
						$user->roles
					);

					?>
					<tr>
						<td><a href="<?php echo esc_url( $user_profile_url ); ?>"><?php echo esc_html( $user->user_login ); ?></a></td>
						<td><?php echo esc_html( implode( ', ', $user_roles ) ); ?></td>
						<td><?php echo esc_html( $login_info ); ?></td>
						<td><?php echo esc_html( $expiration_date ); ?></td>
						<td>
								<a href="
								<?php
								echo esc_url(
									wp_nonce_url(
										add_query_arg(
											array(
												'page'    => 'support-access',
												'action'  => 'generate_access_url',
												'user_id' => $user->ID,
											),
											admin_url( 'users.php' )
										),
										'generate_access_url_' . $user->ID
									)
								);
								?>
								">
									<span class="dashicons dashicons-admin-links" style="vertical-align: text-top;"></span>
									<?php esc_html_e( 'Generate New URL', $this->textdomain ); ?>
								</a>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<?php wp_nonce_field( 'delete_access_user_' . $user->ID ); ?>
								<input type="hidden" name="action" value="delete_access_user">
								<input type="hidden" name="delete_access_user_id" value="<?php echo esc_attr( $user->ID ); ?>">
								<button type="submit" class="action-icon delete" style="border: none; background: none; padding: 0;">
									<span class="dashicons dashicons-trash" 
										  title="<?php esc_attr_e( 'Delete User', $this->textdomain ); ?>">
									</span> <?php esc_html_e( 'Delete', $this->textdomain ); ?>
								</button>
							</form>
						</td>
					</tr>
					<?php
				}

				echo '</tbody>';
				echo '</table>';
			}
		}

		/**
		 * Handle temporary admin deletion.
		 */
		public function handle_access_deletion() {
			if ( isset( $_POST['delete_access_user_id'] ) && current_user_can( 'manage_options' ) ) {
				$user_id = absint( $_POST['delete_access_user_id'] );
				if ( wp_verify_nonce( $_POST['_wpnonce'], 'delete_access_user_' . $user_id ) ) {
					wp_delete_user( $user_id );

					// Store deletion message in transient.
					set_transient(
						'support_access_message_' . get_current_user_id(),
						array(
							'type'    => 'success',
							'message' => __( 'Support access user deleted successfully.', $this->textdomain ),
						),
						30
					);

					wp_redirect( admin_url( 'users.php?page=support-access' ) );
					exit;
				}
			}
		}

		/**
		 * Handle generating new access URL.
		 */
		public function handle_url_generation() {
			if ( ! isset( $_GET['action'], $_GET['user_id'] ) || 'generate_access_url' !== $_GET['action'] ) {
				return;
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$user_id = absint( $_GET['user_id'] );
			if ( ! wp_verify_nonce( $_GET['_wpnonce'], 'generate_access_url_' . $user_id ) ) {
				wp_die( 'Invalid nonce' );
			}

			// Generate new token and hash
			$access_token = wp_generate_password( 32, false );
			$token_hash   = hash( 'sha256', $access_token );
			update_user_meta( $user_id, 'support_access_token_hash', $token_hash );

			// Redirect with success message and access token
			wp_redirect(
				add_query_arg(
					array(
						'page'    => 'support-access',
						'message' => 'success',
						'user_id' => $user_id,
						'token'   => $access_token,
					),
					admin_url( 'users.php' )
				)
			);
			exit;
		}

		/* ---------------------------------------------------------------------
		 * PII anonymization
		 *
		 * When a support user is flagged with a masking level, we register
		 * read-time filters that mask sensitive meta / option / core values for
		 * that session ONLY. Stored data is never modified, and non-support
		 * sessions are never affected because the filters are only registered
		 * when the current user carries the flag.
		 * ------------------------------------------------------------------- */

		/**
		 * Register masking filters when the current user is an anonymized support user.
		 */
		public function maybe_enable_anonymization() {
			$user_id = get_current_user_id();
			if ( ! $user_id ) {
				return;
			}

			// Only ever act on our own temporary support users.
			if ( ! get_user_meta( $user_id, 'support_access_token_hash', true ) ) {
				return;
			}

			$settings = $this->get_anonymize_settings( $user_id );
			if ( empty( $settings ) ) {
				return;
			}

			/**
			 * Master switch to force anonymization on or off for a support user.
			 *
			 * @param bool $enabled Whether masking is enabled.
			 * @param int  $user_id The support user ID.
			 */
			if ( ! apply_filters( 'support_access_is_anonymized', true, $user_id ) ) {
				return;
			}

			$this->anonymize_settings = $settings;

			add_filter( 'get_user_metadata', array( $this, 'filter_meta_read' ), 10, 5 );
			add_filter( 'get_post_metadata', array( $this, 'filter_meta_read' ), 10, 5 );

			// Explicitly configured option keys (default: none).
			foreach ( $settings['options'] as $option_name ) {
				add_filter( 'option_' . $option_name, array( $this, 'filter_option_read' ), 99 );
			}

			// Best-effort masking of core display names in author/comment output.
			if ( ! empty( $settings['mask_core'] ) ) {
				add_filter( 'the_author', array( $this, 'mask_string_filter' ) );
				add_filter( 'get_comment_author', array( $this, 'mask_string_filter' ) );
				add_filter( 'get_comment_author_email', array( $this, 'mask_string_filter' ) );
			}

			// Attach the PII masker to arbitrary object getter/output filters.
			// WooCommerce order/customer getters are included as built-in
			// defaults, but any plugin can register its own hooks via the
			// support_access_anonymize_filters filter below.
			$this->register_masking_filters( $user_id );

			// Mask PII in REST API responses. Modern admin screens (WooCommerce
			// Analytics and the wc-admin customers/orders reports, block/React
			// editors, etc.) are fed by REST and bypass the meta/option/getter
			// filters entirely.
			add_filter( 'rest_post_dispatch', array( $this, 'filter_rest_response' ), 99, 3 );
		}

		/**
		 * Attach the PII masker to a list of filter hooks.
		 *
		 * This is how sensitive data that is not read through core meta/option
		 * filters (e.g. WooCommerce CRUD getters, which work on both legacy and
		 * HPOS storage, or any other plugin's getter/output filters) gets masked.
		 *
		 * @param int $user_id The support user ID.
		 */
		private function register_masking_filters( $user_id ) {
			$hooks = array();

			// Built-in defaults: WooCommerce order/customer getters. These fire
			// regardless of whether orders use legacy posts or HPOS storage.
			if ( function_exists( 'WC' ) ) {
				$props = array(
					'first_name',
					'last_name',
					'company',
					'address_1',
					'address_2',
					'city',
					'state',
					'postcode',
					'country',
					'email',
					'phone',
				);
				foreach ( $props as $prop ) {
					$hooks[] = "woocommerce_order_get_billing_{$prop}";
					$hooks[] = "woocommerce_order_get_shipping_{$prop}";
					$hooks[] = "woocommerce_customer_get_billing_{$prop}";
					$hooks[] = "woocommerce_customer_get_shipping_{$prop}";
				}
				$hooks[] = 'woocommerce_order_get_customer_ip_address';
				$hooks[] = 'woocommerce_order_get_customer_note';
			}

			/**
			 * Filter the list of hook names that should have PII masking applied.
			 *
			 * Any plugin can add its own getter/output filters here so their
			 * sensitive fields are masked for anonymized support users - the
			 * mechanism is not WooCommerce specific. Values passing through each
			 * listed hook are masked (numeric values included, since the hook is
			 * an explicit declaration that the field is PII).
			 *
			 * @param string[] $hooks   Filter hook names.
			 * @param int      $user_id The support user ID.
			 */
			$hooks = apply_filters( 'support_access_anonymize_filters', $hooks, $user_id );

			foreach ( array_unique( (array) $hooks ) as $hook ) {
				if ( is_string( $hook ) && '' !== $hook ) {
					add_filter( $hook, array( $this, 'mask_pii_filter' ), 99 );
				}
			}
		}

		/**
		 * Resolve the effective anonymization settings for a support user.
		 *
		 * @param int $user_id The support user ID.
		 * @return array|false Settings array, or false when masking is off.
		 */
		private function get_anonymize_settings( $user_id ) {
			$level = get_user_meta( $user_id, 'support_access_anonymize_level', true );
			if ( empty( $level ) || 'off' === $level ) {
				return false;
			}

			$match_terms = $this->get_pii_key_terms();
			$skip_terms  = $this->get_pii_skip_terms();
			$value_scan  = true;
			$mask_core   = true;

			switch ( $level ) {
				case 'low':
					$value_scan = false;
					$mask_core  = false;
					break;

				case 'high':
					// Broaden the match set with more ambiguous but often-personal tokens.
					$match_terms = array_merge(
						$match_terms,
						array( 'name', 'user', 'account', 'contact', 'customer', 'personal', 'note', 'comment' )
					);
					break;

				case 'custom':
					$custom = get_user_meta( $user_id, 'support_access_anonymize_custom', true );
					if ( is_array( $custom ) ) {
						if ( ! empty( $custom['match_terms'] ) ) {
							$match_terms = $custom['match_terms'];
						}
						if ( isset( $custom['skip_terms'] ) ) {
							$skip_terms = (array) $custom['skip_terms'];
						}
						$value_scan = ! empty( $custom['value_scan'] );
						$mask_core  = ! empty( $custom['mask_core'] );
					}
					break;

				case 'medium':
				default:
					break;
			}

			$settings = array(
				'level'        => $level,
				'match_terms'  => $match_terms,
				'skip_terms'   => $skip_terms,
				'value_scan'   => $value_scan,
				'mask_core'    => $mask_core,
				'user_meta'    => array(),
				'post_meta'    => array(),
				'options'      => array(),
				'exclude_keys' => array(),
			);

			// Merge host-plugin (instance) config so an embedding plugin can declare
			// its own PII fields declaratively.
			$config = wp_parse_args(
				(array) $this->default_settings['anonymize'],
				array(
					'user_meta_keys' => array(),
					'post_meta_keys' => array(),
					'options'        => array(),
					'extra_terms'    => array(),
					'exclude_keys'   => array(),
				)
			);
			$settings['user_meta']    = (array) $config['user_meta_keys'];
			$settings['post_meta']    = (array) $config['post_meta_keys'];
			$settings['options']      = (array) $config['options'];
			$settings['exclude_keys'] = (array) $config['exclude_keys'];
			if ( ! empty( $config['extra_terms'] ) ) {
				$settings['match_terms'] = array_merge( $settings['match_terms'], (array) $config['extra_terms'] );
			}

			// Runtime filters so any plugin can tune detection per support user.
			$settings['match_terms']  = (array) apply_filters( 'support_access_pii_key_terms', $settings['match_terms'], $user_id );
			$settings['skip_terms']   = (array) apply_filters( 'support_access_pii_skip_terms', $settings['skip_terms'], $user_id );
			$settings['user_meta']    = (array) apply_filters( 'support_access_anonymize_user_meta', $settings['user_meta'], $user_id );
			$settings['post_meta']    = (array) apply_filters( 'support_access_anonymize_post_meta', $settings['post_meta'], $user_id );
			$settings['options']      = (array) apply_filters( 'support_access_anonymize_options', $settings['options'], $user_id );
			$settings['exclude_keys'] = (array) apply_filters( 'support_access_anonymize_exclude_keys', $settings['exclude_keys'], $user_id );
			$settings['value_scan']   = (bool) apply_filters( 'support_access_anonymize_enable_value_scan', $settings['value_scan'], $user_id );

			return $settings;
		}

		/**
		 * Filter callback for get_user_metadata / get_post_metadata.
		 *
		 * @param mixed  $check     Short-circuit value (null by default).
		 * @param int    $object_id Object ID.
		 * @param string $meta_key  Meta key being read.
		 * @param bool   $single    Whether a single value was requested.
		 * @param string $meta_type 'user' or 'post'.
		 * @return mixed Masked value(s), or $check to fall through.
		 */
		public function filter_meta_read( $check, $object_id, $meta_key, $single, $meta_type ) {
			if ( null !== $check ) {
				return $check; // Respect another short-circuit.
			}

			$settings = $this->anonymize_settings;
			if ( empty( $settings ) || '' === $meta_key ) {
				return $check;
			}

			if ( $this->is_protected_key( $meta_key ) || in_array( $meta_key, $settings['exclude_keys'], true ) ) {
				return $check;
			}

			$exact     = ( 'post' === $meta_type ) ? $settings['post_meta'] : $settings['user_meta'];
			$key_match = in_array( $meta_key, $exact, true ) || $this->is_sensitive_key( $meta_key, $settings );

			// Nothing to do unless the key matches or value scanning is enabled.
			if ( ! $key_match && empty( $settings['value_scan'] ) ) {
				return $check;
			}

			// Read the real value(s) without re-triggering this filter.
			static $busy = false;
			if ( $busy ) {
				return $check;
			}
			$busy = true;
			$raw  = get_metadata( $meta_type, $object_id, $meta_key, false );
			$busy = false;

			if ( ! is_array( $raw ) || empty( $raw ) ) {
				return $check;
			}

			$changed = false;
			foreach ( $raw as $i => $value ) {
				if ( $key_match ) {
					$raw[ $i ] = $this->mask_value( $value );
					$changed   = true;
				} elseif ( $this->value_is_pii( $value ) ) {
					$raw[ $i ] = $this->mask_value( $value );
					$changed   = true;
				}
			}

			if ( ! $changed ) {
				return $check;
			}

			return $single ? $raw[0] : $raw;
		}

		/**
		 * Filter callback for configured option_{$name} reads.
		 *
		 * @param mixed $value The option value.
		 * @return mixed Masked value.
		 */
		public function filter_option_read( $value ) {
			if ( empty( $this->anonymize_settings ) ) {
				return $value;
			}
			return $this->mask_value( $value );
		}

		/**
		 * Generic string masking filter (used for core display names, etc.).
		 *
		 * @param mixed $value Incoming value.
		 * @return mixed Masked value.
		 */
		public function mask_string_filter( $value ) {
			if ( empty( $this->anonymize_settings ) || ! is_string( $value ) || '' === trim( $value ) ) {
				return $value;
			}
			return $this->mask_value( $value );
		}

		/**
		 * Masking filter for fields known to be PII (e.g. WooCommerce getters).
		 *
		 * Unlike mask_string_filter(), this masks numeric values too, because the
		 * context guarantees the value is personal data (a phone number, postcode,
		 * etc.) rather than something used in a calculation.
		 *
		 * @param mixed $value Incoming value.
		 * @return mixed Masked value.
		 */
		public function mask_pii_filter( $value ) {
			if ( empty( $this->anonymize_settings ) || ! is_string( $value ) || '' === trim( $value ) ) {
				return $value;
			}
			return $this->mask_value( $value, true );
		}

		/**
		 * Mask PII in REST API responses (wc-admin/analytics, block editors, etc.).
		 *
		 * The same key-name detection used for meta is applied recursively to the
		 * response data, so any field whose key looks like PII (email, first_name,
		 * billing.*, phone, …) is masked. Structural keys (id, count, total, …) are
		 * vetoed by the skip list, so counts and totals are left intact.
		 *
		 * @param mixed           $response Result to send to the client.
		 * @param mixed           $server   Server instance (unused).
		 * @param WP_REST_Request $request  Request used to generate the response.
		 * @return mixed
		 */
		public function filter_rest_response( $response, $server, $request ) {
			if ( empty( $this->anonymize_settings ) || ! ( $response instanceof WP_REST_Response ) ) {
				return $response;
			}

			$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';

			/**
			 * REST route prefixes whose responses should be scanned for PII.
			 * Limited by default to admin data routes to bound overhead.
			 *
			 * @param string[] $prefixes Route prefixes (no leading slash).
			 * @param int      $user_id  The support user ID.
			 */
			// Default to read-only reporting routes. Editable routes are excluded
			// so a masked value can never be saved back over real data; add more
			// via the filter if you know a route is display-only.
			$prefixes = apply_filters(
				'support_access_anonymize_rest_routes',
				array( 'wc-analytics', 'wp/v2/users' ),
				get_current_user_id()
			);

			$matched = false;
			foreach ( (array) $prefixes as $prefix ) {
				if ( 0 === strpos( ltrim( $route, '/' ), $prefix ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				return $response;
			}

			$response->set_data( $this->mask_rest_data( $response->get_data() ) );
			return $response;
		}

		/**
		 * Recursively mask values whose keys look like PII within REST data.
		 *
		 * @param mixed $data  Data node.
		 * @param int   $depth Current recursion depth.
		 * @return mixed
		 */
		private function mask_rest_data( $data, $depth = 0 ) {
			if ( $depth > 12 ) {
				return $data;
			}

			if ( is_array( $data ) ) {
				foreach ( $data as $key => $value ) {
					if ( is_string( $key ) && is_scalar( $value ) && $this->rest_key_is_pii( $key ) ) {
						$data[ $key ] = $this->mask_value( $value, true );
					} else {
						$data[ $key ] = $this->mask_rest_data( $value, $depth + 1 );
					}
				}
			} elseif ( is_object( $data ) ) {
				foreach ( get_object_vars( $data ) as $key => $value ) {
					if ( is_scalar( $value ) && $this->rest_key_is_pii( $key ) ) {
						$data->$key = $this->mask_value( $value, true );
					} else {
						$data->$key = $this->mask_rest_data( $value, $depth + 1 );
					}
				}
			}

			return $data;
		}

		/**
		 * Whether a REST response key should be masked.
		 *
		 * @param string $key The key.
		 * @return bool
		 */
		private function rest_key_is_pii( $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				return false;
			}
			if ( $this->is_protected_key( $key ) || in_array( $key, $this->anonymize_settings['exclude_keys'], true ) ) {
				return false;
			}
			return $this->is_sensitive_key( $key, $this->anonymize_settings );
		}

		/**
		 * Determine whether a meta/option key looks sensitive by its name.
		 *
		 * Keys are tokenized (split on separators and camelCase) and compared as
		 * whole tokens. A "skip" term vetoes a match so field definitions and
		 * settings (e.g. "email_template") are not masked.
		 *
		 * @param string $key      The key to test.
		 * @param array  $settings Resolved settings.
		 * @return bool
		 */
		private function is_sensitive_key( $key, $settings ) {
			$tokens = $this->tokenize_key( $key );
			if ( empty( $tokens ) ) {
				return false;
			}
			$normalized = '_' . implode( '_', $tokens ) . '_';

			foreach ( $settings['skip_terms'] as $term ) {
				if ( $this->term_matches( $term, $tokens, $normalized ) ) {
					return false;
				}
			}
			foreach ( $settings['match_terms'] as $term ) {
				if ( $this->term_matches( $term, $tokens, $normalized ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Split a key into lowercase tokens (handles snake_case, kebab-case, camelCase).
		 *
		 * @param string $key The key.
		 * @return array
		 */
		private function tokenize_key( $key ) {
			$key    = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $key );
			$key    = strtolower( $key );
			$tokens = preg_split( '/[^a-z0-9]+/', $key, -1, PREG_SPLIT_NO_EMPTY );
			return is_array( $tokens ) ? $tokens : array();
		}

		/**
		 * Match a single term against a key's tokens.
		 *
		 * Single-word terms match a whole token; multi-word terms (with "_", "-"
		 * or spaces, e.g. "first_name") match as a token sequence.
		 *
		 * @param string $term       The term to test.
		 * @param array  $tokens     The key's tokens.
		 * @param string $normalized The key normalized to "_a_b_c_".
		 * @return bool
		 */
		private function term_matches( $term, $tokens, $normalized ) {
			$term = strtolower( trim( (string) $term ) );
			if ( '' === $term ) {
				return false;
			}
			if ( preg_match( '/[_\- ]/', $term ) ) {
				$term = '_' . trim( preg_replace( '/[_\- ]+/', '_', $term ), '_' ) . '_';
				return false !== strpos( $normalized, $term );
			}
			return in_array( $term, $tokens, true );
		}

		/**
		 * Whether a key must never be masked (session/permission critical).
		 *
		 * @param string $key The key.
		 * @return bool
		 */
		private function is_protected_key( $key ) {
			$key = (string) $key;

			if ( 0 === strpos( $key, 'support_access' ) ) {
				return true;
			}

			$protected = array(
				'locale',
				'rich_editing',
				'syntax_highlighting',
				'admin_color',
				'use_ssl',
				'show_admin_bar_front',
				'session_tokens',
				'primary_blog',
				'source_domain',
				'dismissed_wp_pointers',
			);
			if ( in_array( $key, $protected, true ) ) {
				return true;
			}

			// Roles/capabilities and user levels (may carry a table prefix on multisite).
			if ( preg_match( '/(capabilities|user_level)$/', $key ) ) {
				return true;
			}

			return false;
		}

		/**
		 * Whether a value looks like PII (email / phone / IP) regardless of key.
		 *
		 * @param mixed $value The value.
		 * @return bool
		 */
		private function value_is_pii( $value ) {
			if ( is_bool( $value ) || null === $value || ! is_scalar( $value ) ) {
				return false;
			}
			$value = (string) $value;
			if ( '' === $value || strlen( $value ) > 2000 ) {
				return false;
			}
			// Email (also matches when embedded in longer text).
			if ( preg_match( '/[^@\s]+@[^@\s]+\.[^@\s]+/', $value ) ) {
				return true;
			}
			// IPv4.
			if ( preg_match( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $value ) ) {
				return true;
			}
			// Phone / card-like: a run of 7+ digits, optionally spaced by common
			// separators (catches both whole-value and embedded numbers).
			if ( preg_match_all( '/\d/', $value ) >= 7 && preg_match( '/(?:\d[\s\-\.\(\)]{0,2}){6,}\d/', $value ) ) {
				return true;
			}
			return false;
		}

		/**
		 * Mask a value while preserving its rough shape so records stay distinguishable.
		 *
		 * @param mixed $value The value.
		 * @return mixed
		 */
		public function mask_value( $value, $force = false ) {
			if ( is_array( $value ) ) {
				$masked = array();
				foreach ( $value as $key => $val ) {
					$masked[ $key ] = $this->mask_value( $val, $force );
				}
				return $masked;
			}
			if ( is_object( $value ) ) {
				foreach ( get_object_vars( $value ) as $key => $val ) {
					$value->$key = $this->mask_value( $val, $force );
				}
				return $value;
			}
			if ( is_bool( $value ) || null === $value ) {
				return $value;
			}

			$string = (string) $value;
			if ( '' === trim( $string ) ) {
				return $value;
			}

			// Never mask purely numeric values in the automatic path. They are
			// frequently used in calculations (order totals, tax, counts,
			// coordinates) and turning them into a masked string changes their
			// type, which can trigger fatal "Unsupported operand types" errors in
			// downstream code. $force is used for fields we know are PII (e.g.
			// WooCommerce phone/postcode getters), which are display-only.
			if ( ! $force && is_numeric( $string ) ) {
				return $value;
			}

			// Email.
			if ( is_email( $string ) ) {
				return $this->mask_email( $string );
			}

			// Digit-heavy values (phone numbers, postcodes, card-like) - keep last 2.
			$digits = preg_replace( '/\D/', '', $string );
			if ( strlen( $digits ) >= 5 && strlen( $digits ) >= ( strlen( $string ) / 2 ) ) {
				$last = substr( $string, -2 );
				return str_repeat( '•', max( 3, strlen( $string ) - 2 ) ) . $last;
			}

			// Generic string - keep the first character.
			$first = function_exists( 'mb_substr' ) ? mb_substr( $string, 0, 1 ) : substr( $string, 0, 1 );
			$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $string ) : strlen( $string );
			return $first . str_repeat( '*', min( 6, max( 3, $len - 1 ) ) );
		}

		/**
		 * Mask an email while preserving shape, e.g. j***@e***.com.
		 *
		 * @param string $email The email.
		 * @return string
		 */
		private function mask_email( $email ) {
			$parts  = explode( '@', $email );
			$local  = isset( $parts[0] ) ? $parts[0] : '';
			$domain = isset( $parts[1] ) ? $parts[1] : '';

			$masked = ( '' !== $local ? substr( $local, 0, 1 ) : '' ) . '***@';

			if ( '' !== $domain ) {
				$dot = strrpos( $domain, '.' );
				if ( false !== $dot ) {
					$masked .= substr( $domain, 0, 1 ) . '***' . substr( $domain, $dot );
				} else {
					$masked .= substr( $domain, 0, 1 ) . '***';
				}
			}

			return $masked;
		}

		/**
		 * Parse a textarea of terms (newline or comma separated) into a clean array.
		 *
		 * @param string $input Raw textarea value.
		 * @return array
		 */
		private function parse_terms_input( $input ) {
			$parts  = preg_split( '/[\r\n,]+/', (string) $input );
			$terms  = array();
			foreach ( (array) $parts as $part ) {
				$part = strtolower( trim( $part ) );
				// Allow letters, numbers, spaces, underscores and hyphens.
				$part = preg_replace( '/[^a-z0-9 _\-]/', '', $part );
				if ( '' !== $part ) {
					$terms[] = $part;
				}
			}
			return array_values( array_unique( $terms ) );
		}

		/**
		 * Default dictionary of PII key terms (match set).
		 *
		 * @return array
		 */
		public function get_pii_key_terms() {
			return array(
				'email',
				'mail',
				'phone',
				'mobile',
				'telephone',
				'fax',
				'address',
				'street',
				'city',
				'zip',
				'postcode',
				'postal',
				'state',
				'country',
				'first_name',
				'last_name',
				'full_name',
				'fullname',
				'nickname',
				'billing',
				'shipping',
				'dob',
				'birthdate',
				'birthday',
				'ssn',
				'vat',
				'tax',
				'card',
				'iban',
				'passport',
				'license',
				'ip',
				'geo',
				'latitude',
				'longitude',
				'company',
			);
		}

		/**
		 * Default skip terms (veto set) - structural/config tokens that are not PII.
		 *
		 * @return array
		 */
		public function get_pii_skip_terms() {
			return array(
				'template',
				'label',
				'format',
				'placeholder',
				'default',
				'example',
				'sample',
				'title',
				'subject',
				'type',
				'slug',
				'field',
				'setting',
				'settings',
				'count',
				'method',
				'total',
				'subtotal',
				'amount',
				'quantity',
				'qty',
				'price',
				'discount',
				'currency',
				'enabled',
				'disabled',
				'status',
				'id',
				'key',
				'hash',
				'token',
				'nonce',
				'version',
				'url',
				'link',
				'icon',
				'image',
				'color',
				'style',
				'class',
				'option',
				'schema',
			);
		}
	}

}
