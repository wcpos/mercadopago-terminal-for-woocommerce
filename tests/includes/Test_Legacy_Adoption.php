<?php
namespace WCPOS\WooCommercePOS\MercadoPagoTerminal\Tests\Includes;
use WCPOS\WooCommercePOS\MercadoPagoTerminal\Legacy_Adoption;
use WCPOS\WooCommercePOS\MercadoPagoTerminal\Settings;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\MercadoPagoTerminal\Tests\Conformance\Mercado_Pago_Conformance_Fixture as Transport;
require_once __DIR__ . '/Conformance/Mercado_Pago_Conformance_Fixture.php';
class Test_Legacy_Adoption extends \WP_UnitTestCase {
	public static function order_stores(): array { return array( array( false ), array( true ) ); }
	/** @dataProvider order_stores */
	public function test_only_nonfinal_attempts_adopted_once_and_cron_cleared( bool $hpos ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$this->assertSame( $hpos, \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
		$transport = new Transport(); $transport->install();
		try {
			$orders = array();
			foreach ( array( 'created', 'processed', '' ) as $index => $status ) {
				$order = wc_create_order(); $order->set_total( '24.00' ); $order->set_currency( 'EUR' );
				$order->update_meta_data( Legacy_Adoption::META_CURRENT_MP_ORDER_ID, 'ORDlegacy' . $index );
				$order->update_meta_data( Legacy_Adoption::META_CURRENT_STATUS, $status ); $order->save(); $orders[] = $order;
			}
			update_option( 'mptfwc_version', '0.1.0' );
			wp_schedule_single_event( time() + 60, 'mptfwc_reconcile_stale_payments' );
			Legacy_Adoption::upgrade();
			$this->assertSame( '1.0.0', get_option( 'mptfwc_version' ) );
			$this->assertFalse( wp_next_scheduled( 'mptfwc_reconcile_stale_payments' ) );
			$first = array();
			foreach ( $orders as $index => $order ) {
				$fresh = wc_get_order( $order->get_id() ); $rows = Ledger::instance()->read( $fresh ); $first[] = $rows;
				$this->assertCount( 1 === $index ? 0 : 1, $rows );
				$this->assertSame( 'ORDlegacy' . $index, $fresh->get_meta( Legacy_Adoption::META_CURRENT_MP_ORDER_ID ) );
				if ( $rows ) {
					$this->assertSame( 'pending', $rows[0]['status'] ); $this->assertSame( '24.00', $rows[0]['amount'] );
					$this->assertSame( 'EUR', $rows[0]['currency'] ); $this->assertSame( 'webview', $rows[0]['source'] );
				}
			}
			Legacy_Adoption::upgrade();
			// Even a repeated upgrade after a version-option loss must not duplicate the charge.
			delete_option( 'mptfwc_version' ); Legacy_Adoption::upgrade();
			foreach ( $orders as $index => $order ) { $this->assertSame( $first[ $index ], Ledger::instance()->read( wc_get_order( $order->get_id() ) ) ); }
			$this->assertSame( array(), $transport->transcript() );
		} finally { $transport->uninstall(); }
	}
	private static function legacy_order( string $ref ): \WC_Order {
		$order = wc_create_order(); $order->set_total( '24.00' ); $order->set_currency( 'EUR' );
		$order->update_meta_data( Legacy_Adoption::META_CURRENT_MP_ORDER_ID, $ref );
		$order->update_meta_data( Legacy_Adoption::META_CURRENT_STATUS, 'created' ); $order->save();
		return $order;
	}
	/** @dataProvider order_stores */
	public function test_an_order_paid_in_storage_behind_a_cached_unpaid_copy_is_not_adopted( bool $hpos ): void {
		global $wpdb;
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$transport = new Transport(); $transport->install();
		try {
			$id = self::legacy_order( 'ORDpaidelsewhere' )->get_id();
			// This request caches the order unpaid; then another request's paid status lands in storage.
			$this->assertFalse( wc_get_order( $id )->is_paid() );
			$s = Order_Meta_Store::schema();
			$wpdb->query( $wpdb->prepare( "UPDATE {$s['orders']} SET {$s['status']} = 'wc-processing' WHERE {$s['id']} = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.
			$this->assertFalse( wc_get_order( $id )->is_paid(), 'Precondition: a plain wc_get_order() still reads the cached unpaid copy.' );
			update_option( 'mptfwc_version', '0.1.0' ); delete_option( 'mptfwc_adoption_offset' );
			Legacy_Adoption::upgrade();
			$this->assertSame( '1.0.0', get_option( 'mptfwc_version' ) );
			$this->assertCount( 0, Ledger::instance()->read( Ledger::instance()->fresh( $id ) ), 'A paid order gets no pending row.' );
			$this->assertSame( array(), $transport->transcript() );
		} finally { $transport->uninstall(); }
	}
	/** @dataProvider order_stores */
	public function test_an_attempt_another_request_adopted_behind_this_requests_caches_is_not_adopted_twice( bool $hpos ): void {
		global $wpdb;
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$transport = new Transport(); $transport->install();
		try {
			$id = self::legacy_order( 'ORDadoptedelsewhere' )->get_id();
			$s = Order_Meta_Store::schema();
			$meta_rows = function () use ( $wpdb, $s, $id ): array {
				return $wpdb->get_results( $wpdb->prepare( "SELECT {$s['meta_id']} AS id, meta_key, meta_value FROM {$s['meta']} WHERE {$s['owner']} = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.
			};
			$option_rows = function () use ( $wpdb ): array {
				return $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE '\\_wcpos\\_pro\\_adopted\\_action\\_%'", ARRAY_A );
			};
			// The other request's adoption, captured from storage and taken back out of it.
			$meta_before = array_column( $meta_rows(), 'id' ); $options_before = array_column( $option_rows(), 'option_name' );
			update_option( 'mptfwc_version', '0.1.0' ); delete_option( 'mptfwc_adoption_offset' );
			Legacy_Adoption::upgrade();
			$this->assertCount( 1, Ledger::instance()->read( Ledger::instance()->fresh( $id ) ) );
			$landed_meta = array_values( array_filter( $meta_rows(), static function ( $row ) use ( $meta_before ) { return ! in_array( $row['id'], $meta_before, true ); } ) );
			$landed_options = array_values( array_filter( $option_rows(), static function ( $row ) use ( $options_before ) { return ! in_array( $row['option_name'], $options_before, true ); } ) );
			$this->assertNotEmpty( $landed_meta ); $this->assertCount( 1, $landed_options );
			foreach ( $landed_meta as $row ) { $wpdb->delete( $s['meta'], array( $s['meta_id'] => $row['id'] ) ); }
			$wpdb->delete( $wpdb->options, array( 'option_name' => $landed_options[0]['option_name'] ) );
			Order_Meta_Store::forget( $id ); wp_cache_delete( $landed_options[0]['option_name'], 'options' ); wp_cache_delete( 'notoptions', 'options' );
			// This request reads the order and the adoption lookup before the other request's adoption lands.
			$this->assertCount( 0, Ledger::instance()->read( wc_get_order( $id ) ) );
			$this->assertNull( wcpos_pro_payment_id_for_action( 'mercadopago', 'ORDadoptedelsewhere' ) );
			foreach ( $landed_meta as $row ) { $wpdb->insert( $s['meta'], array( $s['owner'] => $id, 'meta_key' => $row['meta_key'], 'meta_value' => $row['meta_value'] ) ); }
			$wpdb->insert( $wpdb->options, $landed_options[0] );
			$this->assertCount( 0, Ledger::instance()->read( wc_get_order( $id ) ), 'Precondition: a plain wc_get_order() still reads the cached copy without the row.' );
			$this->assertNull( wcpos_pro_payment_id_for_action( 'mercadopago', 'ORDadoptedelsewhere' ), 'Precondition: the lookup is still the cached miss.' );
			update_option( 'mptfwc_version', '0.1.0' ); delete_option( 'mptfwc_adoption_offset' );
			Legacy_Adoption::upgrade();
			$this->assertSame( '1.0.0', get_option( 'mptfwc_version' ) );
			$this->assertCount( 1, Ledger::instance()->read( Ledger::instance()->fresh( $id ) ), 'The other request\'s row is the only one.' );
			$this->assertSame( array(), $transport->transcript() );
		} finally { $transport->uninstall(); }
	}
	/** @dataProvider order_stores */
	public function test_an_adoption_pro_throws_on_is_logged_final_and_the_upgrade_finishes( bool $hpos ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$transport = new Transport(); $transport->install();
		$orders = array();
		foreach ( array( 'ORDbroken', 'ORDfine' ) as $ref ) {
			$order = wc_create_order(); $order->set_total( '24.00' ); $order->set_currency( 'EUR' );
			$order->update_meta_data( Legacy_Adoption::META_CURRENT_MP_ORDER_ID, $ref );
			$order->update_meta_data( Legacy_Adoption::META_CURRENT_STATUS, 'created' ); $order->save(); $orders[] = $order;
		}
		// A stored ledger Free cannot decode: its locked write throws Ledger_Persistence_Exception out of
		// wcpos_pro_adopt_legacy_attempt(). Written past the order object, as storage damage would be.
		global $wpdb;
		$schema = \WCPOS\WooCommercePOS\Services\Order_Meta_Store::schema();
		$wpdb->insert( $schema['meta'], array( $schema['owner'] => $orders[0]->get_id(), 'meta_key' => Ledger::META_KEY, 'meta_value' => '{"schema":"damaged"}' ) );
		$old_logger = wc_get_logger();
		$logger = $this->getMockBuilder( \WC_Logger::class )->setConstructorArgs( array( array(), 'debug' ) )->onlyMethods( array( 'error' ) )->getMock();
		$logger->expects( $this->once() )->method( 'error' )->with(
			$this->callback( static function ( $message ) use ( $orders ) { return false !== strpos( $message, 'order ' . $orders[0]->get_id() . ':' ) && false !== strpos( $message, 'mptfwc_adoption_failed' ); } ),
			$this->equalTo( array( 'source' => 'mercadopago-terminal' ) )
		);
		$logging = static function () use ( &$logger ) { return $logger; };
		add_filter( 'woocommerce_logging_class', $logging );
		try {
			update_option( 'mptfwc_version', '0.1.0' ); delete_option( 'mptfwc_adoption_offset' );
			Legacy_Adoption::upgrade();
			// Final for that order, as any other refusal: the offset moves past it and the short page completes.
			$this->assertFalse( get_option( 'mptfwc_adoption_offset' ) );
			$this->assertSame( '1.0.0', get_option( 'mptfwc_version' ) );
			$this->assertCount( 1, Ledger::instance()->read( wc_get_order( $orders[1]->get_id() ) ) );
			$this->assertSame( array(), $transport->transcript() );
		} finally {
			$logger = $old_logger; wc_get_logger(); remove_filter( 'woocommerce_logging_class', $logging );
			$transport->uninstall();
		}
	}
	/** @dataProvider order_stores */
	public function test_thirty_legacy_orders_hold_page_on_busy_lock_then_all_adopt( bool $hpos ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$transport = new Transport(); $transport->install();
		$orders = array();
		for ( $i = 0; $i < 30; ++$i ) {
			$order = wc_create_order(); $order->set_total( '24.00' ); $order->set_currency( 'EUR' );
			$order->update_meta_data( Legacy_Adoption::META_CURRENT_MP_ORDER_ID, 'ORDpage' . $i );
			$order->update_meta_data( Legacy_Adoption::META_CURRENT_STATUS, 'created' ); $order->save(); $orders[] = $order;
		}
		$lock = new \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock();
		$this->assertTrue( $lock->acquire( $orders[0]->get_id() ) );
		// Isolate init: repeating all of WordPress init reruns unrelated Free migrations.
		global $wp_filter;
		$old_init = $wp_filter['init'];
		$wp_filter['init'] = new \WP_Hook();
		$old_logger = wc_get_logger();
		$logger = $this->getMockBuilder( \WC_Logger::class )->setConstructorArgs( array( array(), 'debug' ) )->onlyMethods( array( 'error' ) )->getMock();
		$logger->expects( $this->once() )->method( 'error' )->with(
			$this->callback( static function ( $message ) use ( $orders ) { return false !== strpos( $message, (string) $orders[0]->get_id() ) && false !== strpos( $message, 'wcpos_payment_locked' ); } ),
			$this->equalTo( array( 'source' => 'mercadopago-terminal' ) )
		);
		$logging = static function () use ( &$logger ) { return $logger; };
		add_filter( 'woocommerce_logging_class', $logging );
		try {
			update_option( 'mptfwc_version', '0.1.0' ); delete_option( 'mptfwc_adoption_offset' );
			\WCPOS\WooCommercePOS\MercadoPagoTerminal\init();
			$this->assertSame( 20, has_action( 'init', array( Legacy_Adoption::class, 'upgrade' ) ) );
			do_action( 'init' );
			// A busy lock clears, so the page is held for the next init rather than skipped.
			$this->assertSame( 0, (int) get_option( 'mptfwc_adoption_offset', 0 ) );
			$this->assertSame( '0.1.0', get_option( 'mptfwc_version' ) );
			$this->assertCount( 0, Ledger::instance()->read( wc_get_order( $orders[0]->get_id() ) ) );
			$lock->release( $orders[0]->get_id() );
			for ( $calls = 0; $calls < 4 && '1.0.0' !== get_option( 'mptfwc_version' ); ++$calls ) { do_action( 'init' ); }
			$this->assertFalse( get_option( 'mptfwc_adoption_offset' ) );
			$this->assertSame( '1.0.0', get_option( 'mptfwc_version' ) );
			foreach ( $orders as $order ) { $this->assertCount( 1, Ledger::instance()->read( wc_get_order( $order->get_id() ) ) ); }
			$this->assertSame( array(), $transport->transcript() );
		} finally {
			$lock->release( $orders[0]->get_id() );
			$wp_filter['init'] = $old_init;
			$logger = $old_logger; wc_get_logger(); remove_filter( 'woocommerce_logging_class', $logging );
			$transport->uninstall();
		}
	}
}
