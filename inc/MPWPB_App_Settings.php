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
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		}

		public static function defaults(): array {
			return array(
				'app_enabled'                 => 'no',
				'app_name'                    => '',
				'app_logo'                    => '',
				'app_primary_color'           => '#0f766e',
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

		public static function allowed_url_schemes(): array {
			$local = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
			return $local ? array( 'https', 'http' ) : array( 'https' );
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

		public function enqueue_assets( string $hook ): void {
			if ( false === strpos( $hook, self::PAGE ) ) {
				return;
			}
			$ver = defined( 'MPWPB_VERSION' ) ? MPWPB_VERSION : '1.4.4';
			wp_enqueue_media();
			wp_enqueue_style( 'mpwpb-app-admin', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb-app-admin.css', array(), $ver );
			wp_enqueue_script( 'mpwpb-app-admin', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb-app-admin.js', array(), $ver, true );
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
			$action  = sanitize_key( wp_unslash( $_POST['mpwpb_app_settings_action'] ) );
			$current = self::get();
			$schemes = self::allowed_url_schemes();

			if ( 'save_customer' === $action ) {
				$color   = sanitize_hex_color( wp_unslash( $_POST['app_primary_color'] ?? '' ) );
				$bg      = sanitize_hex_color( wp_unslash( $_POST['app_background_color'] ?? '' ) );
				$timeout = isset( $_POST['app_payment_timeout_minutes'] ) ? absint( $_POST['app_payment_timeout_minutes'] ) : 30;
				$current['app_enabled']                 = isset( $_POST['app_enabled'] ) && 'yes' === $_POST['app_enabled'] ? 'yes' : 'no';
				$current['app_name']                    = sanitize_text_field( wp_unslash( $_POST['app_name'] ?? '' ) );
				$current['app_logo']                    = self::sanitize_url_strict( wp_unslash( $_POST['app_logo'] ?? '' ), array( 'https', 'http' ) );
				$current['app_primary_color']           = $color ?: '#0f766e';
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
				$current['app_ios_store_url']           = self::sanitize_url_strict( wp_unslash( $_POST['app_ios_store_url'] ?? '' ), $schemes );
				$current['app_android_store_url']       = self::sanitize_url_strict( wp_unslash( $_POST['app_android_store_url'] ?? '' ), $schemes );
				$current['app_android_apk_url']         = self::sanitize_url_strict( wp_unslash( $_POST['app_android_apk_url'] ?? '' ), $schemes );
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
			$notice           = $this->handle_save();
			$connection_token = MPWPB_App_Builder_Connection::handle_actions();
			$pro_notice       = apply_filters( 'mpwpb_staff_app_handle_admin_actions', '' );
			$active_tab       = isset( $_GET['app_tab'] ) ? sanitize_key( wp_unslash( $_GET['app_tab'] ) ) : 'customer';
			$tabs             = array(
				'customer'   => array(
					'label' => __( 'Customer App', 'service-booking-manager' ),
					'icon'  => 'dashicons-smartphone',
				),
				'staff'      => array(
					'label' => __( 'Staff App (PRO)', 'service-booking-manager' ),
					'icon'  => 'dashicons-id-alt',
				),
				'promotion'  => array(
					'label' => __( 'Download Banner', 'service-booking-manager' ),
					'icon'  => 'dashicons-megaphone',
				),
				'connection' => array(
					'label' => __( 'Build Connection', 'service-booking-manager' ),
					'icon'  => 'dashicons-admin-links',
				),
			);
			if ( ! array_key_exists( $active_tab, $tabs ) ) {
				$active_tab = 'customer';
			}
			$settings         = self::get();
			$staff_enabled    = (bool) apply_filters( 'mpwpb_staff_app_enabled', false );
			$conn_state       = get_option( MPWPB_App_Builder_Connection::OPTION, array() );
			$builder_active   = ! empty( $conn_state['hash'] );
			$cpt              = class_exists( 'MPWPB_Function' ) ? MPWPB_Function::get_cpt() : 'mpwpb_item';
			$base_url         = admin_url( 'edit.php?post_type=' . $cpt . '&page=' . self::PAGE );
			?>
			<div class="wrap mpwpb-app-wrap">
				<div class="mpwpb-app-hero">
					<div class="mpwpb-app-hero-left">
						<div class="mpwpb-app-hero-icon"><span class="dashicons dashicons-smartphone" aria-hidden="true"></span></div>
						<div>
							<h1><?php esc_html_e( 'Service Booking Mobile Apps', 'service-booking-manager' ); ?></h1>
							<p><?php esc_html_e( 'Configure Android & iOS Customer and Staff apps, checkout policies, banners, and apps.bithi.online build keys.', 'service-booking-manager' ); ?></p>
						</div>
					</div>
					<div class="mpwpb-app-hero-pills">
						<span class="mpwpb-pill <?php echo 'yes' === $settings['app_enabled'] ? 'is-on' : 'is-warn'; ?>">
							<span class="mpwpb-pill-dot"></span>
							<?php echo 'yes' === $settings['app_enabled'] ? esc_html__( 'Customer API Live', 'service-booking-manager' ) : esc_html__( 'Customer API Off', 'service-booking-manager' ); ?>
						</span>
						<span class="mpwpb-pill <?php echo $staff_enabled ? 'is-on' : ''; ?>">
							<span class="mpwpb-pill-dot"></span>
							<?php echo $staff_enabled ? esc_html__( 'Staff App Live', 'service-booking-manager' ) : esc_html__( 'Staff App Off', 'service-booking-manager' ); ?>
						</span>
						<span class="mpwpb-pill <?php echo $builder_active ? 'is-on' : 'is-warn'; ?>">
							<span class="mpwpb-pill-dot"></span>
							<?php echo $builder_active ? esc_html__( 'Builder Key Active', 'service-booking-manager' ) : esc_html__( 'Builder Not Connected', 'service-booking-manager' ); ?>
						</span>
					</div>
				</div>

				<?php if ( $notice ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
				<?php endif; ?>
				<?php if ( is_string( $pro_notice ) && '' !== $pro_notice ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $pro_notice ); ?></p></div>
				<?php endif; ?>

				<nav class="mpwpb-app-tabs" aria-label="<?php esc_attr_e( 'Mobile App sections', 'service-booking-manager' ); ?>">
					<?php foreach ( $tabs as $tab_key => $tab_meta ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'app_tab', $tab_key, $base_url ) ); ?>" class="mpwpb-app-tab <?php echo $active_tab === $tab_key ? 'is-active' : ''; ?>">
							<span class="dashicons <?php echo esc_attr( $tab_meta['icon'] ); ?>" aria-hidden="true"></span>
							<span><?php echo esc_html( $tab_meta['label'] ); ?></span>
						</a>
					<?php endforeach; ?>
				</nav>

				<?php if ( 'customer' === $active_tab ) : ?>
					<form method="post" action="<?php echo esc_url( add_query_arg( 'app_tab', 'customer', $base_url ) ); ?>">
						<?php wp_nonce_field( self::PAGE ); ?>
						<input type="hidden" name="mpwpb_app_settings_action" value="save_customer" />

						<div class="mpwpb-app-grid">
							<section class="mpwpb-card">
								<header class="mpwpb-card-head">
									<div class="mpwpb-card-title-group">
										<div class="mpwpb-card-icon"><span class="dashicons dashicons-admin-appearance"></span></div>
										<div>
											<h2><?php esc_html_e( 'API Access & App Branding', 'service-booking-manager' ); ?></h2>
											<p><?php esc_html_e( 'Enable endpoints and customize app identity and colors.', 'service-booking-manager' ); ?></p>
										</div>
									</div>
								</header>
								<div class="mpwpb-card-body">
									<div class="mpwpb-toggle-row">
										<div class="mpwpb-toggle-copy">
											<strong><?php esc_html_e( 'Enable Customer Mobile App API', 'service-booking-manager' ); ?></strong>
											<span><?php esc_html_e( 'Exposes /wp-json/mpwpb-app/v1/* for Android & iOS apps.', 'service-booking-manager' ); ?></span>
										</div>
										<label class="mpwpb-switch">
											<input type="checkbox" name="app_enabled" value="yes" <?php checked( $settings['app_enabled'], 'yes' ); ?> />
											<span class="mpwpb-switch-slider"></span>
										</label>
									</div>

									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_app_name"><?php esc_html_e( 'App Display Name', 'service-booking-manager' ); ?></label>
										<input id="mpwpb_app_name" type="text" name="app_name" value="<?php echo esc_attr( $settings['app_name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
									</div>

									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_app_logo"><?php esc_html_e( 'App Icon / Logo', 'service-booking-manager' ); ?></label>
										<div class="mpwpb-media-row">
											<div class="mpwpb-media-preview" id="mpwpb_app_logo_preview">
												<?php if ( ! empty( $settings['app_logo'] ) ) : ?>
													<img src="<?php echo esc_url( $settings['app_logo'] ); ?>" alt="" />
												<?php else : ?>
													<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
												<?php endif; ?>
											</div>
											<div class="mpwpb-media-inputs">
												<input id="mpwpb_app_logo" type="url" name="app_logo" value="<?php echo esc_attr( $settings['app_logo'] ); ?>" placeholder="https://example.com/wp-content/uploads/app-logo.png" />
												<button type="button" class="mpwpb-btn" data-mpwpb-media-btn data-mpwpb-media-input="mpwpb_app_logo" data-mpwpb-media-preview="mpwpb_app_logo_preview" data-mpwpb-media-title="<?php esc_attr_e( 'Select App Logo', 'service-booking-manager' ); ?>"><?php esc_html_e( 'Choose', 'service-booking-manager' ); ?></button>
											</div>
										</div>
										<span class="mpwpb-field-hint"><?php esc_html_e( 'Recommended 1024x1024 PNG/JPG over HTTPS for Android & iOS builds.', 'service-booking-manager' ); ?></span>
									</div>

									<div class="mpwpb-field-row">
										<div class="mpwpb-field" data-mpwpb-color-pair>
											<label class="mpwpb-field-label" for="mpwpb_app_primary_color"><?php esc_html_e( 'Primary Color', 'service-booking-manager' ); ?></label>
											<div class="mpwpb-color-control">
												<input type="color" value="<?php echo esc_attr( $settings['app_primary_color'] ?: '#0f766e' ); ?>" aria-label="<?php esc_attr_e( 'Primary Color Picker', 'service-booking-manager' ); ?>" />
												<input id="mpwpb_app_primary_color" type="text" name="app_primary_color" value="<?php echo esc_attr( $settings['app_primary_color'] ); ?>" />
											</div>
										</div>
										<div class="mpwpb-field" data-mpwpb-color-pair>
											<label class="mpwpb-field-label" for="mpwpb_app_bg_color"><?php esc_html_e( 'Background Color', 'service-booking-manager' ); ?></label>
											<div class="mpwpb-color-control">
												<input type="color" value="<?php echo esc_attr( $settings['app_background_color'] ?: '#f8fafc' ); ?>" aria-label="<?php esc_attr_e( 'Background Color Picker', 'service-booking-manager' ); ?>" />
												<input id="mpwpb_app_bg_color" type="text" name="app_background_color" value="<?php echo esc_attr( $settings['app_background_color'] ); ?>" />
											</div>
										</div>
									</div>
								</div>
							</section>

							<section class="mpwpb-card">
								<header class="mpwpb-card-head">
									<div class="mpwpb-card-title-group">
										<div class="mpwpb-card-icon"><span class="dashicons dashicons-shield"></span></div>
										<div>
											<h2><?php esc_html_e( 'Accounts, Checkout & Push', 'service-booking-manager' ); ?></h2>
											<p><?php esc_html_e( 'Control sign-up, guest checkout, payment window, and Expo Push alerts.', 'service-booking-manager' ); ?></p>
										</div>
									</div>
								</header>
								<div class="mpwpb-card-body">
									<div class="mpwpb-toggle-row">
										<div class="mpwpb-toggle-copy">
											<strong><?php esc_html_e( 'Allow Customer Registration', 'service-booking-manager' ); ?></strong>
											<span><?php esc_html_e( 'Let customers create new accounts directly inside the mobile app.', 'service-booking-manager' ); ?></span>
										</div>
										<label class="mpwpb-switch">
											<input type="checkbox" name="app_registration_enabled" value="yes" <?php checked( $settings['app_registration_enabled'], 'yes' ); ?> />
											<span class="mpwpb-switch-slider"></span>
										</label>
									</div>

									<div class="mpwpb-toggle-row">
										<div class="mpwpb-toggle-copy">
											<strong><?php esc_html_e( 'Allow Guest Booking Checkout', 'service-booking-manager' ); ?></strong>
											<span><?php esc_html_e( 'Permit customers to book appointments without signing in first.', 'service-booking-manager' ); ?></span>
										</div>
										<label class="mpwpb-switch">
											<input type="checkbox" name="app_guest_checkout_enabled" value="yes" <?php checked( $settings['app_guest_checkout_enabled'], 'yes' ); ?> />
											<span class="mpwpb-switch-slider"></span>
										</label>
									</div>

									<div class="mpwpb-toggle-row">
										<div class="mpwpb-toggle-copy">
											<strong><?php esc_html_e( 'Enable Expo Push Notifications', 'service-booking-manager' ); ?></strong>
											<span><?php esc_html_e( 'Send real-time booking confirmation & status alerts.', 'service-booking-manager' ); ?></span>
										</div>
										<label class="mpwpb-switch">
											<input id="mpwpb_app_push_enabled" type="checkbox" name="app_push_enabled" value="yes" <?php checked( $settings['app_push_enabled'], 'yes' ); ?> />
											<span class="mpwpb-switch-slider"></span>
										</label>
									</div>

									<div class="mpwpb-field-row">
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_timeout"><?php esc_html_e( 'Payment Hold Timeout (min)', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_timeout" type="number" min="5" max="180" name="app_payment_timeout_minutes" value="<?php echo esc_attr( (string) $settings['app_payment_timeout_minutes'] ); ?>" />
										</div>
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_expo_id"><?php esc_html_e( 'Expo EAS Project ID', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_expo_id" type="text" name="app_expo_project_id" value="<?php echo esc_attr( $settings['app_expo_project_id'] ); ?>" placeholder="Optional UUID" />
										</div>
									</div>
								</div>
							</section>

							<section class="mpwpb-card">
								<header class="mpwpb-card-head">
									<div class="mpwpb-card-title-group">
										<div class="mpwpb-card-icon"><span class="dashicons dashicons-sos"></span></div>
										<div>
											<h2><?php esc_html_e( 'Support & Store Policy Links', 'service-booking-manager' ); ?></h2>
											<p><?php esc_html_e( 'Displayed in Profile & Help screens for Play Store / App Store review.', 'service-booking-manager' ); ?></p>
										</div>
									</div>
								</header>
								<div class="mpwpb-card-body">
									<div class="mpwpb-field-row">
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_support_email"><?php esc_html_e( 'Support Email', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_support_email" type="email" name="app_support_email" value="<?php echo esc_attr( $settings['app_support_email'] ); ?>" placeholder="support@example.com" />
										</div>
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_support_phone"><?php esc_html_e( 'Support Phone', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_support_phone" type="text" name="app_support_phone" value="<?php echo esc_attr( $settings['app_support_phone'] ); ?>" placeholder="+1 555 010 2030" />
										</div>
									</div>
									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_app_support_url"><?php esc_html_e( 'Support Website URL', 'service-booking-manager' ); ?></label>
										<input id="mpwpb_app_support_url" type="url" name="app_support_url" value="<?php echo esc_attr( $settings['app_support_url'] ); ?>" placeholder="https://example.com/support" />
									</div>
									<div class="mpwpb-field-row">
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_terms_url"><?php esc_html_e( 'Terms of Service URL', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_terms_url" type="url" name="app_terms_url" value="<?php echo esc_attr( $settings['app_terms_url'] ); ?>" placeholder="https://example.com/terms" />
										</div>
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_privacy_url"><?php esc_html_e( 'Privacy Policy URL', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_privacy_url" type="url" name="app_privacy_url" value="<?php echo esc_attr( $settings['app_privacy_url'] ); ?>" placeholder="https://example.com/privacy" />
										</div>
									</div>
									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_app_del_url"><?php esc_html_e( 'Account Deletion Info URL', 'service-booking-manager' ); ?></label>
										<input id="mpwpb_app_del_url" type="url" name="app_account_deletion_url" value="<?php echo esc_attr( $settings['app_account_deletion_url'] ); ?>" placeholder="https://example.com/account-deletion" />
									</div>
								</div>
							</section>

							<section class="mpwpb-card">
								<header class="mpwpb-card-head">
									<div class="mpwpb-card-title-group">
										<div class="mpwpb-card-icon"><span class="dashicons dashicons-cloud-upload"></span></div>
										<div>
											<h2><?php esc_html_e( 'Releases, Versions & Maintenance', 'service-booking-manager' ); ?></h2>
											<p><?php esc_html_e( 'Store links, direct Android APK URL, and optional maintenance notice.', 'service-booking-manager' ); ?></p>
										</div>
									</div>
								</header>
								<div class="mpwpb-card-body">
									<div class="mpwpb-field-row">
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_ios_url"><?php esc_html_e( 'Apple App Store / TestFlight URL', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_ios_url" type="url" name="app_ios_store_url" value="<?php echo esc_attr( $settings['app_ios_store_url'] ); ?>" placeholder="https://apps.apple.com/..." />
										</div>
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_app_play_url"><?php esc_html_e( 'Google Play Store URL', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_app_play_url" type="url" name="app_android_store_url" value="<?php echo esc_attr( $settings['app_android_store_url'] ); ?>" placeholder="https://play.google.com/..." />
										</div>
									</div>
									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_app_apk_url"><?php esc_html_e( 'Direct Android APK Download URL', 'service-booking-manager' ); ?></label>
										<input id="mpwpb_app_apk_url" type="url" name="app_android_apk_url" value="<?php echo esc_attr( $settings['app_android_apk_url'] ); ?>" placeholder="https://apps.bithi.online/..." />
									</div>
									<div class="mpwpb-field-row">
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_min_ios"><?php esc_html_e( 'Min iOS Version', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_min_ios" type="text" name="app_min_ios_version" value="<?php echo esc_attr( $settings['app_min_ios_version'] ); ?>" />
										</div>
										<div class="mpwpb-field">
											<label class="mpwpb-field-label" for="mpwpb_min_android"><?php esc_html_e( 'Min Android Version', 'service-booking-manager' ); ?></label>
											<input id="mpwpb_min_android" type="text" name="app_min_android_version" value="<?php echo esc_attr( $settings['app_min_android_version'] ); ?>" />
										</div>
									</div>
									<div class="mpwpb-toggle-row">
										<div class="mpwpb-toggle-copy">
											<strong><?php esc_html_e( 'App Maintenance Mode', 'service-booking-manager' ); ?></strong>
											<span><?php esc_html_e( 'Displays a maintenance notice inside the mobile app without disabling your website.', 'service-booking-manager' ); ?></span>
										</div>
										<label class="mpwpb-switch">
											<input type="checkbox" name="app_maintenance" value="yes" <?php checked( $settings['app_maintenance'], 'yes' ); ?> />
											<span class="mpwpb-switch-slider"></span>
										</label>
									</div>
									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_maint_msg"><?php esc_html_e( 'Maintenance Message', 'service-booking-manager' ); ?></label>
										<textarea id="mpwpb_maint_msg" name="app_maintenance_message" rows="2" placeholder="<?php esc_attr_e( 'Scheduled maintenance is underway. Please try again shortly.', 'service-booking-manager' ); ?>"><?php echo esc_textarea( $settings['app_maintenance_message'] ); ?></textarea>
									</div>
								</div>
							</section>
						</div>

						<div class="mpwpb-savebar">
							<span class="mpwpb-savebar-note"><?php esc_html_e( 'Changes take effect immediately across connected Android & iOS apps.', 'service-booking-manager' ); ?></span>
							<button type="submit" class="mpwpb-btn mpwpb-btn-primary"><?php esc_html_e( 'Save Customer App Settings', 'service-booking-manager' ); ?></button>
						</div>
					</form>

				<?php elseif ( 'staff' === $active_tab ) : ?>
					<?php
					if ( has_action( 'mpwpb_app_staff_settings_tab' ) ) {
						do_action( 'mpwpb_app_staff_settings_tab', $base_url );
					} else {
						?>
						<div class="mpwpb-app-grid mpwpb-app-grid--single">
							<section class="mpwpb-card">
								<header class="mpwpb-card-head">
									<div class="mpwpb-card-title-group">
										<div class="mpwpb-card-icon"><span class="dashicons dashicons-lock"></span></div>
										<div>
											<h2><?php esc_html_e( 'Staff & Provider Mobile App (PRO)', 'service-booking-manager' ); ?></h2>
											<p><?php esc_html_e( 'Dedicated native Android & iOS companion app for your service specialists.', 'service-booking-manager' ); ?></p>
										</div>
									</div>
								</header>
								<div class="mpwpb-card-body">
									<p><?php esc_html_e( 'Activate Service Booking Manager PRO to enable the Staff App REST APIs, PIN check-in verification, live job queue, and mobile schedule editor.', 'service-booking-manager' ); ?></p>
								</div>
							</section>
						</div>
						<?php
					}
					?>

				<?php elseif ( 'promotion' === $active_tab ) : ?>
					<?php
					$preview_bg    = $settings['app_primary_color'] ?: '#0f766e';
					$preview_title = $settings['app_promo_title'] ?: ( $settings['app_name'] ?: __( 'Service Booking Mobile App', 'service-booking-manager' ) );
					$preview_desc  = $settings['app_promo_description'] ?: __( 'Book appointments faster, manage reschedules, and track service status on Android & iOS.', 'service-booking-manager' );
					$preview_btn   = $settings['app_promo_button_text'] ?: __( 'Download Android APK', 'service-booking-manager' );
					?>
					<form method="post" action="<?php echo esc_url( add_query_arg( 'app_tab', 'promotion', $base_url ) ); ?>">
						<?php wp_nonce_field( self::PAGE ); ?>
						<input type="hidden" name="mpwpb_app_settings_action" value="save_promotion" />

						<div class="mpwpb-app-grid">
							<section class="mpwpb-card">
								<header class="mpwpb-card-head">
									<div class="mpwpb-card-title-group">
										<div class="mpwpb-card-icon"><span class="dashicons dashicons-megaphone"></span></div>
										<div>
											<h2><?php esc_html_e( 'Website App Download Banner', 'service-booking-manager' ); ?></h2>
											<p><?php esc_html_e( 'Customize the Customer App promotion card rendered by the shortcode.', 'service-booking-manager' ); ?></p>
										</div>
									</div>
								</header>
								<div class="mpwpb-card-body">
									<div class="mpwpb-toggle-row">
										<div class="mpwpb-toggle-copy">
											<strong><?php esc_html_e( 'Enable Customer App Download Banner', 'service-booking-manager' ); ?></strong>
											<span><?php esc_html_e( 'Required for [mpwpb_app_download] to render publicly when an APK/Store URL is set.', 'service-booking-manager' ); ?></span>
										</div>
										<label class="mpwpb-switch">
											<input type="checkbox" name="app_promo_enabled" value="yes" <?php checked( $settings['app_promo_enabled'], 'yes' ); ?> />
											<span class="mpwpb-switch-slider"></span>
										</label>
									</div>

									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_promo_title"><?php esc_html_e( 'Banner Title', 'service-booking-manager' ); ?></label>
										<input id="mpwpb_promo_title" type="text" name="app_promo_title" value="<?php echo esc_attr( $settings['app_promo_title'] ); ?>" placeholder="<?php esc_attr_e( 'Book Services Faster on Mobile', 'service-booking-manager' ); ?>" />
									</div>

									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_promo_desc"><?php esc_html_e( 'Banner Description', 'service-booking-manager' ); ?></label>
										<textarea id="mpwpb_promo_desc" name="app_promo_description" rows="3" placeholder="<?php esc_attr_e( 'Install our Android or iOS app to book slots, track updates, and manage appointments.', 'service-booking-manager' ); ?>"><?php echo esc_textarea( $settings['app_promo_description'] ); ?></textarea>
									</div>

									<div class="mpwpb-field">
										<label class="mpwpb-field-label" for="mpwpb_promo_btn"><?php esc_html_e( 'Android Button Label', 'service-booking-manager' ); ?></label>
										<input id="mpwpb_promo_btn" type="text" name="app_promo_button_text" value="<?php echo esc_attr( $settings['app_promo_button_text'] ); ?>" placeholder="<?php esc_attr_e( 'Download Android APK', 'service-booking-manager' ); ?>" />
									</div>
								</div>
							</section>

							<section class="mpwpb-card">
								<header class="mpwpb-card-head">
									<div class="mpwpb-card-title-group">
										<div class="mpwpb-card-icon"><span class="dashicons dashicons-shortcode"></span></div>
										<div>
											<h2><?php esc_html_e( 'Shortcodes & Live Banner Preview', 'service-booking-manager' ); ?></h2>
											<p><?php esc_html_e( 'Copy either shortcode onto any WordPress page or Elementor widget.', 'service-booking-manager' ); ?></p>
										</div>
									</div>
								</header>
								<div class="mpwpb-card-body">
									<div class="mpwpb-shortcode-row">
										<div>
											<code id="mpwpb_sc_customer">[mpwpb_app_download]</code>
											<div class="mpwpb-field-hint"><?php esc_html_e( 'Customer App download card', 'service-booking-manager' ); ?></div>
										</div>
										<div>
											<button type="button" class="mpwpb-btn" data-mpwpb-copy="mpwpb_sc_customer" data-mpwpb-copy-status="mpwpb_sc_cust_status"><?php esc_html_e( 'Copy', 'service-booking-manager' ); ?></button>
											<span class="mpwpb-copy-feedback" id="mpwpb_sc_cust_status"></span>
										</div>
									</div>

									<div class="mpwpb-shortcode-row">
										<div>
											<code id="mpwpb_sc_staff">[mpwpb_staff_app_download]</code>
											<div class="mpwpb-field-hint"><?php esc_html_e( 'Staff App download card (PRO)', 'service-booking-manager' ); ?></div>
										</div>
										<div>
											<button type="button" class="mpwpb-btn" data-mpwpb-copy="mpwpb_sc_staff" data-mpwpb-copy-status="mpwpb_sc_staff_status"><?php esc_html_e( 'Copy', 'service-booking-manager' ); ?></button>
											<span class="mpwpb-copy-feedback" id="mpwpb_sc_staff_status"></span>
										</div>
									</div>

									<div>
										<span class="mpwpb-field-label" style="display:block;margin-bottom:8px;"><?php esc_html_e( 'Customer Banner Preview', 'service-booking-manager' ); ?></span>
										<div class="mpwpb-banner-preview" style="background: <?php echo esc_attr( $preview_bg ); ?>;">
											<div class="mpwpb-banner-preview-main">
												<?php if ( ! empty( $settings['app_logo'] ) ) : ?>
													<img src="<?php echo esc_url( $settings['app_logo'] ); ?>" alt="" />
												<?php endif; ?>
												<div>
													<h4><?php echo esc_html( $preview_title ); ?></h4>
													<p><?php echo esc_html( $preview_desc ); ?></p>
												</div>
											</div>
											<span class="mpwpb-banner-preview-cta"><?php echo esc_html( $preview_btn ); ?></span>
										</div>
									</div>
								</div>
							</section>
						</div>

						<div class="mpwpb-savebar">
							<span class="mpwpb-savebar-note"><?php esc_html_e( 'Remember to configure an APK or Store URL in the Customer App tab so the banner is visible.', 'service-booking-manager' ); ?></span>
							<button type="submit" class="mpwpb-btn mpwpb-btn-primary"><?php esc_html_e( 'Save Banner Settings', 'service-booking-manager' ); ?></button>
						</div>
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
