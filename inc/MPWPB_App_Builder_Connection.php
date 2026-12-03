<?php
/**
 * Limited, revocable connection between Service Booking Manager and apps.bithi.online.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Builder_Connection' ) ) {
	class MPWPB_App_Builder_Connection {
		const OPTION = 'mpwpb_app_builder_connection';
		const PAGE   = 'mpwpb-app-home';

		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'routes' ) );
		}

		public function routes(): void {
			foreach ( array( 'manifest', 'release' ) as $route ) {
				register_rest_route(
					MPWPB_App_Config::REST_NAMESPACE,
					'/builder/' . $route,
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'permission_callback' => array( $this, 'authorize' ),
						'callback'            => array( $this, $route ),
					)
				);
			}
		}

		public static function is_builder_request( $request ): bool {
			return 'POST' === $request->get_method()
				&& in_array(
					$request->get_route(),
					array(
						'/' . MPWPB_App_Config::REST_NAMESPACE . '/builder/manifest',
						'/' . MPWPB_App_Config::REST_NAMESPACE . '/builder/release',
					),
					true
				);
		}

		private static function request_variant( $request ) {
			$data    = $request->get_json_params();
			$variant = is_array( $data ) && array_key_exists( 'app_variant', $data ) ? $data['app_variant'] : 'service-customer';
			if ( ! in_array( $variant, array( 'service-customer', 'service-staff' ), true ) ) {
				return new WP_Error( 'mpwpb_builder_invalid_variant', __( 'Choose Service Customer App or Service Staff App.', 'service-booking-manager' ), array( 'status' => 400 ) );
			}
			return $variant;
		}

		public function authorize( $request ) {
			$token     = (string) $request->get_header( 'X-MPWPB-Builder-Token' );
			$state     = get_option( self::OPTION, array() );
			$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$is_local  = in_array( $site_host, array( 'localhost', '127.0.0.1', '::1' ), true ) || in_array( wp_get_environment_type(), array( 'local', 'development' ), true );

			if ( ( ! is_ssl() && ! $is_local ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || empty( $state['hash'] ) || ! hash_equals( $state['hash'], hash( 'sha256', $token ) ) ) {
				return new WP_Error( 'mpwpb_builder_unauthorized', __( 'The app build connection is not authorized.', 'service-booking-manager' ), array( 'status' => 401 ) );
			}
			$variant = self::request_variant( $request );
			if ( is_wp_error( $variant ) ) {
				return $variant;
			}
			if ( 'service-staff' === $variant ) {
				$staff_ready = apply_filters( 'mpwpb_staff_app_builder_authorized', false );
				if ( is_wp_error( $staff_ready ) ) {
					return $staff_ready;
				}
				if ( true !== $staff_ready ) {
					return new WP_Error( 'mpwpb_staff_builder_unavailable', __( 'Service Staff App builds require Service Booking Manager PRO with Staff App enabled.', 'service-booking-manager' ), array( 'status' => 409 ) );
				}
				return true;
			}
			if ( 'yes' !== MPWPB_App_Settings::get()['app_enabled'] ) {
				return new WP_Error( 'mpwpb_app_disabled', __( 'Enable the Mobile App API before connecting the build dashboard.', 'service-booking-manager' ), array( 'status' => 409 ) );
			}
			return true;
		}

		public function manifest( $request ) {
			$variant = self::request_variant( $request );
			if ( is_wp_error( $variant ) ) {
				return $variant;
			}
			if ( 'service-staff' === $variant ) {
				$staff_manifest = apply_filters( 'mpwpb_staff_app_builder_manifest', null );
				if ( is_wp_error( $staff_manifest ) ) {
					return $staff_manifest;
				}
				if ( ! is_array( $staff_manifest ) ) {
					return new WP_Error( 'mpwpb_staff_builder_unavailable', __( 'Service Staff App manifest is unavailable.', 'service-booking-manager' ), array( 'status' => 409 ) );
				}
				$response = new WP_REST_Response( $staff_manifest );
				$response->header( 'Cache-Control', 'private, no-store' );
				return $response;
			}

			$config = rest_do_request( new WP_REST_Request( 'GET', '/' . MPWPB_App_Config::REST_NAMESPACE . '/config' ) );
			if ( $config->is_error() ) {
				return $config;
			}
			$config_data = $config->get_data();
			$response    = new WP_REST_Response(
				array(
					'schema_version' => 1,
					'product'        => 'service-booking-manager',
					'app_variant'    => 'service-customer',
					'capabilities'   => array( 'staff' => false ),
					'config'         => $config_data,
					'plugins'        => array(
						'free' => defined( 'MPWPB_VERSION' ) ? MPWPB_VERSION : '',
						'pro'  => MPWPB_Global_Function::is_pro_active(),
						'pdf'  => class_exists( '\\Mpdf\\Mpdf' ),
					),
					'website'        => array(
						'home'               => home_url( '/' ),
						'download_shortcode' => '[mpwpb_app_download]',
					),
				)
			);
			$response->header( 'Cache-Control', 'private, no-store' );
			return $response;
		}

		public function release( $request ) {
			$variant = self::request_variant( $request );
			if ( is_wp_error( $variant ) ) {
				return $variant;
			}
			$data = $request->get_json_params();
			$url  = is_array( $data ) && isset( $data['url'] ) && is_string( $data['url'] ) ? MPWPB_App_Promotion::apk_url( $data['url'] ) : '';
			$uri  = wp_parse_url( $url );
			if ( ! $url || ! is_array( $uri ) || 'https' !== ( $uri['scheme'] ?? '' ) || ! empty( $uri['port'] ) || ! empty( $uri['query'] ) || ! empty( $uri['fragment'] ) || ! isset( $data['version'], $data['sha256'], $data['size'], $data['project_id'] ) || ! is_int( $data['version'] ) || $data['version'] < 1 || ! is_int( $data['size'] ) || $data['size'] < 1024 || $data['size'] > 104857600 || ! is_string( $data['sha256'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $data['sha256'] ) || ! is_string( $data['project_id'] ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $data['project_id'] ) ) {
				return new WP_Error( 'mpwpb_builder_invalid_release', __( 'The app release details are invalid.', 'service-booking-manager' ), array( 'status' => 400 ) );
			}

			$release_option = 'service-staff' === $variant ? 'mpwpb_staff_app_builder_release' : 'mpwpb_app_builder_release';
			$previous       = get_option( $release_option, array() );
			if ( ! empty( $previous['project_id'] ) && ( $previous['project_id'] !== $data['project_id'] || (int) $previous['version'] > $data['version'] || ( (int) $previous['version'] === $data['version'] && $previous['sha256'] !== $data['sha256'] ) ) ) {
				return new WP_Error( 'mpwpb_builder_release_conflict', __( 'A different app identity or newer release is already published. Reset the build connection before replacing it.', 'service-booking-manager' ), array( 'status' => 409 ) );
			}

			if ( 'service-staff' === $variant ) {
				do_action( 'mpwpb_staff_app_builder_release', $url, $data );
			} else {
				$settings                        = MPWPB_App_Settings::get();
				$settings['app_android_apk_url'] = $url;
				update_option( MPWPB_App_Settings::OPTION, $settings, false );
			}
			update_option(
				$release_option,
				array(
					'project_id' => $data['project_id'],
					'version'    => $data['version'],
					'sha256'     => $data['sha256'],
					'size'       => $data['size'],
					'url'        => $url,
					'published'  => time(),
				),
				false
			);

			$response = new WP_REST_Response(
				array(
					'ok'          => true,
					'url'         => $url,
					'app_variant' => $variant,
					'shortcode'   => 'service-staff' === $variant ? '[mpwpb_staff_app_download]' : '[mpwpb_app_download]',
				)
			);
			$response->header( 'Cache-Control', 'private, no-store' );
			return $response;
		}

		public static function handle_actions(): string {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Administrator access required.', 'service-booking-manager' ), '', array( 'response' => 403 ) );
			}
			$token = '';
			if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['mpwpb_connection_action'] ) ) {
				check_admin_referer( self::PAGE . '_connection' );
				$action = sanitize_key( wp_unslash( $_POST['mpwpb_connection_action'] ) );
				if ( 'create' === $action ) {
					$token = bin2hex( random_bytes( 32 ) );
					update_option( self::OPTION, array( 'hash' => hash( 'sha256', $token ), 'created' => time() ), false );
				} elseif ( 'revoke' === $action ) {
					delete_option( self::OPTION );
				} elseif ( 'reset' === $action ) {
					delete_option( self::OPTION );
					delete_option( 'mpwpb_app_builder_release' );
				} elseif ( 'reset_staff' === $action ) {
					delete_option( 'mpwpb_staff_app_builder_release' );
				}
			}
			return $token;
		}

		public static function render_panel( string $token = '' ): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$state         = get_option( self::OPTION, array() );
			$connected     = ! empty( $state['hash'] );
			$created_ts    = ! empty( $state['created'] ) ? (int) $state['created'] : 0;
			$release       = get_option( 'mpwpb_app_builder_release', array() );
			$staff_rel     = get_option( 'mpwpb_staff_app_builder_release', array() );
			$settings      = MPWPB_App_Settings::get();
			$staff_enabled = (bool) apply_filters( 'mpwpb_staff_app_enabled', false );
			$site_url      = home_url( '/' );
			$is_https      = is_ssl() || 0 === strpos( strtolower( $site_url ), 'https://' );
			$cpt           = class_exists( 'MPWPB_Function' ) ? MPWPB_Function::get_cpt() : 'mpwpb_item';
			$action_url    = admin_url( 'edit.php?post_type=' . $cpt . '&page=' . self::PAGE . '&app_tab=connection' );
			?>
			<div class="mpwpb-app-grid">
				<section class="mpwpb-card">
					<header class="mpwpb-card-head">
						<div class="mpwpb-card-title-group">
							<div class="mpwpb-card-icon"><span class="dashicons dashicons-admin-links"></span></div>
							<div>
								<h2><?php esc_html_e( 'Website Connection & Key', 'service-booking-manager' ); ?></h2>
								<p><?php esc_html_e( 'Pair this site with https://apps.bithi.online to build branded Customer & Staff apps.', 'service-booking-manager' ); ?></p>
							</div>
						</div>
						<span class="mpwpb-pill <?php echo $connected ? 'is-on' : 'is-warn'; ?>">
							<span class="mpwpb-pill-dot"></span>
							<?php echo $connected ? esc_html__( 'Key Active', 'service-booking-manager' ) : esc_html__( 'Not Connected', 'service-booking-manager' ); ?>
						</span>
					</header>
					<div class="mpwpb-card-body">
						<div class="mpwpb-field">
							<label class="mpwpb-field-label" for="mpwpb_builder_site_url"><?php esc_html_e( 'Website URL (paste into apps.bithi.online)', 'service-booking-manager' ); ?></label>
							<div class="mpwpb-input-group">
								<input id="mpwpb_builder_site_url" type="url" readonly value="<?php echo esc_url( $site_url ); ?>" />
								<button type="button" class="mpwpb-btn" data-mpwpb-copy="mpwpb_builder_site_url" data-mpwpb-copy-status="mpwpb_url_copy_status"><?php esc_html_e( 'Copy URL', 'service-booking-manager' ); ?></button>
							</div>
							<span class="mpwpb-copy-feedback" id="mpwpb_url_copy_status" role="status"></span>
						</div>

						<?php if ( ! $is_https ) : ?>
							<div class="mpwpb-inline-alert">
								<strong><?php esc_html_e( 'Local HTTP Site Detected:', 'service-booking-manager' ); ?></strong>
								<?php esc_html_e( 'The cloud builder at https://apps.bithi.online only connects to publicly reachable HTTPS WordPress websites. Your key here works on localhost/API tests and on live HTTPS deployments; for local LAN testing, sideload local test APKs directly.', 'service-booking-manager' ); ?>
							</div>
						<?php endif; ?>

						<?php if ( $token ) : ?>
							<div class="mpwpb-key-box is-fresh">
								<strong class="mpwpb-field-label"><?php esc_html_e( 'Your New One-Time Connection Key — Copy Now', 'service-booking-manager' ); ?></strong>
								<textarea id="mpwpb_connection_token" readonly rows="3"><?php echo esc_textarea( $token ); ?></textarea>
								<div class="mpwpb-key-actions">
									<button type="button" class="mpwpb-btn mpwpb-btn-primary" data-mpwpb-copy="mpwpb_connection_token" data-mpwpb-copy-status="mpwpb_key_copy_status"><?php esc_html_e( 'Copy Connection Key', 'service-booking-manager' ); ?></button>
									<span class="mpwpb-copy-feedback" id="mpwpb_key_copy_status" role="status"></span>
								</div>
								<span class="mpwpb-field-hint" style="display:block;margin-top:8px;">
									<?php esc_html_e( 'For security, this key is stored as a SHA-256 hash and shown only right after creation. Paste it into apps.bithi.online before leaving this page.', 'service-booking-manager' ); ?>
								</span>
							</div>
						<?php elseif ( $connected ) : ?>
							<div class="mpwpb-key-box is-hashed">
								<strong class="mpwpb-field-label"><?php esc_html_e( 'Connection Key Is Active (Hidden for Security)', 'service-booking-manager' ); ?></strong>
								<p class="mpwpb-field-hint" style="margin:6px 0 0;">
									<?php
									if ( $created_ts ) {
										echo esc_html(
											sprintf(
												/* translators: %s: formatted date/time */
												__( 'Created on %s. Existing keys are stored hashed and cannot be viewed again. Need the key to connect apps.bithi.online? Click "Rotate Connection Key" below to generate and reveal a fresh key.', 'service-booking-manager' ),
												wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created_ts )
											)
										);
									} else {
										esc_html_e( 'Existing keys are stored hashed and cannot be viewed again. Click "Rotate Connection Key" below to generate and reveal a fresh key.', 'service-booking-manager' );
									}
									?>
								</p>
							</div>
						<?php else : ?>
							<div class="mpwpb-key-box">
								<strong class="mpwpb-field-label"><?php esc_html_e( 'Generate Your First Connection Key', 'service-booking-manager' ); ?></strong>
								<p class="mpwpb-field-hint" style="margin:6px 0 0;">
									<?php esc_html_e( 'No connection key exists yet. Click "Create Connection Key" below — your 64-character key will appear here with a Copy button so you can connect apps.bithi.online.', 'service-booking-manager' ); ?>
								</p>
							</div>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( $action_url ); ?>" class="mpwpb-key-actions">
							<?php wp_nonce_field( self::PAGE . '_connection' ); ?>
							<button type="submit" name="mpwpb_connection_action" value="create" class="mpwpb-btn mpwpb-btn-primary">
								<?php echo $connected ? esc_html__( 'Rotate Connection Key', 'service-booking-manager' ) : esc_html__( 'Create Connection Key', 'service-booking-manager' ); ?>
							</button>
							<?php if ( $connected ) : ?>
								<button type="submit" name="mpwpb_connection_action" value="revoke" class="mpwpb-btn mpwpb-btn-danger">
									<?php esc_html_e( 'Revoke Key', 'service-booking-manager' ); ?>
								</button>
							<?php endif; ?>
						</form>
					</div>
				</section>

				<section class="mpwpb-card">
					<header class="mpwpb-card-head">
						<div class="mpwpb-card-title-group">
							<div class="mpwpb-card-icon"><span class="dashicons dashicons-welcome-learn-more"></span></div>
							<div>
								<h2><?php esc_html_e( 'How to Connect & Build', 'service-booking-manager' ); ?></h2>
								<p><?php esc_html_e( 'Follow these three steps on https://apps.bithi.online.', 'service-booking-manager' ); ?></p>
							</div>
						</div>
						<a href="https://apps.bithi.online/" target="_blank" rel="noopener noreferrer" class="mpwpb-btn"><?php esc_html_e( 'Open Dashboard', 'service-booking-manager' ); ?> ↗</a>
					</header>
					<div class="mpwpb-card-body">
						<div class="mpwpb-checklist">
							<div class="mpwpb-check-item">
								<span><?php esc_html_e( 'Customer Mobile App API Enabled', 'service-booking-manager' ); ?></span>
								<span class="mpwpb-check-badge <?php echo 'yes' === $settings['app_enabled'] ? 'is-ok' : 'is-todo'; ?>">
									<?php echo 'yes' === $settings['app_enabled'] ? esc_html__( 'Ready', 'service-booking-manager' ) : esc_html__( 'Enable in Tab 1', 'service-booking-manager' ); ?>
								</span>
							</div>
							<div class="mpwpb-check-item">
								<span><?php esc_html_e( 'Customer App Name & Logo Set', 'service-booking-manager' ); ?></span>
								<span class="mpwpb-check-badge <?php echo ( '' !== trim( (string) $settings['app_name'] ) && '' !== trim( (string) $settings['app_logo'] ) ) ? 'is-ok' : 'is-todo'; ?>">
									<?php echo ( '' !== trim( (string) $settings['app_name'] ) && '' !== trim( (string) $settings['app_logo'] ) ) ? esc_html__( 'Ready', 'service-booking-manager' ) : esc_html__( 'Set in Tab 1', 'service-booking-manager' ); ?>
								</span>
							</div>
							<div class="mpwpb-check-item">
								<span><?php esc_html_e( 'Staff App (PRO) Enabled', 'service-booking-manager' ); ?></span>
								<span class="mpwpb-check-badge <?php echo $staff_enabled ? 'is-ok' : 'is-todo'; ?>">
									<?php echo $staff_enabled ? esc_html__( 'Ready', 'service-booking-manager' ) : esc_html__( 'Optional PRO', 'service-booking-manager' ); ?>
								</span>
							</div>
						</div>

						<ol class="mpwpb-steps">
							<li>
								<span class="mpwpb-step-num">1</span>
								<div class="mpwpb-step-copy">
									<strong><?php esc_html_e( 'Save App Branding & Name', 'service-booking-manager' ); ?></strong>
									<span><?php esc_html_e( 'Set your display name, logo, and primary color under Customer App (and Staff App if using PRO).', 'service-booking-manager' ); ?></span>
								</div>
							</li>
							<li>
								<span class="mpwpb-step-num">2</span>
								<div class="mpwpb-step-copy">
									<strong><?php esc_html_e( 'Generate & Copy Connection Key', 'service-booking-manager' ); ?></strong>
									<span><?php esc_html_e( 'Click "Create Connection Key" (or "Rotate Connection Key") on the left, then copy both your Website URL and the revealed key.', 'service-booking-manager' ); ?></span>
								</div>
							</li>
							<li>
								<span class="mpwpb-step-num">3</span>
								<div class="mpwpb-step-copy">
									<strong><?php esc_html_e( 'Choose App Type & Build APK/AAB', 'service-booking-manager' ); ?></strong>
									<span><?php esc_html_e( 'In apps.bithi.online, select "Service Customer App" or "Service Staff App", connect your site, queue Android APK/AAB, and publish straight back here.', 'service-booking-manager' ); ?></span>
								</div>
							</li>
						</ol>
					</div>
				</section>
			</div>

			<?php if ( ! empty( $release['url'] ) || ! empty( $staff_rel['url'] ) ) : ?>
				<div class="mpwpb-app-grid">
					<?php if ( ! empty( $release['url'] ) ) : ?>
						<section class="mpwpb-card">
							<div class="mpwpb-card-body">
								<strong><?php esc_html_e( 'Published Customer Android Release', 'service-booking-manager' ); ?></strong>
								<span class="mpwpb-field-hint"><?php echo esc_html( sprintf( __( 'Version Code %d', 'service-booking-manager' ), (int) ( $release['version'] ?? 1 ) ) ); ?></span>
								<a class="mpwpb-btn mpwpb-btn-primary" href="<?php echo esc_url( $release['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download Customer APK', 'service-booking-manager' ); ?></a>
							</div>
						</section>
					<?php endif; ?>
					<?php if ( ! empty( $staff_rel['url'] ) ) : ?>
						<section class="mpwpb-card">
							<div class="mpwpb-card-body">
								<strong><?php esc_html_e( 'Published Staff Android Release', 'service-booking-manager' ); ?></strong>
								<span class="mpwpb-field-hint"><?php echo esc_html( sprintf( __( 'Version Code %d', 'service-booking-manager' ), (int) ( $staff_rel['version'] ?? 1 ) ) ); ?></span>
								<a class="mpwpb-btn mpwpb-btn-primary" href="<?php echo esc_url( $staff_rel['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download Staff APK', 'service-booking-manager' ); ?></a>
							</div>
						</section>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( $connected || ! empty( $release['project_id'] ) || ! empty( $staff_rel['project_id'] ) ) : ?>
				<details class="mpwpb-details-card">
					<summary><?php esc_html_e( 'Advanced: Replace Existing App Release Identity', 'service-booking-manager' ); ?></summary>
					<p class="mpwpb-field-hint" style="margin:10px 0 12px;"><?php esc_html_e( 'Use only if connecting a brand-new builder project to overwrite existing Customer or Staff release locks.', 'service-booking-manager' ); ?></p>
					<form method="post" action="<?php echo esc_url( $action_url ); ?>" class="mpwpb-key-actions">
						<?php wp_nonce_field( self::PAGE . '_connection' ); ?>
						<button type="submit" name="mpwpb_connection_action" value="reset" class="mpwpb-btn"><?php esc_html_e( 'Reset Customer Release Lock & Revoke Key', 'service-booking-manager' ); ?></button>
						<button type="submit" name="mpwpb_connection_action" value="reset_staff" class="mpwpb-btn"><?php esc_html_e( 'Reset Staff Release Lock', 'service-booking-manager' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
			<?php
		}
	}
	new MPWPB_App_Builder_Connection();
}
