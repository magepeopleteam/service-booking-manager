<?php
/**
 * wp eval-file /absolute/path/to/tests/booking-price-and-service-content.php
 * Run on a disposable site with Service Booking Manager active (WooCommerce optional;
 * its cart checks are skipped without it). Fixtures are created here and removed at the end.
 *
 * 1. The booking total comes from whole, positive, in-range quantities of services and
 *    extras that are each chosen once, and is worked out again before an order is made.
 * 2. Service Overview / Details: a Contributor cannot store them through the Custom
 *    Fields routes, and a stored value never prints script.
 *
 * MPWPB_TEST_SOFT=1 logs every failure and keeps going.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!class_exists('MPWPB_Woocommerce')) {
	WP_CLI::error('Activate Service Booking Manager before running this test.');
}

$checks = 0;
$failed = 0;
$soft = (bool) getenv('MPWPB_TEST_SOFT');
$assert = static function ($condition, $message) use (&$checks, &$failed, $soft) {
	if (!$condition) {
		if (!$soft) {
			throw new RuntimeException($message);
		}
		$failed++;
		WP_CLI::log('FAIL ' . $message);
		return;
	}
	$checks++;
	WP_CLI::log('PASS ' . $message);
};

add_filter('wp_doing_ajax', '__return_true');
add_filter('pre_wp_mail', '__return_true');
add_filter('wp_die_ajax_handler', static function () {
	return static function ($message) {
		throw new Exception(is_string($message) ? $message : '');
	};
});

$saved_settings = get_option('mpwpb_payment_method_settings', null);
$posts = array();
$users = array();
try {
	update_option('mpwpb_payment_method_settings', array_merge((array) $saved_settings, array('payment_method_type' => 'custom', 'offline_enabled' => 'on')));
	wp_set_current_user(1);
	$suffix = strtolower(wp_generate_password(6, false));
	$service_id = wp_insert_post(array('post_type' => MPWPB_Function::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Price fixture ' . $suffix));
	$posts[] = $service_id;
	$meta = array(
		'mpwpb_service' => array(array('name' => 'Cut', 'price' => '200', 'duration' => '30 min', 'details' => ''), array('name' => 'Shave', 'price' => '50', 'duration' => '30 min', 'details' => '')),
		'mpwpb_multiple_service_select' => 'on',
		'mpwpb_date_type' => 'repeated',
		'mpwpb_repeated_start_date' => gmdate('Y-m-d', time() + 2 * DAY_IN_SECONDS),
		'mpwpb_repeated_after' => 1,
		'mpwpb_active_days' => 10,
		'mpwpb_time_slot_length' => 30,
		'mpwpb_default_start_time' => 10,
		'mpwpb_default_end_time' => 14,
		'mpwpb_capacity_per_session' => 50,
		'mpwpb_enable_recurring' => 'yes',
		'mpwpb_max_recurring_count' => 5,
		'mpwpb_recurring_discount' => 10,
		'mpwpb_extra_service_active' => 'on',
		'mpwpb_extra_service' => array(array('name' => 'Wash', 'price' => '10', 'qty' => '10'), array('name' => 'Gel', 'price' => '4', 'qty' => '2')),
	);
	foreach ($meta as $key => $value) {
		update_post_meta($service_id, $key, $value);
	}
	$slots = array();
	foreach (array_slice(MPWPB_Function::get_date($service_id), 0, 3) as $date) {
		$times = MPWPB_Function::get_time_slot($service_id, $date);
		$slots[] = substr(reset($times), 0, 16);
	}
	$assert(3 === count(array_filter($slots)), 'fixture: three open slots');

	wp_set_current_user(0);
	$request = static function (array $fields = array()) use ($service_id, $slots) {
		$_POST = $_REQUEST = wp_slash(array_merge(array(
			'action' => 'mpwpb_add_to_cart', 'nonce' => wp_create_nonce('mpwpb_nonce'), 'link_id' => $service_id,
			'mpwpb_service' => array('1'), 'mpwpb_service_qty' => array(1 => '1'), 'mpwpb_date' => $slots[0],
			'is_recurring_on' => 'off', 'recurringCount' => '1', 'mpwpb_staff_member' => '',
		), $fields));
	};
	$book = static function (array $fields = array()) use ($request, $service_id) {
		$request($fields);
		$item = MPWPB_Woocommerce::build_booking_item_from_request($service_id);
		$_POST = $_REQUEST = array();
		return $item;
	};
	$extras = static function (array $names, array $quantities) {
		return array('mpwpb_extra_service_type' => $names, 'mpwpb_extra_service_qty' => $quantities);
	};

	/* ── 1. Bookings the form makes ─────────────────────────────────────────────── */
	$accepted = array(
		'one service' => array(array(), 200),
		'an extra x2' => array($extras(array('Wash'), array('2')), 220),
		'an extra at its limit' => array($extras(array('Wash'), array('10')), 300),
		'two different extras' => array($extras(array('Wash', 'Gel'), array('1', '2')), 218),
		'two services, one x3' => array(array('mpwpb_service' => array('1', '2'), 'mpwpb_service_qty' => array(1 => '1', 2 => '3')), 350),
		'three dates with 10% off' => array(array('mpwpb_date' => implode(',', $slots), 'is_recurring_on' => 'on', 'recurringCount' => '3') + $extras(array('Wash'), array('1')), 567),
	);
	foreach ($accepted as $label => $case) {
		$item = $book($case[0]);
		$assert(isset($item['mpwpb_tp']) && abs($item['mpwpb_tp'] - $case[1]) < 0.01, 'price: ' . $label . ' costs ' . $case[1]);
		$assert(true === MPWPB_Woocommerce::validate_stored_booking_item($item), 'checkout: ' . $label . ' is accepted');
	}

	/* ── 2. Altered requests ────────────────────────────────────────────────────── */
	$refused = array(
		'extra quantity -5' => $extras(array('Wash'), array('-5')),
		'the same extra twice at -10' => $extras(array('Wash', 'Wash'), array('-10', '-10')),
		'the same extra twice at 1' => $extras(array('Wash', 'Wash'), array('1', '1')),
		'extra quantity 0' => $extras(array('Wash'), array('0')),
		'extra quantity 1.5' => $extras(array('Wash'), array('1.5')),
		'extra quantity 1e1' => $extras(array('Wash'), array('1e1')),
		'extra quantity "2abc"' => $extras(array('Wash'), array('2abc')),
		'extra without a quantity' => $extras(array('Wash'), array()),
		'extra quantity over the limit' => $extras(array('Gel'), array('3')),
		'an unknown extra' => $extras(array('Nope'), array('1')),
		'service "-1"' => array('mpwpb_service' => array('-1')),
		'service "1abc"' => array('mpwpb_service' => array('1abc')),
		'service 1 together with "-2"' => array('mpwpb_service' => array('1', '-2')),
		'the same service twice' => array('mpwpb_service' => array('1', '1')),
		'service quantity -3' => array('mpwpb_service_qty' => array(1 => '-3')),
		'service quantity 11' => array('mpwpb_service_qty' => array(1 => '11')),
	);
	foreach ($refused as $label => $fields) {
		$request($fields);
		$result = MPWPB_Woocommerce::validate_booking_request($service_id);
		$assert(is_wp_error($result) && array() === MPWPB_Woocommerce::build_booking_item_from_request($service_id), 'request: ' . $label . ' is refused');
	}
	$_POST = $_REQUEST = array();
	$services = array(array('service_id' => '1', 'price' => 200, 'qty' => 1));
	$assert(200.0 === (float) MPWPB_Woocommerce::get_cart_total_price($service_id, $services, array('Wash', 'Wash'), array('-10', '-10'), array('', '')), 'price: a negative quantity never lowers the total');
	$info = MPWPB_Woocommerce::cart_extra_service_info($service_id, $slots[0], array('Wash'), array('-10'));
	$assert(0 === $info[0]['ex_qty'], 'record: a negative quantity is not stored');

	/* ── 3. Cart items are priced again before the order ────────────────────────── */
	$good = $book($extras(array('Wash'), array('2')));
	$stored = static function (array $change) use ($good) {
		return MPWPB_Woocommerce::validate_stored_booking_item(array_replace($good, $change));
	};
	$wash = $good['mpwpb_extra_service_info'][0];
	$assert(is_wp_error($stored(array('mpwpb_tp' => 0))), 'checkout: a stored total of 0 is refused');
	$assert(is_wp_error($stored(array('mpwpb_tp' => 219))), 'checkout: a total below the selection is refused');
	$assert(is_wp_error($stored(array('mpwpb_tp' => 0, 'mpwpb_extra_service_info' => array(array_merge($wash, array('ex_qty' => '-10')), array_merge($wash, array('ex_qty' => '-10')))))), 'checkout: a cart filled before the update with negative extras is refused');
	$assert(is_wp_error($stored(array('mpwpb_tp' => 20, 'mpwpb_service' => array(array('service_id' => '-1', 'name' => '', 'price' => 0, 'qty' => 1))))), 'checkout: a stored service "-1" is refused');
	$assert(is_wp_error($stored(array('mpwpb_service' => array()))), 'checkout: an item without a service is refused');
	$assert(true === $stored(array('mpwpb_is_balance_payment' => true, 'mpwpb_tp' => 30, 'mpwpb_service' => array(), 'mpwpb_extra_service_info' => array())), 'checkout: paying the balance of a booking still works');
	$addon = static function ($item) {
		$item['mpwpb_tp'] -= 25;
		return $item;
	};
	add_filter('mpwpb_add_cart_item', $addon, 50);
	$item = $book();
	remove_filter('mpwpb_add_cart_item', $addon, 50);
	$assert(175.0 === (float) $item['mpwpb_tp'] && true === MPWPB_Woocommerce::validate_stored_booking_item($item), 'checkout: a price an add-on set through the filter is accepted');
	$legacy = $book(array('mpwpb_is_recurring' => '1', 'mpwpb_recurring_type' => 'weekly', 'mpwpb_recurring_count' => '2000'));
	$assert(200.0 === (float) ($legacy['mpwpb_tp'] ?? 0) && empty($legacy['mpwpb_recurring_dates']), 'request: a repeat count over the service maximum is ignored');

	/* ── 4. The whole guest checkout ────────────────────────────────────────────── */
	$ajax = static function (callable $handler) {
		$reply = '';
		ob_start();
		try {
			$handler();
		} catch (Exception $e) {
			$reply = $e->getMessage();
		}
		$output = ob_get_clean();
		return json_decode($output !== '' ? $output : $reply, true);
	};
	$orders = static function () {
		return get_posts(array('post_type' => 'mpwpb_order', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1));
	};
	// Called directly: its AJAX hook is only added when this payment mode was already on at load.
	$checkout = (new ReflectionClass('MPWPB_Native_Checkout'))->newInstanceWithoutConstructor();
	$submit = static function () use ($ajax, $checkout) {
		$_POST = $_REQUEST = array('nonce' => wp_create_nonce('mpwpb_nonce'), 'mpwpb_ajax_submit' => '1', 'mpwpb_payment_gateway' => 'offline', 'mpwpb_billing_first_name' => 'A', 'mpwpb_billing_last_name' => 'B', 'mpwpb_billing_email' => 'guest@example.invalid');
		return $ajax(array($checkout, 'handle_checkout_submit'));
	};
	$before = $orders();
	$request($extras(array('Wash', 'Wash'), array('-10', '-10')));
	$reply = MPWPB_Woocommerce::validate_booking_request($service_id);
	if (is_wp_error($reply)) { // A success would end the process: the handler prints the URL and dies.
		$reply = $ajax(static function () {
			do_action('wp_ajax_nopriv_mpwpb_add_to_cart');
		});
		$assert(isset($reply['success']) && false === $reply['success'], 'guest: "Book Now" with negative extras is refused');
	} else {
		$assert(false, 'guest: "Book Now" with negative extras is refused');
	}
	MPWPB_Native_Cart::set_item(array_replace($good, array('mpwpb_tp' => 0)));
	$reply = $submit();
	$assert(isset($reply['success']) && false === $reply['success'] && $before === $orders(), 'guest: a zero total makes no order');
	MPWPB_Native_Cart::set_item($good);
	$reply = $submit();
	$new = array_values(array_diff($orders(), $before));
	$assert(!empty($reply['success']) && 1 === count($new), 'guest: a normal booking makes one order');
	if ($new) {
		$booking = get_posts(array('post_type' => 'mpwpb_booking', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => 1, 'meta_key' => 'mpwpb_order_id', 'meta_value' => $new[0]));
		$assert($booking && 220.0 === (float) get_post_meta($booking[0], 'mpwpb_tp', true), 'guest: the booking is recorded at 220');
		$posts = array_merge($posts, $new, get_posts(array('post_type' => array('mpwpb_booking', 'mpwpb_extra_service_booking'), 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'mpwpb_order_id', 'meta_value' => $new[0])));
	}
	$_POST = $_REQUEST = array();

	/* ── 5. Service Overview / Details ──────────────────────────────────────────── */
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once ABSPATH . WPINC . '/class-IXR.php';
	require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
	$login = 'ctr_' . $suffix;
	$pass = wp_generate_password(20, false);
	$contributor = wp_insert_user(array('user_login' => $login, 'user_pass' => $pass, 'user_email' => $login . '@example.invalid', 'role' => 'contributor'));
	$users[] = $contributor;
	$bad = '<p>Hello <strong>there</strong></p><img src=x onerror=alert(document.domain)><script>alert(1)</script>';
	$fields = array();
	foreach (array('mpwpb_service_overview_status' => 'on', 'mpwpb_service_overview_content' => $bad, 'mpwpb_service_details_status' => 'on', 'mpwpb_service_details_content' => $bad) as $key => $value) {
		$fields[] = array('key' => $key, 'value' => $value);
	}
	add_filter('xmlrpc_enabled', '__return_true');
	$xmlrpc = new wp_xmlrpc_server();
	$pending = $xmlrpc->wp_newPost(array(1, $login, $pass, array('post_type' => 'mpwpb_item', 'post_status' => 'pending', 'post_title' => 'Pending ' . $suffix, 'post_content' => 'x', 'custom_fields' => $fields)));
	$assert(is_numeric($pending), 'XML-RPC: a Contributor can still submit a service');
	$pending = (int) $pending;
	$posts[] = $pending;
	$assert('' === get_post_meta($pending, 'mpwpb_service_overview_content', true) && '' === get_post_meta($pending, 'mpwpb_service_details_content', true), 'XML-RPC: custom_fields cannot store the overview or details');
	wp_set_current_user($contributor);
	$_POST = array('metakeyinput' => 'mpwpb_service_overview_content', 'metavalue' => $bad);
	add_meta($pending);
	$_POST = array();
	$assert('' === get_post_meta($pending, 'mpwpb_service_overview_content', true), 'Custom Fields box: a Contributor cannot store the overview');
	$assert(!current_user_can('edit_post_meta', $pending, 'mpwpb_service_details_content') && current_user_can('edit_post_meta', $pending, 'my_note'), 'Custom Fields: only plugin fields are locked');

	// A value stored by an earlier release, seen by the administrator who reviews the service.
	wp_set_current_user(1);
	$template = (new ReflectionClass('MPWPB_Static_Template'))->newInstanceWithoutConstructor();
	$editor = (new ReflectionClass('MPWPB_Service_Details'));
	$show = static function ($post_id) use ($template) {
		$GLOBALS['post'] = get_post($post_id);
		setup_postdata($GLOBALS['post']);
		ob_start();
		$template->show_service_overview();
		$overview = ob_get_clean();
		ob_start();
		$template->show_service_details();
		return array($overview, ob_get_clean());
	};
	foreach (array($pending, $service_id) as $id) {
		update_post_meta($id, 'mpwpb_service_overview_status', 'on');
		update_post_meta($id, 'mpwpb_service_details_status', 'on');
	}
	update_post_meta($pending, 'mpwpb_service_overview_content', $bad);
	update_post_meta($pending, 'mpwpb_service_details_content', $bad);
	foreach (array_combine(array('overview', 'details'), $show($pending)) as $part => $html) {
		$assert(false === stripos($html, 'onerror') && false === stripos($html, '<script'), $part . ': script saved earlier is not printed');
		$assert(false !== strpos($html, '<strong>there</strong>'), $part . ': normal formatting is kept');
	}
	ob_start();
	$editor->newInstanceWithoutConstructor()->service_details($pending);
	$html = ob_get_clean();
	$assert(false !== strpos($html, 'Hello') && false === stripos(html_entity_decode($html), 'onerror=alert'), 'editor: the reviewer does not load the script into the editor');
	$styled = '<style>.x{color:red}</style><p>Admin</p>';
	update_post_meta($service_id, 'mpwpb_service_overview_content', $styled);
	$html = $show($service_id);
	$assert(false !== strpos($html[0], $styled), 'overview: an administrator\'s own <style> block is kept');
	wp_reset_postdata();

	/* ── 6. The WooCommerce cart ────────────────────────────────────────────────── */
	if (function_exists('WC') && class_exists('MPWPB_Hidden_Product')) { // Loaded in WooCommerce payment mode only.
		update_option('mpwpb_payment_method_settings', array_merge((array) $saved_settings, array('payment_method_type' => 'woocommerce')));
		$product_id = MPWPB_Hidden_Product::ensure_hidden_product($service_id);
		$posts[] = $product_id;
		wp_set_current_user(0);
		wc_load_cart();
		WC()->cart->empty_cart();
		$request($extras(array('Wash'), array('2')));
		$key = WC()->cart->add_to_cart($product_id, 1);
		$_POST = $_REQUEST = array();
		WC()->cart->calculate_totals();
		$assert($key && 220.0 === (float) WC()->cart->get_subtotal(), 'WooCommerce: a normal booking costs 220 in the cart');
		wc_clear_notices();
		do_action('woocommerce_after_checkout_validation', array(), new WP_Error());
		$assert(0 === wc_notice_count('error'), 'WooCommerce: a normal booking passes the checkout check');
		WC()->cart->cart_contents[$key]['mpwpb_tp'] = 0;
		do_action('woocommerce_after_checkout_validation', array(), new WP_Error());
		$assert(wc_notice_count('error') > 0, 'WooCommerce: a zero total is stopped at checkout');
		wc_clear_notices();
		WC()->cart->empty_cart();
	} else {
		WP_CLI::log('SKIP WooCommerce payment mode is not on.');
	}
} finally {
	$_POST = $_REQUEST = array();
	wp_set_current_user(1);
	MPWPB_Native_Cart::clear();
	foreach ($posts as $id) {
		wp_delete_post($id, true);
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ($users as $id) {
		wp_delete_user($id);
	}
	null === $saved_settings ? delete_option('mpwpb_payment_method_settings') : update_option('mpwpb_payment_method_settings', $saved_settings);
}

WP_CLI::log(sprintf('%d checks, %d passed, %d failed.', $checks + $failed, $checks, $failed));
if ($failed) {
	WP_CLI::error('Booking price and service content checks failed.');
}
WP_CLI::success('Booking price and service content checks passed.');
