<?php
/**
 * Integration & security verification for Service Booking Manager Free + PRO Mobile App APIs.
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/service-booking-manager/tests/mobile-app-api.php
 */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

if ( ! class_exists( 'MPWPB_App_Config' ) ) {
	throw new RuntimeException( 'Activate service-booking-manager first.' );
}

$checks        = 0;
$created_posts = array();
$created_users = array();
$saved_options = array(
	MPWPB_App_Settings::OPTION          => get_option( MPWPB_App_Settings::OPTION, null ),
	MPWPB_App_Builder_Connection::OPTION => get_option( MPWPB_App_Builder_Connection::OPTION, null ),
	'mpwpb_payment_method_settings'     => get_option( 'mpwpb_payment_method_settings', null ),
	'mpwpb_app_builder_release'         => get_option( 'mpwpb_app_builder_release', null ),
	'mpwpb_staff_app_builder_release'   => get_option( 'mpwpb_staff_app_builder_release', null ),
);
if ( class_exists( 'MPWPB_Staff_App' ) ) {
	$saved_options[ MPWPB_Staff_App::OPTION ] = get_option( MPWPB_Staff_App::OPTION, null );
}
$saved_user = get_current_user_id();

$check = static function ( $cond, $msg ) use ( &$checks ) {
	if ( ! $cond ) {
		throw new RuntimeException( 'FAILED: ' . $msg );
	}
	++$checks;
};

$dispatch = static function ( $method, $route, $params = array(), $headers = array() ) {
	$req = new WP_REST_Request( $method, $route );
	foreach ( $headers as $k => $v ) {
		$req->set_header( $k, $v );
	}
	if ( 'GET' === $method ) {
		$req->set_query_params( $params );
	} else {
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( wp_json_encode( $params ) );
	}
	return rest_do_request( $req );
};

try {
	$suffix = bin2hex( random_bytes( 5 ) );
	// Ensure clean disabled check first.
	update_option( MPWPB_App_Settings::OPTION, array_merge( MPWPB_App_Settings::defaults(), array( 'app_enabled' => 'no' ) ), false );
	$res = $dispatch( 'GET', '/mpwpb-app/v1/config' );
	$check( $res->get_status() === 404, 'Config returns 404 when mobile app API is disabled' );

	// Enable customer app + offline custom payment mode.
	update_option(
		MPWPB_App_Settings::OPTION,
		array_merge(
			MPWPB_App_Settings::defaults(),
			array(
				'app_enabled'                => 'yes',
				'app_name'                   => 'Service Test App',
				'app_logo'                   => 'https://example.com/logo.png',
				'app_registration_enabled'   => 'yes',
				'app_guest_checkout_enabled' => 'no',
			)
		),
		false
	);
	update_option(
		'mpwpb_payment_method_settings',
		array(
			'payment_method_type' => 'custom',
			'offline_enabled'     => 'on',
		),
		false
	);

	$res = $dispatch( 'GET', '/mpwpb-app/v1/config' );
	$check( $res->get_status() === 200, 'Config returns 200 when enabled' );
	$cfg = $res->get_data();
	$check( $cfg['product'] === 'service-booking-manager' && $cfg['branding']['name'] === 'Service Test App', 'Config branding matches settings' );

	// Create test users: customer, admin, staff.
	$cust_email = 'cust_' . $suffix . '@example.invalid';
	$cust_pass  = 'CustPass!' . $suffix . '99';
	$cust_id    = wp_insert_user(
		array(
			'user_login' => 'mpwpb_cust_' . $suffix,
			'user_email' => $cust_email,
			'user_pass'  => $cust_pass,
			'role'       => get_role( 'customer' ) ? 'customer' : 'subscriber',
		)
	);
	$check( ! is_wp_error( $cust_id ), 'Create customer user' );
	$created_users[] = $cust_id;

	$cust2_id = wp_insert_user(
		array(
			'user_login' => 'mpwpb_cust2_' . $suffix,
			'user_email' => 'cust2_' . $suffix . '@example.invalid',
			'user_pass'  => $cust_pass,
			'role'       => get_role( 'customer' ) ? 'customer' : 'subscriber',
		)
	);
	$created_users[] = $cust2_id;

	$admin_email = 'adm_' . $suffix . '@example.invalid';
	$admin_pass  = 'AdmPass!' . $suffix . '99';
	$admin_id    = wp_insert_user(
		array(
			'user_login' => 'mpwpb_adm_' . $suffix,
			'user_email' => $admin_email,
			'user_pass'  => $admin_pass,
			'role'       => 'administrator',
		)
	);
	$created_users[] = $admin_id;

	$staff_email = 'stf_' . $suffix . '@example.invalid';
	$staff_pass  = 'StfPass!' . $suffix . '99';
	$staff_id    = wp_insert_user(
		array(
			'user_login'   => 'mpwpb_stf_' . $suffix,
			'user_email'   => $staff_email,
			'user_pass'    => $staff_pass,
			'display_name' => 'Staff Member ' . $suffix,
			'role'         => 'mpwpb_staff',
		)
	);
	$created_users[] = $staff_id;

	// Admin and Staff must be rejected from customer login.
	$res = $dispatch( 'POST', '/mpwpb-app/v1/auth/login', array( 'email' => $admin_email, 'password' => $admin_pass ) );
	$check( $res->get_status() === 401, 'Admin blocked from customer app login' );
	$res = $dispatch( 'POST', '/mpwpb-app/v1/auth/login', array( 'email' => $staff_email, 'password' => $staff_pass ) );
	$check( $res->get_status() === 401, 'Staff blocked from customer app login' );

	// Customer login & refresh rotation.
	$res = $dispatch( 'POST', '/mpwpb-app/v1/auth/login', array( 'email' => $cust_email, 'password' => $cust_pass ) );
	$check( $res->get_status() === 200 && ! empty( $res->get_data()['access_token'] ), 'Customer login succeeds' );
	$cust_token   = $res->get_data()['access_token'];
	$cust_refresh = $res->get_data()['refresh_token'];

	$res = $dispatch( 'POST', '/mpwpb-app/v1/auth/refresh', array( 'refresh_token' => $cust_refresh ) );
	$check( $res->get_status() === 200 && $res->get_data()['access_token'] !== $cust_token, 'Customer refresh rotates token' );
	$cust_token = $res->get_data()['access_token'];

	// Create published service item.
	$tomorrow   = gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS );
	$service_id = wp_insert_post(
		array(
			'post_type'   => MPWPB_Function::get_cpt(),
			'post_status' => 'publish',
			'post_title'  => 'Test Haircut ' . $suffix,
		)
	);
	$check( $service_id > 0, 'Create test service post' );
	$created_posts[] = $service_id;

	update_post_meta(
		$service_id,
		'mpwpb_service',
		array(
			array( 'name' => 'Standard Cut', 'price' => '45', 'duration' => '30 min', 'details' => 'Clean cut' ),
		)
	);
	update_post_meta( $service_id, 'mpwpb_date_type', 'repeated' );
	update_post_meta( $service_id, 'mpwpb_repeated_start_date', $tomorrow );
	update_post_meta( $service_id, 'mpwpb_repeated_after', 1 );
	update_post_meta( $service_id, 'mpwpb_active_days', 5 );
	update_post_meta( $service_id, 'mpwpb_time_slot_length', 30 );
	update_post_meta( $service_id, 'mpwpb_default_start_time', 10 );
	update_post_meta( $service_id, 'mpwpb_default_end_time', 14 );
	update_post_meta( $service_id, 'mpwpb_capacity_per_session', 3 );
	update_post_meta( $service_id, 'mpwpb_staff_member_add', 'on' );
	update_post_meta( $service_id, 'mpwpb_selected_staff_ids', array( $staff_id ) );

	// Draft service must not be readable.
	$draft_id = wp_insert_post(
		array(
			'post_type'   => MPWPB_Function::get_cpt(),
			'post_status' => 'draft',
			'post_title'  => 'Draft Service ' . $suffix,
		)
	);
	$created_posts[] = $draft_id;
	$res = $dispatch( 'GET', '/mpwpb-app/v1/services/' . $draft_id );
	$check( $res->get_status() === 404, 'Draft service returns 404' );

	// Public discovery: services, dates, slots, staff.
	$res = $dispatch( 'GET', '/mpwpb-app/v1/services/' . $service_id );
	$check( $res->get_status() === 200 && count( $res->get_data()['services'] ) === 1, 'Service detail returns options' );

	$res = $dispatch( 'GET', '/mpwpb-app/v1/services/' . $service_id . '/dates' );
	$dates = $res->get_data()['dates'] ?? array();
	$check( $res->get_status() === 200 && in_array( $tomorrow, $dates, true ), 'Dates include tomorrow' );

	$res = $dispatch( 'GET', '/mpwpb-app/v1/services/' . $service_id . '/slots', array( 'date' => $tomorrow ) );
	$slots = $res->get_data()['slots'] ?? array();
	$check( $res->get_status() === 200 && ! empty( $slots ), 'Slots returned for tomorrow' );
	$slot_dt = $slots[0]['datetime'];

	$res = $dispatch( 'GET', '/mpwpb-app/v1/services/' . $service_id . '/staff', array( 'dates' => $slot_dt ) );
	$check( $res->get_status() === 200 && ! empty( $res->get_data()['staff'] ), 'Available staff returned' );

	// Quote calculation is server-authoritative.
	$res = $dispatch(
		'POST',
		'/mpwpb-app/v1/quote',
		array(
			'service_id' => $service_id,
			'services'   => array( array( 'service_id' => 1, 'qty' => 1 ) ),
			'dates'      => array( $slot_dt ),
			'staff_id'   => $staff_id,
		)
	);
	$check( $res->get_status() === 200 && (float) $res->get_data()['grand_total'] === 45.0, 'Server quote equals 45.0' );

	// Unauthenticated checkout blocked when guest checkout disabled.
	$res = $dispatch( 'POST', '/mpwpb-app/v1/checkout', array( 'service_id' => $service_id ) );
	$check( $res->get_status() === 401, 'Guest checkout rejected when disabled' );

	// Authenticated native offline checkout.
	$res = $dispatch(
		'POST',
		'/mpwpb-app/v1/checkout',
		array(
			'idempotency_key' => 'test_idem_' . $suffix . '_001',
			'terms_accepted'  => true,
			'service_id'      => $service_id,
			'services'        => array( array( 'service_id' => 1, 'qty' => 1 ) ),
			'dates'           => array( $slot_dt ),
			'staff_id'        => $staff_id,
			'payment_gateway' => 'offline',
			'billing'         => array(
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'email'      => $cust_email,
				'phone'      => '555-0100',
			),
		),
		array( 'Authorization' => 'Bearer ' . $cust_token )
	);
	$check( $res->get_status() === 201 && $res->get_data()['status'] === 'confirmed', 'Native offline checkout creates confirmed booking' );
	$order_id   = (int) $res->get_data()['order_id'];
	$booking_id = (int) ( $res->get_data()['booking_ids'][0] ?? 0 );
	$check( $order_id > 0 && $booking_id > 0, 'Order and booking IDs returned' );
	$created_posts[] = $order_id;
	$created_posts[] = $booking_id;

	// IDOR check: customer 2 cannot read or cancel customer 1's booking.
	$res2 = $dispatch( 'POST', '/mpwpb-app/v1/auth/login', array( 'email' => 'cust2_' . $suffix . '@example.invalid', 'password' => $cust_pass ) );
	$cust2_token = $res2->get_data()['access_token'];
	$res = $dispatch( 'GET', '/mpwpb-app/v1/bookings/' . $booking_id, array(), array( 'Authorization' => 'Bearer ' . $cust2_token ) );
	$check( $res->get_status() === 403, 'Other customer blocked from reading booking (IDOR)' );

	// Cancellation request by owner succeeds.
	$res = $dispatch(
		'POST',
		'/mpwpb-app/v1/bookings/' . $booking_id . '/cancel-request',
		array( 'reason' => 'Need to reschedule later' ),
		array( 'Authorization' => 'Bearer ' . $cust_token )
	);
	$check( $res->get_status() === 200 && $res->get_data()['requested'] === true, 'Owner cancellation request succeeds' );

	// Builder connection checks.
	$builder_token = bin2hex( random_bytes( 32 ) );
	update_option( MPWPB_App_Builder_Connection::OPTION, array( 'hash' => hash( 'sha256', $builder_token ), 'created' => time() ), false );

	$res = $dispatch( 'POST', '/mpwpb-app/v1/builder/manifest', array( 'app_variant' => 'service-customer' ), array( 'X-MPWPB-Builder-Token' => 'bad' ) );
	$check( $res->get_status() === 401, 'Invalid builder token rejected' );

	$res = $dispatch( 'POST', '/mpwpb-app/v1/builder/manifest', array( 'app_variant' => 'service-customer' ), array( 'X-MPWPB-Builder-Token' => $builder_token ) );
	$check( $res->get_status() === 200 && $res->get_data()['app_variant'] === 'service-customer', 'Valid builder token returns service-customer manifest' );

	// PRO Staff App checks if PRO is active.
	if ( class_exists( 'MPWPB_Staff_App' ) ) {
		update_option(
			MPWPB_Staff_App::OPTION,
			array_merge(
				MPWPB_Staff_App::defaults(),
				array(
					'enabled' => 'yes',
					'name'    => 'Service Staff App',
					'logo'    => 'https://example.com/staff-logo.png',
				)
			),
			false
		);
		$res = $dispatch( 'POST', '/mpwpb-app/v1/builder/manifest', array( 'app_variant' => 'service-staff' ), array( 'X-MPWPB-Builder-Token' => $builder_token ) );
		$check( $res->get_status() === 200 && $res->get_data()['app_variant'] === 'service-staff', 'PRO builder manifest returns service-staff' );

		// Customer blocked from staff login & customer token blocked from staff queue.
		$res = $dispatch( 'POST', '/mpwpb-app/v1/staff/auth/login', array( 'email' => $cust_email, 'password' => $cust_pass ) );
		$check( $res->get_status() === 401, 'Customer blocked from staff login' );

		$res = $dispatch( 'GET', '/mpwpb-app/v1/staff/queue', array(), array( 'Authorization' => 'Bearer ' . $cust_token ) );
		$check( $res->get_status() === 401, 'Customer bearer token rejected on staff queue' );

		// Staff login + queue + check-in + status update.
		$res = $dispatch( 'POST', '/mpwpb-app/v1/staff/auth/login', array( 'email' => $staff_email, 'password' => $staff_pass ) );
		$check( $res->get_status() === 200 && ! empty( $res->get_data()['access_token'] ), 'Staff login succeeds' );
		$staff_token = $res->get_data()['access_token'];

		$res = $dispatch( 'GET', '/mpwpb-app/v1/staff/queue', array(), array( 'Authorization' => 'Bearer ' . $staff_token ) );
		$check( $res->get_status() === 200 && count( $res->get_data()['items'] ) >= 1, 'Staff queue returns assigned booking' );

		$pin = (string) get_post_meta( $booking_id, 'mpwpb_pin', true );
		$check( 1 === preg_match( '/^[0-9]{8}$/D', $pin ), 'New native booking stores an eight-digit verification PIN' );
		$res = $dispatch( 'POST', '/mpwpb-app/v1/staff/bookings/' . $booking_id . '/verify', array( 'pin' => '' ), array( 'Authorization' => 'Bearer ' . $staff_token ) );
		$check( $res->get_status() === 400 && $res->get_data()['code'] === 'mpwpb_pin_required', 'Staff check-in requires the ticket PIN' );
		$res = $dispatch( 'POST', '/mpwpb-app/v1/staff/bookings/' . $booking_id . '/verify', array( 'pin' => $pin ), array( 'Authorization' => 'Bearer ' . $staff_token ) );
		$check( $res->get_status() === 200 && $res->get_data()['verified'] === true, 'Staff check-in succeeds with the customer PIN' );

		$res = $dispatch( 'POST', '/mpwpb-app/v1/staff/bookings/' . $booking_id . '/status', array( 'service_status' => 'service_completed', 'note' => 'Done' ), array( 'Authorization' => 'Bearer ' . $staff_token ) );
		$check( $res->get_status() === 200 && $res->get_data()['booking']['service_status'] === 'service_completed', 'Staff status update succeeds' );
	}

	echo "PASSED {$checks} checks.\n";
} finally {
	wp_set_current_user( $saved_user );
	foreach ( $created_posts as $pid ) {
		wp_delete_post( $pid, true );
	}
	foreach ( $created_users as $uid ) {
		MPWPB_App_Auth::revoke_all( $uid );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
	}
	foreach ( $saved_options as $opt => $val ) {
		if ( null === $val ) {
			delete_option( $opt );
		} else {
			update_option( $opt, $val );
		}
	}
}
