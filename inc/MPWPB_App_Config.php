<?php
/**
 * Read-only public bootstrap configuration contract for the Service Booking native app.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Config' ) ) {
	class MPWPB_App_Config {
		const REST_NAMESPACE = 'mpwpb-app/v1';

		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		}

		public function register_routes(): void {
			register_rest_route(
				self::REST_NAMESPACE,
				'/config',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_config' ),
					'permission_callback' => '__return_true',
				)
			);
		}

		public function get_config() {
			$settings = MPWPB_App_Settings::get();
			if ( 'yes' !== $settings['app_enabled'] ) {
				return new WP_Error( 'mpwpb_app_disabled', __( 'App configuration is disabled.', 'service-booking-manager' ), array( 'status' => 404 ) );
			}
			$use_wc = MPWPB_Global_Function::is_wc_payment_mode();
			$logo   = $settings['app_logo'] ?: wp_get_attachment_image_url( get_theme_mod( 'custom_logo' ), 'full' );
			$pro_active = MPWPB_Global_Function::is_pro_active();

			$response = new WP_REST_Response(
				array(
					'schema_version' => 1,
					'api_namespace'  => self::REST_NAMESPACE,
					'product'        => 'service-booking-manager',
					'site'           => array(
						'url'      => home_url( '/' ),
						'rest_url' => rest_url(),
						'name'     => self::plain_text( get_bloginfo( 'name' ) ),
						'locale'   => get_locale(),
						'rtl'      => is_rtl(),
						'timezone' => wp_timezone_string(),
					),
					'branding'       => array(
						'name'             => $settings['app_name'] ?: self::plain_text( get_bloginfo( 'name' ) ),
						'logo_url'         => $logo ? esc_url_raw( $logo, array( 'https', 'http' ) ) : '',
						'primary_color'    => $settings['app_primary_color'],
						'background_color' => $settings['app_background_color'],
					),
					'support'        => array(
						'email' => $settings['app_support_email'],
						'phone' => $settings['app_support_phone'],
						'url'   => $settings['app_support_url'],
					),
					'legal'          => array(
						'terms_url'            => $settings['app_terms_url'],
						'privacy_url'          => $settings['app_privacy_url'] ?: get_privacy_policy_url(),
						'account_deletion_url' => $settings['app_account_deletion_url'],
					),
					'release'        => array(
						'ios'         => array(
							'minimum_version' => $settings['app_min_ios_version'],
							'store_url'       => $settings['app_ios_store_url'],
						),
						'android'     => array(
							'minimum_version' => $settings['app_min_android_version'],
							'store_url'       => $settings['app_android_store_url'],
							'apk_url'         => $settings['app_android_apk_url'],
						),
						'maintenance' => 'yes' === $settings['app_maintenance'],
						'message'     => $settings['app_maintenance_message'],
					),
					'auth'           => array(
						'registration_enabled'    => 'yes' === $settings['app_registration_enabled'],
						'minimum_password_length' => 10,
						'guest_checkout_enabled'  => 'yes' === $settings['app_guest_checkout_enabled'] && ( ! $use_wc || 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) ),
					),
					'push'           => array(
						'enabled'    => class_exists( 'MPWPB_App_Push' ) && MPWPB_App_Push::enabled(),
						'project_id' => $settings['app_expo_project_id'],
					),
					'booking'        => array(
						'payment_mode'        => $use_wc ? 'woocommerce' : 'custom',
						'wc_active'           => $use_wc,
						'currency'            => self::currency(),
						'configured_gateways' => self::configured_gateways( $use_wc ),
						'partial_payment'     => class_exists( 'MPWPB_Partial_Payment' ) && MPWPB_Partial_Payment::is_enabled(),
						'gdpr_enabled'        => MPWPB_Global_Function::is_gdpr_enabled(),
						'time_format_24hour'  => 'yes' === MPWPB_Global_Function::get_settings( 'mpwpb_global_settings', 'time_format_24hour', 'no' ),
						'payment_timeout_sec' => (int) $settings['app_payment_timeout_minutes'] * MINUTE_IN_SECONDS,
					),
					'backend_features' => array(
						'pro'                => $pro_active,
						'staff_app'          => (bool) apply_filters( 'mpwpb_staff_app_enabled', false ),
						'partial_payment'    => class_exists( 'MPWPB_Partial_Payment' ) && MPWPB_Partial_Payment::is_enabled(),
						'pdf_tickets'        => $pro_active && class_exists( '\\Mpdf\\Mpdf' ),
						'booking_verification' => $pro_active && 'yes' === MPWPB_Global_Function::get_settings( 'mpwpb_verification_settings', 'enable_verification', 'no' ),
					),
				)
			);
			$response->header( 'Cache-Control', 'no-store' );
			return $response;
		}

		public static function currency(): array {
			$use_wc = MPWPB_Global_Function::is_wc_payment_mode() && function_exists( 'get_woocommerce_currency' );
			if ( $use_wc ) {
				return array(
					'code'               => get_woocommerce_currency(),
					'symbol'             => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
					'decimals'           => wc_get_price_decimals(),
					'decimal_separator'  => wc_get_price_decimal_separator(),
					'thousand_separator' => wc_get_price_thousand_separator(),
					'position'           => get_option( 'woocommerce_currency_pos', 'left' ),
				);
			}
			$code = (string) MPWPB_Global_Function::native_currency_setting( 'currency_code', 'USD' );
			return array(
				'code'               => $code ?: 'USD',
				'symbol'             => html_entity_decode( (string) MPWPB_Global_Function::native_currency_setting( 'currency_symbol', '$' ), ENT_QUOTES, 'UTF-8' ),
				'decimals'           => max( 0, (int) MPWPB_Global_Function::native_currency_setting( 'currency_decimals', 2 ) ),
				'decimal_separator'  => (string) MPWPB_Global_Function::native_currency_setting( 'decimal_separator', '.' ),
				'thousand_separator' => (string) MPWPB_Global_Function::native_currency_setting( 'thousand_separator', ',' ),
				'position'           => (string) MPWPB_Global_Function::native_currency_setting( 'currency_position', 'left' ),
			);
		}

		public static function configured_gateways( bool $use_wc ): array {
			$methods = array();
			if ( $use_wc && function_exists( 'WC' ) && WC() && WC()->payment_gateways() ) {
				foreach ( WC()->payment_gateways()->get_available_payment_gateways() as $gateway ) {
					if ( 'yes' === $gateway->enabled ) {
						$methods[] = array(
							'id'    => $gateway->id,
							'title' => self::plain_text( $gateway->get_title() ),
						);
					}
				}
			} elseif ( class_exists( 'MPWPB_Native_Checkout' ) ) {
				foreach ( MPWPB_Native_Checkout::get_enabled_gateways() as $id => $title ) {
					$methods[] = array(
						'id'    => $id,
						'title' => self::plain_text( $title ),
					);
				}
			}
			return $methods;
		}

		public static function plain_text( $value ): string {
			return html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		}
	}
	new MPWPB_App_Config();
}
