<?php
namespace WCPOS\WooCommercePOS\MercadoPagoTerminal;

use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger_Persistence_Exception;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;

class Legacy_Adoption {
	public const META_CURRENT_MP_ORDER_ID = '_mptfwc_current_mp_order_id';
	public const META_CURRENT_STATUS = '_mptfwc_current_status';
	/** The 0.x attempt statuses still waiting on the terminal. */
	private const LIVE_STATUSES = array( 'created', 'at_terminal', 'action_required', 'creating', '' );
	public static function upgrade(): void {
		if ( version_compare( get_option( 'mptfwc_version', '0' ), '1.0.0', '>=' ) ) { return; }
		wp_clear_scheduled_hook( 'mptfwc_reconcile_stale_payments' );
		$count = 0;
		$offset = (int) get_option( 'mptfwc_adoption_offset', 0 );
		$orders = wc_get_orders( array( 'type' => 'shop_order', 'limit' => 25, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => self::META_CURRENT_MP_ORDER_ID, 'meta_compare' => 'EXISTS' ) );
		foreach ( $orders as $order ) {
			$ref = (string) $order->get_meta( self::META_CURRENT_MP_ORDER_ID );
			if ( '' === $ref || ! in_array( $order->get_meta( self::META_CURRENT_STATUS ), self::LIVE_STATUSES, true ) || wcpos_pro_payment_id_for_action( 'mercadopago', $ref ) ) { continue; }
			$result = Order_Lock::instance()->with_lock( $order->get_id(), static function () use ( $order, $ref ) {
				try {
					// A storage read under the lock, past the copy the page query cached: another request may have
					// paid the order, moved the attempt on, or adopted it since. Pro's adoption reads its rows from
					// this copy, so an attempt adopted meanwhile is found, not adopted twice.
					// Only a paid order is skipped: an unpaid one whose status takes no payment still has a live
					// terminal attempt, and Pro's row is what tracks its outcome.
					$fresh = Ledger::instance()->fresh( $order->get_id() );
					if ( $ref !== (string) $fresh->get_meta( self::META_CURRENT_MP_ORDER_ID ) || ! in_array( $fresh->get_meta( self::META_CURRENT_STATUS ), self::LIVE_STATUSES, true ) || $fresh->is_paid() ) { return true; }
					if ( wcpos_pro_payment_id_for_action( 'mercadopago', $ref ) ) { return true; }
					return wcpos_pro_adopt_legacy_attempt( $fresh, Settings::GATEWAY_ID, $ref, (string) $fresh->get_total(), $fresh->get_currency() );
				} catch ( Ledger_Persistence_Exception $e ) {
					// The order is gone from storage, or Free's ledger write did not land (an unreadable stored ledger,
					// a failed read or save). Thrown out of init it would fail every request on this page; logged
					// below, it is final for the order.
					return new \WP_Error( 'mptfwc_adoption_failed', $e->getMessage() );
				}
			} );
			if ( is_wp_error( $result ) ) {
				wc_get_logger()->error( 'Legacy Mercado Pago adoption failed for order ' . $order->get_id() . ': ' . $result->get_error_code(), array( 'source' => 'mercadopago-terminal' ) );
				// A held lock clears, so stop before the offset moves and rerun this page next init;
				// any other refusal is final for the order and must not wedge the upgrade.
				if ( 'wcpos_payment_locked' === $result->get_error_code() ) { return; }
				continue;
			}
			++$count;
		}
		wc_get_logger()->info( 'Adopted legacy Mercado Pago attempts: ' . $count, array( 'source' => 'mercadopago-terminal' ) );
		update_option( 'mptfwc_adoption_offset', $offset + count( $orders ), false );
		if ( count( $orders ) < 25 ) {
			delete_option( 'mptfwc_adoption_offset' );
			update_option( 'mptfwc_version', '1.0.0', false );
		}
	}
}
