<?php
/**
 * Contains the Legacy_Pro_Hepsijet_Return compatibility shim.
 *
 * @package Hezarfen\Inc\Returns
 */

namespace Hezarfen\Inc\Returns\Compat;

defined( 'ABSPATH' ) || exit();

/**
 * Keeps an outdated Hezarfen Pro from offering a second return flow.
 *
 * Hezarfen Pro up to 1.17 shipped its own hepsiJET return form on the
 * customer's order page (`HezarfenPro\Hepsijet_Shipment_Return`). From 1.18
 * on, Pro offers hepsiJET as a shipping method of this module instead. A
 * store that updates Hezarfen but not Pro would otherwise show both: the
 * customer could book a courier from Pro's form, and the merchant would
 * never see that return in the returns screen.
 *
 * While this module is enabled, Pro's form is taken off the page. The list
 * of return shipments the customer already booked through it stays, so a
 * pickup that is still pending does not vanish from their order page. The
 * merchant is told to update Pro.
 *
 * Detection looks for Pro's hook itself rather than comparing version
 * numbers, so it only ever acts on a Pro that actually registered the form.
 */
class Legacy_Pro_Hepsijet_Return {

	const LEGACY_CLASS = 'HezarfenPro\\Hepsijet_Shipment_Return';

	const HOOK = 'woocommerce_order_details_after_order_table';

	/**
	 * Pro's legacy form object, once taken off the hook.
	 *
	 * @var object|null
	 */
	private $legacy = null;

	/**
	 * Constructor.
	 *
	 * Runs on `init`, after Pro has registered its hook on `plugins_loaded`.
	 */
	public function __construct() {
		$priority = $this->detach_legacy_form();

		if ( null === $this->legacy ) {
			return;
		}

		add_action( self::HOOK, array( $this, 'render_existing_return_shipments' ), $priority );
		add_action( 'admin_notices', array( $this, 'render_update_pro_notice' ) );
	}

	/**
	 * Removes Pro's legacy form callback and remembers its object.
	 *
	 * @return int Priority the callback was registered at.
	 */
	private function detach_legacy_form() {
		global $wp_filter;

		if ( ! class_exists( self::LEGACY_CLASS, false ) || empty( $wp_filter[ self::HOOK ] ) ) {
			return 10;
		}

		foreach ( $wp_filter[ self::HOOK ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];

				if ( is_array( $function ) && is_a( $function[0], self::LEGACY_CLASS ) && 'render_return_shipments' === $function[1] ) {
					$this->legacy = $function[0];
					remove_action( self::HOOK, $function, $priority );

					return (int) $priority;
				}
			}
		}

		return 10;
	}

	/**
	 * Shows the return shipments the customer already booked through Pro.
	 *
	 * @param \WC_Order $order Order being viewed.
	 *
	 * @return void
	 */
	public function render_existing_return_shipments( $order ) {
		if ( ! $order instanceof \WC_Order
			|| ! function_exists( 'hez_pro_get_return_shipments_by_order_id' )
			|| ! method_exists( $this->legacy, 'render_return_shipment_list' ) ) {
			return;
		}

		$return_shipments = hez_pro_get_return_shipments_by_order_id( $order->get_id() );

		if ( empty( $return_shipments ) ) {
			return;
		}

		$this->legacy->render_return_shipment_list( $order, $return_shipments );
	}

	/**
	 * Tells the merchant why Pro's form is gone and what to do about it.
	 *
	 * @return void
	 */
	public function render_update_pro_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Hezarfen Pro sürümünüz Hezarfen iade yönetimiyle uyumlu değil. Müşterilere iki ayrı iade akışı gösterilmemesi için Pro\'nun eski hepsiJET iade formu gizlendi; müşteriler iade taleplerini Hezarfen iade akışından oluşturuyor. Hezarfen Pro\'yu en son sürüme güncelleyin.', 'hezarfen-for-woocommerce' )
		);
	}
}
