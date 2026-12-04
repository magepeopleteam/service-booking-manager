<?php
/**
 * Download banner shortcodes for Service Booking Customer & Staff mobile apps.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Promotion' ) ) {
	class MPWPB_App_Promotion {
		public function __construct() {
			add_shortcode( 'mpwpb_app_download', array( $this, 'shortcode_customer' ) );
			add_shortcode( 'mpwpb_staff_app_download', array( $this, 'shortcode_staff' ) );
		}

		public static function apk_url( $url ): string {
			return MPWPB_App_Settings::sanitize_url_strict( $url, array( 'https' ) );
		}

		public function shortcode_customer( $atts = array() ): string {
			$atts    = shortcode_atts( array( 'app' => 'customer' ), $atts, 'mpwpb_app_download' );
			$variant = 'staff' === $atts['app'] ? 'staff' : 'customer';
			return self::render_banner( $variant );
		}

		public function shortcode_staff(): string {
			return self::render_banner( 'staff' );
		}

		public static function render_banner( string $variant = 'customer' ): string {
			$settings = MPWPB_App_Settings::get();
			if ( 'staff' === $variant ) {
				$staff_cfg = apply_filters( 'mpwpb_staff_app_banner_config', array() );
				if ( empty( $staff_cfg['enabled'] ) || empty( $staff_cfg['apk_url'] ) ) {
					return '';
				}
				$name    = $staff_cfg['name'] ?: __( 'Service Staff App', 'service-booking-manager' );
				$title   = $staff_cfg['title'] ?: $name;
				$desc    = $staff_cfg['description'] ?: __( 'Manage assigned appointments, service queue, and check-ins from your phone.', 'service-booking-manager' );
				$btn     = $staff_cfg['button_text'] ?: __( 'Download Staff Android APK', 'service-booking-manager' );
				$apk_url = self::apk_url( $staff_cfg['apk_url'] );
				$ios_url = self::apk_url( $staff_cfg['ios_url'] ?? '' );
			} else {
				if ( 'yes' !== $settings['app_promo_enabled'] ) {
					return '';
				}
				$apk_url = self::apk_url( $settings['app_android_apk_url'] );
				$ios_url = self::apk_url( $settings['app_ios_store_url'] );
				if ( ! $apk_url && ! $ios_url && ! $settings['app_android_store_url'] ) {
					return '';
				}
				$name  = $settings['app_name'] ?: get_bloginfo( 'name' );
				$title = $settings['app_promo_title'] ?: sprintf( __( 'Get the %s Mobile App', 'service-booking-manager' ), $name );
				$desc  = $settings['app_promo_description'] ?: __( 'Book appointments faster, pick your preferred staff & slot, and track bookings on your phone.', 'service-booking-manager' );
				$btn   = $settings['app_promo_button_text'] ?: __( 'Download Android APK', 'service-booking-manager' );
			}

			ob_start();
			?>
			<div class="mpwpb-app-banner" style="border:1px solid #e2e8f0;border-radius:14px;padding:20px;background:#ffffff;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:16px;margin:16px 0;">
				<div style="flex:1 1 260px;">
					<strong style="display:block;font-size:18px;color:#0f172a;margin-bottom:6px;"><?php echo esc_html( $title ); ?></strong>
					<p style="margin:0;color:#475569;font-size:14px;line-height:1.5;"><?php echo esc_html( $desc ); ?></p>
				</div>
				<div style="display:flex;flex-wrap:wrap;gap:10px;">
					<?php if ( $apk_url ) : ?>
						<a href="<?php echo esc_url( $apk_url ); ?>" style="display:inline-block;padding:10px 18px;border-radius:10px;background:#2563eb;color:#fff;text-decoration:none;font-weight:600;font-size:14px;"><?php echo esc_html( $btn ); ?></a>
					<?php endif; ?>
					<?php if ( $ios_url ) : ?>
						<a href="<?php echo esc_url( $ios_url ); ?>" style="display:inline-block;padding:10px 18px;border-radius:10px;background:#0f172a;color:#fff;text-decoration:none;font-weight:600;font-size:14px;"><?php esc_html_e( 'iOS App Store / TestFlight', 'service-booking-manager' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
			<?php
			return (string) ob_get_clean();
		}
	}
	new MPWPB_App_Promotion();
}
