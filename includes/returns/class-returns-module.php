<?php
/**
 * Contains the Returns_Module bootstrap.
 *
 * @package Hezarfen\Inc\Returns
 */

namespace Hezarfen\Inc\Returns;

use Hezarfen\Inc\Returns\Core\Return_Eligibility;
use Hezarfen\Inc\Returns\Core\Return_Event_Repository;
use Hezarfen\Inc\Returns\Core\Return_Policy_Resolver;
use Hezarfen\Inc\Returns\Core\Return_Reasons;
use Hezarfen\Inc\Returns\Core\Return_Repository;
use Hezarfen\Inc\Returns\Core\Return_Service;
use Hezarfen\Inc\Returns\Core\Return_Settings;
use Hezarfen\Inc\Returns\Core\Returns_Schema;
use Hezarfen\Inc\Returns\Shipping\Return_Shipping_Registry;

defined( 'ABSPATH' ) || exit();

/**
 * Composition root of the returns module.
 *
 * Owns the object graph and the wiring; it is the only class that knows
 * which concrete implementation satisfies which contract. Everything else
 * receives its collaborators through the constructor.
 */
class Returns_Module {

	/**
	 * The contract this module offers add-ons, as a whole number.
	 *
	 * Hezarfen Pro extends the module from another codebase, updated on its
	 * own schedule: it implements the provider interfaces, calls into the
	 * service and the settings, and reads Return_Request. Both plugins are
	 * updated independently, so any pair of versions can meet on a store.
	 *
	 * Merely checking that the module exists cannot tell an add-on whether
	 * the module is one it understands, so the module says so out loud.
	 * Raise this whenever the surface an add-on touches changes in a way
	 * that would break one written against the previous number -- a renamed
	 * or removed public method, a changed signature or return shape, a
	 * dropped filter, a renamed setting field id the injector looks for.
	 * Adding something new breaks nobody and needs no bump.
	 */
	const API_VERSION = 1;

	/**
	 * The oldest contract this module still honours.
	 *
	 * Raise it when support for an older add-on is genuinely dropped -- the
	 * moment a removal makes it impossible to serve one. Keeping this behind
	 * API_VERSION is what lets a Pro written against an earlier contract keep
	 * working instead of being locked out for being merely older.
	 */
	const API_MIN_COMPAT = 1;

	/**
	 * Singleton instance.
	 *
	 * @var Returns_Module|null
	 */
	private static $instance = null;

	/**
	 * The contract this module currently offers.
	 *
	 * Static and side-effect free: an add-on has to be able to ask before
	 * deciding whether it may boot, which is long before the module has
	 * built anything.
	 *
	 * @return int
	 */
	public static function api_version() {
		return self::API_VERSION;
	}

	/**
	 * The oldest contract this module still honours.
	 *
	 * @return int
	 */
	public static function api_min_compat() {
		return self::API_MIN_COMPAT;
	}

	/**
	 * Lazily built services keyed by name.
	 *
	 * @var array<string, mixed>
	 */
	private $services = array();

	/**
	 * Policy that may hold new requests for review; null approves them all.
	 *
	 * @var Core\Return_Approval_Policy_Interface|null
	 */
	private $approval_policy = null;

	/**
	 * Returns the shared instance.
	 *
	 * @return Returns_Module
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Loads the module and hooks it into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		$module = self::instance();

		$module->define_constants();
		$module->load_files();

		// The settings screen must exist even while the feature is off,
		// otherwise the merchant has no way to switch it on.
		add_action( 'init', array( $module, 'on_init' ), 15 );

		// Personal data outlives the switch: a store that tried returns and
		// turned them off still holds the addresses, and a customer's export
		// or erasure request must still reach them.
		new Core\Return_Privacy();

		if ( is_admin() ) {
			new Admin\Returns_Settings();
		}
	}

	/**
	 * Runs the schema check and boots the customer facing pieces once the
	 * feature is enabled.
	 *
	 * @return void
	 */
	public function on_init() {
		if ( ! Return_Settings::is_enabled() ) {
			return;
		}

		Returns_Schema::maybe_install();

		new Frontend\My_Account_Returns( $this );
		new Frontend\Return_Form_Handler( $this );
		new Frontend\Return_Assets();
		new Frontend\Return_Address_Ajax();
		new Emails\Return_Emails();
		new Shipping\Carrier_Sync( $this );
		new Core\Return_Order_Sync();
		new Compat\Legacy_Pro_Hepsijet_Return();

		if ( is_admin() ) {
			new Admin\Returns_Admin( $this );
			new Admin\Order_Returns_Panel( $this );
		}

		/**
		 * Fires once the returns module is fully booted.
		 *
		 * Add-ons register their reason, policy and shipping providers on
		 * this action.
		 *
		 * @param Returns_Module $module The module instance.
		 */
		do_action( 'hezarfen_returns_loaded', $this );
	}

	/**
	 * Defines the module's path constants.
	 *
	 * @return void
	 */
	private function define_constants() {
		if ( ! defined( 'HEZARFEN_RETURNS_PATH' ) ) {
			define( 'HEZARFEN_RETURNS_PATH', WC_HEZARFEN_UYGULAMA_YOLU . 'includes/returns/' );
		}

		if ( ! defined( 'HEZARFEN_RETURNS_TEMPLATE_PATH' ) ) {
			define( 'HEZARFEN_RETURNS_TEMPLATE_PATH', WC_HEZARFEN_UYGULAMA_YOLU . 'templates/' );
		}

		if ( ! defined( 'HEZARFEN_RETURNS_ASSETS_URL' ) ) {
			define( 'HEZARFEN_RETURNS_ASSETS_URL', WC_HEZARFEN_UYGULAMA_URL . 'assets/returns/' );
		}
	}

	/**
	 * Requires the module's classes.
	 *
	 * @return void
	 */
	private function load_files() {
		$files = array(
			'core/class-returns-schema.php',
			'core/class-return-settings.php',
			'core/class-return-status.php',
			'core/class-return-features.php',
			'core/trait-hydrates-props.php',
			'core/class-return-pickup-address.php',
			'core/class-return-item.php',
			'core/class-return-event.php',
			'core/class-return-request.php',
			'core/interface-return-approval-policy.php',
			'core/interface-return-repository.php',
			'core/class-return-repository.php',
			'core/class-return-event-repository.php',
			'core/interface-return-reason-provider.php',
			'core/class-default-reason-provider.php',
			'core/class-return-reasons.php',
			'core/class-return-policy.php',
			'core/interface-return-policy-provider.php',
			'core/class-global-return-policy-provider.php',
			'core/class-return-policy-resolver.php',
			'core/class-return-eligibility.php',
			'core/class-return-privacy.php',
			'core/class-return-refunds.php',
			'core/class-return-service.php',
			'core/class-return-order-sync.php',
			'shipping/interface-return-shipping-method.php',
			'shipping/interface-return-shipping-customer-copy.php',
			'shipping/class-customer-ships-method.php',
			'shipping/class-kargokit-return-method.php',
			'shipping/class-return-shipping-registry.php',
			'shipping/class-carrier-sync.php',
			'frontend/class-return-assets.php',
			'frontend/class-return-access.php',
			'frontend/class-return-address-ajax.php',
			'frontend/class-return-form-handler.php',
			'frontend/class-my-account-returns.php',
			'compat/class-legacy-pro-hepsijet-return.php',
			// The e-mail classes extend WC_Email, which WooCommerce only
			// loads once the mailer boots, so they are required inside the
			// `woocommerce_email_classes` filter instead of here.
			'emails/class-return-emails.php',
			'admin/class-returns-pro-teasers.php',
			'admin/class-returns-settings.php',
			'template-functions.php',
		);

		if ( is_admin() ) {
			$files[] = 'admin/class-returns-list-table.php';
			$files[] = 'admin/class-returns-admin.php';
			$files[] = 'admin/class-order-returns-panel.php';
		}

		foreach ( $files as $file ) {
			require_once HEZARFEN_RETURNS_PATH . $file;
		}
	}

	/**
	 * Request store.
	 *
	 * @return Core\Return_Repository_Interface
	 */
	public function repository() {
		if ( ! isset( $this->services['repository'] ) ) {
			/**
			 * Filters the repository implementation the module uses.
			 *
			 * @param Core\Return_Repository_Interface $repository Default wpdb backed repository.
			 */
			$this->services['repository'] = apply_filters( 'hezarfen_returns_repository', new Return_Repository() );
		}

		return $this->services['repository'];
	}

	/**
	 * Timeline store.
	 *
	 * @return Return_Event_Repository
	 */
	public function events() {
		if ( ! isset( $this->services['events'] ) ) {
			$this->services['events'] = new Return_Event_Repository();
		}

		return $this->services['events'];
	}

	/**
	 * Reason registry.
	 *
	 * @return Return_Reasons
	 */
	public function reasons() {
		if ( ! isset( $this->services['reasons'] ) ) {
			$this->services['reasons'] = new Return_Reasons();
		}

		return $this->services['reasons'];
	}

	/**
	 * Policy resolver.
	 *
	 * @return Return_Policy_Resolver
	 */
	public function policies() {
		if ( ! isset( $this->services['policies'] ) ) {
			$this->services['policies'] = new Return_Policy_Resolver();
		}

		return $this->services['policies'];
	}

	/**
	 * Eligibility calculator.
	 *
	 * @return Return_Eligibility
	 */
	public function eligibility() {
		if ( ! isset( $this->services['eligibility'] ) ) {
			$this->services['eligibility'] = new Return_Eligibility( $this->repository(), $this->policies() );
		}

		return $this->services['eligibility'];
	}

	/**
	 * Shipping method registry.
	 *
	 * @return Return_Shipping_Registry
	 */
	public function shipping() {
		if ( ! isset( $this->services['shipping'] ) ) {
			$this->services['shipping'] = new Return_Shipping_Registry();
		}

		return $this->services['shipping'];
	}

	/**
	 * Application service.
	 *
	 * @return Return_Service
	 */
	public function service() {
		if ( ! isset( $this->services['service'] ) ) {
			$this->services['service'] = new Return_Service(
				$this->repository(),
				$this->events(),
				$this->eligibility(),
				$this->reasons(),
				$this->shipping()
			);
		}

		return $this->services['service'];
	}

	/**
	 * Hands the module the policy that decides whether new requests are
	 * approved on creation.
	 *
	 * Free approves every request; holding them for review is Hezarfen
	 * Pro's.
	 *
	 * @internal Pro seam, not a public extension point.
	 *
	 * @param Core\Return_Approval_Policy_Interface $policy Policy.
	 *
	 * @return void
	 */
	public function set_approval_policy( Core\Return_Approval_Policy_Interface $policy ) {
		$this->approval_policy = $policy;
	}

	/**
	 * Whether new requests are approved the moment they are created.
	 *
	 * Yes unless a policy says otherwise: a request only gets this far
	 * after the eligibility checks passed, and making every customer wait
	 * for a person to click "approve" mostly delays the parcel.
	 *
	 * @param Core\Return_Request|null $request The request about to be
	 *                                          approved, or null when asking
	 *                                          about the store in general.
	 *
	 * @return bool
	 */
	public function approves_automatically( $request = null ) {
		return null === $this->approval_policy || $this->approval_policy->approves_automatically( $request );
	}
}
