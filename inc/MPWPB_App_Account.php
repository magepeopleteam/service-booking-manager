<?php
/**
 * Customer account profile, push device ownership, and account deletion request APIs.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Account' ) ) {
	class MPWPB_App_Account {
		const DEVICES_META = '_mpwpb_app_devices';

		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		}

		public function register_routes(): void {
			register_rest_route(
				MPWPB_App_Config::REST_NAMESPACE,
				'/me',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_me' ),
						'permission_callback' => array( 'MPWPB_App_Auth', 'require_any_user' ),
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'update_me' ),
						'permission_callback' => array( 'MPWPB_App_Auth', 'require_any_user' ),
					),
				)
			);
			register_rest_route(
				MPWPB_App_Config::REST_NAMESPACE,
				'/me/delete-request',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'request_deletion' ),
					'permission_callback' => array( 'MPWPB_App_Auth', 'require_user' ),
				)
			);
			register_rest_route(
				MPWPB_App_Config::REST_NAMESPACE,
				'/devices',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'register_device' ),
						'permission_callback' => array( 'MPWPB_App_Auth', 'require_any_user' ),
					),
					array(
						'methods'             => WP_REST_Server::DELETABLE,
						'callback'            => array( $this, 'unregister_device' ),
						'permission_callback' => array( 'MPWPB_App_Auth', 'require_any_user' ),
					),
				)
			);
		}

		public function get_me(): WP_REST_Response {
			$user = wp_get_current_user();
			return new WP_REST_Response(
				array(
					'user'       => MPWPB_App_Auth::user_data( $user ),
					'first_name' => (string) get_user_meta( $user->ID, 'first_name', true ),
					'last_name'  => (string) get_user_meta( $user->ID, 'last_name', true ),
					'phone'      => (string) ( get_user_meta( $user->ID, 'billing_phone', true ) ?: get_user_meta( $user->ID, 'phone', true ) ),
					'address_1'  => (string) get_user_meta( $user->ID, 'billing_address_1', true ),
				)
			);
		}

		public function update_me( WP_REST_Request $request ) {
			$user_id = get_current_user_id();
			$fields  = array();
			foreach ( array( 'name' => 200, 'first_name' => 120, 'last_name' => 120, 'phone' => 60, 'address_1' => 250 ) as $key => $maximum ) {
				if ( ! $request->has_param( $key ) ) {
					continue;
				}
				$value = $request->get_param( $key );
				if ( ! is_string( $value ) || strlen( $value ) > $maximum ) {
					return MPWPB_App_Auth::error( 'mpwpb_app_invalid_profile', __( 'Enter valid profile details and try again.', 'service-booking-manager' ) );
				}
				$fields[ $key ] = sanitize_text_field( $value );
			}

			$user_data = array_intersect_key( $fields, array( 'first_name' => true, 'last_name' => true ) );
			if ( ! empty( $fields['name'] ) || '0' === ( $fields['name'] ?? '' ) ) {
				$user_data['display_name'] = $fields['name'];
				$user_data['nickname']     = $fields['name'];
			}
			if ( $user_data ) {
				$updated = wp_update_user( wp_slash( array_merge( array( 'ID' => $user_id ), $user_data ) ) );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
			}
			foreach ( array( 'first_name', 'last_name', 'phone', 'address_1' ) as $key ) {
				if ( isset( $fields[ $key ] ) ) {
					update_user_meta( $user_id, 'billing_' . $key, wp_slash( $fields[ $key ] ) );
				}
			}
			if ( isset( $fields['phone'] ) ) {
				update_user_meta( $user_id, 'phone', wp_slash( $fields['phone'] ) );
			}
			if ( isset( $fields['first_name'] ) || isset( $fields['last_name'] ) ) {
				update_user_meta( $user_id, MPWPB_App_Auth::PROFILE_NAME_META, 'yes' );
			}
			return $this->get_me();
		}

		public function request_deletion( WP_REST_Request $request ) {
			$user_id = get_current_user_id();
			$reason  = sanitize_textarea_field( MPWPB_App_Auth::string_param( $request, 'reason', 500 ) );
			update_user_meta(
				$user_id,
				'_mpwpb_app_deletion_request',
				array(
					'requested_at' => current_time( 'mysql' ),
					'reason'       => $reason,
				)
			);
			MPWPB_App_Auth::revoke_all( $user_id );
			$admin_email = get_option( 'admin_email' );
			if ( is_email( $admin_email ) ) {
				$user = get_user_by( 'id', $user_id );
				wp_mail(
					$admin_email,
					sprintf( '[%s] Mobile App Account Deletion Request', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
					sprintf( "User #%d (%s) requested account deletion.\nReason: %s", $user_id, $user ? $user->user_email : '', $reason ?: 'Not specified' )
				);
			}
			return new WP_REST_Response(
				array(
					'requested' => true,
					'message'   => __( 'Your account deletion request has been submitted and your app sessions have been signed out.', 'service-booking-manager' ),
				)
			);
		}

		public function register_device( WP_REST_Request $request ) {
			$token = trim( MPWPB_App_Auth::string_param( $request, 'token', 255 ) );
			if ( ! preg_match( '/^ExponentPushToken\[[A-Za-z0-9._-]{8,180}\]$/D', $token ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_push_token', __( 'Invalid Expo push token format.', 'service-booking-manager' ) );
			}
			$platform = sanitize_key( MPWPB_App_Auth::string_param( $request, 'platform', 20 ) );
			if ( ! in_array( $platform, array( 'ios', 'android' ), true ) ) {
				$platform = 'android';
			}
			$user_id  = get_current_user_id();
			$selector = MPWPB_App_Auth::current_session();
			$devices  = get_user_meta( $user_id, self::DEVICES_META, true );
			$devices  = is_array( $devices ) ? $devices : array();

			$devices[ hash( 'sha256', $token ) ] = array(
				'token'    => $token,
				'platform' => $platform,
				'selector' => $selector,
				'updated'  => time(),
			);
			if ( count( $devices ) > 10 ) {
				uasort(
					$devices,
					static function ( $a, $b ) {
						return ( $a['updated'] ?? 0 ) <=> ( $b['updated'] ?? 0 );
					}
				);
				$devices = array_slice( $devices, -10, 10, true );
			}
			update_user_meta( $user_id, self::DEVICES_META, $devices );
			return new WP_REST_Response( array( 'registered' => true ) );
		}

		public function unregister_device( WP_REST_Request $request ) {
			$token   = trim( MPWPB_App_Auth::string_param( $request, 'token', 255 ) );
			$user_id = get_current_user_id();
			$devices = get_user_meta( $user_id, self::DEVICES_META, true );
			if ( is_array( $devices ) && '' !== $token ) {
				unset( $devices[ hash( 'sha256', $token ) ] );
				update_user_meta( $user_id, self::DEVICES_META, $devices );
			}
			return new WP_REST_Response( array( 'unregistered' => true ) );
		}

		public static function remove_session_devices( int $user_id, string $selector ): void {
			$devices = get_user_meta( $user_id, self::DEVICES_META, true );
			if ( ! is_array( $devices ) || empty( $devices ) ) {
				return;
			}
			$filtered = array_filter(
				$devices,
				static function ( $device ) use ( $selector ) {
					return ( $device['selector'] ?? '' ) !== $selector;
				}
			);
			if ( count( $filtered ) !== count( $devices ) ) {
				update_user_meta( $user_id, self::DEVICES_META, $filtered );
			}
		}

		public static function tokens_for_user( int $user_id ): array {
			$devices = get_user_meta( $user_id, self::DEVICES_META, true );
			if ( ! is_array( $devices ) ) {
				return array();
			}
			$tokens = array();
			foreach ( $devices as $device ) {
				if ( ! empty( $device['token'] ) && is_string( $device['token'] ) ) {
					$tokens[] = $device['token'];
				}
			}
			return array_values( array_unique( $tokens ) );
		}
	}
	new MPWPB_App_Account();
}
