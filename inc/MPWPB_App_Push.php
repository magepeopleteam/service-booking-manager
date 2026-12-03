<?php
/**
 * Expo Push notification dispatch for booking lifecycle events.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

if ( ! class_exists( 'MPWPB_App_Push' ) ) {
	class MPWPB_App_Push {
		public function __construct() {
			add_action( 'mpwpb_cancellation_approved', array( $this, 'on_cancellation_approved' ), 10, 2 );
			add_action( 'mpwpb_cancellation_rejected', array( $this, 'on_cancellation_rejected' ), 10, 2 );
			add_action( 'mpwpb_app_booking_confirmed', array( $this, 'on_booking_confirmed' ), 10, 2 );
			add_action( 'mpwpb_staff_app_status_updated', array( $this, 'on_service_status_updated' ), 10, 2 );
		}

		public static function enabled(): bool {
			$settings = MPWPB_App_Settings::get();
			return 'yes' === $settings['app_push_enabled'];
		}

		public static function send_to_user( int $user_id, string $title, string $body, array $data = array() ): void {
			if ( ! self::enabled() || ! $user_id ) {
				return;
			}
			$tokens = MPWPB_App_Account::tokens_for_user( $user_id );
			if ( empty( $tokens ) ) {
				return;
			}
			$messages = array();
			foreach ( $tokens as $token ) {
				$messages[] = array(
					'to'    => $token,
					'sound' => 'default',
					'title' => wp_strip_all_tags( $title ),
					'body'  => wp_strip_all_tags( $body ),
					'data'  => array_merge( $data, array( 'site_url' => home_url( '/' ) ) ),
				);
			}
			wp_remote_post(
				'https://exp.host/--/api/v2/push/send',
				array(
					'timeout'  => 5,
					'blocking' => false,
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => wp_json_encode( $messages ),
				)
			);
		}

		public function on_booking_confirmed( int $booking_id, int $user_id ): void {
			$service_id = (int) get_post_meta( $booking_id, 'mpwpb_id', true );
			$title      = $service_id ? get_the_title( $service_id ) : __( 'Service Booking', 'service-booking-manager' );
			self::send_to_user(
				$user_id,
				__( 'Booking Confirmed', 'service-booking-manager' ),
				sprintf( __( 'Your appointment for %s is confirmed.', 'service-booking-manager' ), $title ),
				array( 'type' => 'booking', 'booking_id' => $booking_id )
			);
		}

		public function on_cancellation_approved( $booking_id ): void {
			$user_id = (int) get_post_meta( $booking_id, 'mpwpb_user_id', true );
			self::send_to_user(
				$user_id,
				__( 'Cancellation Approved', 'service-booking-manager' ),
				sprintf( __( 'Your cancellation request for booking #%d was approved.', 'service-booking-manager' ), (int) $booking_id ),
				array( 'type' => 'booking', 'booking_id' => (int) $booking_id )
			);
		}

		public function on_cancellation_rejected( $booking_id ): void {
			$user_id = (int) get_post_meta( $booking_id, 'mpwpb_user_id', true );
			self::send_to_user(
				$user_id,
				__( 'Cancellation Update', 'service-booking-manager' ),
				sprintf( __( 'Your cancellation request for booking #%d was declined.', 'service-booking-manager' ), (int) $booking_id ),
				array( 'type' => 'booking', 'booking_id' => (int) $booking_id )
			);
		}

		public function on_service_status_updated( int $booking_id, string $new_status ): void {
			$user_id = (int) get_post_meta( $booking_id, 'mpwpb_user_id', true );
			self::send_to_user(
				$user_id,
				__( 'Appointment Status Updated', 'service-booking-manager' ),
				sprintf( __( 'Booking #%1$d status is now: %2$s.', 'service-booking-manager' ), $booking_id, $new_status ),
				array( 'type' => 'booking', 'booking_id' => $booking_id )
			);
		}
	}
	new MPWPB_App_Push();
}
