<?php
/**
 * Mobile App settings and admin workspace for Service Booking Manager.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Settings' ) ) {
	class MPWPB_App_Settings {
		const OPTION = 'mpwpb_app_settings';
		const PAGE   = 'mpwpb-app-home';

		public function __construct() {
			add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		}

		public static function defaults(): array {
			return array(
				'app_enabled'                 => 'no',
				'app_name'                    => '',
				'app_logo'                    => '',
				'app_primary_color'           => '#2563eb',
				'app_background_color'        => '#f8fafc',
				'app_registration_enabled'    => 'yes',
				'app_guest_checkout_enabled'  => 'no',
				'app_payment_timeout_minutes' => 30,
				'app_support_email'           => '',
				'app_support_phone'           => '',
				'app_support_url'             => '',
				'app_terms_url'               => '',
				'app_privacy_url'             => '',
				'app_account_deletion_url'    => '',
				'app_ios_store_url'           => '',
				'app_android_store_url'       => '',
				'app_android_apk_url'         => '',
				'app_min_ios_version'         => '1.0.0',
				'app_min_android_version'     => '1.0.0',
				'app_maintenance'             => 'no',
				'app_maintenance_message'     => '',
				'app_expo_project_id'         => '',
				'app_push_enabled'            => 'no',
				'app_promo_enabled'           => 'no',
				'app_promo_title'             => '',
				'app_promo_description'       => '',
				'app_promo_button_text'       => '',
			);
		}

		public static function get(): array {
			$saved = get_option( self::OPTION, array() );
			return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}

		public static function sanitize_url_strict( $value, array $schemes = array( 'https' ) ): string {
			$url = esc_url_raw( trim( (string) $value ), $schemes );
			if ( ! $url ) {
				return '';
			}
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), $schemes, true ) || empty( $parts['host'] ) ) {
				return '';
			}
			if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) ) {
				return '';
			}
			return $url;
		}

		public function menu(): void {
			$cpt = class_exists( 'MPWPB_Function' ) ? MPWPB_Function::get_cpt() : 'mpwpb_item';
			add_submenu_page(
				'edit.php?post_type=' . $cpt,
				__( 'Mobile App', 'service-booking-manager' ),
				__( 'Mobile App', 'service-booking-manager' ),
				'manage_options',
				self::PAGE,
				array( $this, 'render_page' )
			);
		}

		private function handle_save(): string {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Administrator access required.', 'service-booking-manager' ), '', array( 'response' => 403 ) );
			}
			if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['mpwpb_app_settings_action'] ) ) {
				return '';
			}
			check_admin_referer( self::PAGE );
			$action = sanitize_key( wp_unslash( $_POST['mpwpb_app_settings_action'] ) );
			$current = self::get();

			if ( 'save_customer' === $action ) {
				$color = sanitize_hex_color( wp_unslash( $_POST['app_primary_color'] ?? '' ) );
				$bg    = sanitize_hex_color( wp_unslash( $_POST['app_background_color'] ?? '' ) );
				$timeout = isset( $_POST['app_payment_timeout_minutes'] ) ? absint( $_POST['app_payment_timeout_minutes'] ) : 30;
				$current['app_enabled']                 = isset( $_POST['app_enabled'] ) && 'yes' === $_POST['app_enabled'] ? 'yes' : 'no';
				$current['app_name']                    = sanitize_text_field( wp_unslash( $_POST['app_name'] ?? '' ) );
				$current['app_logo']                    = self::sanitize_url_strict( wp_unslash( $_POST['app_logo'] ?? '' ), array( 'https', 'http' ) );
				$current['app_primary_color']           = $color ?: '#2563eb';
				$current['app_background_color']        = $bg ?: '#f8fafc';
				$current['app_registration_enabled']    = isset( $_POST['app_registration_enabled'] ) && 'yes' === $_POST['app_registration_enabled'] ? 'yes' : 'no';
				$current['app_guest_checkout_enabled']  = isset( $_POST['app_guest_checkout_enabled'] ) && 'yes' === $_POST['app_guest_checkout_enabled'] ? 'yes' : 'no';
				$current['app_payment_timeout_minutes'] = max( 5, min( 180, $timeout ) );
				$current['app_support_email']           = sanitize_email( wp_unslash( $_POST['app_support_email'] ?? '' ) );
				$current['app_support_phone']           = sanitize_text_field( wp_unslash( $_POST['app_support_phone'] ?? '' ) );
				$current['app_support_url']             = self::sanitize_url_strict( wp_unslash( $_POST['app_support_url'] ?? '' ), array( 'https', 'http' ) );
				$current['app_terms_url']               = self::sanitize_url_strict( wp_unslash( $_POST['app_terms_url'] ?? '' ), array( 'https', 'http' ) );
				$current['app_privacy_url']             = self::sanitize_url_strict( wp_unslash( $_POST['app_privacy_url'] ?? '' ), array( 'https', 'http' ) );
				$current['app_account_deletion_url']    = self::sanitize_url_strict( wp_unslash( $_POST['app_account_deletion_url'] ?? '' ), array( 'https', 'http' ) );
				$current['app_ios_store_url']           = self::sanitize_url_strict( wp_unslash( $_POST['app_ios_store_url'] ?? '' ), array( 'https' ) );
				$current['app_android_store_url']       = self::sanitize_url_strict( wp_unslash( $_POST['app_android_store_url'] ?? '' ), array( 'https' ) );
				$current['app_android_apk_url']         = self::sanitize_url_strict( wp_unslash( $_POST['app_android_apk_url'] ?? '' ), array( 'https' ) );
				$current['app_min_ios_version']         = sanitize_text_field( wp_unslash( $_POST['app_min_ios_version'] ?? '1.0.0' ) );
				$current['app_min_android_version']     = sanitize_text_field( wp_unslash( $_POST['app_min_android_version'] ?? '1.0.0' ) );
				$current['app_maintenance']             = isset( $_POST['app_maintenance'] ) && 'yes' === $_POST['app_maintenance'] ? 'yes' : 'no';
				$current['app_maintenance_message']     = sanitize_textarea_field( wp_unslash( $_POST['app_maintenance_message'] ?? '' ) );
				$current['app_expo_project_id']         = sanitize_text_field( wp_unslash( $_POST['app_expo_project_id'] ?? '' ) );
				$current['app_push_enabled']            = isset( $_POST['app_push_enabled'] ) && 'yes' === $_POST['app_push_enabled'] ? 'yes' : 'no';
				update_option( self::OPTION, $current, false );
				return __( 'Customer mobile app settings saved.', 'service-booking-manager' );
			}

			if ( 'save_promotion' === $action ) {
				$current['app_promo_enabled']     = isset( $_POST['app_promo_enabled'] ) && 'yes' === $_POST['app_promo_enabled'] ? 'yes' : 'no';
				$current['app_promo_title']       = sanitize_text_field( wp_unslash( $_POST['app_promo_title'] ?? '' ) );
				$current['app_promo_description'] = sanitize_textarea_field( wp_unslash( $_POST['app_promo_description'] ?? '' ) );
				$current['app_promo_button_text'] = sanitize_text_field( wp_unslash( $_POST['app_promo_button_text'] ?? '' ) );
				update_option( self::OPTION, $current, false );
				return __( 'App download banner settings saved.', 'service-booking-manager' );
			}

			return '';
		}

		public function render_page(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Administrator access required.', 'service-booking-manager' ), '', array( 'response' => 403 ) );
			}
			$notice = $this->handle_save();
			$connection_token = MPWPB_App_Builder_Connection::handle_actions();
			$pro_notice = apply_filters( 'mpwpb_staff_app_handle_admin_actions', '' );
			$active_tab = isset( $_GET['app_tab'] ) ? sanitize_key( wp_unslash( $_GET['app_tab'] ) ) : 'customer';
			$tabs = array(
				'customer'   => __( 'Customer App', 'service-booking-manager' ),
				'staff'      => __( 'Staff App (PRO)', 'service-booking-manager' ),
				'promotion'  => __( 'Download Banner', 'service-booking-manager' ),
				'connection' => __( 'Build Connection', 'service-booking-manager' ),
			);
			if ( ! array_key_exists( $active_tab, $tabs ) ) {
				$active_tab = 'customer';
			}
			$settings = self::get();
			$cpt = class_exists( 'MPWPB_Function' ) ? MPWPB_Function::get_cpt() : 'mpwpb_item';
			$base_url = admin_url( 'edit.php?post_type=' . $cpt . '&page=' . self::PAGE );
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Service Booking Mobile Apps', 'service-booking-manager' ); ?></h1>
				<?php if ( $notice ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
				<?php endif; ?>
				<?php if ( is_string( $pro_notice ) && '' !== $pro_notice ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $pro_notice ); ?></p></div>
				<?php endif; ?>
				<nav class="nav-tab-wrapper" style="margin-bottom:18px;">
					<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'app_tab', $tab_key, $base_url ) ); ?>" class="nav-tab <?php echo $active_tab === $tab_key ? 'nav-tab-active' : ''; ?>">
							<?php echo esc_html( $tab_label ); ?>
						</a>
					<?php endforeach; ?>
				</nav>

				<?php if ( 'customer' === $active_tab ) : ?>
					<form method="post" action="<?php echo esc_url( add_query_arg( 'app_tab', 'customer', $base_url ) ); ?>">
						<?php wp_nonce_field( self::PAGE ); ?>
						<input type="hidden" name="mpwpb_app_settings_action" value="save_customer" />
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Enable Mobile App API', 'service-booking-manager' ); ?></th>
								<td>
									<label><input type="checkbox" name="app_enabled" value="yes" <?php checked( $settings['app_enabled'], 'yes' ); ?> /> <?php esc_html_e( 'Expose the mpwpb-app/v1 REST API for native Android & iOS apps', 'service-booking-manager' ); ?></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_app_name"><?php esc_html_e( 'App Display Name', 'service-booking-manager' ); ?></label></th>
								<td><input id="mpwpb_app_name" type="text" name="app_name" class="regular-text" value="<?php echo esc_attr( $settings['app_name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_app_logo"><?php esc_html_e( 'App Icon / Logo URL (HTTPS)', 'service-booking-manager' ); ?></label></th>
								<td><input id="mpwpb_app_logo" type="url" name="app_logo" class="regular-text" value="<?php echo esc_attr( $settings['app_logo'] ); ?>" placeholder="https://example.com/wp-content/uploads/app-logo.png" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_app_primary_color"><?php esc_html_e( 'Primary Color', 'service-booking-manager' ); ?></label></th>
								<td><input id="mpwpb_app_primary_color" type="text" name="app_primary_color" class="small-text" value="<?php echo esc_attr( $settings['app_primary_color'] ); ?>" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_app_bg_color"><?php esc_html_e( 'Background Color', 'service-booking-manager' ); ?></label></th>
								<td><input id="mpwpb_app_bg_color" type="text" name="app_background_color" class="small-text" value="<?php echo esc_attr( $settings['app_background_color'] ); ?>" /></td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Account & Checkout Policy', 'service-booking-manager' ); ?></th>
								<td>
									<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="app_registration_enabled" value="yes" <?php checked( $settings['app_registration_enabled'], 'yes' ); ?> /> <?php esc_html_e( 'Allow new customer sign-up from the app', 'service-booking-manager' ); ?></label>
									<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="app_guest_checkout_enabled" value="yes" <?php checked( $settings['app_guest_checkout_enabled'], 'yes' ); ?> /> <?php esc_html_e( 'Allow guest booking checkout without signing in', 'service-booking-manager' ); ?></label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_app_push_enabled"><?php esc_html_e( 'Push Notifications', 'service-booking-manager' ); ?></label></th>
								<td>
									<label style="display:block;margin-bottom:6px;"><input id="mpwpb_app_push_enabled" type="checkbox" name="app_push_enabled" value="yes" <?php checked( $settings['app_push_enabled'], 'yes' ); ?> /> <?php esc_html_e( 'Send booking confirmations & updates via Expo Push API', 'service-booking-manager' ); ?></label>
									<input type="text" name="app_expo_project_id" class="regular-text" value="<?php echo esc_attr( $settings['app_expo_project_id'] ); ?>" placeholder="Expo EAS Project ID (optional)" />
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_app_support_email"><?php esc_html_e( 'Support Contact', 'service-booking-manager' ); ?></label></th>
								<td>
									<input id="mpwpb_app_support_email" type="email" name="app_support_email" class="regular-text" value="<?php echo esc_attr( $settings['app_support_email'] ); ?>" placeholder="support@example.com" /><br/><br/>
									<input type="text" name="app_support_phone" class="regular-text" value="<?php echo esc_attr( $settings['app_support_phone'] ); ?>" placeholder="+1 555 010 2030" /><br/><br/>
									<input type="url" name="app_support_url" class="regular-text" value="<?php echo esc_attr( $settings['app_support_url'] ); ?>" placeholder="https://example.com/support" />
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Legal URLs (App Store & Play Store)', 'service-booking-manager' ); ?></th>
								<td>
									<input type="url" name="app_terms_url" class="regular-text" value="<?php echo esc_attr( $settings['app_terms_url'] ); ?>" placeholder="Terms URL (https://...)" /><br/><br/>
									<input type="url" name="app_privacy_url" class="regular-text" value="<?php echo esc_attr( $settings['app_privacy_url'] ); ?>" placeholder="Privacy Policy URL (https://...)" /><br/><br/>
									<input type="url" name="app_account_deletion_url" class="regular-text" value="<?php echo esc_attr( $settings['app_account_deletion_url'] ); ?>" placeholder="Account Deletion URL (https://...)" />
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Release & Store Links', 'service-booking-manager' ); ?></th>
								<td>
									<input type="url" name="app_ios_store_url" class="regular-text" value="<?php echo esc_attr( $settings['app_ios_store_url'] ); ?>" placeholder="Apple App Store / TestFlight URL (https://...)" /><br/><br/>
									<input type="url" name="app_android_store_url" class="regular-text" value="<?php echo esc_attr( $settings['app_android_store_url'] ); ?>" placeholder="Google Play Store URL (https://...)" /><br/><br/>
									<input type="url" name="app_android_apk_url" class="regular-text" value="<?php echo esc_attr( $settings['app_android_apk_url'] ); ?>" placeholder="Direct Android APK URL (https://...)" />
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Minimum App Versions & Maintenance', 'service-booking-manager' ); ?></th>
								<td>
									iOS: <input type="text" name="app_min_ios_version" class="small-text" value="<?php echo esc_attr( $settings['app_min_ios_version'] ); ?>" />
									&nbsp;Android: <input type="text" name="app_min_android_version" class="small-text" value="<?php echo esc_attr( $settings['app_min_android_version'] ); ?>" /><br/><br/>
									<label><input type="checkbox" name="app_maintenance" value="yes" <?php checked( $settings['app_maintenance'], 'yes' ); ?> /> <?php esc_html_e( 'Maintenance mode', 'service-booking-manager' ); ?></label><br/><br/>
									<textarea name="app_maintenance_message" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'Maintenance message shown inside the app', 'service-booking-manager' ); ?>"><?php echo esc_textarea( $settings['app_maintenance_message'] ); ?></textarea>
								</td>
							</tr>
						</table>
						<?php submit_button( __( 'Save Customer App Settings', 'service-booking-manager' ) ); ?>
					</form>
				<?php elseif ( 'staff' === $active_tab ) : ?>
					<?php
					if ( has_action( 'mpwpb_app_staff_settings_tab' ) ) {
						do_action( 'mpwpb_app_staff_settings_tab', $base_url );
					} else {
						echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Activate Service Booking Manager PRO to enable the native Staff & Provider App settings and queue endpoints.', 'service-booking-manager' ) . '</p></div>';
					}
					?>
				<?php elseif ( 'promotion' === $active_tab ) : ?>
					<form method="post" action="<?php echo esc_url( add_query_arg( 'app_tab', 'promotion', $base_url ) ); ?>">
						<?php wp_nonce_field( self::PAGE ); ?>
						<input type="hidden" name="mpwpb_app_settings_action" value="save_promotion" />
						<p><?php esc_html_e( 'Place [mpwpb_app_download] on any page for the Customer App download banner, or [mpwpb_staff_app_download] for the Staff App banner.', 'service-booking-manager' ); ?></p>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Enable Download Banner', 'service-booking-manager' ); ?></th>
								<td><label><input type="checkbox" name="app_promo_enabled" value="yes" <?php checked( $settings['app_promo_enabled'], 'yes' ); ?> /> <?php esc_html_e( 'Render Customer App download banner for [mpwpb_app_download]', 'service-booking-manager' ); ?></label></td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_promo_title"><?php esc_html_e( 'Banner Title', 'service-booking-manager' ); ?></label></th>
								<td><input id="mpwpb_promo_title" type="text" name="app_promo_title" class="regular-text" value="<?php echo esc_attr( $settings['app_promo_title'] ); ?>" placeholder="<?php esc_attr_e( 'Book Services Faster on Mobile', 'service-booking-manager' ); ?>" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_promo_desc"><?php esc_html_e( 'Banner Description', 'service-booking-manager' ); ?></label></th>
								<td><textarea id="mpwpb_promo_desc" name="app_promo_description" rows="3" class="large-text"><?php echo esc_textarea( $settings['app_promo_description'] ); ?></textarea></td>
							</tr>
							<tr>
								<th scope="row"><label for="mpwpb_promo_btn"><?php esc_html_e( 'Android Button Label', 'service-booking-manager' ); ?></label></th>
								<td><input id="mpwpb_promo_btn" type="text" name="app_promo_button_text" class="regular-text" value="<?php echo esc_attr( $settings['app_promo_button_text'] ); ?>" placeholder="<?php esc_attr_e( 'Download Android APK', 'service-booking-manager' ); ?>" /></td>
							</tr>
						</table>
						<?php submit_button( __( 'Save Banner Settings', 'service-booking-manager' ) ); ?>
					</form>
				<?php else : ?>
					<?php MPWPB_App_Builder_Connection::render_panel( $connection_token ); ?>
				<?php endif; ?>
			</div>
			<?php
		}
	}
	new MPWPB_App_Settings();
}
