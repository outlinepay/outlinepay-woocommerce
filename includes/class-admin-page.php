<?php
/**
 * WooCommerce > OutlinePay: connect, setup, status, self-check, method
 * switches, disconnect.
 *
 * Nothing on this page calls OutlinePay until the merchant connects. After
 * connect, the page shows the setup screen until every local self-check row
 * passes (see Setup): the nine checks, Fix all and Check again. Checkout
 * shows no OutlinePay method until then. After that, the page is the
 * connected view.
 *
 * @package OutlinePay\WooCommerce
 */

namespace OutlinePay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The admin page.
 */
final class Admin_Page {

	const SLUG       = 'outlinepay';
	const CAPABILITY = 'manage_woocommerce';
	const SCRIPT     = 'outlinepay-admin';

	/**
	 * The page's hook suffix, set when the menu is added.
	 *
	 * @var string
	 */
	private static $hook_suffix = '';

	/**
	 * Test seam: returns the Self_Check the page and its handlers use. Null
	 * uses a new Self_Check.
	 *
	 * @var callable|null
	 */
	private static $self_check = null;

	/**
	 * Test seam: receives the redirect URL instead of redirecting. It must
	 * not return (a test throws from it). Null redirects and exits.
	 *
	 * @var callable|null
	 */
	private static $redirect = null;

	/**
	 * Hooks the page and its form handlers.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( self::class, 'menu' ), 60 );
		add_action( 'admin_post_outlinepay_connect', array( self::class, 'connect' ) );
		add_action( 'admin_post_outlinepay_disconnect', array( self::class, 'disconnect' ) );
		add_action( 'admin_post_outlinepay_save_settings', array( self::class, 'save_settings' ) );
		add_action( 'admin_post_outlinepay_methods', array( self::class, 'save_methods' ) );
		add_action( 'admin_post_outlinepay_copy_separate', array( self::class, 'copy_separate' ) );
		add_action( 'admin_post_outlinepay_copy_moved', array( self::class, 'copy_moved' ) );
		add_action( 'admin_post_outlinepay_self_check', array( self::class, 'self_check' ) );
		add_action( 'admin_post_outlinepay_self_check_email', array( self::class, 'save_self_check_email' ) );
		add_action( 'admin_post_outlinepay_run_jobs', array( self::class, 'run_jobs' ) );
		add_action( 'admin_post_outlinepay_set_currency', array( self::class, 'set_currency' ) );
		add_action( 'admin_post_outlinepay_fix_all', array( self::class, 'fix_all' ) );
		add_action( 'admin_post_outlinepay_shopper_cancel', array( self::class, 'save_shopper_cancel' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_notices', array( self::class, 'copy_notice' ) );
		add_action( 'admin_notices', array( self::class, 'activation_notice' ) );
		add_action( 'admin_init', array( Site_Identity::class, 'ensure_saved' ) );
		add_action( 'admin_init', array( self::class, 'redirect_gateway_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OUTLINEPAY_PLUGIN_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Sends clicks on WooCommerce > Settings > Payments > Manage for any
	 * OutlinePay gateway straight to the OutlinePay page.
	 *
	 * @return void
	 */
	public static function redirect_gateway_settings() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing read-only query args to the OutlinePay page.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'wc-settings' !== $page || 'checkout' !== $tab || null === Settings::method_for_gateway( $section ) ) {
			return;
		}
		self::redirect( self::url() );
	}

	/**
	 * URL of the page.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Adds the submenu under WooCommerce.
	 *
	 * @return void
	 */
	public static function menu() {
		self::$hook_suffix = (string) add_submenu_page(
			'woocommerce',
			__( 'OutlinePay', 'outlinepay-for-woocommerce' ),
			__( 'OutlinePay', 'outlinepay-for-woocommerce' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * The copy-code script and the page's styles, on this page only. Plain
	 * files, no build step.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ) {
		if ( '' === self::$hook_suffix || self::$hook_suffix !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/admin.js', OUTLINEPAY_PLUGIN_FILE ), array(), OUTLINEPAY_VERSION, true );
		wp_enqueue_style( self::SCRIPT, plugins_url( 'assets/css/admin.css', OUTLINEPAY_PLUGIN_FILE ), array(), OUTLINEPAY_VERSION );
		if ( Brand::connected() ) {
			// Accent color reflects the saved brand and refreshes on the next load if changed during render().
			$accent = Brand::accent();
			if ( null !== $accent ) {
				$escaped_accent = esc_attr( $accent );
				$escaped_fg     = esc_attr( Brand::accent_foreground( $accent ) );
				$inline_css     = '.outlinepay-admin{--outlinepay-accent:' . $escaped_accent . ';--outlinepay-accent-fg:' . $escaped_fg . '}'
					. '.outlinepay-admin .button-primary{background:' . $escaped_accent . ';border-color:' . $escaped_accent . ';color:var(--outlinepay-accent-fg,#fff)}'
					. '.outlinepay-admin .button-primary:hover,.outlinepay-admin .button-primary:focus{background:' . $escaped_accent . ';border-color:' . $escaped_accent . ';color:var(--outlinepay-accent-fg,#fff);filter:brightness(.92)}';
				wp_add_inline_style( self::SCRIPT, $inline_css );
			}
		}
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'outlinepay-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Handles the connect form.
	 *
	 * @return void
	 */
	public static function connect() {
		self::require_capability();
		check_admin_referer( 'outlinepay_connect' );
		$code = isset( $_POST['outlinepay_connect_code'] ) ? sanitize_text_field( wp_unslash( $_POST['outlinepay_connect_code'] ) ) : '';
		$code = preg_replace( '/[^A-Za-z0-9_]/', '', $code );
		if ( '' === $code ) {
			self::back( 'code_missing' );
		}

		try {
			$installation = ( new Api_Client() )->connect( $code, home_url( '/' ), Settings::callback_url(), Settings::platform_versions() );
		} catch ( Api_Error $error ) {
			self::back( self::connect_error( $error ) );
		}

		if ( empty( $installation['token'] ) || empty( $installation['signing_secret'] ) ) {
			Logger::error( 'Connect answer had no credentials' );
			self::back( 'connect_failed' );
		}

		self::finish_connect( $installation );
		self::back( 'connected' );
	}

	/**
	 * Saves a successful connect and fetches the methods so checkout has them
	 * right away.
	 *
	 * @param array $installation Connect answer, with token and signing_secret.
	 * @return void
	 */
	public static function finish_connect( array $installation ) {
		// Drop per-installation state from any earlier connection.
		delete_option( Setup::OPTION_DONE );
		delete_option( Self_Check::OPTION_LAST );
		delete_option( Self_Check::OPTION_DAILY );
		delete_option( Self_Check::OPTION_EMAILED_AT );
		delete_option( Scheduler::OPTION_CURSOR );
		delete_option( Scheduler::OPTION_FAILURES );
		// The version goes first: a request that lands while the connection is
		// being saved must not mistake this fresh connect for an upgrade
		// (see Setup::upgrade).
		update_option( Settings::OPTION_VERSION, OUTLINEPAY_VERSION, false );
		Credentials::save( $installation['token'], $installation['signing_secret'] );
		Site_Identity::remember_current();
		unset( $installation['token'], $installation['signing_secret'] );
		Settings::save_installation( $installation );
		Logger::info( 'Store connected', array( 'status' => isset( $installation['status'] ) ? $installation['status'] : '' ) );

		if ( ! Scheduler::refresh_methods() ) {
			// The background job tries again in a moment.
			Scheduler::queue_methods_refresh();
		}
		Scheduler::schedule_recurring();
	}

	/**
	 * Handles the disconnect form. The server is told first, best effort.
	 *
	 * @return void
	 */
	public static function disconnect() {
		self::require_capability();
		check_admin_referer( 'outlinepay_disconnect' );
		// Never from a copy of the store: that would revoke the live store's connection.
		if ( Credentials::present() && ! Site_Identity::is_copy() ) {
			try {
				( new Api_Client() )->disconnect();
			} catch ( Api_Error $error ) {
				// The token may already be revoked. Local cleanup goes ahead.
				Logger::warning( 'Disconnect not confirmed by the server', array( 'code' => $error->get_error_code() ) );
			}
		}
		Settings::clear_connection();
		Scheduler::unschedule_all();
		self::back( 'disconnected' );
	}

	/**
	 * "Connect this copy separately": removes the copied connection from this
	 * site only. OutlinePay is not told, so the live store keeps working.
	 *
	 * @return void
	 */
	public static function copy_separate() {
		self::require_capability();
		check_admin_referer( 'outlinepay_copy_separate' );
		if ( ! Site_Identity::is_copy() ) {
			self::back( 'copy_none' );
		}
		Site_Identity::forget_copied_connection();
		self::back( 'copy_cleared' );
	}

	/**
	 * "I moved my store to this address", after the confirm step.
	 *
	 * @return void
	 */
	public static function copy_moved() {
		self::require_capability();
		check_admin_referer( 'outlinepay_copy_moved' );
		if ( ! Site_Identity::is_copy() ) {
			self::back( 'copy_none' );
		}
		$updated = Site_Identity::accept_move();
		Scheduler::schedule_recurring();
		self::back( $updated ? 'moved' : 'moved_callback_failed' );
	}

	/**
	 * Persistent notice on every admin page (except the OutlinePay page) while
	 * the store is not connected.
	 *
	 * @return void
	 */
	public static function activation_notice() {
		if ( ! current_user_can( self::CAPABILITY ) || ! empty( Settings::installation() ) || Credentials::present() || Credentials::unreadable() || Site_Identity::is_copy() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which page is showing.
		if ( isset( $_GET['page'] ) && self::SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		echo '<div class="notice notice-info outlinepay-activated"><p>' . esc_html__( 'OutlinePay is active. Paste your connect code to start taking payments.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::url( array( 'focus' => 'connect_code' ) ) ) . '">' . esc_html__( 'Connect OutlinePay', 'outlinepay-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * Admin notice on every admin page while this site looks like a copy.
	 * The OutlinePay page shows its own banner instead.
	 *
	 * @return void
	 */
	public static function copy_notice() {
		if ( ! current_user_can( self::CAPABILITY ) || ! Site_Identity::is_copy() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which page is showing.
		if ( isset( $_GET['page'] ) && self::SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		echo '<div class="notice notice-error outlinepay-copy-notice">';
		self::copy_text();
		echo '<p><a class="button button-primary" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open the OutlinePay page', 'outlinepay-for-woocommerce' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * The copy explanation, shared by the notice and the banner.
	 *
	 * @return void
	 */
	private static function copy_text() {
		echo '<p><strong>' . esc_html__( 'This looks like a copy of your store.', 'outlinepay-for-woocommerce' ) . '</strong></p>';
		self::copy_details();
	}

	/**
	 * The two address and status sentences explaining a copied store.
	 *
	 * @return void
	 */
	private static function copy_details() {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: address the store was connected at, 2: this site's address. */
				__( 'It was connected at %1$s. This site is %2$s.', 'outlinepay-for-woocommerce' ),
				Site_Identity::saved(),
				Site_Identity::current()
			)
		) . '</p>';
		echo '<p>' . esc_html__( 'OutlinePay is off here, so this copy cannot take real payments.', 'outlinepay-for-woocommerce' ) . '</p>';
	}

	/**
	 * The banner and the two ways out, on the OutlinePay page.
	 *
	 * @return void
	 */
	private static function render_copy_banner() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: shows the confirm step, which posts with its own nonce.
		$confirm = isset( $_GET['outlinepay_confirm_move'] );
		self::card_open(
			__( 'This looks like a copy of your store.', 'outlinepay-for-woocommerce' ),
			array(
				'class' => 'outlinepay-card-warn outlinepay-copy-banner',
				'pill'  => self::pill( __( 'Payments paused', 'outlinepay-for-woocommerce' ), 'warn' ),
			)
		);
		self::copy_details();

		if ( $confirm ) {
			echo '<div class="outlinepay-copy-confirm">';
			echo '<h3>' . esc_html__( 'Confirm the move', 'outlinepay-for-woocommerce' ) . '</h3>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: this site's address. */
					__( 'Only confirm if %s is now your real store.', 'outlinepay-for-woocommerce' ),
					Site_Identity::current()
				)
			) . '</p>';
			echo '<p>' . esc_html__( 'Payments turn back on at this address. OutlinePay sends payment updates to this address from now on.', 'outlinepay-for-woocommerce' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="outlinepay-action-bar">';
			wp_nonce_field( 'outlinepay_copy_moved' );
			echo '<input type="hidden" name="action" value="outlinepay_copy_moved">';
			submit_button( __( 'Yes, my store moved here', 'outlinepay-for-woocommerce' ), 'primary', 'submit', false );
			echo '<a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'outlinepay-for-woocommerce' ) . '</a>';
			echo '</form>';
			echo '</div>';
			self::card_close();
			return;
		}

		echo '<div class="outlinepay-copy-choices">';
		echo '<div class="outlinepay-copy-choice">';
		echo '<h3>' . esc_html__( 'Connect this copy separately', 'outlinepay-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'This removes the copied connection from this site only. Your live store keeps working. You can then connect this site with its own connect code.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'outlinepay_copy_separate' );
		echo '<input type="hidden" name="action" value="outlinepay_copy_separate">';
		submit_button( __( 'Connect this copy separately', 'outlinepay-for-woocommerce' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '</div>';

		echo '<div class="outlinepay-copy-choice">';
		echo '<h3>' . esc_html__( 'I moved my store to this address', 'outlinepay-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'Choose this if this site is now your real store.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<p class="outlinepay-choice-action"><a class="button" href="' . esc_url( self::url( array( 'outlinepay_confirm_move' => '1' ) ) ) . '">' . esc_html__( 'I moved my store to this address', 'outlinepay-for-woocommerce' ) . '</a></p>';
		echo '</div>';
		echo '</div>';
		self::card_close();
	}

	/**
	 * "Run check": runs the self-check with trigger page and comes back to
	 * the page, which shows the stored result.
	 *
	 * OutlinePay takes one run a minute. Another run may have just happened
	 * without the merchant: a run queued by a change (see Self_Check_Watch)
	 * runs on the admin page load that shows this button. Then the click
	 * still gets fresh local rows and OutlinePay's rows from under a minute
	 * ago, the same as a new run: the page says the check finished. It says
	 * a check ran less than a minute ago only when no such rows are there.
	 *
	 * @return void
	 */
	public static function self_check() {
		self::require_capability();
		check_admin_referer( 'outlinepay_self_check' );
		$was_done = Setup::is_done();
		$outcome  = self::engine()->run( Self_Check::TRIGGER_PAGE );
		if ( ! $was_done ) {
			self::back( Setup::is_done() ? 'setup_done' : 'setup_pending' );
		}
		$fresh = ! $outcome['rate_limited'] || Self_Check::answered_recently( $outcome['result'], (int) $outcome['result']['ran_at'] );
		self::back( $fresh ? 'self_check_done' : 'self_check_rate_limited' );
	}

	/**
	 * "Fix all" on the setup screen: every fix the plugin can make itself, in
	 * this request, each only when its check fails. Then the checks run again.
	 * When OutlinePay refuses a second run within a minute, the local rows
	 * are still fresh (see Self_Check::run).
	 *
	 * @return void
	 */
	public static function fix_all() {
		self::require_capability();
		check_admin_referer( 'outlinepay_fix_all' );
		if ( ! Settings::is_connected() ) {
			self::back( 'fix_not_connected' );
		}
		$engine = self::engine();
		$failed = array();
		foreach ( $engine->local() as $check ) {
			if ( ! $check['ok'] ) {
				$failed[ $check['code'] ] = true;
			}
		}
		if ( isset( $failed['store_currency'] ) && ! Settings::provider_takes( get_woocommerce_currency() ) ) {
			Settings::set_store_currency();
		}
		if ( isset( $failed['scheduler_jobs'] ) || isset( $failed['wp_cron'] ) ) {
			Scheduler::schedule_recurring();
			Scheduler::reconcile();
		}
		if ( isset( $failed['scheduler_jobs'] ) || isset( $failed['methods_fresh'] ) ) {
			Scheduler::refresh_methods();
		}
		$was_done = Setup::is_done();
		$engine->run( Self_Check::TRIGGER_PAGE );
		if ( ! $was_done ) {
			self::back( Setup::is_done() ? 'setup_done' : 'setup_pending' );
		}
		self::back( 'self_check_done' );
	}

	/**
	 * The Self_Check to use.
	 *
	 * @return Self_Check
	 */
	private static function engine() {
		return self::$self_check ? call_user_func( self::$self_check ) : new Self_Check();
	}

	/**
	 * Replaces the Self_Check, for tests. Null restores it.
	 *
	 * @param callable|null $factory Returns a Self_Check.
	 * @return void
	 */
	public static function set_self_check( $factory ) {
		self::$self_check = $factory;
	}

	/**
	 * "Run now" on the scheduler_jobs and wp_cron checks: the background
	 * payment check and the method refresh, in this request.
	 *
	 * @return void
	 */
	public static function run_jobs() {
		self::require_capability();
		check_admin_referer( 'outlinepay_run_jobs' );
		if ( ! Settings::is_connected() ) {
			self::back( 'jobs_not_connected' );
		}
		Scheduler::reconcile();
		self::back( Scheduler::refresh_methods() ? 'jobs_ran' : 'jobs_ran_methods_failed' );
	}

	/**
	 * "Set store currency to KRW": the provider's first currency, with its
	 * number of decimals. Only while the store is connected.
	 *
	 * @return void
	 */
	public static function set_currency() {
		self::require_capability();
		check_admin_referer( 'outlinepay_set_currency' );
		if ( ! Settings::is_connected() ) {
			self::back( 'currency_not_connected' );
		}
		Settings::set_store_currency();
		self::back( 'currency_set' );
	}

	/**
	 * Saves payment methods, shopper cancellation and notification settings together.
	 *
	 * @return void
	 */
	public static function save_settings() {
		self::require_capability();
		check_admin_referer( 'outlinepay_save_settings' );
		self::apply_methods_from_post();
		self::apply_shopper_cancel_from_post();
		self::apply_self_check_email_from_post();
		self::back( 'settings_saved' );
	}

	/**
	 * Saves "Email me when a daily check fails".
	 *
	 * @return void
	 */
	public static function save_self_check_email() {
		self::require_capability();
		check_admin_referer( 'outlinepay_self_check_email' );
		self::apply_self_check_email_from_post();
		self::back( 'self_check_email_saved' );
	}

	/**
	 * Saves "Let shoppers cancel their own paid orders" and its statuses.
	 *
	 * @return void
	 */
	public static function save_shopper_cancel() {
		self::require_capability();
		check_admin_referer( 'outlinepay_shopper_cancel' );
		self::apply_shopper_cancel_from_post();
		self::back( 'shopper_cancel_saved' );
	}

	/**
	 * Handles the method switches.
	 *
	 * @return void
	 */
	public static function save_methods() {
		self::require_capability();
		check_admin_referer( 'outlinepay_methods' );
		self::apply_methods_from_post();
		self::back( 'methods_saved' );
	}

	/**
	 * Applies the posted daily self-check email preference.
	 *
	 * @return void
	 */
	private static function apply_self_check_email_from_post() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified its nonce.
		$on = isset( $_POST['outlinepay_self_check_email'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['outlinepay_self_check_email'] ) );
		update_option( Self_Check::OPTION_EMAIL, $on ? 'yes' : 'no', false );
	}

	/**
	 * Applies the posted shopper cancellation settings.
	 *
	 * @return void
	 */
	private static function apply_shopper_cancel_from_post() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- caller verified its nonce.
		$on       = isset( $_POST['outlinepay_cancel_enabled'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['outlinepay_cancel_enabled'] ) );
		$statuses = isset( $_POST['outlinepay_cancel_statuses'] ) && is_array( $_POST['outlinepay_cancel_statuses'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['outlinepay_cancel_statuses'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! $on ) {
			// The status boxes are greyed out while the switch is off, and greyed
			// boxes do not post. Keep the stored statuses for when it is turned on.
			$statuses = Settings::shopper_cancel()['statuses'];
		}
		Settings::save_shopper_cancel( $on, $statuses );
	}

	/**
	 * Applies the posted payment method switches and contract PG choices.
	 *
	 * @return void
	 */
	private static function apply_methods_from_post() {
		$methods = Settings::methods();
		if ( empty( $methods ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- caller verified its nonce.
		$shown = isset( $_POST['outlinepay_shown'] ) && is_array( $_POST['outlinepay_shown'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['outlinepay_shown'] ) ) : array();
		$pgs   = array();
		if ( isset( $_POST['outlinepay_pg'] ) && is_array( $_POST['outlinepay_pg'] ) ) {
			foreach ( wp_unslash( $_POST['outlinepay_pg'] ) as $contract_type => $pg ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitized below and must match a PG name the server sent.
				if ( is_string( $pg ) ) {
					$pgs[ (string) absint( $contract_type ) ] = sanitize_text_field( $pg );
				}
			}
		}
		$offered = isset( $_POST['outlinepay_offered'] ) && is_array( $_POST['outlinepay_offered'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['outlinepay_offered'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$contracts = Settings::contracts();
		if ( $contracts ) {
			Settings::save_pgs( $pgs );
		}
		foreach ( $methods as $row ) {
			if ( $contracts && ! in_array( $row['method'], $offered, true ) ) {
				// Its box was not sent (another PG's, or the PG radio changed
				// without JavaScript). Keep the merchant's choice.
				continue;
			}
			Settings::set_shown( $row['method'], in_array( $row['method'], $shown, true ) );
		}
	}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$installation = Settings::installation();
		$has_link     = ! empty( $installation ) && Credentials::present();

		$is_copy      = $has_link && Site_Identity::is_copy();
		$in_setup     = false;
		$finished_now = false;
		if ( $has_link && ! $is_copy ) {
			self::refresh();
			$installation = Settings::installation();
			if ( isset( $installation['status'] ) && 'connected' === $installation['status'] && ! Setup::is_done() ) {
				self::refresh_setup_checks();
				$in_setup     = ! Setup::is_done();
				$finished_now = ! $in_setup;
			}
		}

		echo '<div class="wrap outlinepay-admin">';
		self::render_header();
		self::render_notice( $in_setup );
		if ( $finished_now ) {
			echo '<div class="notice notice-' . ( self::advisory_failed_now() > 0 ? 'warning' : 'success' ) . ' is-dismissible"><p>' . esc_html( self::setup_done_message() ) . '</p></div>';
		}

		if ( Credentials::unreadable() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The saved connection can no longer be read. This happens when the site security keys change. Disconnect, then connect again with a new code.', 'outlinepay-for-woocommerce' ) . '</p></div>';
		}

		if ( ! $has_link ) {
			self::render_connect_form();
			self::render_disconnect_form( Credentials::unreadable() );
			echo '</div>';
			return;
		}

		if ( $is_copy ) {
			self::render_copy_banner();
			self::render_self_check();
			echo '</div>';
			return;
		}

		if ( $in_setup ) {
			self::render_setup();
			self::render_disconnect_form( true );
			echo '</div>';
			return;
		}

		$status = isset( $installation['status'] ) ? (string) $installation['status'] : '';
		self::render_status( $installation );

		if ( 'connected' === $status ) {
			self::render_currency_warning();
			self::render_settings_form();
			self::render_self_check( true );
		} else {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'OutlinePay no longer accepts this store\'s connection. Payments are off. Ask your payment provider for a new connect code, then disconnect and connect again.', 'outlinepay-for-woocommerce' ) . '</p></div>';
			self::render_self_check( false );
		}

		self::render_disconnect_form( true );
		echo '</div>';
	}

	/**
	 * Refreshes the installation and the method list. Called on page load when connected.
	 *
	 * @return void
	 */
	private static function refresh() {
		$client = new Api_Client();
		try {
			$installation = $client->get_installation();
			Settings::save_installation( $installation );
		} catch ( Api_Error $error ) {
			if ( 401 === $error->get_http_status() ) {
				Settings::mark_revoked();
			}
			return;
		}
		$updates = array();
		if ( isset( $installation['callback_url'] ) && is_string( $installation['callback_url'] ) && Settings::callback_url() !== $installation['callback_url'] ) {
			$updates['callback_url'] = Settings::callback_url();
		}
		if ( isset( $installation['site_url'] ) && is_string( $installation['site_url'] ) && rtrim( Site_Identity::current(), '/' ) !== rtrim( $installation['site_url'], '/' ) ) {
			$updates['site_url'] = Site_Identity::current();
		}
		if ( ! empty( $updates ) ) {
			// The store moved, or a move could not be reported earlier.
			try {
				$client->update_installation( $updates );
			} catch ( Api_Error $error ) {
				// Logged by the client. Retried on the next page load.
				unset( $error );
			}
		}
		if ( Settings::is_connected() ) {
			Scheduler::refresh_methods();
			Scheduler::schedule_recurring();
		}
	}

	/**
	 * During setup, on every page load: the local rows run fresh, so a fix
	 * made elsewhere shows. The full check (with OutlinePay) runs only when
	 * no stored result has reached OutlinePay yet, such as right after connect.
	 *
	 * @return void
	 */
	private static function refresh_setup_checks() {
		$last = Self_Check::last();
		if ( ! $last || ! Self_Check::has_row( $last, 'api_reachable' ) ) {
			self::engine()->run( Self_Check::TRIGGER_PAGE );
			return;
		}
		self::engine()->run_local();
	}

	/**
	 * The setup screen: the checks with their result, Fix all and Check again.
	 *
	 * @return void
	 */
	private static function render_setup() {
		$last = Self_Check::last();
		self::card_open(
			__( 'Set up OutlinePay', 'outlinepay-for-woocommerce' ),
			array( 'heading_id' => 'outlinepay-setup' )
		);
		echo '<p class="outlinepay-card-intro">' . esc_html__( 'Payment methods show at checkout when every check needed to take payments passes.', 'outlinepay-for-woocommerce' ) . '</p>';
		self::render_rate_limited_notice();
		if ( $last ) {
			self::render_check_table( $last, true );
		}
		echo '<div class="outlinepay-action-bar">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'outlinepay_fix_all' );
		echo '<input type="hidden" name="action" value="outlinepay_fix_all">';
		submit_button( __( 'Fix all', 'outlinepay-for-woocommerce' ), 'primary', 'outlinepay_fix_all', false );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'outlinepay_self_check' );
		echo '<input type="hidden" name="action" value="outlinepay_self_check">';
		submit_button( __( 'Check again', 'outlinepay-for-woocommerce' ), 'secondary', 'outlinepay_check_again', false );
		echo '</form>';
		echo '</div>';
		if ( $last ) {
			self::render_support_line( $last );
		}
		self::card_close();
		if ( $last && self::none_shown( $last ) && Settings::methods() ) {
			// The merchant hid every method: the switches are the only fix.
			self::render_methods();
		}
	}

	/**
	 * Whether methods_fresh failed because no method is shown at checkout.
	 *
	 * @param array $result Self-check result.
	 * @return bool
	 */
	private static function none_shown( array $result ) {
		foreach ( $result['checks'] as $check ) {
			if ( isset( $check['code'] ) && 'methods_fresh' === $check['code'] && empty( $check['ok'] ) ) {
				return isset( $check['detail']['problem'] ) && 'none_shown' === $check['detail']['problem'];
			}
		}
		return false;
	}

	/**
	 * The notice when setup is still not done after Fix all or Check again.
	 *
	 * @return string
	 */
	private static function setup_pending_message() {
		$last  = Self_Check::last();
		$count = $last ? Setup::remaining( $last ) : count( Self_Check::LETTERS );
		return sprintf(
			/* translators: %d: number of setup checks that have not passed. */
			_n( '%d check still needs you. Follow the step in its row.', '%d checks still need you. Follow the step in each row.', $count, 'outlinepay-for-woocommerce' ),
			$count
		);
	}

	/**
	 * The notice when setup finishes. When an advisory check still fails, it
	 * says how many.
	 *
	 * @return string
	 */
	private static function setup_done_message() {
		$advisory = self::advisory_failed_now();
		return $advisory > 0
			? self::advisory_message( $advisory )
			: __( 'Setup is complete. Your payment methods now show at checkout.', 'outlinepay-for-woocommerce' );
	}

	/**
	 * The notice after a check. When every blocking check passes and an
	 * advisory one fails, it says how many.
	 *
	 * @return string
	 */
	private static function check_done_message() {
		$advisory = self::advisory_failed_now();
		if ( $advisory > 0 ) {
			return sprintf(
				/* translators: %d: number of recommended checks that fail. */
				_n( 'The check finished. %d recommended check needs attention.', 'The check finished. %d recommended checks need attention.', $advisory, 'outlinepay-for-woocommerce' ),
				$advisory
			);
		}
		return __( 'The check finished. The results are below.', 'outlinepay-for-woocommerce' );
	}

	/**
	 * How many advisory checks fail in the stored result, 0 when a blocking
	 * check fails too or nothing is stored.
	 *
	 * @return int
	 */
	private static function advisory_failed_now() {
		$last = Self_Check::last();
		if ( ! $last || ! Setup::complete( $last ) ) {
			return 0;
		}
		return Self_Check::advisory_failed( $last );
	}

	/**
	 * Setup is complete, with the number of advisory checks that fail.
	 *
	 * @param int $count Failing advisory checks.
	 * @return string
	 */
	private static function advisory_message( $count ) {
		return sprintf(
			/* translators: %d: number of recommended checks that fail. */
			_n( 'Setup is complete and your payment methods show at checkout. %d recommended check needs attention.', 'Setup is complete and your payment methods show at checkout. %d recommended checks need attention.', $count, 'outlinepay-for-woocommerce' ),
			$count
		);
	}

	/**
	 * The connect form.
	 *
	 * @return void
	 */
	private static function render_connect_form() {
		self::card_open( __( 'Connect your store', 'outlinepay-for-woocommerce' ) );
		echo '<p class="outlinepay-card-intro">' . esc_html__( 'Your payment provider gives you a connect code. Paste it here to start taking payments.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<p class="outlinepay-help">' . esc_html__( 'Connecting sends this store\'s address, its callback address and its software versions to OutlinePay.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="outlinepay-connect-form">';
		wp_nonce_field( 'outlinepay_connect' );
		echo '<input type="hidden" name="action" value="outlinepay_connect">';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: focuses the field.
		$focus = isset( $_GET['focus'] ) && 'connect_code' === sanitize_key( wp_unslash( $_GET['focus'] ) );
		echo '<div class="outlinepay-field">';
		echo '<label for="outlinepay_connect_code" class="outlinepay-field-label">' . esc_html__( 'Connect code', 'outlinepay-for-woocommerce' ) . '</label>';
		echo '<input type="text" class="outlinepay-code-input code" id="outlinepay_connect_code" name="outlinepay_connect_code" autocomplete="off" spellcheck="false" placeholder="olp_cc_..." required' . ( $focus ? ' autofocus' : '' ) . '>';
		echo '</div>';
		echo '<div class="outlinepay-action-bar">';
		submit_button( __( 'Connect', 'outlinepay-for-woocommerce' ), 'primary', 'submit', false );
		echo '</div>';
		echo '</form>';
		self::card_close();
	}

	/**
	 * The page heading. Before connect: OutlinePay in a matching masthead
	 * card. Once connected: the provider's name as a styled typographic
	 * wordmark, and one pill that says OutlinePay runs the plugin.
	 *
	 * @return void
	 */
	public static function render_header() {
		if ( ! Brand::connected() ) {
			echo '<div class="outlinepay-brand-header">';
			echo '<div class="outlinepay-brand-left">';
			echo '<span class="outlinepay-brand-tile outlinepay-brand-tile-default" aria-hidden="true"></span>';
			echo '<h1 class="outlinepay-brand"><span class="outlinepay-wordmark">' . esc_html__( 'OutlinePay', 'outlinepay-for-woocommerce' ) . '</span></h1>';
			echo '</div>';
			echo '</div>';
			// WordPress moves admin notices here, below the masthead card.
			echo '<hr class="wp-header-end">';
			return;
		}
		$name     = Brand::user_name();
		$monogram = Brand::monogram( $name );
		echo '<div class="outlinepay-brand-header">';
		echo '<div class="outlinepay-brand-left">';
		if ( '' !== $monogram ) {
			echo '<span class="outlinepay-brand-tile" aria-hidden="true">' . esc_html( $monogram ) . '</span>';
		}
		echo '<h1 class="outlinepay-brand"><span class="outlinepay-wordmark">' . esc_html( $name ) . '</span></h1>';
		echo '</div>';
		// English on every site: it names the software, like the plugin list does.
		echo '<p class="outlinepay-powered"><span class="outlinepay-powered-mark" aria-hidden="true"></span>Powered by OutlinePay</p>';
		echo '</div>';
		// WordPress moves admin notices here, below the masthead card.
		echo '<hr class="wp-header-end">';
	}

	/**
	 * The connection summary card.
	 *
	 * @param array $installation Installation summary.
	 * @return void
	 */
	private static function render_status( array $installation ) {
		$status = isset( $installation['status'] ) ? (string) $installation['status'] : '';
		$labels = array(
			'connected' => __( 'Connected', 'outlinepay-for-woocommerce' ),
			'revoked'   => __( 'Disconnected by OutlinePay', 'outlinepay-for-woocommerce' ),
			'pending'   => __( 'Pending', 'outlinepay-for-woocommerce' ),
		);
		$tones  = array(
			'connected' => 'ok',
			'revoked'   => 'err',
			'pending'   => 'warn',
		);
		$pills  = self::pill(
			isset( $labels[ $status ] ) ? $labels[ $status ] : $status,
			isset( $tones[ $status ] ) ? $tones[ $status ] : 'neutral'
		);
		if ( Settings::is_test_mode() ) {
			$pills .= self::pill( __( 'Test mode', 'outlinepay-for-woocommerce' ), 'warn' );
		}

		$provider = Brand::connected()
			? Brand::user_name()
			: Settings::provider_name( isset( $installation['provider'] ) ? (string) $installation['provider'] : '' );

		self::card_open(
			__( 'Connection', 'outlinepay-for-woocommerce' ),
			array( 'pill' => $pills )
		);
		echo '<dl class="outlinepay-conn-grid">';
		echo '<div><dt>' . esc_html__( 'Payment provider', 'outlinepay-for-woocommerce' ) . '</dt><dd>' . esc_html( $provider ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Mode', 'outlinepay-for-woocommerce' ) . '</dt><dd>' . esc_html( Settings::is_test_mode() ? __( 'Test mode', 'outlinepay-for-woocommerce' ) : __( 'Live', 'outlinepay-for-woocommerce' ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Refunds', 'outlinepay-for-woocommerce' ) . '</dt><dd>' . esc_html( Settings::refunds_permitted() ? __( 'On', 'outlinepay-for-woocommerce' ) : __( 'Off', 'outlinepay-for-woocommerce' ) ) . '</dd></div>';
		if ( ! empty( $installation['connected_at'] ) ) {
			echo '<div><dt>' . esc_html__( 'Connected since', 'outlinepay-for-woocommerce' ) . '</dt><dd>' . esc_html( Order_Display::deadline( (string) $installation['connected_at'] ) ) . '</dd></div>';
		}
		echo '</dl>';

		if ( Settings::is_test_mode() ) {
			echo '<p class="outlinepay-callout outlinepay-callout-warn">' . esc_html__( 'Test. Test payments are not real sales. Do not ship goods.', 'outlinepay-for-woocommerce' ) . '</p>';
		}

		echo '<div class="outlinepay-conn-meta">';
		if ( ! empty( $installation['id'] ) ) {
			echo '<span>' . esc_html__( 'Installation', 'outlinepay-for-woocommerce' ) . ' <code class="outlinepay-code-select">' . esc_html( (string) $installation['id'] ) . '</code></span>';
		}
		// The software's name, untranslated, as the plugin list shows it.
		echo '<span>' . esc_html__( 'Plugin', 'outlinepay-for-woocommerce' ) . ' ' . esc_html( 'OutlinePay for WooCommerce ' . OUTLINEPAY_VERSION ) . '</span>';
		echo '</div>';
		self::card_close();
	}

	/**
	 * The combined settings form on the connected view: payment methods,
	 * refunds and cancellations, notifications, and one sticky Save changes bar.
	 *
	 * @return void
	 */
	private static function render_settings_form() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="outlinepay-settings-form">';
		wp_nonce_field( 'outlinepay_save_settings' );
		echo '<input type="hidden" name="action" value="outlinepay_save_settings">';
		self::render_methods( false );
		self::render_shopper_cancel( false );
		self::render_notifications();
		self::render_save_bar( __( 'Save changes', 'outlinepay-for-woocommerce' ), 'outlinepay_save_settings' );
		echo '</form>';
	}

	/**
	 * The daily self-check failure email switch card.
	 *
	 * @return void
	 */
	private static function render_notifications() {
		$email_on = Self_Check::email_enabled();
		self::card_open( __( 'Notifications', 'outlinepay-for-woocommerce' ) );
		echo '<label for="outlinepay-self-check-email" class="outlinepay-switch-row' . ( $email_on ? ' is-checked' : '' ) . '" data-outlinepay-check-label>';
		echo '<span class="outlinepay-switch-text">' . esc_html(
			sprintf(
				/* translators: %s: the site admin email address. */
				__( 'Email me when a daily check fails (to the site admin address, %s)', 'outlinepay-for-woocommerce' ),
				(string) get_option( 'admin_email' )
			)
		) . '</span>';
		echo '<input type="checkbox" id="outlinepay-self-check-email" class="outlinepay-toggle" role="switch" name="outlinepay_self_check_email" value="yes"' . checked( $email_on, true, false ) . '>';
		echo '</label>';
		self::card_close();
	}

	/**
	 * Whether the current result notice belongs to a self-check action.
	 *
	 * @return bool
	 */
	private static function self_check_result_active() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: decides whether the self-check accordion opens.
		$result = isset( $_GET['outlinepay_result'] ) ? sanitize_key( wp_unslash( $_GET['outlinepay_result'] ) ) : '';
		return in_array(
			$result,
			array(
				'self_check_done',
				'self_check_rate_limited',
				'jobs_ran',
				'jobs_ran_methods_failed',
				'currency_set',
			),
			true
		);
	}

	/**
	 * The self-check: the last stored result, the code to send to the
	 * provider and the Run check button. On the connected view, wraps it in a
	 * native <details> accordion collapsed when all checks pass.
	 *
	 * @param bool $collapsible Whether to wrap in a collapsible <details> block.
	 * @return void
	 */
	private static function render_self_check( $collapsible = false ) {
		$last = Self_Check::last();

		if ( $collapsible ) {
			$failed       = $last ? (int) $last['failed_count'] : 0;
			$open         = ! $last || $failed > 0 || self::self_check_result_active();
			$status_class = 'outlinepay-self-check-status-warn';
			if ( ! $last ) {
				$summary = __( 'No check has run yet.', 'outlinepay-for-woocommerce' );
			} elseif ( 0 === $failed ) {
				$status_class = 'outlinepay-self-check-status-ok';
				$summary      = __( 'All checks passed', 'outlinepay-for-woocommerce' );
			} else {
				$summary = sprintf(
					/* translators: %d: number of checks that failed. */
					_n( '%d check needs attention', '%d checks need attention', $failed, 'outlinepay-for-woocommerce' ),
					$failed
				);
			}
			$last_run = ( $last && ! empty( $last['ran_at'] ) )
				? sprintf(
					/* translators: %s: date and time of the last check. */
					__( 'Last run %s.', 'outlinepay-for-woocommerce' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['ran_at'] )
				)
				: '';

			echo '<details class="outlinepay-self-check-details" id="outlinepay-self-check"' . ( $open ? ' open' : '' ) . '>';
			echo '<summary class="outlinepay-self-check-summary">';
			echo '<span class="outlinepay-self-check-title">' . esc_html__( 'Self-check', 'outlinepay-for-woocommerce' ) . '</span>';
			echo '<span class="outlinepay-self-check-status ' . esc_attr( $status_class ) . '">' . esc_html( $summary ) . '</span>';
			if ( '' !== $last_run ) {
				echo '<span class="outlinepay-self-check-time">' . esc_html( $last_run ) . '</span>';
			}
			echo '</summary>';
			echo '<div class="outlinepay-self-check-body">';
		} else {
			self::card_open(
				__( 'Self-check', 'outlinepay-for-woocommerce' ),
				array( 'heading_id' => 'outlinepay-self-check' )
			);
		}

		echo '<p class="outlinepay-card-intro">' . esc_html__( 'Checks the connection between this store, OutlinePay and your payment provider. No shopper or order details are checked or sent.', 'outlinepay-for-woocommerce' ) . '</p>';
		self::render_rate_limited_notice();

		if ( $last ) {
			self::render_check_code( $last );
			self::render_check_table( $last, false );
		} else {
			echo '<p class="outlinepay-help">' . esc_html__( 'No check has run yet.', 'outlinepay-for-woocommerce' ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="outlinepay-action-bar">';
		wp_nonce_field( 'outlinepay_self_check' );
		echo '<input type="hidden" name="action" value="outlinepay_self_check">';
		submit_button( __( 'Run check', 'outlinepay-for-woocommerce' ), 'secondary', 'outlinepay_run_check', false );
		echo '</form>';

		if ( $collapsible ) {
			echo '</div></details>';
		} else {
			self::card_close();
		}
	}

	/**
	 * "A check ran less than a minute ago", after a run OutlinePay refused.
	 *
	 * @return void
	 */
	private static function render_rate_limited_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: picks one of the fixed messages below.
		$notice = isset( $_GET['outlinepay_result'] ) ? sanitize_key( wp_unslash( $_GET['outlinepay_result'] ) ) : '';
		if ( 'self_check_rate_limited' === $notice ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A check ran less than a minute ago.', 'outlinepay-for-woocommerce' ) . '</p></div>';
		}
	}

	/**
	 * The setup screen's last resort: one line that sends the merchant to the
	 * provider's support page with the diagnostic code to give them.
	 *
	 * @param array $last Stored result.
	 * @return void
	 */
	private static function render_support_line( array $last ) {
		$url          = Brand::support_url();
		$installation = Settings::installation();
		$name         = Brand::connected() ? Brand::user_name() : ( isset( $installation['provider'] ) ? Settings::provider_name( (string) $installation['provider'] ) : '' );
		echo '<p class="outlinepay-support-line">';
		echo esc_html__( 'Still stuck?', 'outlinepay-for-woocommerce' ) . ' ';
		$label = '' !== $name
			/* translators: %s: payment provider name, such as CookiePay. */
			? sprintf( __( 'Contact %s support.', 'outlinepay-for-woocommerce' ), $name )
			: __( 'Contact your payment provider.', 'outlinepay-for-woocommerce' );
		if ( '' !== $url ) {
			echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a> ';
		} else {
			echo esc_html( $label ) . ' ';
		}
		echo esc_html__( 'Give them this code:', 'outlinepay-for-woocommerce' ) . ' ';
		echo '<code id="outlinepay-check-code" class="outlinepay-code-select">' . esc_html( $last['code'] ) . '</code>';
		echo '<button type="button" class="button button-small" id="outlinepay-copy-code" data-outlinepay-copy data-target="outlinepay-check-code" data-status="outlinepay-copy-status" data-copied="' . esc_attr__( 'Copied', 'outlinepay-for-woocommerce' ) . '" data-manual="' . esc_attr__( 'Selected. Press Ctrl+C to copy.', 'outlinepay-for-woocommerce' ) . '">' . esc_html__( 'Copy', 'outlinepay-for-woocommerce' ) . '</button>';
		echo '<span id="outlinepay-copy-status" class="outlinepay-copy-status" aria-live="polite"></span></p>';
		echo '<p class="outlinepay-support-time">' . esc_html(
			sprintf(
				/* translators: %s: date and time of the last check. */
				__( 'Last run %s.', 'outlinepay-for-woocommerce' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['ran_at'] )
			)
		) . '</p>';
	}

	/**
	 * The diagnostic code box of a result, with Copy.
	 *
	 * @param array $last Stored result.
	 * @return void
	 */
	private static function render_check_code( array $last ) {
		$ok = 0 === (int) $last['failed_count'];
		echo '<div class="outlinepay-check-code ' . ( $ok ? 'outlinepay-check-code-ok' : 'outlinepay-check-code-fail' ) . '">';
		echo '<p class="outlinepay-check-code-label">' . esc_html__( 'Diagnostic code', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<p class="outlinepay-check-code-row"><code id="outlinepay-check-code" class="outlinepay-code-select">' . esc_html( $last['code'] ) . '</code>';
		echo '<button type="button" class="button button-small" id="outlinepay-copy-code" data-outlinepay-copy data-target="outlinepay-check-code" data-status="outlinepay-copy-status" data-copied="' . esc_attr__( 'Copied', 'outlinepay-for-woocommerce' ) . '" data-manual="' . esc_attr__( 'Selected. Press Ctrl+C to copy.', 'outlinepay-for-woocommerce' ) . '">' . esc_html__( 'Copy', 'outlinepay-for-woocommerce' ) . '</button>';
		echo '<span id="outlinepay-copy-status" class="outlinepay-copy-status" aria-live="polite"></span></p>';
		echo '<p class="outlinepay-check-code-help">' . esc_html__( 'Send this code to your payment provider if you need help.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<p class="outlinepay-check-code-time">' . esc_html(
			sprintf(
				/* translators: %s: date and time of the last check. */
				'daily' === $last['trigger'] ? __( 'Last run %s (daily check).', 'outlinepay-for-woocommerce' ) : __( 'Last run %s.', 'outlinepay-for-woocommerce' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['ran_at'] )
			)
		);
		if ( empty( $last['online'] ) ) {
			echo ' ' . esc_html__( 'OutlinePay was not reached, so this code was made on this site.', 'outlinepay-for-woocommerce' );
		}
		echo '</p></div>';
	}

	/**
	 * The rows of a result in two groups, blocking first (see
	 * Self_Check::severity), each in result order: pass or fail, the
	 * sentence, the fix, who acts next. A group with no rows is left out.
	 * The setup screen and the self-check share it.
	 *
	 * @param array $last  Stored result.
	 * @param bool  $setup True on the setup screen, where Fix all replaces the per-row fixes it covers.
	 * @return void
	 */
	private static function render_check_table( array $last, $setup ) {
		$groups = Self_Check::groups( $last['checks'] );
		$titles = array(
			Self_Check::BLOCKING => __( 'Needed to take payments', 'outlinepay-for-woocommerce' ),
			Self_Check::ADVISORY => __( 'Keeps things running smoothly', 'outlinepay-for-woocommerce' ),
		);
		foreach ( $titles as $severity => $title ) {
			if ( empty( $groups[ $severity ] ) ) {
				continue;
			}
			echo '<h3 class="outlinepay-check-group">' . esc_html( $title ) . '</h3>';
			self::render_check_rows( $groups[ $severity ], $severity, $setup );
		}
	}

	/**
	 * One group's table.
	 *
	 * @param array  $checks   Checks of the group.
	 * @param string $severity blocking or advisory.
	 * @param bool   $setup    True on the setup screen.
	 * @return void
	 */
	private static function render_check_rows( array $checks, $severity, $setup ) {
		echo '<table class="outlinepay-check-table outlinepay-checks" data-severity="' . esc_attr( $severity ) . '"><thead><tr>';
		echo '<th scope="col" class="outlinepay-check-col-result">' . esc_html__( 'Result', 'outlinepay-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Check', 'outlinepay-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="outlinepay-check-col-who">' . esc_html__( 'Who acts next', 'outlinepay-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $checks as $check ) {
			$ok = ! empty( $check['ok'] );
			echo '<tr class="' . ( $ok ? 'outlinepay-check-ok' : 'outlinepay-check-failed' ) . '">';
			echo '<td>' . ( $ok
				? self::pill( __( 'Pass', 'outlinepay-for-woocommerce' ), 'ok' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() escapes.
				: self::pill( __( 'Fail', 'outlinepay-for-woocommerce' ), 'err' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() escapes.
			) . '</td>';
			echo '<td>' . esc_html( Self_Check::sentence( $check ) );
			if ( ! $ok ) {
				self::render_check_action( $check, $setup );
			}
			echo '</td>';
			echo '<td class="outlinepay-check-who">' . ( $ok ? '' : esc_html( Self_Check::who( isset( $check['side'] ) ? $check['side'] : 'unknown' ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The one-click fix under a failed check, when the plugin has one. Each
	 * button posts a nonce-protected action, or opens an existing confirm step.
	 * On the setup screen, Fix all covers the currency and the background
	 * jobs. The currency row says what Fix all does. The job rows show their
	 * sentence only, without a button.
	 *
	 * @param array $check Failed check.
	 * @param bool  $setup True on the setup screen.
	 * @return void
	 */
	private static function render_check_action( array $check, $setup = false ) {
		$code = isset( $check['code'] ) ? $check['code'] : '';
		$side = isset( $check['side'] ) ? $check['side'] : 'unknown';
		switch ( $code ) {
			case 'open_problems_7d':
				if ( 'unknown' !== $side ) {
					return;
				}
				echo '<br><button type="button" class="button button-small" data-outlinepay-copy data-target="outlinepay-check-code" data-status="outlinepay-copy-status-problems" data-copied="' . esc_attr__( 'Copied', 'outlinepay-for-woocommerce' ) . '" data-manual="' . esc_attr__( 'Selected. Press Ctrl+C to copy.', 'outlinepay-for-woocommerce' ) . '">' . esc_html__( 'Copy code', 'outlinepay-for-woocommerce' ) . '</button>';
				echo ' <span id="outlinepay-copy-status-problems" aria-live="polite"></span>';
				return;
			case 'store_currency':
				if ( Settings::is_connected() && ! Settings::provider_takes( get_woocommerce_currency() ) ) {
					if ( $setup ) {
						echo ' ' . esc_html(
							sprintf(
								/* translators: %s: currency code such as KRW. */
								__( 'Fix all sets the store currency to %s.', 'outlinepay-for-woocommerce' ),
								Settings::provider_currencies()[0]
							)
						) . ' ' . esc_html( self::prices_note() );
						return;
					}
					echo ' ' . esc_html( self::prices_note() );
					self::render_currency_button();
				}
				return;
			case 'not_a_copy':
				if ( Site_Identity::is_copy() ) {
					// The confirm step of "I moved my store to this address" (see copy_moved).
					echo '<br><a class="button button-small" href="' . esc_url( self::url( array( 'outlinepay_confirm_move' => '1' ) ) ) . '">' . esc_html__( 'Use this address', 'outlinepay-for-woocommerce' ) . '</a>';
				}
				return;
			case 'scheduler_jobs':
			case 'wp_cron':
				if ( Settings::is_connected() && ! $setup ) {
					self::render_action_form( 'outlinepay_run_jobs', __( 'Run now', 'outlinepay-for-woocommerce' ) );
				}
				return;
		}
	}

	/**
	 * The currency fix as a warning on the connected view. The setup screen
	 * carries it in the currency row instead.
	 *
	 * @return void
	 */
	private static function render_currency_warning() {
		if ( Settings::provider_takes( get_woocommerce_currency() ) ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html(
			sprintf(
				/* translators: 1: store currency code such as USD, 2: payment provider name, 3: currency codes the provider takes, such as KRW. */
				__( 'Your store currency is %1$s. %2$s takes payments in %3$s only.', 'outlinepay-for-woocommerce' ),
				get_woocommerce_currency(),
				Brand::user_name(),
				implode( ', ', Settings::provider_currencies() )
			)
		) . ' ' . esc_html( self::prices_note() ) . '</p>';
		self::render_currency_button();
		echo '</div>';
	}

	/**
	 * What the currency switch does to prices, said next to every button.
	 *
	 * @return string
	 */
	private static function prices_note() {
		return __( 'Prices keep their numbers. Check your product prices after switching.', 'outlinepay-for-woocommerce' );
	}

	/**
	 * "Set store currency to KRW".
	 *
	 * @return void
	 */
	private static function render_currency_button() {
		self::render_action_form(
			'outlinepay_set_currency',
			sprintf(
				/* translators: %s: currency code such as KRW. */
				__( 'Set store currency to %s', 'outlinepay-for-woocommerce' ),
				Settings::provider_currencies()[0]
			)
		);
	}

	/**
	 * A small form with one button that posts an admin action.
	 *
	 * @param string $action admin_post action, also the nonce action.
	 * @param string $label  Button label.
	 * @return void
	 */
	private static function render_action_form( $action, $label ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="outlinepay-inline-action">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		submit_button( $label, 'secondary small', 'submit', false );
		echo '</form>';
	}

	/**
	 * The shopper cancel setting card.
	 *
	 * @param bool $standalone True to render its own form and submit button.
	 * @return void
	 */
	private static function render_shopper_cancel( $standalone = true ) {
		$setting   = Settings::shopper_cancel();
		$permitted = Settings::refunds_permitted();
		$labels    = array(
			'processing' => __( 'Processing', 'outlinepay-for-woocommerce' ),
			'on-hold'    => __( 'On hold', 'outlinepay-for-woocommerce' ),
		);
		self::card_open(
			__( 'Refunds and cancellations', 'outlinepay-for-woocommerce' ),
			array(
				'pill' => self::pill(
					$permitted ? __( 'On', 'outlinepay-for-woocommerce' ) : __( 'Off', 'outlinepay-for-woocommerce' ),
					$permitted ? 'ok' : 'neutral'
				),
			)
		);
		if ( $permitted ) {
			echo '<p class="outlinepay-card-intro">' . esc_html__( 'Refund card, international card, bank transfer, KakaoPay and Naver Pay payments from the order screen with the Refund button. You can refund all of a payment or part of it. Your payment provider decides whether it accepts a partial refund for each payment method.', 'outlinepay-for-woocommerce' ) . '</p>';
		} else {
			echo '<p class="outlinepay-card-intro">' . esc_html__( 'Your payment provider has not turned on refunds for this store. Refund payments in your payment provider\'s dashboard. Shoppers cannot cancel paid orders until refunds are on.', 'outlinepay-for-woocommerce' ) . '</p>';
		}
		if ( $standalone ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'outlinepay_shopper_cancel' );
			echo '<input type="hidden" name="action" value="outlinepay_shopper_cancel">';
		}
		// The statuses belong to the switch: admin.js disables them while it is off.
		echo '<label for="outlinepay-cancel-enabled" class="outlinepay-switch-row' . ( $setting['enabled'] ? ' is-checked' : '' ) . '" data-outlinepay-check-label>';
		echo '<span class="outlinepay-switch-text">' . esc_html__( 'Let shoppers cancel their own paid orders', 'outlinepay-for-woocommerce' ) . '</span>';
		echo '<input type="checkbox" id="outlinepay-cancel-enabled" class="outlinepay-toggle" role="switch" name="outlinepay_cancel_enabled" value="yes"' . checked( $setting['enabled'], true, false ) . '>';
		echo '</label>';
		echo '<div id="outlinepay-cancel-statuses" class="outlinepay-cancel-statuses' . ( $setting['enabled'] ? '' : ' is-disabled' ) . '" data-outlinepay-cancel-statuses>';
		echo '<p class="outlinepay-help">' . esc_html__( 'Shoppers see Cancel in My Account when the order has one of these statuses and nothing was refunded yet. Cancelling refunds the full payment immediately without your approval and cancels the order. Leave this off unless you move orders out of the checked statuses before preparing them, or accept cancellations until orders are completed.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<fieldset class="outlinepay-chips"><legend class="screen-reader-text">' . esc_html__( 'Order statuses shoppers can cancel', 'outlinepay-for-woocommerce' ) . '</legend>';
		foreach ( Settings::CANCEL_STATUSES as $status ) {
			$checked = in_array( $status, $setting['statuses'], true );
			echo '<label class="outlinepay-chip' . ( $checked ? ' is-checked' : '' ) . '" data-outlinepay-check-label><input type="checkbox" name="outlinepay_cancel_statuses[]" value="' . esc_attr( $status ) . '"' . checked( $checked, true, false ) . ( $setting['enabled'] ? '' : ' disabled' ) . '><span>' . esc_html( $labels[ $status ] ) . '</span></label>';
		}
		echo '</fieldset>';
		echo '</div>';
		if ( $standalone ) {
			echo '<div class="outlinepay-action-bar">';
			submit_button( __( 'Save', 'outlinepay-for-woocommerce' ), 'secondary', 'outlinepay_save_cancel', false );
			echo '</div>';
			echo '</form>';
		}
		self::card_close();
	}

	/**
	 * The method switches.
	 *
	 * @param bool $standalone True to render its own form and submit button.
	 * @return void
	 */
	private static function render_methods( $standalone = true ) {
		$methods = Settings::methods();
		if ( empty( $methods ) ) {
			self::card_open( __( 'Payment methods', 'outlinepay-for-woocommerce' ) );
			echo '<p class="outlinepay-card-intro">' . esc_html__( 'Your payment provider has no methods enabled for this store yet. Reload this page later.', 'outlinepay-for-woocommerce' ) . '</p>';
			self::card_close();
			return;
		}
		$contracts = Settings::contracts();
		if ( $contracts ) {
			self::render_contract_methods( $contracts, $standalone );
			return;
		}
		if ( $standalone ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="outlinepay-methods-form">';
			wp_nonce_field( 'outlinepay_methods' );
			echo '<input type="hidden" name="action" value="outlinepay_methods">';
		}
		self::card_open( __( 'Payment methods', 'outlinepay-for-woocommerce' ) );
		echo '<p class="outlinepay-card-intro">' . esc_html__( 'These are the methods your payment provider has enabled for your store. You can hide any of them. To add a method, ask your payment provider.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<fieldset class="outlinepay-methods-fieldset"><legend class="screen-reader-text">' . esc_html__( 'Show at checkout', 'outlinepay-for-woocommerce' ) . '</legend>';
		echo '<div class="outlinepay-methods">';
		foreach ( $methods as $row ) {
			self::method_row( 'outlinepay_shown_' . $row['method'], $row['method'], true, false );
		}
		echo '</div></fieldset>';
		self::card_close();
		if ( $standalone ) {
			self::render_save_bar( __( 'Save methods', 'outlinepay-for-woocommerce' ), 'submit' );
			echo '</form>';
		}
	}

	/**
	 * The method switches grouped by contract, one card per contract in the
	 * server's order. A card's header holds the contract's name and number
	 * and, when it runs on two or more payment gateways (PGs), a PG choice.
	 * Every PG's method rows are in the card: those of the PGs not chosen are
	 * hidden and their switches disabled, so they are not sent. admin.js swaps
	 * them when the choice changes.
	 *
	 * @param array $contracts  From Settings::contracts().
	 * @param bool  $standalone True to render its own form and submit button.
	 * @return void
	 */
	private static function render_contract_methods( array $contracts, $standalone = true ) {
		echo '<section class="outlinepay-section">';
		echo '<h2 class="outlinepay-section-heading">' . esc_html__( 'Payment methods', 'outlinepay-for-woocommerce' ) . '</h2>';
		echo '<p class="outlinepay-section-intro">' . esc_html__( 'These are the methods your payment provider has enabled for your store, grouped by contract. Tick the methods to show at checkout. Each contract takes payments through one payment gateway. Where you have more than one, pick the one that takes the payments. Switching the gateway hides the other gateway\'s methods at checkout. Your ticks are kept.', 'outlinepay-for-woocommerce' ) . '</p>';
		if ( $standalone ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="outlinepay-methods-form">';
			wp_nonce_field( 'outlinepay_methods' );
			echo '<input type="hidden" name="action" value="outlinepay_methods">';
		}
		echo '<div class="outlinepay-contracts">';
		foreach ( $contracts as $contract ) {
			$type   = (int) $contract['contract_type'];
			$chosen = Settings::pg_for_contract( $type );
			echo '<div class="outlinepay-contract"><div class="outlinepay-contract-head"><div class="outlinepay-contract-title">';
			/* translators: %d: the contract's number at the payment provider. */
			echo '<h3><span class="outlinepay-contract-name">' . esc_html( Settings::contract_name( $contract ) ) . '</span> <span class="outlinepay-contract-tag">' . esc_html( sprintf( __( 'Contract %d', 'outlinepay-for-woocommerce' ), $type ) ) . '</span></h3>';
			$description = Settings::contract_description( $contract );
			if ( '' !== $description ) {
				echo '<p class="outlinepay-contract-desc">' . esc_html( $description ) . '</p>';
			}
			echo '</div><div class="outlinepay-pg">';
			if ( count( $contract['pgs'] ) > 1 ) {
				echo '<span class="outlinepay-pg-label" aria-hidden="true">' . esc_html__( 'Payment gateway', 'outlinepay-for-woocommerce' ) . '</span>';
				echo '<fieldset class="outlinepay-seg"><legend class="screen-reader-text">' . esc_html__( 'Payment gateway', 'outlinepay-for-woocommerce' ) . '</legend>';
				foreach ( $contract['pgs'] as $pg ) {
					$name = Settings::pg_name( $pg );
					$on   = $pg['pg'] === $chosen;
					echo '<label class="outlinepay-seg-option' . ( $on ? ' is-checked' : '' ) . '"><input type="radio" name="outlinepay_pg[' . esc_attr( (string) $type ) . ']" value="' . esc_attr( $pg['pg'] ) . '" data-outlinepay-pg-choice data-contract="' . esc_attr( (string) $type ) . '"' . checked( $pg['pg'], $chosen, false ) . '>';
					echo '<svg class="outlinepay-check" viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 8.5l3 3 7-7"/></svg>';
					echo '<span>' . esc_html( $name ) . '</span></label>';
				}
				echo '</fieldset>';
			} else {
				echo '<span class="outlinepay-pg-label">' . esc_html__( 'Payment gateway', 'outlinepay-for-woocommerce' ) . '</span>';
				echo '<span class="outlinepay-pg-one">' . esc_html( Settings::pg_name( $contract['pgs'][0] ) ) . '</span>';
			}
			echo '</div></div>';
			echo '<fieldset class="outlinepay-methods-fieldset"><legend class="screen-reader-text">' . esc_html__( 'Show at checkout', 'outlinepay-for-woocommerce' ) . '</legend>';
			foreach ( $contract['pgs'] as $index => $pg ) {
				echo '<div class="outlinepay-methods"' . self::pg_attributes( $type, $pg['pg'], $chosen ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pg_attributes() escapes.
				foreach ( $pg['methods'] as $row ) {
					self::method_row(
						'outlinepay_shown_' . $type . '_' . $index . '_' . $row['method'],
						$row['method'],
						$pg['pg'] === $chosen,
						true
					);
				}
				echo '</div>';
			}
			echo '</fieldset>';
			echo '</div>';
		}
		echo '</div>';
		if ( $standalone ) {
			self::render_save_bar( __( 'Save methods', 'outlinepay-for-woocommerce' ), 'submit' );
			echo '</form>';
		}
		echo '</section>';
	}

	/**
	 * The attributes that tie a group of method rows to one PG of a
	 * contract, hidden when that PG is not the chosen one.
	 *
	 * @param int    $contract_type Contract number.
	 * @param string $pg            PG name.
	 * @param string $chosen        The chosen PG name.
	 * @return string Escaped attributes with a leading space.
	 */
	private static function pg_attributes( $contract_type, $pg, $chosen ) {
		return ' data-outlinepay-pg-rows data-contract="' . esc_attr( (string) $contract_type ) . '" data-pg="' . esc_attr( $pg ) . '"' . ( $pg === $chosen ? '' : ' style="display:none"' );
	}

	/**
	 * One "show at checkout" method row with its 48x28 badge, name, and toggle
	 * switch. Disabled when its PG is not the chosen one.
	 *
	 * @param string $id           Input id.
	 * @param string $method       Method key.
	 * @param bool   $active       Whether its PG is the chosen one.
	 * @param bool   $with_offered Whether to emit the hidden outlinepay_offered[] marker.
	 * @return void
	 */
	private static function method_row( $id, $method, $active, $with_offered ) {
		$shown    = Settings::shown( $method );
		$icon_url = Gateway::method_icon_url( $method );
		echo '<label for="' . esc_attr( $id ) . '" class="outlinepay-method' . ( $shown ? ' is-checked' : '' ) . '" data-outlinepay-check-label>';
		echo '<span class="outlinepay-method-info">';
		if ( '' !== $icon_url ) {
			echo '<img src="' . esc_url( $icon_url ) . '" alt="" class="outlinepay-method-badge" width="48" height="28" aria-hidden="true">';
		}
		echo '<span class="outlinepay-method-name">' . esc_html( Settings::method_name( $method ) ) . '</span>';
		echo '</span>';
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="outlinepay_shown[]" value="' . esc_attr( $method ) . '" class="outlinepay-toggle" role="switch"' . checked( $shown, true, false ) . ( $active ? '' : ' disabled' ) . '>';
		echo '</label>';
		if ( $with_offered ) {
			// Tells save_methods the box was on the form, ticked or not.
			echo '<input type="hidden" name="outlinepay_offered[]" value="' . esc_attr( $method ) . '"' . ( $active ? '' : ' disabled' ) . '>';
		}
	}

	/**
	 * The sticky form-level save bar with live dirty-state notice.
	 *
	 * @param string $label Button label.
	 * @param string $name  Submit input name.
	 * @return void
	 */
	private static function render_save_bar( $label, $name ) {
		echo '<div class="outlinepay-save-bar">';
		echo '<div class="outlinepay-save">';
		submit_button( $label, 'primary', $name, false );
		echo ' <span class="outlinepay-save-note" data-dirty-label="' . esc_attr__( 'Unsaved changes', 'outlinepay-for-woocommerce' ) . '" aria-live="polite">' . esc_html__( 'Changes apply after you save.', 'outlinepay-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * The disconnect form, styled as a subtle danger zone card.
	 *
	 * @param bool $show Whether to show it.
	 * @return void
	 */
	private static function render_disconnect_form( $show ) {
		if ( ! $show ) {
			return;
		}
		self::card_open(
			__( 'Disconnect', 'outlinepay-for-woocommerce' ),
			array( 'base_class' => 'outlinepay-danger-zone' )
		);
		echo '<p class="outlinepay-card-intro">' . esc_html__( 'Disconnecting turns off OutlinePay payments in this store. Reconnecting needs a new connect code from your payment provider.', 'outlinepay-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-outlinepay-confirm="' . esc_attr__( 'Disconnect this store from OutlinePay?', 'outlinepay-for-woocommerce' ) . '">';
		wp_nonce_field( 'outlinepay_disconnect' );
		echo '<input type="hidden" name="action" value="outlinepay_disconnect">';
		submit_button( __( 'Disconnect', 'outlinepay-for-woocommerce' ), 'secondary outlinepay-danger-button', 'submit', false );
		echo '</form>';
		self::card_close();
	}

	/**
	 * Opens a unified admin card.
	 *
	 * @param string $title Card heading.
	 * @param array  $args  Optional class, base_class, heading_id, pill (pre-escaped HTML).
	 * @return void
	 */
	private static function card_open( $title, array $args = array() ) {
		$base_class = isset( $args['base_class'] ) ? (string) $args['base_class'] : 'outlinepay-card';
		$extra      = isset( $args['class'] ) && '' !== (string) $args['class'] ? ' ' . (string) $args['class'] : '';
		$heading_id = isset( $args['heading_id'] ) && '' !== (string) $args['heading_id'] ? ' id="' . esc_attr( (string) $args['heading_id'] ) . '"' : '';
		$pill_html  = isset( $args['pill'] ) ? (string) $args['pill'] : '';

		echo '<section class="' . esc_attr( $base_class . $extra ) . '">';
		if ( '' !== $title ) {
			echo '<div class="outlinepay-card-head">';
			echo '<h2' . $heading_id . '>' . esc_html( $title ) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $heading_id is escaped above.
			if ( '' !== $pill_html ) {
				echo '<div class="outlinepay-card-pills">' . $pill_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by self::pill().
			}
			echo '</div>';
		}
		echo '<div class="outlinepay-card-body">';
	}

	/**
	 * Closes a unified admin card.
	 *
	 * @return void
	 */
	private static function card_close() {
		echo '</div></section>';
	}

	/**
	 * A small rounded status pill.
	 *
	 * @param string $label Text label.
	 * @param string $tone  ok, warn, err, or neutral.
	 * @return string Escaped HTML.
	 */
	private static function pill( $label, $tone = 'neutral' ) {
		$allowed = array( 'ok', 'warn', 'err', 'neutral' );
		$tone    = in_array( $tone, $allowed, true ) ? $tone : 'neutral';
		return '<span class="outlinepay-pill outlinepay-pill-' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Result notice after a form post. Fixed messages only.
	 *
	 * @param bool $in_setup Whether the page shows the setup screen.
	 * @return void
	 */
	private static function render_notice( $in_setup = false ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: picks one of the fixed messages below.
		$result   = isset( $_GET['outlinepay_result'] ) ? sanitize_key( wp_unslash( $_GET['outlinepay_result'] ) ) : '';
		$messages = array(
			'connected'               => array( 'success', $in_setup ? __( 'Your store is connected. Finish setup below.', 'outlinepay-for-woocommerce' ) : __( 'Your store is connected.', 'outlinepay-for-woocommerce' ) ),
			'disconnected'            => array( 'success', __( 'Your store is disconnected.', 'outlinepay-for-woocommerce' ) ),
			'settings_saved'          => array( 'success', __( 'Settings saved.', 'outlinepay-for-woocommerce' ) ),
			'methods_saved'           => array( 'success', __( 'Payment methods saved.', 'outlinepay-for-woocommerce' ) ),
			'code_missing'            => array( 'error', __( 'Enter the connect code from your payment provider.', 'outlinepay-for-woocommerce' ) ),
			'code_invalid'            => array( 'error', __( 'This connect code is not valid. It may have expired or already been used. Ask your payment provider for a new code.', 'outlinepay-for-woocommerce' ) ),
			'site_refused'            => array( 'error', __( 'OutlinePay could not accept this store\'s address. The store must be reachable over HTTPS from the internet.', 'outlinepay-for-woocommerce' ) ),
			'rate_limited'            => array( 'error', __( 'Too many connect attempts. Wait a minute and try again.', 'outlinepay-for-woocommerce' ) ),
			'unreachable'             => array( 'error', __( 'OutlinePay could not be reached. Check that this server can make outgoing HTTPS requests, then try again.', 'outlinepay-for-woocommerce' ) ),
			'connect_failed'          => array( 'error', __( 'The store could not be connected. Try again in a moment.', 'outlinepay-for-woocommerce' ) ),
			'copy_cleared'            => array( 'success', __( 'The copied connection is removed from this site. Your live store keeps working.', 'outlinepay-for-woocommerce' ) ),
			'copy_none'               => array( 'error', __( 'This site no longer looks like a copy. Nothing changed.', 'outlinepay-for-woocommerce' ) ),
			'moved'                   => array( 'success', __( 'This address is saved as your store. Payments are back on.', 'outlinepay-for-woocommerce' ) ),
			'moved_callback_failed'   => array( 'warning', __( 'This address is saved as your store and payments are back on. OutlinePay could not be told the new address yet. Open this page again later to retry.', 'outlinepay-for-woocommerce' ) ),
			'self_check_done'         => array( self::advisory_failed_now() > 0 ? 'warning' : 'success', self::check_done_message() ),
			'self_check_email_saved'  => array( 'success', __( 'Email setting saved.', 'outlinepay-for-woocommerce' ) ),
			'shopper_cancel_saved'    => array( 'success', __( 'Cancellation setting saved.', 'outlinepay-for-woocommerce' ) ),
			'jobs_ran'                => array( 'success', __( 'The payment check and the method refresh ran now.', 'outlinepay-for-woocommerce' ) ),
			'jobs_ran_methods_failed' => array( 'warning', __( 'The payment check ran now. The method list could not be refreshed. Try again in a few minutes.', 'outlinepay-for-woocommerce' ) ),
			'jobs_not_connected'      => array( 'error', __( 'The store is not connected. Nothing ran.', 'outlinepay-for-woocommerce' ) ),
			/* translators: %s: currency code such as KRW. */
			'currency_set'            => array( 'success', sprintf( __( 'Store currency set to %s. Prices kept their numbers. Check your product prices.', 'outlinepay-for-woocommerce' ), get_woocommerce_currency() ) ),
			'currency_not_connected'  => array( 'error', __( 'The store is not connected. Nothing changed.', 'outlinepay-for-woocommerce' ) ),
			'fix_not_connected'       => array( 'error', __( 'The store is not connected. Nothing changed.', 'outlinepay-for-woocommerce' ) ),
			'setup_pending'           => array( 'warning', self::setup_pending_message() ),
			'setup_done'              => array( self::advisory_failed_now() > 0 ? 'warning' : 'success', self::setup_done_message() ),
		);
		if ( ! isset( $messages[ $result ] ) ) {
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $messages[ $result ][0] ) . ' is-dismissible"><p>' . esc_html( $messages[ $result ][1] ) . '</p></div>';
	}

	/**
	 * Maps a connect refusal to a notice key.
	 *
	 * @param Api_Error $error Refusal.
	 * @return string
	 */
	private static function connect_error( Api_Error $error ) {
		if ( 'authentication_error' === $error->get_error_code() ) {
			return 'code_invalid';
		}
		if ( 'invalid_request' === $error->get_error_code() ) {
			return 'site_refused';
		}
		if ( 429 === $error->get_http_status() ) {
			return 'rate_limited';
		}
		if ( 0 === $error->get_http_status() ) {
			return 'unreachable';
		}
		return 'connect_failed';
	}

	/**
	 * Capability check for a form post. The nonce is checked by each handler.
	 *
	 * @return void
	 */
	private static function require_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change OutlinePay settings.', 'outlinepay-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Redirects back to the page with a result.
	 *
	 * @param string $result Notice key.
	 * @param array  $args   Extra query args.
	 * @return void
	 */
	private static function back( $result, array $args = array() ) {
		self::redirect( self::url( array_merge( array( 'outlinepay_result' => $result ), $args ) ) );
	}

	/**
	 * Redirects to a URL, using the test seam when set.
	 *
	 * @param string $url Destination URL.
	 * @return void
	 */
	private static function redirect( $url ) {
		if ( self::$redirect ) {
			call_user_func( self::$redirect, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Replaces the redirect, for tests. Null restores it.
	 *
	 * @param callable|null $handler Receives the URL and throws.
	 * @return void
	 */
	public static function set_redirect( $handler ) {
		self::$redirect = $handler;
	}
}
