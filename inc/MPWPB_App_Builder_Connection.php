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
			$state     = get_option( self::OPTION, array() );
			$connected = ! empty( $state['hash'] );
			$release   = get_option( 'mpwpb_app_builder_release', array() );
			$staff_rel = get_option( 'mpwpb_staff_app_builder_release', array() );
			$cpt       = class_exists( 'MPWPB_Function' ) ? MPWPB_Function::get_cpt() : 'mpwpb_item';
			$action_url = admin_url( 'edit.php?post_type=' . $cpt . '&page=' . self::PAGE . '&app_tab=connection' );
			?>
			<h2><?php esc_html_e( 'App Build Dashboard Connection (apps.bithi.online)', 'service-booking-manager' ); ?></h2>
			<p><?php esc_html_e( 'Connect this website to https://apps.bithi.online to build branded Android (APK/AAB) and iOS-ready Service Booking Customer & Staff apps.', 'service-booking-manager' ); ?></p>
			<?php if ( $token ) : ?>
				<div class="notice notice-warning inline" style="padding:12px;">
					<p><strong><?php esc_html_e( 'Copy this connection code now (shown once):', 'service-booking-manager' ); ?></strong></p>
					<p><code style="font-size:14px;user-select:all;"><?php echo esc_html( $token ); ?></code></p>
				</div>
			<?php endif; ?>
			<p>
				<strong><?php esc_html_e( 'Status:', 'service-booking-manager' ); ?></strong>
				<?php echo $connected ? esc_html__( 'Connection code configured', 'service-booking-manager' ) : esc_html__( 'Not connected', 'service-booking-manager' ); ?>
			</p>
			<?php if ( ! empty( $release['url'] ) ) : ?>
				<p><strong><?php esc_html_e( 'Published Customer APK:', 'service-booking-manager' ); ?></strong> <a href="<?php echo esc_url( $release['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $release['url'] ); ?></a> (v<?php echo esc_html( (string) ( $release['version'] ?? 1 ) ); ?>)</p>
			<?php endif; ?>
			<?php if ( ! empty( $staff_rel['url'] ) ) : ?>
				<p><strong><?php esc_html_e( 'Published Staff APK:', 'service-booking-manager' ); ?></strong> <a href="<?php echo esc_url( $staff_rel['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $staff_rel['url'] ); ?></a> (v<?php echo esc_html( (string) ( $staff_rel['version'] ?? 1 ) ); ?>)</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( $action_url ); ?>" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px;">
				<?php wp_nonce_field( self::PAGE . '_connection' ); ?>
				<button type="submit" name="mpwpb_connection_action" value="create" class="button button-primary"><?php echo $connected ? esc_html__( 'Rotate Connection Code', 'service-booking-manager' ) : esc_html__( 'Create Connection Code', 'service-booking-manager' ); ?></button>
				<?php if ( $connected ) : ?>
					<button type="submit" name="mpwpb_connection_action" value="revoke" class="button"><?php esc_html_e( 'Revoke Code', 'service-booking-manager' ); ?></button>
					<button type="submit" name="mpwpb_connection_action" value="reset" class="button"><?php esc_html_e( 'Reset Customer Release Lock', 'service-booking-manager' ); ?></button>
					<button type="submit" name="mpwpb_connection_action" value="reset_staff" class="button"><?php esc_html_e( 'Reset Staff Release Lock', 'service-booking-manager' ); ?></button>
				<?php endif; ?>
			</form>
			<?php
		}
	}
	new MPWPB_App_Builder_Connection();
}
