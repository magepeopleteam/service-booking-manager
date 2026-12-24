<?php
/**
 * wp eval-file /absolute/path/to/tests/staff-id-and-cancel-reason-plain-text.php
 * Run on a site with WooCommerce and Service Booking Manager active. Fixtures (users,
 * a service, orders, bookings) are created here and removed at the end.
 *
 * A booking's staff member must be empty or the id of a staff member assigned to the
 * service; only that integer is stored. Extra-service quantities and the recurring
 * type are stored as values, not text. A customer's cancellation reason goes into the
 * order notes as text. Orders saved before this show "<" + whitespace as text on the
 * order screen (WooCommerce prints item meta and notes through wp_kses_post(), which
 * would rebuild "< div ..." into markup).
 *
 * MPWPB_TEST_SOFT=1 logs every failure and keeps going.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!class_exists('MPWPB_Woocommerce') || !function_exists('WC')) {
	WP_CLI::error('Activate WooCommerce and Service Booking Manager before running this test.');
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

// The researcher's payload: "< div" survives sanitize_text_field(); kses rebuilds it.
$payload = '< div id="tagsdiv-post_tag">< /div>< div class="tagsdiv" id="x&quot;&gt;&lt;img src=x onerror=alert(document.domain)&gt;">< textarea class="the-tags">a< /textarea>< ul class="tagchecklist">< /ul>< /div>';
$is_markup = static function ($html) {
	return false !== stripos((string) $html, '<div') || false !== stripos((string) $html, '<textarea') || false !== stripos((string) $html, '<img');
};
$shown_meta = static function (WC_Order_Item $item) {
	$out = array();
	foreach ($item->get_all_formatted_meta_data('') as $meta) { // As the admin order screen lists it.
		$out[trim(wp_strip_all_tags($meta->display_key))] = wp_kses_post(force_balance_tags($meta->display_value));
	}
	return $out;
};
$shown_notes = static function ($order_id) {
	$out = array();
	foreach (wc_get_order_notes(array('order_id' => $order_id)) as $note) {
		$out[] = wpautop(wc_wptexturize_order_note(wp_kses_post($note->content))); // html-order-notes.php
	}
	return implode("\n", $out);
};
$ajax = static function ($action, array $post) {
	$_POST = $_REQUEST = $post;
	$reply = null;
	ob_start();
	try {
		do_action((is_user_logged_in() ? 'wp_ajax_' : 'wp_ajax_nopriv_') . $action);
	} catch (Exception $e) {
		$reply = $e->getMessage();
	}
	$output = ob_get_clean();
	$_POST = $_REQUEST = array();
	return json_decode($output !== '' ? $output : (string) $reply, true);
};

$created_posts = array();
$created_orders = array();
$created_users = array();
$saved_options = array();
foreach (array('mpwpb_payment_method_settings', 'woocommerce_cod_settings', 'mpwpb_general_settings') as $option) {
	$saved_options[$option] = get_option($option, null);
}

add_filter('wp_doing_ajax', '__return_true');
add_filter('pre_wp_mail', '__return_true'); // No mail from the cancellation flow.
add_filter('wp_die_ajax_handler', static function () {
	return static function ($message) {
		throw new Exception(is_string($message) ? $message : '');
	};
});

try {
	$suffix = strtolower(wp_generate_password(6, false));
	update_option('mpwpb_payment_method_settings', array_merge((array) $saved_options['mpwpb_payment_method_settings'], array('payment_method_type' => 'woocommerce')));
	update_option('woocommerce_cod_settings', array_merge((array) $saved_options['woocommerce_cod_settings'], array('enabled' => 'yes')));
	WC()->payment_gateways()->init();

	$staff_id = wp_insert_user(array('user_login' => 'stf_' . $suffix, 'user_email' => 'stf_' . $suffix . '@example.invalid', 'user_pass' => wp_generate_password(), 'role' => 'mpwpb_staff', 'display_name' => 'Sam & Co'));
	$other_staff = wp_insert_user(array('user_login' => 'stf2_' . $suffix, 'user_email' => 'stf2_' . $suffix . '@example.invalid', 'user_pass' => wp_generate_password(), 'role' => 'mpwpb_staff'));
	$customer = wp_insert_user(array('user_login' => 'cus_' . $suffix, 'user_email' => 'cus_' . $suffix . '@example.invalid', 'user_pass' => wp_generate_password(), 'role' => 'customer'));
	$intruder = wp_insert_user(array('user_login' => 'cux_' . $suffix, 'user_email' => 'cux_' . $suffix . '@example.invalid', 'user_pass' => wp_generate_password(), 'role' => 'customer'));
	$created_users = array($staff_id, $other_staff, $customer, $intruder);

	wp_set_current_user(1);
	$start = gmdate('Y-m-d', time() + 2 * DAY_IN_SECONDS);
	$service_id = wp_insert_post(array('post_type' => MPWPB_Function::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Staff fixture ' . $suffix));
	$created_posts[] = $service_id;
	update_post_meta($service_id, 'mpwpb_service', array(array('name' => 'Standard Cut', 'price' => '45', 'duration' => '30 min', 'details' => '')));
	update_post_meta($service_id, 'mpwpb_date_type', 'repeated');
	update_post_meta($service_id, 'mpwpb_repeated_start_date', $start);
	update_post_meta($service_id, 'mpwpb_repeated_after', 1);
	update_post_meta($service_id, 'mpwpb_active_days', 10);
	update_post_meta($service_id, 'mpwpb_time_slot_length', 30);
	update_post_meta($service_id, 'mpwpb_default_start_time', 10);
	update_post_meta($service_id, 'mpwpb_default_end_time', 14);
	update_post_meta($service_id, 'mpwpb_capacity_per_session', 5);
	update_post_meta($service_id, 'mpwpb_staff_member_add', 'on');
	update_post_meta($service_id, 'mpwpb_selected_staff_ids', array($staff_id));
	update_post_meta($service_id, 'mpwpb_extra_service_active', 'on');
	update_post_meta($service_id, 'mpwpb_extra_service', array(array('name' => 'Wash', 'price' => '5', 'qty' => '3')));
	$product_id = MPWPB_Hidden_Product::ensure_hidden_product($service_id);
	$created_posts[] = $product_id;
	$slot = '';
	foreach (MPWPB_Function::get_date($service_id) as $date) {
		foreach (MPWPB_Function::get_time_slot($service_id, $date) as $time) {
			if (MPWPB_Staff_Booking::get_date_check($staff_id, $date, (string) ((int) substr($time, 11, 2) + ((int) substr($time, 14, 2) / 60)))) {
				$slot = substr($time, 0, 16);
				break 2;
			}
		}
	}
	$assert('' !== $slot, 'fixture: an open slot with the staff member available');

	/* ── 1. The staff value ─────────────────────────────────────────────────────── */
	$has_parse = method_exists('MPWPB_Woocommerce', 'parse_staff_id');
	$assert($has_parse && 0 === MPWPB_Woocommerce::parse_staff_id('') && 7 === MPWPB_Woocommerce::parse_staff_id('7') && -1 === MPWPB_Woocommerce::parse_staff_id($payload) && -1 === MPWPB_Woocommerce::parse_staff_id('7abc') && -1 === MPWPB_Woocommerce::parse_staff_id(array(7)), 'staff: only "" or a whole number is read as a staff value');
	$payload_for = static function ($staff, array $extra = array()) use ($slot) {
		return array_merge(array(
			'mpwpb_service' => array(1), 'mpwpb_service_qty' => array(1 => 1), 'mpwpb_date' => $slot,
			'is_recurring_on' => 'off', 'recurringCount' => 1, 'mpwpb_staff_member' => $staff,
			'mpwpb_extra_service_type' => array(), 'mpwpb_extra_service_qty' => array(),
		), $extra);
	};
	// validate_booking_payload() is the shared validator on main; older releases read the request directly.
	$validate = static function (array $fields) use ($service_id) {
		if (method_exists('MPWPB_Woocommerce', 'validate_booking_payload')) {
			return MPWPB_Woocommerce::validate_booking_payload($service_id, $fields);
		}
		$_POST = $_REQUEST = $fields;
		$result = MPWPB_Woocommerce::validate_booking_request($service_id);
		$_POST = $_REQUEST = array();
		return $result;
	};
	$res = $validate($payload_for($payload));
	$assert(is_wp_error($res) && 'mpwpb_invalid_staff' === $res->get_error_code(), 'staff: markup as the staff member is refused (it used to count as "no staff")');
	$res = $validate($payload_for((string) $other_staff));
	$assert(is_wp_error($res), 'staff: a staff member not assigned to the service is refused');
	$res = $validate($payload_for('42' . $staff_id . '9'));
	$assert(is_wp_error($res), 'staff: an id that is not a staff member is refused');
	$assert(true === $validate($payload_for((string) $staff_id)), 'staff: the assigned staff member is accepted');
	$assert(true === $validate($payload_for('')), 'staff: a booking without a staff member is accepted');

	/* ── 2. Guest "Book Now" and the real cart ─────────────────────────────────── */
	wp_set_current_user(0);
	wc_load_cart();
	WC()->cart->empty_cart();
	$form = static function ($staff, array $extra = array()) use ($product_id, $slot) {
		return array_merge(array(
			'action' => 'mpwpb_add_to_cart', 'nonce' => wp_create_nonce('mpwpb_nonce'), 'link_id' => $product_id,
			'mpwpb_service' => array(1), 'mpwpb_service_qty' => array(1 => 1), 'mpwpb_date' => $slot,
			'recurringCount' => '1', 'is_recurring_on' => 'false', 'mpwpb_payment_choice' => 'full', 'mpwpb_staff_member' => $staff,
		), $extra);
	};
	$_POST = $_REQUEST = $form($payload);
	$pre = MPWPB_Woocommerce::validate_booking_request($product_id);
	$_POST = $_REQUEST = array();
	if (is_wp_error($pre)) {
		$reply = $ajax('mpwpb_add_to_cart', $form($payload));
		$assert(is_array($reply) && false === $reply['success'] && 0 === count(WC()->cart->get_cart()), 'cart: a guest booking with markup as the staff member is refused, nothing is added');
	} else {
		// The handler would add it to the cart and end the request with die().
		$assert(false, 'cart: a guest booking with markup as the staff member is refused, nothing is added');
	}

	$add = static function (array $post) use ($product_id) {
		WC()->cart->empty_cart();
		wc_clear_notices();
		$_POST = $_REQUEST = $post;
		try {
			$key = WC()->cart->add_to_cart($product_id, 1);
		} catch (Exception $e) {
			$key = false;
		}
		$_POST = $_REQUEST = array();
		if (!$key && getenv('MPWPB_TEST_DEBUG')) {
			WP_CLI::log('add_to_cart refused: ' . wp_strip_all_tags(implode(' | ', wp_list_pluck(wc_get_notices('error'), 'notice'))));
		}
		return $key ? WC()->cart->get_cart_item($key) : array();
	};
	$line = $add($form((string) $staff_id, array('mpwpb_extra_service_type' => array('Wash'), 'mpwpb_extra_service_qty' => array('1'))));
	$assert(!empty($line) && (string) $staff_id === (string) $line['mpwpb_staff_member_id'] && get_userdata($staff_id)->display_name === $line['mpwpb_staff_name'], 'cart: the assigned staff member is stored as its id and name');
	$assert(!empty($line) && 1 === ($line['mpwpb_extra_service_info'][0]['ex_qty'] ?? null), 'cart: an extra-service quantity is stored as a number');
	$line = $add($form((string) $staff_id, array('mpwpb_extra_service_type' => array('Wash'), 'mpwpb_extra_service_qty' => array('1' . $payload))));
	$assert(empty($line['mpwpb_id']) && empty($line['mpwpb_extra_service_info']), 'cart: a quantity with text after the number does not make a booking');
	$line = $add($form('', array('mpwpb_is_recurring' => '1', 'mpwpb_recurring_type' => $payload, 'mpwpb_recurring_count' => '2')));
	$assert(!empty($line) && empty($line['mpwpb_recurring_type']) && empty($line['mpwpb_is_recurring']), 'cart: a recurring type that is not offered is not stored');
	$line = $add($form(''));
	$assert(!empty($line) && '' === $line['mpwpb_staff_member_id'], 'cart: a booking without staff stores no staff id');
	WC()->cart->empty_cart();

	$old_line = array('mpwpb_id' => $service_id, 'mpwpb_date' => $slot, 'mpwpb_staff_member_id' => $payload);
	$res = MPWPB_Woocommerce::validate_stored_booking_item($old_line);
	$assert(is_wp_error($res), 'checkout: a cart item holding a staff value that is not an id is refused');

	/* ── 3. The order line, also from a cart filled before this check ─────────── */
	wp_set_current_user(1);
	$wc = new MPWPB_Woocommerce();
	if (method_exists($wc, 'order_item_display_meta_value')) {
		remove_filter('woocommerce_order_item_display_meta_value', array($wc, 'order_item_display_meta_value'), 10);
	}
	$order = wc_create_order();
	$created_orders[] = $order->get_id();
	$item = new WC_Order_Item_Product();
	$item->set_product_id($product_id);
	$item->set_name('Staff fixture');
	$wc->checkout_create_order_line_item($item, 'k', array(
		'mpwpb_id' => $service_id, 'mpwpb_category' => '', 'mpwpb_sub_category' => '', 'mpwpb_date' => $slot,
		'mpwpb_service' => array(array('name' => 'Standard Cut', 'price' => 45, 'qty' => 1)),
		'mpwpb_staff_name' => $payload, 'mpwpb_staff_member_id' => $payload, 'mpwpb_tp' => 45,
		'mpwpb_extra_service_info' => array(array('ex_name' => 'Wash', 'ex_price' => 5, 'ex_qty' => '1' . $payload, 'mpwpb_date' => $slot)),
		'mpwpb_coupon_code' => '', 'mpwpb_discount_amount' => 0,
	), $order);
	$order->add_item($item);
	$order->save();
	$display = $shown_meta($item);
	$bad = array_keys(array_filter($display, $is_markup));
	$assert(empty($bad), 'order line from an old cart: no meta value becomes markup on the order screen (' . implode(', ', $bad) . ')');
	$assert('' === (string) $item->get_meta('_mpwpb_staff_term_id'), 'order line from an old cart: a staff value that is not an id is not stored');

	/* ── 4. Orders saved before the fix ─────────────────────────────────────────── */
	$guard = method_exists($wc, 'order_item_display_meta_value');
	if ($guard) {
		add_filter('woocommerce_order_item_display_meta_value', array($wc, 'order_item_display_meta_value'), 10, 3);
	}
	$legacy = new WC_Order_Item_Product();
	$legacy->set_product_id($product_id);
	$legacy->set_name('Staff fixture');
	$legacy->add_meta_data('_mpwpb_id', $service_id);
	$legacy->add_meta_data('_mpwpb_staff_term_id', $payload);
	$legacy->add_meta_data('Price ', '<span class="woocommerce-Price-amount amount">45</span>');
	$order->add_item($legacy);
	$order->save();
	$display = $shown_meta($legacy);
	$assert(!$is_markup($display['_mpwpb_staff_term_id'] ?? ''), 'saved order: a stored "< div" staff value is shown as text');
	$assert(false !== strpos($display['Price'] ?? '', '<span class="woocommerce-Price-amount amount">'), 'saved order: the plugin\'s own price markup is unchanged');
	$other = new WC_Order_Item_Product();
	$other->set_name('Other product');
	$assert($guard && 'kept' === $wc->order_item_display_meta_value('kept', (object) array('value' => '< b>x'), $other), 'saved order: lines of other products are left alone');

	/* ── 5. A customer's cancellation reason ───────────────────────────────────── */
	$booking_order = wc_create_order(array('customer_id' => $customer));
	$created_orders[] = $booking_order->get_id();
	$booking_item = new WC_Order_Item_Product();
	$booking_item->set_name('Staff fixture');
	$booking_item->add_meta_data('_mpwpb_id', $service_id);
	$booking_order->add_item($booking_item);
	$booking_order->set_status('processing');
	$booking_order->save();
	$booking_id = wp_insert_post(array('post_type' => 'mpwpb_booking', 'post_status' => 'publish', 'post_title' => 'Booking ' . $suffix));
	$created_posts[] = $booking_id;
	update_post_meta($booking_id, 'mpwpb_id', $service_id);
	update_post_meta($booking_id, 'mpwpb_user_id', $customer);
	update_post_meta($booking_id, 'mpwpb_order_id', $booking_order->get_id());
	update_post_meta($booking_id, 'mpwpb_order_status', 'processing');
	update_post_meta($booking_id, 'mpwpb_date', gmdate('Y-m-d', time() + 10 * DAY_IN_SECONDS) . ' 10:00');

	$cancel = static function ($user_id) use ($ajax, $booking_id, $payload) {
		wp_set_current_user($user_id);
		return $ajax('mpwpb_cancel_booking', array('booking_id' => $booking_id, 'reason' => 'Plans changed ' . $payload, 'nonce' => wp_create_nonce('mpwpb_dashboard_nonce')));
	};
	$reply = $cancel($intruder);
	$assert(is_array($reply) && false === $reply['success'] && '' === (string) get_post_meta($booking_id, 'mpwpb_cancellation_status', true), 'cancel: another customer cannot request a cancellation of this booking');
	$reply = $cancel($customer);
	$assert(is_array($reply) && true === $reply['success'], 'cancel: the owner can request a cancellation');
	$notes = $shown_notes($booking_order->get_id());
	$assert(false !== strpos($notes, 'Plans changed') && !$is_markup($notes), 'cancel: the reason shows in the order note as text');
	wp_set_current_user(1);
	$assert(true === MPWPB_Cancellation::approve($booking_id, 'OK ' . $payload), 'cancel: the administrator approves the request');
	$notes = $shown_notes($booking_order->get_id());
	$assert(false !== strpos($notes, 'Customer reason') && !$is_markup($notes), 'cancel: the approval note repeats the reason as text');

	/* ── 6. Cancellation notes saved before the fix ────────────────────────────── */
	$booking_order = wc_get_order($booking_order->get_id());
	$booking_order->add_order_note('Customer requested cancellation. Reason: ' . $payload);
	$assert(!$is_markup($shown_notes($booking_order->get_id())), 'saved order: a stored "< div" note on a booking order is shown as text');
	$plain_order = wc_create_order();
	$created_orders[] = $plain_order->get_id();
	$plain_order->add_order_note('Note < b>kept</b>');
	$assert(false !== strpos(implode('', wp_list_pluck(wc_get_order_notes(array('order_id' => $plain_order->get_id())), 'content')), '< b>kept'), 'saved order: notes on orders without a booking are left alone');
} finally {
	$_POST = $_REQUEST = array();
	if (WC()->cart) {
		WC()->cart->empty_cart();
	}
	wp_set_current_user(1);
	foreach ($created_orders as $id) {
		$o = wc_get_order($id);
		if ($o) {
			$o->delete(true);
		}
	}
	foreach ($created_posts as $id) {
		wp_delete_post($id, true);
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ($created_users as $id) {
		wp_delete_user($id);
	}
	foreach ($saved_options as $option => $value) {
		null === $value ? delete_option($option) : update_option($option, $value);
	}
}

WP_CLI::log(sprintf('%d checks, %d passed, %d failed.', $checks + $failed, $checks, $failed));
if ($failed) {
	WP_CLI::error('Staff id and cancellation reason checks failed.');
}
WP_CLI::success('Staff id and cancellation reason checks passed.');
