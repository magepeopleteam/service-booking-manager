<?php
/**
 * Isolated WooCommerce session handler for mobile-app checkout handoffs.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_WC_Session' ) && class_exists( 'WC_Session_Handler' ) ) {
	class MPWPB_App_WC_Session extends WC_Session_Handler {
		public function get_customer_unique_id() {
			return MPWPB_App_Checkout::wc_customer_id();
		}

		public function set_customer_session_cookie( $set ) {
			if ( $set ) {
				parent::set_customer_session_cookie( true );
			}
		}
	}
}
