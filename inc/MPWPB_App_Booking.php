<?php
/**
 * Service discovery, availability, server-authoritative quoting, and customer booking lifecycle REST APIs.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Booking' ) ) {
	class MPWPB_App_Booking {
		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		}

		public function register_routes(): void {
			$ns = MPWPB_App_Config::REST_NAMESPACE;
			register_rest_route(
				$ns,
				'/services',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_services' ),
					'permission_callback' => '__return_true',
				)
			);
			register_rest_route(
				$ns,
				'/services/(?P<id>\d+)',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_service' ),
					'permission_callback' => '__return_true',
				)
			);
			register_rest_route(
				$ns,
				'/services/(?P<id>\d+)/dates',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_dates' ),
					'permission_callback' => '__return_true',
				)
			);
			register_rest_route(
				$ns,
				'/services/(?P<id>\d+)/slots',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_slots' ),
					'permission_callback' => '__return_true',
				)
			);
			register_rest_route(
				$ns,
				'/services/(?P<id>\d+)/staff',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_staff' ),
					'permission_callback' => '__return_true',
				)
			);
			register_rest_route(
				$ns,
				'/quote',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'quote' ),
					'permission_callback' => '__return_true',
				)
			);
			register_rest_route(
				$ns,
				'/bookings',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_bookings' ),
					'permission_callback' => array( 'MPWPB_App_Auth', 'require_user' ),
				)
			);
			register_rest_route(
				$ns,
				'/bookings/(?P<id>\d+)',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_booking' ),
					'permission_callback' => array( 'MPWPB_App_Auth', 'require_user' ),
				)
			);
			register_rest_route(
				$ns,
				'/bookings/(?P<id>\d+)/cancel-request',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_request' ),
					'permission_callback' => array( 'MPWPB_App_Auth', 'require_user' ),
				)
			);
			register_rest_route(
				$ns,
				'/bookings/(?P<id>\d+)/reschedule',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reschedule' ),
					'permission_callback' => array( 'MPWPB_App_Auth', 'require_user' ),
				)
			);
			register_rest_route(
				$ns,
				'/bookings/(?P<id>\d+)/pay-balance',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'pay_balance' ),
					'permission_callback' => array( 'MPWPB_App_Auth', 'require_user' ),
				)
			);
		}

		private static function published_service( int $service_id ) {
			$post = get_post( $service_id );
			if ( ! $post || $post->post_type !== MPWPB_Function::get_cpt() || 'publish' !== $post->post_status || post_password_required( $post ) ) {
				return null;
			}
			return $post;
		}

		private static function image_url( $attachment_id, string $size = 'medium_large' ): string {
			$id = absint( $attachment_id );
			if ( ! $id ) {
				return '';
			}
			$url = wp_get_attachment_image_url( $id, $size );
			return $url ? esc_url_raw( $url, array( 'https', 'http' ) ) : '';
		}

		public function list_services( WP_REST_Request $request ): WP_REST_Response {
			$page     = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
			$per_page = min( 50, max( 1, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
			$search   = sanitize_text_field( (string) $request->get_param( 'search' ) );
			$cat_slug = sanitize_title( (string) $request->get_param( 'category' ) );

			$args = array(
				'post_type'      => MPWPB_Function::get_cpt(),
				'post_status'    => 'publish',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'menu_order date',
				'order'          => 'DESC',
			);
			if ( '' !== $search ) {
				$args['s'] = $search;
			}
			if ( '' !== $cat_slug ) {
				$args['tax_query'] = array(
					array(
						'taxonomy' => 'mpwpb_category',
						'field'    => 'slug',
						'terms'    => $cat_slug,
					),
				);
			}
			$query = new WP_Query( $args );
			$items = array();
			foreach ( $query->posts as $post ) {
				if ( post_password_required( $post ) ) {
					continue;
				}
				$items[] = self::summarize_service( $post );
			}

			$terms      = get_terms( array( 'taxonomy' => 'mpwpb_category', 'hide_empty' => true ) );
			$categories = array();
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$categories[] = array(
						'id'    => (int) $term->term_id,
						'name'  => MPWPB_App_Config::plain_text( $term->name ),
						'slug'  => $term->slug,
						'count' => (int) $term->count,
					);
				}
			}

			return new WP_REST_Response(
				array(
					'services'   => $items,
					'categories' => $categories,
					'pagination' => array(
						'page'        => $page,
						'per_page'    => $per_page,
						'total'       => (int) $query->found_posts,
						'total_pages' => (int) $query->max_num_pages,
					),
				)
			);
		}

		private static function summarize_service( WP_Post $post ): array {
			$post_id      = (int) $post->ID;
			$raw_services = (array) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_service', array() );
			$prices       = array();
			foreach ( $raw_services as $svc ) {
				if ( isset( $svc['price'] ) && '' !== $svc['price'] ) {
					$prices[] = (float) $svc['price'];
				}
			}
			$thumb_id = get_post_thumbnail_id( $post_id );
			$terms    = wp_get_post_terms( $post_id, 'mpwpb_category' );
			$tax_cats = array();
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$tax_cats[] = array( 'id' => (int) $term->term_id, 'name' => MPWPB_App_Config::plain_text( $term->name ), 'slug' => $term->slug );
				}
			}
			$slot_length = MPWPB_Function::get_slot_length( $post_id );
			return array(
				'id'                 => $post_id,
				'title'              => MPWPB_App_Config::plain_text( get_the_title( $post ) ),
				'slug'               => $post->post_name,
				'excerpt'            => MPWPB_App_Config::plain_text( $post->post_excerpt ?: wp_trim_words( $post->post_content, 24 ) ),
				'image_url'          => self::image_url( $thumb_id, 'large' ),
				'min_price'          => ! empty( $prices ) ? min( $prices ) : 0.0,
				'service_count'      => count( $raw_services ),
				'slot_minutes'       => $slot_length,
				'slot_duration_text' => MPWPB_Function::format_slot_duration( $slot_length ),
				'tax_categories'     => $tax_cats,
				'recurring_enabled'  => 'yes' === MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_enable_recurring', 'no' ),
				'staff_enabled'      => 'on' === get_post_meta( $post_id, 'mpwpb_staff_member_add', true ),
				'happy_hours_badge'  => class_exists( 'MPWPB_Happy_Hours_Helper' ) ? MPWPB_Happy_Hours_Helper::get_badge_label( $post_id ) : '',
			);
		}

		public function get_service( WP_REST_Request $request ) {
			$post_id = absint( $request->get_param( 'id' ) );
			$post    = self::published_service( $post_id );
			if ( ! $post ) {
				return MPWPB_App_Auth::error( 'mpwpb_service_not_found', __( 'Service not found.', 'service-booking-manager' ), 404 );
			}

			$raw_cats  = (array) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_category_service', array() );
			$raw_subs  = (array) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_sub_category_service', array() );
			$raw_svcs  = (array) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_service', array() );
			$raw_extra = (array) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_extra_service', array() );
			$raw_faqs  = (array) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_faq', array() );

			$categories = array();
			foreach ( $raw_cats as $cat_idx => $cat ) {
				if ( empty( $cat['name'] ) ) {
					continue;
				}
				$categories[] = array(
					'id'        => $cat_idx + 1,
					'raw_index' => (int) $cat_idx,
					'name'      => MPWPB_App_Config::plain_text( $cat['name'] ),
					'image_url' => self::image_url( $cat['image'] ?? 0 ),
				);
			}

			$sub_categories = array();
			foreach ( $raw_subs as $sub_idx => $sub ) {
				if ( empty( $sub['name'] ) ) {
					continue;
				}
				$sub_categories[] = array(
					'id'          => $sub_idx + 1,
					'raw_index'   => (int) $sub_idx,
					'category_id' => isset( $sub['cat_id'] ) && '' !== (string) $sub['cat_id'] ? ( (int) $sub['cat_id'] + 1 ) : 0,
					'name'        => MPWPB_App_Config::plain_text( $sub['name'] ),
					'image_url'   => self::image_url( $sub['image'] ?? 0 ),
				);
			}

			$services = array();
			foreach ( $raw_svcs as $svc_idx => $svc ) {
				if ( empty( $svc['name'] ) ) {
					continue;
				}
				$duration = (string) ( $svc['duration'] ?? '' );
				$services[] = array(
					'id'              => $svc_idx + 1,
					'category_id'     => isset( $svc['parent_cat'] ) && '' !== (string) $svc['parent_cat'] ? ( (int) $svc['parent_cat'] + 1 ) : 0,
					'sub_category_id' => isset( $svc['sub_cat'] ) && '' !== (string) $svc['sub_cat'] ? ( (int) $svc['sub_cat'] + 1 ) : 0,
					'name'            => MPWPB_App_Config::plain_text( $svc['name'] ),
					'price'           => (float) ( $svc['price'] ?? 0 ),
					'duration'        => MPWPB_Function::format_duration_text( $duration ),
					'details'         => MPWPB_App_Config::plain_text( $svc['details'] ?? '' ),
					'image_url'       => self::image_url( $svc['image'] ?? 0 ),
				);
			}

			$extra_services = array();
			if ( 'on' === MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_extra_service_active', 'off' ) ) {
				foreach ( $raw_extra as $ex ) {
					if ( empty( $ex['name'] ) ) {
						continue;
					}
					$extra_services[] = array(
						'name'      => MPWPB_App_Config::plain_text( $ex['name'] ),
						'price'     => (float) ( $ex['price'] ?? 0 ),
						'max_qty'   => max( 1, absint( $ex['qty'] ?? 1 ) ),
						'details'   => MPWPB_App_Config::plain_text( $ex['details'] ?? '' ),
						'image_url' => self::image_url( $ex['image'] ?? 0 ),
					);
				}
			}

			$faqs = array();
			foreach ( $raw_faqs as $faq ) {
				if ( empty( $faq['title'] ) ) {
					continue;
				}
				$faqs[] = array(
					'question' => MPWPB_App_Config::plain_text( $faq['title'] ),
					'answer'   => MPWPB_App_Config::plain_text( $faq['des'] ?? '' ),
				);
			}

			$overview = MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_service_overview_content', '' );
			$summary  = self::summarize_service( $post );

			return new WP_REST_Response(
				array_merge(
					$summary,
					array(
						'description'             => MPWPB_App_Config::plain_text( $overview ?: $post->post_content ),
						'labels'                  => array(
							'category'     => MPWPB_App_Config::plain_text( MPWPB_Function::get_category_text( $post_id ) ),
							'sub_category' => MPWPB_App_Config::plain_text( MPWPB_Function::get_sub_category_text( $post_id ) ),
							'service'      => MPWPB_App_Config::plain_text( MPWPB_Function::get_service_text( $post_id ) ),
						),
						'multiple_service_select' => 'on' === MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_multiple_service_select', 'off' ),
						'max_service_qty'         => 'on' === MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_multiple_service_select', 'off' ) ? 10 : 1,
						'categories'              => $categories,
						'sub_categories'          => $sub_categories,
						'services'                => $services,
						'extra_services'          => $extra_services,
						'recurring'               => array(
							'enabled'          => 'yes' === MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_enable_recurring', 'no' ),
							'discount_percent' => (float) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_recurring_discount', 0 ),
							'max_count'        => max( 2, absint( MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_max_recurring_count', 26 ) ) ),
						),
						'happy_hours'             => class_exists( 'MPWPB_Happy_Hours_Helper' ) && MPWPB_Happy_Hours_Helper::is_enabled_for_service( $post_id )
							? array_merge( MPWPB_Happy_Hours_Helper::get_rule( $post_id ), array( 'badge' => MPWPB_Happy_Hours_Helper::get_badge_label( $post_id ) ) )
							: null,
						'tax_enabled'             => class_exists( 'MPWPB_Tax_Helper' ) && MPWPB_Tax_Helper::is_enabled_for_service( $post_id ),
						'partial_payment_enabled' => class_exists( 'MPWPB_Partial_Payment' ) && MPWPB_Partial_Payment::is_enabled(),
						'faqs'                    => $faqs,
					)
				)
			);
		}

		public function get_dates( WP_REST_Request $request ) {
			$post_id = absint( $request->get_param( 'id' ) );
			if ( ! self::published_service( $post_id ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_service_not_found', __( 'Service not found.', 'service-booking-manager' ), 404 );
			}
			$dates = array_values( array_filter( (array) MPWPB_Function::get_date( $post_id ) ) );
			return new WP_REST_Response( array( 'service_id' => $post_id, 'dates' => $dates ) );
		}

		public function get_slots( WP_REST_Request $request ) {
			$post_id = absint( $request->get_param( 'id' ) );
			if ( ! self::published_service( $post_id ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_service_not_found', __( 'Service not found.', 'service-booking-manager' ), 404 );
			}
			$date = sanitize_text_field( (string) $request->get_param( 'date' ) );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_date', __( 'Provide date in YYYY-MM-DD format.', 'service-booking-manager' ) );
			}
			$open_dates = (array) MPWPB_Function::get_date( $post_id );
			if ( ! in_array( $date, $open_dates, true ) ) {
				return new WP_REST_Response( array( 'service_id' => $post_id, 'date' => $date, 'slots' => array() ) );
			}

			$slot_minutes = MPWPB_Function::get_slot_length( $post_id );
			$raw_slots    = (array) MPWPB_Function::get_time_slot( $post_id, $date );
			$hh_enabled   = class_exists( 'MPWPB_Happy_Hours_Helper' ) && MPWPB_Happy_Hours_Helper::is_enabled_for_service( $post_id );
			$hh_rule      = $hh_enabled ? MPWPB_Happy_Hours_Helper::get_rule( $post_id ) : null;
			$hh_badge     = $hh_enabled ? MPWPB_Happy_Hours_Helper::get_badge_label( $post_id ) : '';

			$slots = array();
			foreach ( $raw_slots as $slot_dt ) {
				$available = (int) MPWPB_Function::get_total_available( $post_id, $slot_dt );
				$is_hh     = $hh_enabled && $hh_rule && MPWPB_Happy_Hours_Helper::time_in_window( $slot_dt, $hh_rule );
				$slots[]   = array(
					'datetime'          => $slot_dt,
					'time_label'        => MPWPB_Function::format_slot_time_range( $slot_dt, $slot_minutes ),
					'available'         => $available,
					'is_available'      => $available > 0,
					'happy_hours'       => $is_hh,
					'happy_hours_badge' => $is_hh ? $hh_badge : '',
				);
			}
			return new WP_REST_Response( array( 'service_id' => $post_id, 'date' => $date, 'slots' => $slots ) );
		}

		public function get_staff( WP_REST_Request $request ) {
			$post_id = absint( $request->get_param( 'id' ) );
			if ( ! self::published_service( $post_id ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_service_not_found', __( 'Service not found.', 'service-booking-manager' ), 404 );
			}
			if ( 'on' !== get_post_meta( $post_id, 'mpwpb_staff_member_add', true ) ) {
				return new WP_REST_Response( array( 'enabled' => false, 'staff' => array() ) );
			}
			$dates_raw = (string) $request->get_param( 'dates' );
			$datetimes = MPWPB_Staff_Booking::parse_datetimes( $dates_raw );
			if ( empty( $datetimes ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_date', __( 'Select at least one appointment time first.', 'service-booking-manager' ) );
			}
			$selected = get_post_meta( $post_id, 'mpwpb_selected_staff_ids', true );
			$ids      = array();
			if ( is_array( $selected ) ) {
				array_walk_recursive(
					$selected,
					static function ( $val ) use ( &$ids ) {
						$ids[] = absint( $val );
					}
				);
			}
			$ids   = array_values( array_unique( array_filter( $ids ) ) );
			$staff = array();
			foreach ( $ids as $staff_id ) {
				$user = get_userdata( $staff_id );
				if ( ! $user || ! in_array( 'mpwpb_staff', (array) $user->roles, true ) ) {
					continue;
				}
				if ( ! MPWPB_Staff_Booking::is_staff_free( $staff_id, $datetimes ) ) {
					continue;
				}
				$avatar_id = get_user_meta( $staff_id, 'mpwpb_staff_image', true );
				$staff[]   = array(
					'id'         => (int) $user->ID,
					'name'       => MPWPB_App_Config::plain_text( $user->display_name ),
					'title'      => MPWPB_App_Config::plain_text( (string) get_user_meta( $staff_id, 'mpwpb_staff_designation', true ) ),
					'avatar_url' => $avatar_id ? self::image_url( $avatar_id, 'thumbnail' ) : esc_url_raw( (string) get_avatar_url( $user->ID ), array( 'https', 'http' ) ),
				);
			}
			return new WP_REST_Response( array( 'enabled' => true, 'staff' => $staff ) );
		}

		/**
		 * Validate a JSON booking payload and build the normalized server-authoritative booking item.
		 *
		 * @return array|WP_Error
		 */
		public static function validate_and_build_item( array $input, string $billing_email = '', int $user_id = 0 ) {
			$post_id = MPWPB_Woocommerce::resolve_service_id( $input['service_id'] ?? 0 );
			if ( ! $post_id || ! self::published_service( $post_id ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_service', __( 'This booking service is not available.', 'service-booking-manager' ) );
			}

			$raw_services = is_array( $input['services'] ?? null ) ? $input['services'] : array();
			$service_ids  = array();
			$service_qty  = array();
			foreach ( $raw_services as $entry ) {
				if ( is_array( $entry ) ) {
					$sid = absint( $entry['service_id'] ?? ( $entry['id'] ?? 0 ) );
					$qty = absint( $entry['qty'] ?? 1 );
				} else {
					$sid = absint( $entry );
					$qty = 1;
				}
				if ( $sid > 0 ) {
					$service_ids[]      = (string) $sid;
					$service_qty[ $sid ] = (string) max( 1, $qty );
				}
			}

			$raw_extras  = is_array( $input['extra_services'] ?? null ) ? $input['extra_services'] : array();
			$extra_types = array();
			$extra_qty   = array();
			foreach ( $raw_extras as $extra ) {
				if ( is_array( $extra ) && ! empty( $extra['name'] ) && absint( $extra['qty'] ?? 0 ) > 0 ) {
					$extra_types[] = sanitize_text_field( (string) $extra['name'] );
					$extra_qty[]   = (string) absint( $extra['qty'] );
				}
			}

			$dates_in = $input['dates'] ?? array();
			if ( is_string( $dates_in ) ) {
				$dates_in = explode( ',', $dates_in );
			}
			$dates_clean = is_array( $dates_in ) ? array_values( array_filter( array_map( static function ( $d ) {
				return sanitize_text_field( trim( (string) $d ) );
			}, $dates_in ) ) ) : array();

			$is_recurring    = ! empty( $input['is_recurring'] ) || count( $dates_clean ) > 1;
			$recurring_count = $is_recurring ? max( count( $dates_clean ), absint( $input['recurring_count'] ?? count( $dates_clean ) ) ) : 1;
			$payment_choice  = isset( $input['payment_choice'] ) && 'partial' === $input['payment_choice'] && class_exists( 'MPWPB_Partial_Payment' ) && MPWPB_Partial_Payment::is_enabled() ? 'partial' : 'full';

			$payload = array(
				'mpwpb_service'            => $service_ids,
				'mpwpb_service_qty'        => $service_qty,
				'mpwpb_category'           => absint( $input['category_id'] ?? 0 ),
				'mpwpb_sub_category'       => absint( $input['sub_category_id'] ?? 0 ),
				'mpwpb_date'               => implode( ',', $dates_clean ),
				'is_recurring_on'          => $is_recurring ? 'on' : 'off',
				'recurringCount'           => $recurring_count,
				'mpwpb_extra_service_type' => $extra_types,
				'mpwpb_extra_service_qty'  => $extra_qty,
				'mpwpb_staff_member'       => absint( $input['staff_id'] ?? 0 ),
			);

			$valid = MPWPB_Woocommerce::validate_booking_payload( $post_id, $payload );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}

			$date_string = $payload['mpwpb_date'];
			$all_service = array();
			foreach ( $service_ids as $key => $sid ) {
				$all_service[ $key ] = array(
					'service_id' => $sid,
					'name'       => MPWPB_Function::get_service_name( $post_id, $sid ),
					'price'      => MPWPB_Function::get_price( $post_id, $sid, $date_string ),
					'qty'        => isset( $service_qty[ (int) $sid ] ) ? max( 1, absint( $service_qty[ (int) $sid ] ) ) : 1,
				);
			}
			$ex_group    = array_fill( 0, count( $extra_types ), '' );
			$total_price = (float) MPWPB_Woocommerce::get_cart_total_price( $post_id, $all_service, $extra_types, $extra_qty, $ex_group );
			$pre_recurring = $total_price;
			if ( $is_recurring ) {
				$discount_pct = 'yes' === MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_enable_recurring', 'no' )
					? (float) MPWPB_Global_Function::get_post_info( $post_id, 'mpwpb_recurring_discount', 0 )
					: 0.0;
				$total_price = (float) MPWPB_Woocommerce::calculate_discounted_total( $total_price, $recurring_count, $discount_pct );
			}

			$staff_id   = absint( $payload['mpwpb_staff_member'] );
			$staff_user = $staff_id ? get_userdata( $staff_id ) : false;

			$item = array(
				'mpwpb_id'                 => $post_id,
				'mpwpb_category'           => MPWPB_Function::get_category_name( $post_id, $payload['mpwpb_category'] ),
				'mpwpb_sub_category'       => MPWPB_Function::get_sub_category_name( $post_id, $payload['mpwpb_sub_category'] ),
				'mpwpb_service'            => $all_service,
				'mpwpb_date'               => $date_string,
				'mpwpb_slot_length'        => MPWPB_Function::get_slot_length( $post_id ),
				'mpwpb_extra_service_info' => MPWPB_Woocommerce::cart_extra_service_info( $post_id, $date_string, $extra_types, $extra_qty ),
				'mpwpb_staff_member_id'    => $staff_id ?: '',
				'mpwpb_staff_name'         => $staff_user ? $staff_user->display_name : '',
				'mpwpb_tp'                 => $total_price,
				'line_total'               => $total_price,
				'line_subtotal'            => $total_price,
				'mpwpb_payment_choice'     => $payment_choice,
				'_app_base_per_occurrence' => $pre_recurring,
			);

			$coupon_code     = sanitize_text_field( (string) ( $input['coupon_code'] ?? '' ) );
			$discount_amount = 0.0;
			$coupon_message  = '';
			if ( '' !== $coupon_code && class_exists( 'MPWPB_Coupon_Validator' ) ) {
				$context    = MPWPB_Coupon_Validator::build_context( $item, $billing_email, $user_id );
				$validation = MPWPB_Coupon_Validator::validate( $coupon_code, $context );
				if ( empty( $validation['valid'] ) ) {
					return MPWPB_App_Auth::error( 'mpwpb_invalid_coupon', (string) ( $validation['message'] ?? __( 'This coupon cannot be applied.', 'service-booking-manager' ) ) );
				}
				$discount_amount              = (float) MPWPB_Coupon_Validator::calculate_discount( $validation['coupon_id'], $context );
				$item['mpwpb_coupon_code']    = $coupon_code;
				$item['mpwpb_discount_amount'] = $discount_amount;
				$coupon_message               = (string) ( $validation['message'] ?? __( 'Coupon applied.', 'service-booking-manager' ) );
			}

			$net_subtotal = max( 0.0, $total_price - $discount_amount );
			$country      = sanitize_text_field( (string) ( $input['billing']['country'] ?? '' ) );
			$state        = sanitize_text_field( (string) ( $input['billing']['state'] ?? '' ) );
			$postcode     = sanitize_text_field( (string) ( $input['billing']['postcode'] ?? '' ) );
			$tax_amount   = class_exists( 'MPWPB_Tax_Helper' ) ? (float) MPWPB_Tax_Helper::calculate( $post_id, $net_subtotal, $country, $state, $postcode ) : 0.0;
			$grand_total  = round( $net_subtotal + $tax_amount, 2 );
			$split        = class_exists( 'MPWPB_Partial_Payment' ) ? MPWPB_Partial_Payment::split_total( $grand_total, $payment_choice ) : array( 'deposit' => $grand_total, 'due' => 0.0 );

			return array(
				'item'    => $item,
				'summary' => array(
					'service_id'       => $post_id,
					'service_title'    => MPWPB_App_Config::plain_text( get_the_title( $post_id ) ),
					'occurrences'      => count( $dates_clean ),
					'gross_total'      => round( $total_price, 2 ),
					'coupon_code'      => $coupon_code,
					'coupon_message'   => $coupon_message,
					'discount_amount'  => round( $discount_amount, 2 ),
					'tax_amount'       => round( $tax_amount, 2 ),
					'grand_total'      => $grand_total,
					'payment_choice'   => $payment_choice,
					'amount_due_now'   => round( (float) $split['deposit'], 2 ),
					'balance_due'      => round( (float) $split['due'], 2 ),
					'currency'         => MPWPB_App_Config::currency(),
				),
			);
		}

		public function quote( WP_REST_Request $request ) {
			$input = $request->get_json_params();
			if ( ! is_array( $input ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_request', __( 'Send valid JSON quote parameters.', 'service-booking-manager' ) );
			}
			$email  = sanitize_email( (string) ( $input['billing']['email'] ?? '' ) );
			$result = self::validate_and_build_item( $input, $email, get_current_user_id() );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return new WP_REST_Response( $result['summary'] );
		}

		public static function format_booking_record( int $booking_id, bool $with_history = false ): array {
			$service_id   = absint( get_post_meta( $booking_id, 'mpwpb_id', true ) );
			$order_id     = absint( get_post_meta( $booking_id, 'mpwpb_order_id', true ) );
			$date_str     = (string) get_post_meta( $booking_id, 'mpwpb_date', true );
			$slot_minutes = MPWPB_Function::get_booking_slot_length( $booking_id, $service_id );
			$status       = (string) get_post_meta( $booking_id, 'mpwpb_order_status', true );
			$real_status  = (string) get_post_meta( $booking_id, 'mpwpb_real_order_status', true ) ?: $status;
			$cancel_stat  = class_exists( 'MPWPB_Cancellation' ) ? MPWPB_Cancellation::get_status( $booking_id ) : '';
			$paid         = class_exists( 'MPWPB_Partial_Payment' ) ? (float) MPWPB_Partial_Payment::get_amount_paid( $booking_id ) : (float) get_post_meta( $booking_id, 'mpwpb_tp', true );
			$due          = class_exists( 'MPWPB_Partial_Payment' ) ? (float) MPWPB_Partial_Payment::get_amount_due( $booking_id ) : 0.0;

			$can_cancel = 'cancelled' !== $status && MPWPB_Cancellation::STATUS_PENDING !== $cancel_stat && MPWPB_Booking_History::is_within_lead_time( $date_str, 'cancel' );
			$can_resched = 'cancelled' !== $status && MPWPB_Cancellation::STATUS_PENDING !== $cancel_stat && MPWPB_Booking_History::is_within_lead_time( $date_str, 'reschedule' );
			$can_pay_bal = $due > 0 && ! in_array( $real_status, MPWPB_Partial_Payment::TERMINAL_NON_PAYABLE_STATUSES, true );

			$pdf_url = '';
			if ( $order_id && class_exists( 'MPWPB_Pro_Pdf' ) && is_callable( array( 'MPWPB_Pro_Pdf', 'get_pdf_url' ) ) ) {
				$pdf_url = MPWPB_Pro_Pdf::get_pdf_url( array( 'order_id' => $order_id ) );
			}

			$staff_id   = absint( get_post_meta( $booking_id, 'mpwpb_staff_term_id', true ) );
			$staff_user = $staff_id ? get_userdata( $staff_id ) : false;

			$record = array(
				'id'                  => $booking_id,
				'order_id'            => $order_id,
				'service_id'          => $service_id,
				'service_title'       => $service_id ? MPWPB_App_Config::plain_text( get_the_title( $service_id ) ) : __( 'Service', 'service-booking-manager' ),
				'service_image_url'   => $service_id ? self::image_url( get_post_thumbnail_id( $service_id ), 'medium' ) : '',
				'date'                => $date_str,
				'date_label'          => $date_str ? MPWPB_Global_Function::date_format( $date_str ) : '',
				'time_label'          => $date_str ? MPWPB_Function::format_slot_time_range( $date_str, $slot_minutes ) : '',
				'slot_minutes'        => $slot_minutes,
				'category'            => (string) get_post_meta( $booking_id, 'mpwpb_category', true ),
				'sub_category'        => (string) get_post_meta( $booking_id, 'mpwpb_sub_category', true ),
				'services'            => (array) get_post_meta( $booking_id, 'mpwpb_service', true ),
				'extra_services'      => (array) get_post_meta( $booking_id, 'mpwpb_extra_service_info', true ),
				'staff_id'            => $staff_id,
				'staff_name'          => $staff_user ? MPWPB_App_Config::plain_text( $staff_user->display_name ) : '',
				'order_status'        => $status,
				'real_order_status'   => $real_status,
				'service_status'      => (string) get_post_meta( $booking_id, 'mpwpb_service_status', true ) ?: 'pending',
				'cancellation_status' => $cancel_stat,
				'total'               => (float) get_post_meta( $booking_id, 'mpwpb_tp', true ),
				'amount_paid'         => $paid,
				'amount_due'          => $due,
				'payment_method'      => (string) get_post_meta( $booking_id, 'mpwpb_payment_method', true ),
				'pin'                 => (string) get_post_meta( $booking_id, 'mpwpb_pin', true ),
				'can_cancel'          => $can_cancel,
				'can_reschedule'      => $can_resched,
				'can_pay_balance'     => $can_pay_bal,
				'pdf_url'             => $pdf_url,
				'currency'            => MPWPB_App_Config::currency(),
			);

			if ( $with_history ) {
				$history_rows = array();
				foreach ( MPWPB_Booking_History::get_for_booking( $booking_id ) as $row ) {
					$history_rows[] = array(
						'action'   => $row->action_type,
						'old_date' => $row->old_date,
						'new_date' => $row->new_date,
						'note'     => MPWPB_App_Config::plain_text( $row->note ),
						'at'       => $row->date_created,
					);
				}
				$record['history'] = $history_rows;
			}
			return $record;
		}

		public function list_bookings( WP_REST_Request $request ): WP_REST_Response {
			$user_id  = get_current_user_id();
			$page     = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
			$per_page = min( 50, max( 1, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
			$filter   = sanitize_key( (string) $request->get_param( 'filter' ) );

			$meta_query = array(
				array(
					'key'     => 'mpwpb_user_id',
					'value'   => $user_id,
					'compare' => '=',
				),
			);
			if ( 'upcoming' === $filter ) {
				$meta_query[] = array(
					'key'     => 'mpwpb_date',
					'value'   => current_time( 'Y-m-d H:i' ),
					'compare' => '>=',
				);
				$meta_query[] = array(
					'key'     => 'mpwpb_order_status',
					'value'   => 'cancelled',
					'compare' => '!=',
				);
			}

			$query = new WP_Query(
				array(
					'post_type'      => 'mpwpb_booking',
					'post_status'    => 'publish',
					'posts_per_page' => $per_page,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'meta_query'     => $meta_query,
				)
			);
			$bookings = array();
			foreach ( $query->posts as $post ) {
				$bookings[] = self::format_booking_record( (int) $post->ID, false );
			}
			return new WP_REST_Response(
				array(
					'bookings'   => $bookings,
					'pagination' => array(
						'page'        => $page,
						'per_page'    => $per_page,
						'total'       => (int) $query->found_posts,
						'total_pages' => (int) $query->max_num_pages,
					),
				)
			);
		}

		private static function owned_booking( int $booking_id ) {
			if ( ! $booking_id || get_post_type( $booking_id ) !== 'mpwpb_booking' ) {
				return MPWPB_App_Auth::error( 'mpwpb_booking_not_found', __( 'Booking not found.', 'service-booking-manager' ), 404 );
			}
			if ( (int) get_post_meta( $booking_id, 'mpwpb_user_id', true ) !== get_current_user_id() ) {
				return MPWPB_App_Auth::error( 'mpwpb_booking_forbidden', __( 'You do not have access to this booking.', 'service-booking-manager' ), 403 );
			}
			return get_post( $booking_id );
		}

		public function get_booking( WP_REST_Request $request ) {
			$booking_id = absint( $request->get_param( 'id' ) );
			$post       = self::owned_booking( $booking_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			return new WP_REST_Response( self::format_booking_record( $booking_id, true ) );
		}

		public function cancel_request( WP_REST_Request $request ) {
			$booking_id = absint( $request->get_param( 'id' ) );
			$post       = self::owned_booking( $booking_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$reason = MPWPB_App_Auth::string_param( $request, 'reason', 1000 );
			$result = MPWPB_Cancellation::request( $booking_id, get_current_user_id(), $reason );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return new WP_REST_Response(
				array(
					'requested' => true,
					'booking'   => self::format_booking_record( $booking_id, true ),
				)
			);
		}

		public function reschedule( WP_REST_Request $request ) {
			$booking_id = absint( $request->get_param( 'id' ) );
			$post       = self::owned_booking( $booking_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$new_datetime = sanitize_text_field( MPWPB_App_Auth::string_param( $request, 'new_datetime', 40 ) );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $new_datetime ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_invalid_date', __( 'Select a valid appointment date and time (YYYY-MM-DD HH:MM).', 'service-booking-manager' ) );
			}
			$service_id = absint( get_post_meta( $booking_id, 'mpwpb_id', true ) );
			$date_only  = substr( $new_datetime, 0, 10 );
			$slots      = (array) MPWPB_Function::get_time_slot( $service_id, $date_only );
			if ( ! in_array( $new_datetime, $slots, true ) || MPWPB_Function::get_total_available( $service_id, $new_datetime ) < 1 ) {
				return MPWPB_App_Auth::error( 'mpwpb_unavailable_slot', __( 'That time slot is no longer available.', 'service-booking-manager' ), 409 );
			}
			$staff_id = absint( get_post_meta( $booking_id, 'mpwpb_staff_term_id', true ) );
			if ( $staff_id && ! MPWPB_Staff_Booking::is_staff_free( $staff_id, array( $new_datetime ) ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_unavailable_staff', __( 'Your assigned staff member is unavailable at that time.', 'service-booking-manager' ), 409 );
			}
			$result = MPWPB_Booking_History::reschedule( $booking_id, $new_datetime, __( 'Rescheduled via mobile app', 'service-booking-manager' ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return new WP_REST_Response(
				array(
					'rescheduled' => true,
					'booking'     => self::format_booking_record( $booking_id, true ),
				)
			);
		}

		public function pay_balance( WP_REST_Request $request ) {
			$booking_id = absint( $request->get_param( 'id' ) );
			$post       = self::owned_booking( $booking_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			if ( ! class_exists( 'MPWPB_Partial_Payment' ) ) {
				return MPWPB_App_Auth::error( 'mpwpb_balance_unavailable', __( 'Partial payments are not available.', 'service-booking-manager' ), 409 );
			}
			$url = MPWPB_Partial_Payment::create_balance_order( $booking_id );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			return new WP_REST_Response( array( 'checkout_url' => esc_url_raw( $url ) ) );
		}
	}
	new MPWPB_App_Booking();
}
