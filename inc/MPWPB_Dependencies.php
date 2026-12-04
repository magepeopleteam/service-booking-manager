<?php
	/*
   * @Author 		engr.sumonazma@gmail.com
   * Copyright: 	mage-people.com
   */
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('MPWPB_Dependencies')) {
		class MPWPB_Dependencies {
			public function __construct() {
				add_action('init', [$this, 'language_load']);
				$this->load_file();
				add_action( 'admin_init', array( $this, 'mpwpb_upgrade' ) );
				// Print the mobile viewport before theme/page-builder assets.
				// Safari can otherwise keep its 980px fallback layout viewport
				// when a theme emits the viewport tag late in a large wp_head().
				add_action('wp_head', [$this, 'frontend_viewport_meta'], -1000);
				add_action('wp_enqueue_scripts', [$this, 'frontend_script'], 90);
				add_action('wp_footer', [$this, 'ensure_service_import_map'], 1);
				add_action('admin_enqueue_scripts', [$this, 'admin_scripts'], 90);
			}
			public function language_load(): void {
				$plugin_dir = basename(dirname(__DIR__)) . "/languages/";
				load_plugin_textdomain('service-booking-manager', false, $plugin_dir);
			}
			private function load_file(): void {
                require_once MPWPB_PLUGIN_DIR . '/Admin/MPWPB_Service_List.php';
				require_once MPWPB_PLUGIN_DIR . '/Admin/data/MPWPB_Business_Templates_Data.php';
				require_once MPWPB_PLUGIN_DIR . '/Admin/MPWPB_Business_Templates_Import.php';
				require_once MPWPB_PLUGIN_DIR . '/inc/MPWPB_Function.php';
				require_once MPWPB_PLUGIN_DIR . '/inc/MPWPB_Query.php';
				require_once MPWPB_PLUGIN_DIR . '/inc/MPWPB_Layout.php';
				//*************Coupon Engine*****************//
				require_once MPWPB_PLUGIN_DIR . '/inc/MPWPB_Coupon_Function.php';
				require_once MPWPB_PLUGIN_DIR . '/inc/MPWPB_Coupon_Validator.php';
				require_once MPWPB_PLUGIN_DIR . '/inc/MPWPB_Coupon_Usage.php';
				require_once MPWPB_PLUGIN_DIR . '/Admin/MPWPB_Coupon_List.php';
				require_once MPWPB_PLUGIN_DIR . '/Frontend/MPWPB_Coupon_Frontend.php';
				require_once MPWPB_PLUGIN_DIR . '/Admin/MPWPB_Admin.php';
				require_once MPWPB_PLUGIN_DIR . '/Frontend/MPWPB_Frontend.php';

				require_once MPWPB_PLUGIN_DIR . '/Frontend/MPWPB_Form_Hook.php';
				require_once MPWPB_PLUGIN_DIR . '/Frontend/MPWPB_Checkout_Form_Modifier.php';
				require_once MPWPB_PLUGIN_DIR . '/Frontend/MPWPB_Direct_Form_Modifier.php';
				require_once MPWPB_PLUGIN_DIR . '/Frontend/MPWPB_Ajax_File_Upload.php';
				require_once MPWPB_PLUGIN_DIR . '/Frontend/MPWPB_File_Display_Helper.php';
				require_once MPWPB_PLUGIN_DIR . '/inc/MPWPB_App.php';
			}
			public function mpwpb_upgrade() {
				if ( get_option( 'mpwpb_conflict_update' ) != 'completed' ) {
					$global_settings = get_option( 'mp_global_settings' );
					update_option( 'mpwpb_global_settings', $global_settings );
					$style_settings = get_option( 'mp_style_settings' );
					update_option( 'mpwpb_style_settings', $style_settings );
					$slider_settings = get_option( 'mp_slider_settings' );
					update_option( 'mpwpb_slider_settings', $slider_settings );
					$custom_css = get_option( 'mp_add_custom_css' );
					update_option( 'mpwpb_custom_css', $custom_css );
					$license_settings = get_option( 'mp_basic_license_settings' );
					update_option( 'mpwpb_license_settings', $license_settings );
					update_option( 'mpwpb_conflict_update', 'completed' );
				}

			}
			/**
			 * The plugin's classic single-service template discovers the block
			 * theme/WooCommerce modules after WordPress's head import-map pass.
			 * Print the now-complete map before footer modules execute.
			 */
			public function ensure_service_import_map(): void {
				if (is_singular(MPWPB_Function::get_cpt()) && function_exists('wp_script_modules')) {
					wp_script_modules()->print_import_map();
				}
			}
			/**
			 * Ensure iOS Safari receives the booking-flow viewport before large
			 * theme or page-builder styles can delay their own declaration.
			 *
			 * A duplicate viewport declaration is harmless when a well-behaved
			 * theme already prints one. Keeping this scoped to booking contexts
			 * prevents the plugin from changing unrelated frontend pages.
			 */
			public function frontend_viewport_meta(): void {
				$is_booking_flow = is_singular(MPWPB_Function::get_cpt())
					|| (bool) get_query_var('mpwpb_checkout')
					|| MPWPB_Global_Function::current_page_has_shortcode('service-booking');
				if (!$is_booking_flow) {
					return;
				}
				?>
				<meta name="viewport" content="width=device-width, initial-scale=1">
				<?php
			}
			public function global_enqueue() {
				do_action('add_mpwpb_common_script');
				wp_enqueue_style('mage-icon', MPWPB_PLUGIN_URL . '/assets/mage-icon/css/mage-icon.css', array(), MPWPB_VERSION);
				
                self::staff_dashboard_enqueue_scripts();
			}

            public static function staff_dashboard_enqueue_scripts() {
                $current_user = wp_get_current_user();
                if (in_array('mpwpb_staff', $current_user->roles)) {

                    wp_enqueue_script('jquery-ui-sortable');
                    // your script depends on jQuery UI
                    wp_enqueue_style('mpwpb-user-dashboard', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb_user_dashboard.css', array(), MPWPB_VERSION);
                    wp_enqueue_script('mpwpb-user-dashboard', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb_user_dashboard.js', array('jquery'), MPWPB_VERSION, true);
                    wp_localize_script('mpwpb-user-dashboard', 'mpwpb_dashboard', array(
                        'ajaxurl' => admin_url('admin-ajax.php'),
                        'nonce' => wp_create_nonce('mpwpb_dashboard_nonce'),
                        'cancel_confirm' => esc_html__('Are you sure you want to cancel this booking?', 'service-booking-manager'),
                        'reschedule_confirm' => esc_html__('Are you sure you want to reschedule this booking?', 'service-booking-manager')
                    ));
                }
            }
			public function admin_scripts() {
				$this->global_enqueue();
				// ****custom************//
				wp_enqueue_style('mpwpb_admin', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb_admin.css', [], MPWPB_VERSION);
				wp_enqueue_style('admin_style', MPWPB_PLUGIN_URL . '/assets/admin/admin_style.css', [], MPWPB_VERSION);
                wp_enqueue_style('mpwpb_service_list', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb_service_list.css', [], MPWPB_VERSION);
                // Services page list + detail panel; the script no-ops on other screens.
                $mpwpb_sv_css = MPWPB_PLUGIN_DIR . '/assets/admin/mpwpb-service-manage.css';
                $mpwpb_sv_js = MPWPB_PLUGIN_DIR . '/assets/admin/mpwpb-service-manage.js';
                wp_enqueue_style('mpwpb_service_manage', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb-service-manage.css', ['mpwpb_service_list'], file_exists($mpwpb_sv_css) ? (string) filemtime($mpwpb_sv_css) : MPWPB_VERSION);
                wp_enqueue_script('mpwpb_service_manage', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb-service-manage.js', ['jquery'], file_exists($mpwpb_sv_js) ? (string) filemtime($mpwpb_sv_js) : MPWPB_VERSION, true);
                wp_localize_script('mpwpb_service_manage', 'mpwpbServiceManage', array(
                    'copy'   => __('Copy', 'service-booking-manager'),
                    'copied' => __('Copied', 'service-booking-manager'),
                    'addTitle'      => __('Add a service', 'service-booking-manager'),
                    'addIntro'      => __('How would you like to start?', 'service-booking-manager'),
                    'fromTemplate'  => __('Start from a template', 'service-booking-manager'),
                    'fromTemplateSub' => __('Pick a business type and get services, prices, hours, staff and FAQs filled in. Everything stays editable.', 'service-booking-manager'),
                    'fromScratch'   => __('Add service from scratch', 'service-booking-manager'),
                    'fromScratchSub' => __('Open an empty service and set it up step by step yourself.', 'service-booking-manager'),
                    'close'         => __('Close', 'service-booking-manager'),
                    'templatesUrl'  => admin_url('edit.php?post_type=mpwpb_item&page=mpwpb_service_list&mpwpb_templates=1'),
                ));
                $mpwpb_staff_css = MPWPB_PLUGIN_DIR . '/assets/admin/mpwpb_staff_member.css';
                wp_enqueue_style('mpwpb_staff_member', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb_staff_member.css', [], file_exists($mpwpb_staff_css) ? (string) filemtime($mpwpb_staff_css) : MPWPB_VERSION);
                wp_enqueue_style('mpwpb_analytics_dashboard', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb_analytics_dashboard.css', [], MPWPB_VERSION);
				// Versioned by file mtime, not MPWPB_VERSION: this file changes between
				// releases, and with a static version browsers kept serving a stale copy,
				// so newly added admin behaviour (e.g. the Time Slot Length "Custom"
				// toggle) appeared to work only in some browsers/sessions.
				$mpwpb_admin_js = MPWPB_PLUGIN_DIR . '/assets/admin/mpwpb_admin.js';
				$mpwpb_admin_js_ver = file_exists($mpwpb_admin_js) ? (string) filemtime($mpwpb_admin_js) : MPWPB_VERSION;
				wp_enqueue_script('mpwpb_admin', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb_admin.js', ['jquery'], $mpwpb_admin_js_ver, true);
				// Staff Management page reskin — live off-day/schedule-row sync only;
				// no-ops (returns early) on any other admin screen.
				$mpwpb_staff_js = MPWPB_PLUGIN_DIR . '/assets/admin/mpwpb-staff-management-modern.js';
				wp_enqueue_script('mpwpb_staff_management_modern', MPWPB_PLUGIN_URL . '/assets/admin/mpwpb-staff-management-modern.js', ['jquery', 'mpwpb_admin'], file_exists($mpwpb_staff_js) ? (string) filemtime($mpwpb_staff_js) : MPWPB_VERSION, true);
				wp_localize_script('mpwpb_staff_management_modern', 'mpwpbStaffScheduleI18n', array(
					'usual'    => __('Usual hours', 'service-booking-manager'),
					'breakTxt' => __('break', 'service-booking-manager'),
					'dayOff'   => __('Day off', 'service-booking-manager'),
					'custom'   => __('Set different hours', 'service-booking-manager'),
					'useUsual' => __('Use usual hours', 'service-booking-manager'),
				));
				wp_localize_script('mpwpb_admin', 'mpwpb_admin_ajax', array(
					'ajax_url' => admin_url('admin-ajax.php'),
					'nonce'    => wp_create_nonce('mpwpb_admin_nonce'),
					'loadingTxt'    => __('Loading...','service-booking-manager'),
					'staffValidation' => array(
						'usernameRequired' => __('Username is required.', 'service-booking-manager'),
						'usernameShort'    => __('Username must be at least 3 characters.', 'service-booking-manager'),
						'usernameTaken'    => __('This username is already taken.', 'service-booking-manager'),
						'passwordRequired' => __('Password is required.', 'service-booking-manager'),
						'passwordShort'    => __('Password must be at least 8 characters.', 'service-booking-manager'),
						'emailRequired'    => __('Email is required.', 'service-booking-manager'),
						'emailInvalid'     => __('Please enter a valid email address.', 'service-booking-manager'),
						'emailTaken'       => __('This email is already used by another account.', 'service-booking-manager'),
						'checkFailed'      => __('Could not verify the username/email right now. Please try again.', 'service-booking-manager'),					),
				));
				do_action('add_mpwpb_admin_script');
			}
			/**
			 * Cache-busting version for a bundled asset.
			 *
			 * MPWPB_VERSION only changes on a plugin release, so a fix shipped to
			 * a site between releases kept the same ?ver= and stayed stale behind
			 * browser and (worse) CDN caches -- a pull-CDN such as CDN Enabler /
			 * KeyCDN keys purely on the URL, so it can serve the superseded file
			 * indefinitely. Falling back to the file's mtime makes the URL change
			 * whenever the file actually does.
			 */
			public static function asset_version($relative_path) {
				$file = MPWPB_PLUGIN_DIR . $relative_path;
				return file_exists($file) ? MPWPB_VERSION . '.' . filemtime($file) : MPWPB_VERSION;
			}
			public function frontend_script() {
				if (!MPWPB_Global_Function::is_booking_frontend_context()) {
					return;
				}
				$this->global_enqueue();
				wp_enqueue_script('wc-checkout');
				// custom
				wp_enqueue_style('mpwpb', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb.css', [], self::asset_version('/assets/frontend/mpwpb.css'));
				wp_enqueue_script('mpwpb', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb.js', ['jquery'], self::asset_version('/assets/frontend/mpwpb.js'), true);
				wp_enqueue_style('mpwpb_registration', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb_registration.css', [], self::asset_version('/assets/frontend/mpwpb_registration.css'));
				wp_enqueue_script('mpwpb_registration', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb_registration.js', ['jquery'], self::asset_version('/assets/frontend/mpwpb_registration.js'));
				wp_enqueue_style('mpwpb_coupon', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-coupon.css', [], MPWPB_VERSION);
				// Depends on mpwpb_registration (not just jquery) so the
				// mpwpb_ajax object it localizes is guaranteed to already exist.
				wp_enqueue_script('mpwpb_coupon', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-coupon.js', ['jquery', 'mpwpb_registration'], MPWPB_VERSION, true);
				// Pay in Full / Pay Deposit Now toggle on the checkout pages
				// (WC checkout + native checkout) -- same AJAX-then-refresh
				// pattern as mpwpb_coupon above.
				wp_enqueue_script('mpwpb_payment_choice', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-payment-choice.js', ['jquery', 'mpwpb_registration'], MPWPB_VERSION, true);
				// Single service page redesign (hero/tabs/Overview/FAQ/Details) —
				// pure reskin, loaded after mpwpb_registration so its overrides win.
				wp_enqueue_style('mpwpb_service_page_modern', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-service-page-modern.css', ['mpwpb_registration'], self::asset_version('/assets/frontend/mpwpb-service-page-modern.css'));
				wp_enqueue_script('mpwpb_service_page_modern', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-service-page-modern.js', ['jquery', 'mpwpb_registration'], MPWPB_VERSION, true);
				// Static sidebar + popup booking widget redesign — pure reskin
				// (typography, pill buttons/badges, card radius), loaded after
				// both of the above so its overrides win over either. The font
				// stylesheet has no local file to version, so it's registered
				// with a plain null version (its own URL is already
				// Google-cached/fingerprinted) and no deps, so it fetches in
				// parallel with everything else instead of blocking on them.
				wp_enqueue_style('mpwpb_booking_widget_reskin_fonts', 'https://fonts.googleapis.com/css2?family=Sora:wght@600;700&family=Work+Sans:wght@400;500;600;700&display=swap', [], null);
				wp_enqueue_style('mpwpb_booking_widget_reskin', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-booking-widget-reskin.css', ['mpwpb_registration', 'mpwpb_service_page_modern', 'mpwpb_booking_widget_reskin_fonts'], self::asset_version('/assets/frontend/mpwpb-booking-widget-reskin.css'));
				// Reskin-only behavior (currently just the collapsed coupon
				// box toggle) -- never selection/cart/checkout logic, which
				// stays entirely in mpwpb_registration.js.
				wp_enqueue_script('mpwpb_booking_widget_reskin', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-booking-widget-reskin.js', ['jquery'], self::asset_version('/assets/frontend/mpwpb-booking-widget-reskin.js'), true);
				// Copy for the checkout payment block (decoratePayment() in that file).
				wp_localize_script('mpwpb_booking_widget_reskin', 'mpwpbPay', array(
					'eyebrow' => __('Payment', 'service-booking-manager'),
					'heading' => __('How would you like to pay?', 'service-booking-manager'),
					'totalLabel' => __('Total to pay', 'service-booking-manager'),
					'trustSecure' => __('Secure checkout', 'service-booking-manager'),
					'trustReschedule' => __('Free rescheduling up to 24h', 'service-booking-manager'),
					'placeOrder' => __('Place order', 'service-booking-manager'),
					'tags' => array(
						'cod' => __('Pay at your appointment', 'service-booking-manager'),
						'bacs' => __('Booking confirmed once paid', 'service-booking-manager'),
						'cheque' => __('Pay by cheque', 'service-booking-manager'),
						'paypal' => __('Pay with your PayPal account', 'service-booking-manager'),
						'card' => __('Credit or debit card', 'service-booking-manager'),
					),
				));
				// "Our services" sidebar tree expand/collapse only — selecting a
				// service still goes through mpwpb_registration.js unchanged.
				wp_enqueue_script('mpwpb_service_tree', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-service-tree.js', ['jquery', 'mpwpb_registration'], MPWPB_VERSION, true);
				// Live "N services selected · total" summary this file renders
				// into the sidebar's CTA footer, reading the real relocated
				// service rows' data-price + qty -- same real data the popup's
				// own next_service.php "Total:" already shows, just mirrored
				// onto the sidebar where no such summary existed before.
				wp_localize_script('mpwpb_service_tree', 'mpwpbTreeI18n', array(
					'oneServiceTxt' => esc_html__('1 service selected', 'service-booking-manager'),
					'manyServicesTxt' => esc_html__('%d services selected', 'service-booking-manager'),
					'currencySymbol' => MPWPB_Global_Function::is_wc_payment_mode()
						? get_woocommerce_currency_symbol()
						: MPWPB_Global_Function::native_currency_setting('symbol', '$'),
				));
				// Booking popup's inner picker: relocates the real category/
				// service elements (untouched click handlers/hidden inputs)
				// into a unified checkbox-tree — no new selection logic.
				wp_enqueue_script('mpwpb_booking_tree', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-booking-tree.js', ['jquery', 'mpwpb_registration', 'mpwpb_service_tree'], self::asset_version('/assets/frontend/mpwpb-booking-tree.js'), true);
				// "Tap to add" hint relocateService() adds next to each unselected
				// row's qty-stepper slot, matching the sidebar preview tree's own
				// mpwpb-tree-tap-hint copy (category_selection_static.php) -- that
				// element doesn't exist to read the translated text off of in
				// Inline display mode, where the sidebar is skipped entirely.
				wp_localize_script('mpwpb_booking_tree', 'mpwpbBookingTreeI18n', array(
					'tapToAddTxt' => esc_html__('Tap to add', 'service-booking-manager'),
					'yourSelectionTxt' => esc_html__('Your selection', 'service-booking-manager'),
					'totalLabelTxt' => esc_html__('Total', 'service-booking-manager'),
					'addedTxt' => esc_html__('added', 'service-booking-manager'),
				));
				// Account-area presentation: WooCommerce's stock Orders table
				// reskin plus the scoped Custom Payment dashboard cards/table.
				// Loaded after mpwpb_registration so its overrides win.
				wp_enqueue_style('mpwpb_account_orders_modern', MPWPB_PLUGIN_URL . '/assets/frontend/mpwpb-account-orders-modern.css', ['mpwpb_registration'], MPWPB_VERSION);
				wp_localize_script('mpwpb_registration', 'mpwpb_ajax', array(
					'ajax_url' => admin_url('admin-ajax.php'),
					'nonce'    => wp_create_nonce('mpwpb_nonce'),
					'use_24hour' => MPWPB_Global_Function::get_settings('mpwpb_global_settings', 'time_format_24hour', 'no'),
					// Lets the "Proceed to Checkout" handler decide whether the
					// mpwpb_add_to_cart response is a URL to navigate to (WooCommerce)
					// or a signal to load the native billing form inside the same
					// popup instead of leaving it (Custom Payment, WooCommerce off).
					'is_custom_payment_mode' => MPWPB_Global_Function::is_custom_payment_mode(),
					'is_wc_payment_mode' => MPWPB_Global_Function::is_wc_payment_mode(),
					// True only when a real payment method is set up (WooCommerce with
					// an enabled gateway, or a configured native/custom method). When
					// false the "Proceed to Checkout" step is blocked front-end-side
					// with a clear message (the server enforces the same in
					// MPWPB_Woocommerce::mpwpb_add_to_cart()).
					'has_payment_method' => MPWPB_Global_Function::has_functional_payment_method(),
					'is_booking_admin' => current_user_can('manage_options'),
					// Customers never see the technical/admin wording -- only this
					// short, friendly line. Admins get the actionable message plus a
					// button straight to the Payment Method settings section (URL only
					// exposed to users who can actually manage it).
					'no_payment_customer' => esc_html__('Online booking is temporarily unavailable. Please contact us and we\'ll be glad to complete your booking.', 'service-booking-manager'),
					'no_payment_admin' => esc_html__('No payment method is configured. Activate WooCommerce (with a payment gateway) or set up a native payment method to accept bookings.', 'service-booking-manager'),
					'payment_settings_url' => current_user_can('manage_options') ? esc_url(admin_url('edit.php?post_type=mpwpb_item&page=mpwpb_settings_page#mpwpb_payment_method_settings')) : '',
					'payment_settings_label' => esc_html__('Go to Payment Settings', 'service-booking-manager'),
					'booking_error' => esc_html__('The booking could not be completed. Please review your selection and try again.', 'service-booking-manager'),
				));
				do_action('add_mpwpb_frontend_script');
			}
		}
		new MPWPB_Dependencies();
	}
	
