<?php
/**
 * Mobile app checkout supporting both WooCommerce (isolated WebView handoff)
 * and Native/Custom Payment mode (Offline / Stripe / PayPal).
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Checkout' ) ) {
	class MPWPB_App_Checkout {
		const COOKIE = 'mpwpb_app_checkout_context';
		const TTL    = 1800;
		private static $context       = null;
		private static $context_token = '';

		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'routes' ) );
			add_action( 'init', array( $this, 'activate_context' ), -1000 );
			add_action( 'template_redirect', array( $this, 'bridge' ), 0 );
		}

		public function routes(): void {
			$ns = MPWPB_App_Config::REST_NAMESPACE;
			register_rest_route(
				$ns,
				'/checkout',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( __CLASS__, 'can_checkout' ),
				)
			);
			register_rest_route(
				$ns,
				'/checkout/(?P<id>[a-f0-9]{32})/status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'wc_status' ),
					'permission_callback' => array( __CLASS__, 'can_checkout' ),
				)
			);
			register_rest_route(
				$ns,
				'/native-orders/(?P<id>\d+)/status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'native_status' ),
					'permission_callback' => array( __CLASS__, 'can_checkout' ),
				)
			);
		}

		public static function can_checkout( $request ) {
			$settings = MPWPB_App_Settings::get();
			if ( 'yes' !== $settings['app_enabled'] ) {
				return MPWPB_App_Auth::error( 'mpwpb_app_disabled', __( 'The mobile app API is disabled.', 'service-booking-manager' ), 404 );
			}
			$auth_header = (string) $request->get_header( 'authorization' );
			if ( '' !== $auth_header ) {
				return MPWPB_App_Auth::require_user( $request );
			}
			$use_wc        = MPWPB_Global_Function::is_wc_payment_mode();
			$guest_allowed = 'yes' === $settings['app_guest_checkout_enabled']
				&& ( ! $use_wc || ( 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) && MPWPB_Global_Function::get_payment_setting( 'wc_require_login' ) !== 'on' ) );
			if ( ! $guest_allowed ) {
				return MPWPB_App_Auth::error( 'mpwpb_login_required', __( 'Please sign in to complete your booking.', 'service-booking-manager' ), 401 );
			}
			return true;
		}

		private static function key( string $id ): string {
			return 'mpwpb_app_checkout_' . $id;
		}

		public static function wc_customer_id(): string {
			return self::$context['wc_customer_id'] ?? '';
		}

		public static function context_valid( $intent ): bool {
			if ( ! is_array( $intent ) || empty( $intent['wc_customer_id'] ) || ! preg_match( '/^t_[a-f0-9]{30}$/D', $intent['wc_customer_id'] ) || empty( $intent['expires_at'] ) || $intent['expires_at'] <= time() || ! MPWPB_App_Auth::enabled() ) {
				return false;
			}
			if ( ! empty( $intent['user_id'] ) && ! empty( $intent['session'] ) ) {
				return MPWPB_App_Auth::session_active( $intent['session'], (int) $intent['user_id'], 'customer' );
			}
			return true;
		}

		private static function active(): bool {
			return self::$context && self::context_valid( get_transient( self::key( self::$context['checkout_id'] ) ) );
		}

		public function create( WP_REST_Request $request ) {
			if ( ! MPWPB_Global_Function::has_functional_payment_method() ) {
				return MPWPB_App_Auth::error( 'mpwpb_no_payment_method', __( 'Online booking is currently unavailable because no payment method is configured.', 'service-booking-manager' ), 409 );
			}
			$actor = get_current_user_id() ? (string) get_current_user_id() : '';
			$rate  = MPWPB_App_Auth::rate_limit( 'checkout', 20, $actor );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}

			$input = $request->get_json_params();
			if ( ! is_array( $input ) || strlen( $request->get_body() ) > 131072 || true !== ( $input['terms_accepted'] ?? false ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_checkout', __( 'Send booking details and accept the terms to proceed.', 'service-booking-manager' ) );
			}
			$idempotency = sanitize_text_field( (string) ( $input['idempotency_key'] ?? '' ) );
			if ( ! preg_match( '/^[A-Za-z0-9_-]{16,100}$/D', $idempotency ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_idempotency', __( 'A unique checkout request key is required.', 'service-booking-manager' ) );
			}

			$billing = array(
				'first_name' => sanitize_text_field( (string) ( $input['billing']['first_name'] ?? '' ) ),
				'last_name'  => sanitize_text_field( (string) ( $input['billing']['last_name'] ?? '' ) ),
				'email'      => sanitize_email( (string) ( $input['billing']['email'] ?? '' ) ),
				'phone'      => sanitize_text_field( (string) ( $input['billing']['phone'] ?? '' ) ),
				'address_1'  => sanitize_text_field( (string) ( $input['billing']['address_1'] ?? '' ) ),
				'address_2'  => sanitize_text_field( (string) ( $input['billing']['address_2'] ?? '' ) ),
				'city'       => sanitize_text_field( (string) ( $input['billing']['city'] ?? '' ) ),
				'state'      => sanitize_text_field( (string) ( $input['billing']['state'] ?? '' ) ),
				'country'    => sanitize_text_field( (string) ( $input['billing']['country'] ?? '' ) ),
				'postcode'   => sanitize_text_field( (string) ( $input['billing']['postcode'] ?? '' ) ),
			);
			if ( '' === $billing['first_name'] || '' === $billing['last_name'] || ! is_email( $billing['email'] ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_billing', __( 'First name, last name, and a valid email address are required.', 'service-booking-manager' ) );
			}

			$user_id   = get_current_user_id();
			$validated = MPWPB_App_Booking::validate_and_build_item( $input, $billing['email'], $user_id );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}
			$item    = $validated['item'];
			$summary = $validated['summary'];

			$fingerprint = hash( 'sha256', wp_json_encode( $input ) );
			$lock_key    = 'mpwpb_app_co_' . hash( 'sha256', ( $user_id ?: 'guest' ) . '|' . $idempotency );

			return MPWPB_App_Auth::locked(
				$lock_key,
				function () use ( $item, $summary, $billing, $input, $user_id, $fingerprint, $lock_key ) {
					$prior = get_transient( $lock_key );
					if ( is_array( $prior ) ) {
						if ( ! hash_equals( $prior['fingerprint'], $fingerprint ) ) {
							return MPWPB_App_Auth::error( 'mpwpb_checkout_conflict', __( 'This checkout key was already used for different details.', 'service-booking-manager' ), 409 );
						}
						return new WP_REST_Response( $prior['response'], 200 );
					}

					if ( MPWPB_Global_Function::is_wc_payment_mode() ) {
						$response = $this->create_wc_handoff( $item, $billing, $user_id );
					} else {
						$response = $this->create_native_order( $item, $summary, $billing, $input );
					}
					if ( is_wp_error( $response ) ) {
						return $response;
					}
					set_transient(
						$lock_key,
						array(
							'fingerprint' => $fingerprint,
							'response'    => $response,
						),
						self::TTL
					);
					return new WP_REST_Response( $response, 201 );
				}
			);
		}

		private function create_wc_handoff( array $item, array $billing, int $user_id ) {
			if ( ! function_exists( 'WC' ) || ! WC() ) {
				return MPWPB_App_Auth::error( 'mpwpb_wc_unavailable', __( 'WooCommerce checkout is unavailable.', 'service-booking-manager' ), 409 );
			}
			$id         = bin2hex( random_bytes( 16 ) );
			$status_key = bin2hex( random_bytes( 16 ) );
			$intent     = array(
				'checkout_id'    => $id,
				'status_key'     => hash( 'sha256', $status_key ),
				'user_id'        => $user_id,
				'session'        => MPWPB_App_Auth::current_session(),
				'wc_customer_id' => 't_' . bin2hex( random_bytes( 15 ) ),
				'item'           => $item,
				'billing'        => $billing,
				'order_id'       => 0,
				'expires_at'     => time() + self::TTL,
			);
			set_transient( self::key( $id ), $intent, self::TTL );
			$token = bin2hex( random_bytes( 32 ) );
			set_transient( 'mpwpb_app_checkout_bridge_' . hash( 'sha256', $token ), $id, 120 );
			return array(
				'mode'       => 'woocommerce',
				'status'     => 'payment_required',
				'checkout_id' => $id,
				'status_key' => $status_key,
				'url'        => add_query_arg( 'mpwpb_app_begin', $token, home_url( '/' ) ),
				'expires_at' => time() + 120,
			);
		}

		private function create_native_order( array $item, array $summary, array $billing, array $input ) {
			$enabled_gateways = MPWPB_Native_Checkout::get_enabled_gateways();
			$gateway          = sanitize_key( (string) ( $input['payment_gateway'] ?? '' ) );
			if ( ! $gateway ) {
				$gateway = (string) array_key_first( $enabled_gateways );
			}
			if ( ! array_key_exists( $gateway, $enabled_gateways ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_gateway', __( 'Selected payment method is not available.', 'service-booking-manager' ) );
			}

			$currency_code = (string) ( $summary['currency']['code'] ?? 'USD' );
			$grand_total   = (float) $summary['grand_total'];
			$tax_amount    = (float) $summary['tax_amount'];
			$charge_amount = (float) $summary['amount_due_now'];
			$balance_due   = (float) $summary['balance_due'];

			$order_id = MPWPB_Native_Order::create(
				array(
					'billing'        => $billing,
					'line_items'     => $item,
					'total'          => $grand_total,
					'tax_amount'     => $tax_amount,
					'currency'       => $currency_code,
					'payment_choice' => $summary['payment_choice'],
					'amount_paid'    => $charge_amount,
					'amount_due'     => $balance_due,
				)
			);
			if ( ! $order_id ) {
				return MPWPB_App_Auth::error( 'mpwpb_order_failed', __( 'Could not create your booking order.', 'service-booking-manager' ), 500 );
			}
			if ( MPWPB_Global_Function::is_gdpr_enabled() ) {
				update_post_meta( $order_id, 'mpwpb_privacy_policy_consent', ! empty( $input['privacy_consent'] ) ? 'yes' : 'no' );
				update_post_meta( $order_id, 'mpwpb_data_processing_consent', ! empty( $input['data_consent'] ) ? 'yes' : 'no' );
			}
			$order_key = MPWPB_Native_Order::get_access_key( $order_id );

			if ( 'stripe' === $gateway && class_exists( 'MPWPB_Stripe_Gateway' ) ) {
				$success_url = add_query_arg( 'mpwpb_gateway_return', 'stripe', MPWPB_Native_Checkout::get_confirmation_url( $order_id ) ) . '&session_id={CHECKOUT_SESSION_ID}';
				$cancel_url  = MPWPB_Native_Checkout::get_checkout_url();
				$res         = MPWPB_Stripe_Gateway::create_checkout_session( $order_id, $item, $currency_code, $success_url, $cancel_url, $charge_amount );
				if ( empty( $res['ok'] ) ) {
					return MPWPB_App_Auth::error( 'mpwpb_gateway_error', (string) ( $res['error'] ?? __( 'Stripe checkout failed.', 'service-booking-manager' ) ), 502 );
				}
				update_post_meta( $order_id, 'mpwpb_stripe_session_id', $res['session_id'] );
				return array(
					'mode'         => 'native',
					'status'       => 'payment_required',
					'order_id'     => $order_id,
					'order_key'    => $order_key,
					'url'          => $res['url'],
					'booking_ids'  => array(),
				);
			}

			if ( 'paypal' === $gateway && class_exists( 'MPWPB_Paypal_Gateway' ) ) {
				$return_url = add_query_arg( 'mpwpb_gateway_return', 'paypal', MPWPB_Native_Checkout::get_confirmation_url( $order_id ) );
				$cancel_url = MPWPB_Native_Checkout::get_checkout_url();
				$res        = MPWPB_Paypal_Gateway::create_order( $order_id, $item, $currency_code, $return_url, $cancel_url, $charge_amount );
				if ( empty( $res['ok'] ) ) {
					return MPWPB_App_Auth::error( 'mpwpb_gateway_error', (string) ( $res['error'] ?? __( 'PayPal checkout failed.', 'service-booking-manager' ) ), 502 );
				}
				update_post_meta( $order_id, 'mpwpb_paypal_order_id', $res['paypal_order_id'] );
				return array(
					'mode'        => 'native',
					'status'      => 'payment_required',
					'order_id'    => $order_id,
					'order_key'   => $order_key,
					'url'         => $res['approve_url'],
					'booking_ids' => array(),
				);
			}

			MPWPB_Native_Order::mark_paid( $order_id, $gateway, '', $charge_amount );
			MPWPB_Native_Order::process_order( $order_id );
			$booking_ids = MPWPB_User_Dashboard::get_bookings_for_order( $order_id );
			if ( get_current_user_id() && ! empty( $booking_ids ) ) {
				do_action( 'mpwpb_app_booking_confirmed', (int) $booking_ids[0], get_current_user_id() );
			}
			return array(
				'mode'        => 'native',
				'status'      => 'confirmed',
				'order_id'    => $order_id,
				'order_key'   => $order_key,
				'url'         => '',
				'booking_ids' => $booking_ids,
			);
		}

		public function wc_status( WP_REST_Request $request ) {
			$id     = (string) $request->get_param( 'id' );
			$intent = get_transient( self::key( $id ) );
			if ( ! is_array( $intent ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_checkout_not_found', __( 'Checkout session not found or expired.', 'service-booking-manager' ), 404 );
			}
			$user_id    = get_current_user_id();
			$status_key = sanitize_text_field( (string) $request->get_param( 'status_key' ) );
			$authorized = ( $user_id && (int) ( $intent['user_id'] ?? 0 ) === $user_id )
				|| ( '' !== $status_key && ! empty( $intent['status_key'] ) && hash_equals( $intent['status_key'], hash( 'sha256', $status_key ) ) );
			if ( ! $authorized ) {
				return MPWPB_App_Auth::error( 'mpwpb_checkout_forbidden', __( 'You cannot view this checkout session.', 'service-booking-manager' ), 403 );
			}
			$order_id    = absint( $intent['order_id'] ?? 0 );
			$order       = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			$booking_ids = $order_id ? MPWPB_User_Dashboard::get_bookings_for_order( $order_id ) : array();
			$order_status = $order ? $order->get_status() : 'pending';
			$confirmed   = $order && in_array( $order_status, array( 'processing', 'completed', 'on-hold' ), true ) && ! empty( $booking_ids );

			return new WP_REST_Response(
				array(
					'checkout_id'  => $id,
					'status'       => $confirmed ? 'confirmed' : ( $order_id ? $order_status : 'pending' ),
					'order_id'     => $order_id,
					'booking_ids'  => $booking_ids,
				)
			);
		}

		public function native_status( WP_REST_Request $request ) {
			$order_id  = absint( $request->get_param( 'id' ) );
			$order_key = sanitize_text_field( (string) $request->get_param( 'order_key' ) );
			if ( ! MPWPB_Native_Order::current_user_can_view( $order_id, $order_key ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_order_forbidden', __( 'You cannot view this order.', 'service-booking-manager' ), 403 );
			}
			$status      = MPWPB_Native_Order::get_status( $order_id );
			$booking_ids = MPWPB_User_Dashboard::get_bookings_for_order( $order_id );
			return new WP_REST_Response(
				array(
					'order_id'    => $order_id,
					'status'      => 'processing' === $status ? 'confirmed' : $status,
					'booking_ids' => $booking_ids,
				)
			);
		}

		public function bridge(): void {
			if ( empty( $_GET['mpwpb_app_begin'] ) || ! is_string( $_GET['mpwpb_app_begin'] ) ) {
				return;
			}
			$token = sanitize_text_field( wp_unslash( $_GET['mpwpb_app_begin'] ) );
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! function_exists( 'WC' ) ) {
				wp_die( esc_html__( 'Invalid app checkout link.', 'service-booking-manager' ), '', array( 'response' => 403 ) );
			}
			$bridge_key = 'mpwpb_app_checkout_bridge_' . hash( 'sha256', $token );
			$id         = get_transient( $bridge_key );
			delete_transient( $bridge_key );
			$intent = $id ? get_transient( self::key( $id ) ) : false;
			if ( ! self::context_valid( $intent ) ) {
				wp_die( esc_html__( 'App checkout expired. Return to the app and try again.', 'service-booking-manager' ), '', array( 'response' => 403 ) );
			}
			$ctx_token = bin2hex( random_bytes( 32 ) );
			set_transient( 'mpwpb_app_checkout_ctx_' . hash( 'sha256', $ctx_token ), $id, self::TTL );
			setcookie( self::COOKIE, $ctx_token, array( 'expires' => time() + self::TTL, 'path' => COOKIEPATH ?: '/', 'domain' => COOKIE_DOMAIN ?: '', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
			$_COOKIE[ self::COOKIE ] = $ctx_token;
			self::$context           = $intent;
			self::$context_token     = $ctx_token;
			$this->attach_wc_hooks();

			if ( is_null( WC()->session ) ) {
				WC()->initialize_session();
			}
			if ( is_null( WC()->cart ) ) {
				WC()->initialize_cart();
			}
			WC()->cart->empty_cart();

			$item       = $intent['item'];
			$service_id = absint( $item['mpwpb_id'] ?? 0 );
			$product_id = class_exists( 'MPWPB_Hidden_Product' ) ? MPWPB_Hidden_Product::ensure_hidden_product( $service_id ) : $service_id;
			$added      = WC()->cart->add_to_cart( $product_id, 1, 0, array(), $item );
			if ( ! $added ) {
				wp_die( esc_html__( 'Could not prepare the checkout cart.', 'service-booking-manager' ), '', array( 'response' => 409 ) );
			}
			WC()->cart->calculate_totals();
			WC()->session->set_customer_session_cookie( true );
			wp_safe_redirect( add_query_arg( 'mpwpb_app_ready', '1', wc_get_checkout_url() ) );
			exit;
		}

		public function activate_context(): void {
			$token = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! function_exists( 'WC' ) || ! $this->is_checkout_request() ) {
				return;
			}
			$id     = get_transient( 'mpwpb_app_checkout_ctx_' . hash( 'sha256', $token ) );
			$intent = $id ? get_transient( self::key( $id ) ) : false;
			if ( ! self::context_valid( $intent ) ) {
				wp_die( esc_html__( 'App checkout expired. Close this window and return to the app.', 'service-booking-manager' ), '', array( 'response' => 403 ) );
			}
			self::$context       = $intent;
			self::$context_token = $token;
			$this->attach_wc_hooks();
		}

		private function attach_wc_hooks(): void {
			require_once __DIR__ . '/MPWPB_App_WC_Session.php';
			add_filter( 'determine_current_user', '__return_zero', PHP_INT_MAX );
			wp_set_current_user( 0 );
			add_filter( 'woocommerce_cookie', array( $this, 'session_cookie' ) );
			add_filter( 'woocommerce_session_handler', array( $this, 'session_handler' ), PHP_INT_MAX );
			add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
			add_filter( 'woocommerce_checkout_registration_required', '__return_false' );
			add_filter( 'woocommerce_checkout_registration_enabled', '__return_false' );
			add_filter( 'woocommerce_checkout_update_customer_data', '__return_false' );
			add_filter( 'woocommerce_checkout_customer_id', array( $this, 'customer_id' ) );
			add_filter( 'woocommerce_checkout_get_value', array( $this, 'checkout_value' ), 10, 2 );
			add_action( 'woocommerce_checkout_order_created', array( $this, 'record_order' ), 5 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'record_order' ), 5 );
			add_filter( 'woocommerce_order_received_verify_known_shoppers', '__return_false' );
		}

		private function is_checkout_request(): bool {
			if ( isset( $_GET['mpwpb_app_ready'] ) || isset( $_GET['wc-ajax'] ) ) {
				return true;
			}
			$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
			if ( is_string( $path ) && false !== strpos( $path, '/wc/store/' ) ) {
				return true;
			}
			foreach ( array( 'woocommerce_checkout_page_id', 'woocommerce_cart_page_id' ) as $option ) {
				$id       = (int) get_option( $option );
				$url_path = $id ? wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) : '';
				if ( $url_path && '/' !== $url_path && is_string( $path ) && 0 === strpos( trailingslashit( $path ), trailingslashit( $url_path ) ) ) {
					return true;
				}
			}
			return false;
		}

		public function session_cookie( string $cookie ): string {
			return $cookie . '_mpwpb_app_' . substr( self::$context['checkout_id'], 0, 12 );
		}

		public function session_handler(): string {
			return 'MPWPB_App_WC_Session';
		}

		public function customer_id( $customer_id ) {
			return self::active() && ! empty( self::$context['user_id'] ) ? (int) self::$context['user_id'] : $customer_id;
		}

		public function checkout_value( $value, string $input ) {
			if ( ! self::active() || 0 !== strpos( $input, 'billing_' ) ) {
				return $value;
			}
			$field = substr( $input, 8 );
			return self::$context['billing'][ $field ] ?? $value;
		}

		public function record_order( $order ): void {
			if ( ! self::active() || ! $order instanceof WC_Order ) {
				return;
			}
			$intent             = get_transient( self::key( self::$context['checkout_id'] ) );
			$intent['order_id'] = $order->get_id();
			set_transient( self::key( self::$context['checkout_id'] ), $intent, self::TTL );
		}
	}
	new MPWPB_App_Checkout();
}
