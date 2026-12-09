<?php
/**
 * Revocable, device-scoped customer and staff sessions for Service Booking native apps.
 *
 * Customer tokens never grant staff/admin privileges, and staff tokens are
 * issued only through the PRO staff login route with scope isolation.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Auth' ) ) {
	class MPWPB_App_Auth {
		const SESSION_PREFIX = 'mpwpb_app_session_';
		const SESSION_META   = '_mpwpb_app_session';
		const PROFILE_NAME_META = '_mpwpb_app_profile_name_initialized';
		const ACCESS_TTL     = 900;
		const REFRESH_TTL    = 2592000;
		private static $current_selector = '';
		private static $current_scope    = '';
		private $request_context         = array();

		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
			add_filter( 'rest_pre_dispatch', array( $this, 'guard_api' ), 5, 3 );
			add_filter( 'rest_post_dispatch', array( $this, 'private_response' ), 10, 3 );
			add_filter( 'rest_request_before_callbacks', array( $this, 'begin_request' ), 5, 3 );
			add_filter( 'rest_request_after_callbacks', array( $this, 'end_request' ), 100, 3 );
			add_action( 'mpwpb_app_expire_session', array( __CLASS__, 'expire_session' ) );
			add_action( 'delete_user', array( __CLASS__, 'revoke_all' ) );
			add_action( 'after_password_reset', array( $this, 'password_reset' ) );
		}

		public function register_routes(): void {
			foreach ( array( 'register', 'login', 'refresh', 'forgot', 'logout' ) as $action ) {
				register_rest_route(
					MPWPB_App_Config::REST_NAMESPACE,
					'/auth/' . $action,
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $action . '_customer' ),
						'permission_callback' => 'logout' === $action ? array( __CLASS__, 'require_any_user' ) : '__return_true',
					)
				);
			}
		}

		public static function enabled(): bool {
			$settings = MPWPB_App_Settings::get();
			return 'yes' === $settings['app_enabled'];
		}

		public function guard_api( $result, $server, $request ) {
			if ( 0 !== strpos( $request->get_route(), '/' . MPWPB_App_Config::REST_NAMESPACE . '/' ) ) {
				return $result;
			}
			// Staff app routes and builder connector own their own enablement gates.
			if ( class_exists( 'MPWPB_App_Builder_Connection' ) && MPWPB_App_Builder_Connection::is_builder_request( $request ) ) {
				return $result;
			}
			if ( 0 === strpos( $request->get_route(), '/' . MPWPB_App_Config::REST_NAMESPACE . '/staff/' ) ) {
				$staff_enabled = (bool) apply_filters( 'mpwpb_staff_app_enabled', false );
				if ( ! $staff_enabled ) {
					return self::error( 'mpwpb_staff_app_disabled', __( 'The Staff App API is disabled.', 'service-booking-manager' ), 404 );
				}
			} elseif ( ! self::enabled() ) {
				return self::error( 'mpwpb_app_disabled', __( 'The mobile app API is disabled.', 'service-booking-manager' ), 404 );
			}

			$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$is_local  = in_array( $site_host, array( 'localhost', '127.0.0.1', '::1' ), true ) || in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
			if ( ! is_ssl() && ! $is_local ) {
				return self::error( 'mpwpb_app_https_required', __( 'HTTPS is required for the mobile app API.', 'service-booking-manager' ), 403 );
			}
			return $result;
		}

		public function private_response( $response, $server, $request ) {
			if ( 0 === strpos( $request->get_route(), '/' . MPWPB_App_Config::REST_NAMESPACE . '/' ) ) {
				$response = rest_ensure_response( $response );
				$response->header( 'Cache-Control', 'no-store, private' );
			}
			return $response;
		}

		public function begin_request( $response, $handler, $request ) {
			if ( 0 === strpos( $request->get_route(), '/' . MPWPB_App_Config::REST_NAMESPACE . '/' ) ) {
				$this->request_context[ spl_object_id( $request ) ] = array( get_current_user_id(), self::$current_selector, self::$current_scope );
				wp_set_current_user( 0 );
				self::$current_selector = '';
				self::$current_scope    = '';
			}
			return $response;
		}

		public function end_request( $response, $handler, $request ) {
			$key = spl_object_id( $request );
			if ( isset( $this->request_context[ $key ] ) ) {
				list( $user_id, $selector, $scope ) = $this->request_context[ $key ];
				wp_set_current_user( $user_id );
				self::$current_selector = $selector;
				self::$current_scope    = $scope;
				unset( $this->request_context[ $key ] );
			}
			return $response;
		}

		public static function error( string $code, string $message, int $status = 400 ): WP_Error {
			return new WP_Error( $code, $message, array( 'status' => $status ) );
		}

		public static function string_param( $request, string $key, int $maximum = 300 ): string {
			$value = $request->get_param( $key );
			return is_string( $value ) && strlen( $value ) <= $maximum ? $value : '';
		}

		public static function user_data( WP_User $user ): array {
			return array(
				'id'       => (int) $user->ID,
				'name'     => $user->display_name,
				'email'    => $user->user_email,
				'is_staff' => self::staff_allowed( $user ),
				'is_admin' => user_can( $user, 'manage_options' ),
			);
		}

		public static function require_user( $request ) {
			return self::authenticate_bearer( $request, 'customer' );
		}

		public static function require_staff( $request ) {
			return self::authenticate_bearer( $request, 'staff' );
		}

		public static function require_any_user( $request ) {
			return self::authenticate_bearer( $request, '' );
		}

		private static function authenticate_bearer( $request, string $required_scope ) {
			$probe = doing_filter( 'rest_post_dispatch' );
			if ( ! $probe ) {
				self::$current_selector = '';
				self::$current_scope    = '';
				wp_set_current_user( 0 );
			}
			if ( 'staff' === $required_scope ) {
				if ( ! apply_filters( 'mpwpb_staff_app_enabled', false ) ) {
					return self::error( 'mpwpb_staff_app_disabled', __( 'The Staff App API is disabled.', 'service-booking-manager' ), 404 );
				}
			} elseif ( 'customer' === $required_scope && ! self::enabled() ) {
				return self::error( 'mpwpb_app_disabled', __( 'The mobile app API is disabled.', 'service-booking-manager' ), 404 );
			}

			$authorization = (string) $request->get_header( 'authorization' );
			if ( ! preg_match( '/^Bearer ([a-f0-9]{24})\.([a-f0-9]{64})$/D', $authorization, $matches ) ) {
				return self::unauthorized();
			}
			$session = get_option( self::SESSION_PREFIX . $matches[1], array() );
			$user    = ! empty( $session['user_id'] ) ? get_user_by( 'id', $session['user_id'] ) : false;
			$scope   = isset( $session['scope'] ) && is_string( $session['scope'] ) ? $session['scope'] : 'customer';

			if ( '' !== $required_scope && $scope !== $required_scope ) {
				return self::unauthorized();
			}
			$allowed = 'staff' === $scope ? self::staff_allowed( $user ) : self::customer_allowed( $user );
			if ( ! $user || ! $allowed || ! self::valid_session( $session, $user ) || empty( $session['access_expires'] ) || $session['access_expires'] <= time() || ! hash_equals( $session['access_hash'], self::hash_secret( $matches[2] ) ) ) {
				return self::unauthorized();
			}
			if ( ! $probe ) {
				self::$current_selector = $matches[1];
				self::$current_scope    = $scope;
				wp_set_current_user( $user->ID );
			}
			return true;
		}

		private static function valid_session( $session, $user ): bool {
			foreach ( array( 'password_hash', 'access_hash', 'refresh_hash' ) as $key ) {
				if ( ! is_array( $session ) || ! isset( $session[ $key ] ) || ! is_string( $session[ $key ] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $session[ $key ] ) ) {
					return false;
				}
			}
			return hash_equals( $session['password_hash'], self::hash_secret( $user->user_pass ) ) && ! get_user_meta( $user->ID, '_mpwpb_app_deletion_request', true );
		}

		private static function unauthorized(): WP_Error {
			return self::error( 'mpwpb_app_unauthorized', __( 'Please sign in again.', 'service-booking-manager' ), 401 );
		}

		private static function hash_secret( string $secret ): string {
			return hash_hmac( 'sha256', $secret, wp_salt( 'auth' ) );
		}

		public static function current_session(): string {
			return self::$current_selector;
		}

		public static function current_scope(): string {
			return self::$current_scope;
		}

		public static function session_active( string $selector, int $user_id, string $required_scope = 'customer' ): bool {
			if ( ! preg_match( '/^[a-f0-9]{24}$/D', $selector ) ) {
				return false;
			}
			$session = get_option( self::SESSION_PREFIX . $selector, array() );
			$user    = get_user_by( 'id', $user_id );
			$scope   = isset( $session['scope'] ) && is_string( $session['scope'] ) ? $session['scope'] : 'customer';
			$allowed = 'staff' === $scope ? self::staff_allowed( $user ) : self::customer_allowed( $user );
			return is_array( $session ) && $user && (int) ( $session['user_id'] ?? 0 ) === $user_id && $scope === $required_scope && $allowed && self::valid_session( $session, $user ) && ! empty( $session['refresh_expires'] ) && $session['refresh_expires'] > time();
		}

		public static function locked( string $name, callable $callback ) {
			global $wpdb;
			$key = 'mpwpb_app_' . substr( hash( 'sha256', $wpdb->prefix . $name ), 0, 48 );
			if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $key ) ) ) {
				return self::error( 'mpwpb_app_busy', __( 'The service is busy. Please try again.', 'service-booking-manager' ), 503 );
			}
			try {
				return call_user_func( $callback );
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
			}
		}

		public static function rate_limit( string $action, int $maximum = 10, string $identity = '' ) {
			$address = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'cli';
			$actor   = '' !== $identity ? 'owner:' . $identity : 'ip:' . $address;
			$key     = 'mpwpb_app_rate_' . self::hash_secret( $action . '|' . $actor );
			return self::locked(
				$key,
				function () use ( $key, $maximum ) {
					$state = get_transient( $key );
					$state = is_array( $state ) && ! empty( $state['until'] ) && $state['until'] > time() ? $state : array( 'count' => 0, 'until' => time() + 15 * MINUTE_IN_SECONDS );
					if ( $state['count'] >= $maximum ) {
						return self::error( 'mpwpb_app_rate_limited', __( 'Too many attempts. Please try again later.', 'service-booking-manager' ), 429 );
					}
					++$state['count'];
					set_transient( $key, $state, max( 1, $state['until'] - time() ) );
					return true;
				}
			);
		}

		public static function customer_allowed( $user ): bool {
			if ( ! $user instanceof WP_User ) {
				return false;
			}
			$blocked_roles = array( 'administrator', 'editor', 'author', 'contributor', 'shop_manager', 'mpwpb_staff' );
			return ! array_intersect( $user->roles, $blocked_roles )
				&& ! user_can( $user, 'manage_options' )
				&& ! user_can( $user, 'edit_posts' )
				&& ! get_user_meta( $user->ID, '_mpwpb_app_deletion_request', true );
		}

		public static function staff_allowed( $user ): bool {
			if ( ! $user instanceof WP_User ) {
				return false;
			}
			$is_staff = in_array( 'mpwpb_staff', (array) $user->roles, true ) || user_can( $user, 'manage_options' );
			return $is_staff && ! get_user_meta( $user->ID, '_mpwpb_app_deletion_request', true );
		}

		public function login_customer( $request ) {
			$rate = self::rate_limit( 'login', 20 );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}
			$email    = sanitize_email( self::string_param( $request, 'email' ) );
			$password = self::string_param( $request, 'password', 4096 );
			$user     = wp_authenticate( $email, $password );
			if ( is_wp_error( $user ) || ! self::customer_allowed( $user ) ) {
				return self::error( 'mpwpb_app_login_failed', __( 'The email or password is incorrect, or this account cannot use customer sign-in.', 'service-booking-manager' ), 401 );
			}
			return self::issue_session( $user, '', 'customer' );
		}

		public function register_customer( $request ) {
			$rate = self::rate_limit( 'register', 5 );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}
			$settings = MPWPB_App_Settings::get();
			if ( 'yes' !== $settings['app_registration_enabled'] ) {
				return self::error( 'mpwpb_app_registration_disabled', __( 'Account registration is disabled.', 'service-booking-manager' ), 403 );
			}
			$email    = sanitize_email( self::string_param( $request, 'email' ) );
			$name     = sanitize_text_field( self::string_param( $request, 'name', 200 ) );
			$password = self::string_param( $request, 'password', 4096 );
			if ( ! is_email( $email ) || '' === $name || strlen( $password ) < 10 ) {
				return self::error( 'mpwpb_app_invalid_account', __( 'Enter a valid email, name and a password with at least 10 characters.', 'service-booking-manager' ) );
			}
			$result = self::locked(
				'register_' . strtolower( $email ),
				function () use ( $email, $name, $password ) {
					if ( email_exists( $email ) ) {
						return self::error( 'mpwpb_app_registration_failed', __( 'Unable to create this account. Try signing in or resetting your password.', 'service-booking-manager' ), 409 );
					}
					list( $first_name, $last_name ) = self::split_customer_name( $name );
					return wp_insert_user(
						array(
							'user_login'   => 'mpwpb_' . bin2hex( random_bytes( 12 ) ),
							'user_email'   => $email,
							'user_pass'    => $password,
							'display_name' => $name,
							'nickname'     => $name,
							'first_name'   => $first_name,
							'last_name'    => $last_name,
							'meta_input'   => array( self::PROFILE_NAME_META => 'yes' ),
							'role'         => get_role( 'customer' ) ? 'customer' : 'subscriber',
						)
					);
				}
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return self::issue_session( get_user_by( 'id', $result ), '', 'customer' );
		}

		private static function split_customer_name( string $name ): array {
			$parts = preg_split( '/\s+/u', trim( $name ), 2 );
			return array( $parts[0] ?? '', $parts[1] ?? '' );
		}

		private static function initialize_legacy_customer_name( WP_User $user ): void {
			if ( ! preg_match( '/^mpwpb_[a-f0-9]{24}$/D', $user->user_login ) || get_user_meta( $user->ID, self::PROFILE_NAME_META, true ) ) {
				return;
			}
			if ( '' === $user->first_name && '' === $user->last_name && $user->display_name !== $user->user_login ) {
				list( $first_name, $last_name ) = self::split_customer_name( $user->display_name );
				update_user_meta( $user->ID, 'first_name', $first_name );
				update_user_meta( $user->ID, 'last_name', $last_name );
			}
			update_user_meta( $user->ID, self::PROFILE_NAME_META, 'yes' );
		}

		public static function issue_session( WP_User $user, string $selector = '', string $scope = 'customer' ): WP_REST_Response {
			if ( 'customer' === $scope ) {
				self::initialize_legacy_customer_name( $user );
			}
			$selector = $selector ?: bin2hex( random_bytes( 12 ) );
			$access   = bin2hex( random_bytes( 32 ) );
			$refresh  = bin2hex( random_bytes( 32 ) );
			$expires  = time() + self::REFRESH_TTL;
			$session  = array(
				'user_id'         => (int) $user->ID,
				'scope'           => 'staff' === $scope ? 'staff' : 'customer',
				'password_hash'   => self::hash_secret( $user->user_pass ),
				'access_hash'     => self::hash_secret( $access ),
				'refresh_hash'    => self::hash_secret( $refresh ),
				'access_expires'  => time() + self::ACCESS_TTL,
				'refresh_expires' => $expires,
			);
			update_option( self::SESSION_PREFIX . $selector, $session, false );
			add_user_meta( $user->ID, self::SESSION_META, $selector, false );
			$sessions = array_values( array_unique( get_user_meta( $user->ID, self::SESSION_META ) ) );
			while ( count( $sessions ) > 10 ) {
				self::revoke_session( array_shift( $sessions ) );
			}
			wp_clear_scheduled_hook( 'mpwpb_app_expire_session', array( $selector ) );
			wp_schedule_single_event( $expires + MINUTE_IN_SECONDS, 'mpwpb_app_expire_session', array( $selector ) );
			return new WP_REST_Response(
				array(
					'access_token'  => $selector . '.' . $access,
					'refresh_token' => $selector . '.' . $refresh,
					'expires_in'    => self::ACCESS_TTL,
					'scope'         => $session['scope'],
					'user'          => self::user_data( $user ),
				)
			);
		}

		public function refresh_customer( $request ) {
			return self::refresh_for_scope( $request, 'customer' );
		}

		public static function refresh_for_scope( $request, string $required_scope ) {
			$rate = self::rate_limit( 'refresh', 120 );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}
			$token = self::string_param( $request, 'refresh_token', 90 );
			if ( ! preg_match( '/^([a-f0-9]{24})\.([a-f0-9]{64})$/D', $token, $matches ) ) {
				return self::unauthorized();
			}
			return self::locked(
				'session_' . $matches[1],
				function () use ( $matches, $required_scope ) {
					$session = get_option( self::SESSION_PREFIX . $matches[1], array() );
					$user    = ! empty( $session['user_id'] ) ? get_user_by( 'id', $session['user_id'] ) : false;
					$scope   = isset( $session['scope'] ) && is_string( $session['scope'] ) ? $session['scope'] : 'customer';
					$allowed = 'staff' === $scope ? self::staff_allowed( $user ) : self::customer_allowed( $user );
					if ( $scope !== $required_scope || ! $user || ! $allowed || ! self::valid_session( $session, $user ) || empty( $session['refresh_expires'] ) || $session['refresh_expires'] <= time() || ! hash_equals( $session['refresh_hash'], self::hash_secret( $matches[2] ) ) ) {
						return self::unauthorized();
					}
					delete_user_meta( $user->ID, self::SESSION_META, $matches[1] );
					return self::issue_session( $user, $matches[1], $scope );
				}
			);
		}

		public function forgot_customer( $request ) {
			$rate = self::rate_limit( 'forgot', 5 );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}
			$email = sanitize_email( self::string_param( $request, 'email' ) );
			if ( is_email( $email ) ) {
				retrieve_password( $email );
			}
			return array( 'message' => __( 'If this account exists, a password reset email will be sent.', 'service-booking-manager' ) );
		}

		public function logout_customer() {
			if ( self::$current_selector ) {
				$result = self::revoke_session( self::$current_selector );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			wp_set_current_user( 0 );
			return array( 'logged_out' => true );
		}

		public static function revoke_session( $selector ) {
			if ( ! is_string( $selector ) || ! preg_match( '/^[a-f0-9]{24}$/D', $selector ) ) {
				return;
			}
			return self::locked(
				'session_' . $selector,
				function () use ( $selector ) {
					$session = get_option( self::SESSION_PREFIX . $selector, array() );
					delete_option( self::SESSION_PREFIX . $selector );
					wp_clear_scheduled_hook( 'mpwpb_app_expire_session', array( $selector ) );
					if ( ! empty( $session['user_id'] ) ) {
						delete_user_meta( $session['user_id'], self::SESSION_META, $selector );
						if ( class_exists( 'MPWPB_App_Account' ) ) {
							MPWPB_App_Account::remove_session_devices( (int) $session['user_id'], $selector );
						}
					}
					return true;
				}
			);
		}

		public static function revoke_all( int $user_id ): void {
			foreach ( get_user_meta( $user_id, self::SESSION_META ) as $selector ) {
				self::revoke_session( $selector );
			}
			delete_user_meta( $user_id, self::SESSION_META );
		}

		public static function expire_session( string $selector ): void {
			$session = get_option( self::SESSION_PREFIX . $selector, array() );
			if ( empty( $session['refresh_expires'] ) || $session['refresh_expires'] <= time() ) {
				self::revoke_session( $selector );
			}
		}

		public function password_reset( $user ): void {
			self::revoke_all( (int) $user->ID );
		}
	}
	new MPWPB_App_Auth();
}
