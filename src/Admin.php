<?php
namespace AgentCommerceCompanion;

defined( 'ABSPATH' ) || exit;

final class Admin {
	const USAGE_NOTICE = 'wacc_usage_notice';
	const SLUG = 'wacc-readiness';
	const TABS = array( 'setup' => 'Setup', 'readiness' => 'Readiness checks', 'catalogue' => 'Catalogue audit', 'verification' => 'Purchase verification', 'diagnostics' => 'Diagnostics' );

	public function register() {
		add_action( 'admin_notices', array( $this, 'usage_notice' ) );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_wacc_action', array( $this, 'handle' ) );
	}

	/** Offer once per site. Ignoring the invitation never enables reporting. */
	public function usage_notice() {
		if ( ! current_user_can( 'manage_options' ) || 'production' !== wp_get_environment_type()
			|| get_option( Telemetry::OPTION ) || get_option( self::USAGE_NOTICE ) ) { return; }
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'woocommerce_page_' . self::SLUG, 'settings_page_' . self::SLUG ), true ) ) { return; }
		if ( ! add_option( self::USAGE_NOTICE, 'shown', '', false ) ) { return; }

		echo '<div class="notice notice-info"><p><strong>Help improve Agentomise</strong></p>';
		echo '<p>May we send daily usage reports to agentomise.com to improve shopping and checkout reliability? Reports include a random installation ID, software versions, shopping mode, readiness and counts of carts, handoffs, checkout attempts, paid orders and errors.</p>';
		echo '<p>No customer details, payment information or order values are sent. Reports expire after 90 days. Sharing is optional. You can change your choice in Agentomise Setup.</p>';
		$this->form( 'usage_invitation' );
		echo '<p><button class="button button-primary" name="choice" value="allow" type="submit">Allow usage tracking</button> ';
		echo '<button class="button" name="choice" value="decline" type="submit">No thanks</button> ';
		echo '<a href="' . esc_url( self::url() . '#wacc-usage' ) . '">Learn more and preview the report</a></p></form></div>';
	}

	public function menu() {
		if ( defined( 'WC_VERSION' ) ) {
			add_submenu_page( 'woocommerce', 'Agentomise', 'Agentomise', 'manage_woocommerce', self::SLUG, array( $this, 'render' ) );
		} else {
			add_options_page( 'Agentomise', 'Agentomise', 'manage_options', self::SLUG, array( $this, 'render' ) );
		}
	}

	public static function can_manage() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	public static function url( $tab = 'setup' ) {
		return admin_url( ( defined( 'WC_VERSION' ) ? 'admin.php' : 'options-general.php' ) . '?page=' . self::SLUG . '&tab=' . ( isset( self::TABS[$tab] ) ? $tab : 'setup' ) );
	}

	/** All mutations are POST-only, capability checked, and nonce protected. */
	public function handle() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You cannot manage agent commerce.', 'agentomise-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
			wp_die( 'POST required.', '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'wacc_action' );
		$input = wp_unslash( $_POST );
		$task = isset( $input['task'] ) && is_string( $input['task'] ) ? sanitize_key( $input['task'] ) : '';
		$message = 'Saved.';
		$ok = true;
		switch ( $task ) {
			case 'registry_export':
				nocache_headers();
				header( 'Content-Disposition: attachment; filename="server.json"' );
				wp_send_json( Commerce\Discovery::document(), 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
				break;
			case 'usage_invitation':
				if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Access denied.', '', array( 'response' => 403 ) ); }
				$choice = $input['choice'] ?? '';
				if ( ! in_array( $choice, array( 'allow', 'decline' ), true ) ) { wp_die( 'Invalid choice.', '', array( 'response' => 400 ) ); }
				if ( 'shown' !== get_option( self::USAGE_NOTICE ) || get_option( Telemetry::OPTION ) ) {
					$message = 'This invitation is no longer active. Review your usage preference below.';
					break;
				}
				$ok = 'decline' === $choice || Telemetry::consent( true );
				if ( $ok ) {
					update_option( self::USAGE_NOTICE, $choice, false );
					$message = 'allow' === $choice ? 'Usage reporting enabled.' : 'Usage reporting remains off.';
				} else {
					$message = 'Reporting could not be enabled. Check database permissions and try again in Setup.';
				}
				break;
			case 'telemetry':
				if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Access denied.', '', array( 'response' => 403 ) ); }
				$ok = Telemetry::consent( '1' === ( $input['share_usage'] ?? '' ) );
				if ( $ok ) { update_option( self::USAGE_NOTICE, Telemetry::id() ? 'allow' : 'decline', false ); }
				if ( ! $ok ) { $message = 'Could not enable reporting. Check the environment and database permissions.'; }
				break;
			case 'settings':
				Settings::save( $input );
				EventLog::record( 'settings_saved' );
				delete_option( Readiness::OPTION );
				break;
			case 'readiness':
				( new Readiness() )->run();
				$message = 'Readiness checks completed. Review individual results below.';
				break;
			case 'audit':
				$page = isset( $input['audit_page'] ) && is_scalar( $input['audit_page'] ) ? max( 1, absint( $input['audit_page'] ) ) : 1;
				wp_safe_redirect( self::audit_url( $page, isset( $input['include_excluded'] ) && $input['include_excluded'] === '1' ) );
				exit;
			case 'verify':
				$result = Verification::record( $input );
				$ok = ! is_wp_error( $result );
				$message = $ok ? 'Merchant-reported staging verification recorded.' : $result->get_error_message();
				break;
			case 'clear_verification':
				delete_option( Verification::OPTION );
				EventLog::record( 'verification_cleared' );
				break;
			case 'clear_log':
				delete_option( EventLog::OPTION );
				break;
			default:
				wp_die( 'Unknown action.', '', array( 'response' => 400 ) );
		}
		set_transient( 'wacc_notice_' . get_current_user_id(), array( 'message' => $message, 'ok' => $ok ), 60 );
		// Return to the section that owns the action; never trust a submitted redirect URL.
		$tabs = array( 'readiness' => 'readiness', 'verify' => 'verification', 'clear_verification' => 'verification', 'clear_log' => 'diagnostics' );
		wp_safe_redirect( self::url( $tabs[$task] ?? 'setup' ) );
		exit;
	}

	private function form( $task ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wacc_action' );
		echo '<input type="hidden" name="action" value="wacc_action"><input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
	}

	private function button( $task, $label ) {
		$this->form( $task );
		submit_button( $label, 'secondary' );
		echo '</form>';
	}

	private function checkbox( $name, $label, $checked = false ) {
		echo '<p><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label></p>';
	}

	public function render() {
		if ( ! self::can_manage() ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Agentomise', 'agentomise-for-woocommerce' ) . '</h1>';
		echo '<p><strong>Open your shop to AI agents.</strong> <a href="https://agentomise.com/" target="_blank" rel="noopener noreferrer">Agentomise</a></p>';
		echo '<p>Let external customer agents shop through WooCommerce using its existing shipping, tax and payment plugins. Connect agents to the MCP endpoint for native checkout tools, or use the browser checkout handoff. WooCommerce AI and separate processor keys are not required.</p>';
		$notice = get_transient( 'wacc_notice_' . get_current_user_id() );
		if ( is_array( $notice ) ) {
			echo '<div class="notice ' . ( $notice['ok'] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
			delete_transient( 'wacc_notice_' . get_current_user_id() );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab navigation; all mutations use handle() with capability and nonce checks.
		$requested = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$tab = isset( self::TABS[$requested] ) ? $requested : 'setup';
		echo '<nav class="nav-tab-wrapper" aria-label="Agentomise sections">';
		foreach ( self::TABS as $key => $label ) {
			echo '<a class="nav-tab' . ( $tab === $key ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $key ) ) . '"' . ( $tab === $key ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		switch ( $tab ) {
			case 'readiness': $this->checks(); break;
			case 'catalogue': $this->catalog(); break;
			case 'verification': $this->verification(); break;
			case 'diagnostics': $this->events(); break;
			default: $this->setup(); $this->usage(); $this->discovery(); break;
		}
		echo '</div>';
	}

	private function setup() {
		$deps = Dependencies::inspect();
		echo '<h2 id="wacc-setup">Setup and controls</h2><ol><li>Install and configure WooCommerce, its checkout page, shipping and a payment gateway.</li><li>Choose Browse only or Shopping enabled below. Use HTTPS for production; isolated staging sites can use local HTTP.</li><li>Open the shopper page to test searching, variant selection and checkout handoff. You can also add <code>[agent_commerce_shop]</code> to a WordPress page.</li><li>Connect an external agent using the capabilities and OpenAPI links below, then test a gateway-test-mode purchase on staging.</li></ol>';
		echo '<p>WooCommerce: <strong>' . esc_html( $deps['woocommerce'] ? $deps['wc_version'] : 'Not active' ) . '</strong> · WooCommerce AI: <strong>' . esc_html( $deps['ai']['active'] ? $deps['ai']['version'] : 'Not detected as active' ) . '</strong></p>';
		echo '<p><a href="' . esc_url( add_query_arg( 'wacc_shop', '1', home_url( '/' ) ) ) . '" target="_blank" rel="noopener noreferrer">Open shopper page</a> · <a href="' . esc_url( rest_url( Shopping\Api::NS . '/capabilities' ) ) . '">Agent capabilities</a> · <a href="' . esc_url( rest_url( Shopping\Api::NS . '/schema' ) ) . '">Browser handoff OpenAPI schema</a></p><p>The browser handoff API and the native purchase MCP tools are separate interfaces. Optional WooCommerce AI/UCP integration remains separate and is not required.</p>';
		echo '<p><strong>Agent MCP endpoint:</strong> <code>' . esc_html( rest_url( Shopping\Api::NS . '/mcp' ) ) . '</code></p><p>The MCP tools use native WooCommerce carts and checkout through the installed gateways. Gateway-specific payment tokens must come from an authorised payment flow; a language model cannot invent them. Gateway JavaScript, bank authentication or redirects can still require customer action. Test each installed extension before offering agent purchases.</p>';
		$settings = Settings::get();
		$this->form( 'settings' );
		echo '<fieldset><legend><h3>Agent shopping status</h3></legend><p>Choose what AI agents can do on your store. Ordinary WooCommerce shopping continues in every mode.</p>';
		foreach ( array(
			'off' => array( 'Off', 'Disable Agentomise shopping access.' ),
			'browse' => array( 'Browse only', 'Let agents discover products. Block new carts, cart changes and purchases.' ),
			'shopping' => array( 'Shopping enabled', 'Let agents browse, build carts and check out using your existing WooCommerce payment methods.' ),
		) as $value => $option ) {
			echo '<p><label><input type="radio" name="shopping_status" value="' . esc_attr( $value ) . '" ' . checked( $settings['shopping_status'], $value, false ) . '> <strong>' . esc_html( $option[0] ) . '</strong><br><span style="margin-left:25px;display:inline-block">' . esc_html( $option[1] ) . '</span></label></p>';
		}
		echo '</fieldset><p class="description">Switch to Browse only to pause purchases. This does not cancel orders, reverse payments or stop requests already in progress. Existing browser carts remain available through normal WooCommerce checkout.</p>';
		if ( Settings::legacy_handoff_only() ) {
			echo '<div class="notice notice-warning inline"><p>Your previous configuration enabled browser handoffs but not native agent checkout. It now uses Browse only to avoid enabling new purchase permissions automatically. Test your gateway, then select Shopping enabled to restore handoffs and enable MCP purchases.</p></div>';
		}
		echo '<details><summary>Purchase requirements</summary><p>Shopping enabled requires compatible WooCommerce native checkout, PHP OpenSSL, HTTPS in production and working same-site REST loopbacks. Uses existing payment plugins; no separate Stripe credentials. Gateway authentication may still require customer action. Test your gateway before accepting agent purchases.</p></details>';
		$this->checkbox( 'logging', 'Keep a limited diagnostic history (fixed event codes and numeric counts only)', ! empty( $settings['logging'] ) );
		echo '<p class="description">Off by default. Up to 50 events are retained for seven days; expired entries are pruned on the next write and hidden on reads. Request bodies, credentials, customer data and payment payloads are never collected. Turning this off deletes the history.</p>';
		submit_button( 'Save controls' );
		echo '</form>';
	}

	private function usage() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		echo '<h2 id="wacc-usage">Help improve Agentomise</h2>';
		echo '<p>Optional daily reports help Agentomise measure adoption and checkout reliability. Reports include a random installation ID, software versions, shopping mode, readiness and counts of carts, handoffs, native attempts, paid orders and fixed errors. No customer details, order IDs or amounts are sent.</p>';
		echo '<p>Agentomise stores reports at agentomise.com. The server receives your server IP and uses a temporary hash for rate limiting. Reports expire after 90 days. Uncheck and save to stop sharing and erase the local reporting queue. All features work without sharing.</p>';
		echo '<details><summary>Preview today\'s report (UTC)</summary><pre>' . esc_html( wp_json_encode( Telemetry::report( gmdate( 'Y-m-d' ) ), JSON_PRETTY_PRINT ) ) . '</pre></details>';
		echo '<p><a href="https://agentomise.com/?agentomise-privacy=usage" rel="noreferrer">Telemetry privacy policy</a></p>';
		if ( 'production' !== wp_get_environment_type() ) {
			echo '<p>Reporting is disabled outside production.</p>';
			if ( ! get_option( Telemetry::OPTION ) ) { return; }
		}
		$this->form( 'telemetry' );
		$this->checkbox( 'share_usage', 'Allow Agentomise to share usage data', (bool) Telemetry::id() );
		submit_button( 'Save usage preference', 'secondary' );
		echo '</form>';
	}

	private function discovery() {
		echo '<h2>Agent discovery and registry publication</h2><p>Connection metadata: <a href="' . esc_url( Commerce\Discovery::url() ) . '">' . esc_html( Commerce\Discovery::url() ) . '</a>. Store pages advertise this document through HTML and HTTP alternate links in Browse only or Shopping enabled. A convenience alias at <code>' . esc_html( home_url( '/mcp-server.json' ) ) . '</code> works when your server routes that path to WordPress; use the REST URL with plain permalinks.</p>';
		echo '<p>Modern clients can call <code>server/discover</code> using MCP 2026-07-28 per-request metadata and headers. Existing clients can continue using the 2025-06-18 initialize handshake. The document uses the official registry schema; its URL and alternate links are discovery conventions, not a universally supported automatic connection mechanism.</p>';
		$this->button( 'registry_export', 'Download registry server.json' );
		echo '<ol><li>Select Browse only or Shopping enabled and test the public HTTPS MCP endpoint. Localhost and private staging addresses cannot serve public buyers.</li><li>Download server.json. Review its canonical URL and reverse-domain name: <code>' . esc_html( Commerce\Discovery::document()['name'] ) . '</code>.</li><li>Install the official mcp-publisher CLI using the <a href="https://modelcontextprotocol.io/registry/quickstart" target="_blank" rel="noopener noreferrer">registry quickstart</a>.</li><li>Follow the <a href="https://modelcontextprotocol.io/registry/authentication" target="_blank" rel="noopener noreferrer">DNS or HTTP domain verification instructions</a> for your domain. Keep signing keys outside WordPress; never upload private keys to this plugin.</li><li>In the directory containing your reviewed server.json, run <code>mcp-publisher publish</code>. Check the returned listing and republish when your endpoint or version changes.</li></ol><p>Export does not publish or verify ownership. Registry inclusion helps clients that consult that registry; each agent controls discovery, connection approval and payment authorisation.</p>';
	}

	private function checks() {
		echo '<h2 id="wacc-checks">Readiness checks</h2><p>Runs a bounded HTTPS GET to your domain-root discovery document. It does not follow advertised endpoints, modify carts, create orders or charge payments.</p>';
		echo '<p>Discovery URL: <code>' . esc_html( Readiness::discovery_url() ) . '</code></p>';
		$this->button( 'readiness', 'Run readiness checks' );
		$report = get_option( Readiness::OPTION, array() );
		if ( empty( $report['checks'] ) ) {
			echo '<p>No saved readiness report. Run checks after changing dependencies or settings.</p>';
			return;
		}
		echo '<p>Snapshot: ' . esc_html( wp_date( 'Y-m-d H:i T', $report['time'] ) ) . '. Rerun after configuration changes.</p>';
		echo '<table class="widefat striped"><caption class="screen-reader-text">Readiness results</caption><thead><tr><th scope="col">Check</th><th scope="col">Result</th><th scope="col">Details</th></tr></thead><tbody>';
		foreach ( $report['checks'] as $check ) {
			echo '<tr><th scope="row">' . esc_html( $check['name'] ) . '</th><td><strong>' . esc_html( strtoupper( $check['status'] ) ) . '</strong></td><td>' . esc_html( $check['detail'] ) . '</td></tr>';
		}
		echo '</tbody></table><p>PASS confirms only the stated check. REVIEW needs further evidence. FAIL identifies a blocker or active pause. These results never certify a successful purchase.</p>';
	}

	public static function audit_url( $page, $include_excluded = false ) {
		return add_query_arg( 'include_excluded', $include_excluded ? '1' : '0', add_query_arg( 'audit_page', $page, self::url( 'catalogue' ) ) );
	}

	private function catalog() {
		echo '<p>To exclude a product from agentic shopping, open <strong>Products → Edit product → Product data → General</strong>, tick <strong>Exclude from agentic shopping</strong>, and update it. All variations inherit the parent exclusion. Normal WooCommerce shopping is unaffected.</p>';
		echo '<h2 id="wacc-catalog">Catalogue audit</h2><p>Read-only checks of 20 published parent products per page and up to 100 published variations per variable product. Findings are review suggestions, not automatic edits.</p>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only catalogue scope and pagination; no settings or product data are changed.
		$include_excluded = isset( $_GET['include_excluded'] ) && $_GET['include_excluded'] === '1';
		echo '<p>By default, products excluded from agentic shopping and their variations are skipped. Including them here does not enable them for agents.</p>';
		$this->form( 'audit' );
		$this->checkbox( 'include_excluded', 'Include excluded products', $include_excluded );
		echo '<label>Page <input type="number" name="audit_page" value="1" min="1" max="1000000" class="small-text"></label>';
		submit_button( 'Audit catalogue page', 'secondary' );
		echo '</form>';
		if ( ! isset( $_GET['audit_page'] ) || ! is_scalar( $_GET['audit_page'] ) ) {
			return;
		}
		$page = min( 1000000, max( 1, absint( wp_unslash( $_GET['audit_page'] ) ) ) );
		$result = ( new CatalogAudit() )->run( $page, $include_excluded );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( isset( $result['error'] ) ) {
			echo '<p>' . esc_html( $result['error'] ) . '</p>';
			return;
		}
		echo '<p><strong>Audit scope:</strong> ' . ( $include_excluded ? 'All published products, including excluded products.' : 'Published products not excluded from agentic shopping.' ) . '</p>';
		echo '<p>' . esc_html( sprintf( 'Page %d of %d; %d published parent products in this scope. Checked %d products and variations on this page.', $result['page'], $result['pages'], $result['total'], $result['checked'] ) ) . '</p>';
		if ( empty( $result['rows'] ) ) {
			echo '<p>No findings on this page. Product suitability and shipping/payment compatibility still need testing.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">Product</th><th scope="col">Findings</th></tr></thead><tbody>';
			foreach ( $result['rows'] as $row ) {
				$link = get_edit_post_link( $row['edit_id'], 'raw' );
				echo '<tr><th scope="row"><a href="' . esc_url( $link ) . '">' . esc_html( $row['name'] ) . '</a> (#' . esc_html( $row['id'] ) . ')</th><td><ul>';
				foreach ( $row['issues'] as $issue ) {
					echo '<li>' . esc_html( $issue ) . '</li>';
				}
				echo '</ul></td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $result['page'] < $result['pages'] ) {
			echo '<p><a class="button" href="' . esc_url( self::audit_url( $result['page'] + 1, $include_excluded ) . '#wacc-catalog' ) . '">Audit next page</a></p>';
		}
	}

	private function verification() {
		echo '<h2 id="wacc-verify">Purchase verification</h2><p>This is a merchant-attested checklist. Agentomise checks the selected order’s WooCommerce paid status and payment date; it cannot independently prove agent origin, processor settlement, authorisation or retry correctness.</p>';
		$record = get_option( Verification::OPTION, array() );
		if ( ! empty( $record ) ) {
			echo '<div class="notice notice-info inline"><p><strong>Merchant-reported test:</strong> ' . esc_html( $record['service'] ) . '; order #' . esc_html( $record['order_id'] ) . '; ' . esc_html( $record['environment'] ) . '; ' . esc_html( wp_date( 'Y-m-d H:i T', $record['time'] ) ) . '. WooCommerce ' . esc_html( $record['wc_version'] ) . ', WooCommerce AI ' . esc_html( $record['ai_version'] ) . '. Historical evidence only; repeat after upgrades or configuration changes.</p></div>';
			$this->button( 'clear_verification', 'Clear recorded verification' );
		}
		if ( wp_get_environment_type() === 'production' ) {
			echo '<p><strong>Recording is disabled on production.</strong> On an isolated staging site, set <code>WP_ENVIRONMENT_TYPE</code> to <code>staging</code> in wp-config.php and use your gateway’s test mode. Environment type alone does not enable payment test mode.</p>';
			return;
		}
		echo '<p>Use an external buying agent supported by your shopping service. Enable the gateway’s test mode yourself. Complete the purchase there, then enter its WooCommerce order ID below. This form sends no payment requests.</p>';
		$this->form( 'verify' );
		echo '<p><label>Shopping service or agent <input type="text" name="service" maxlength="100" required class="regular-text" autocomplete="off"></label></p><p><label>Paid test order ID <input type="number" name="order_id" min="1" required></label></p>';
		foreach ( Verification::STEPS as $key => $label ) {
			$this->checkbox( $key, $label );
		}
		submit_button( 'Record merchant-reported test', 'secondary' );
		echo '</form>';
	}

	private function events() {
		echo '<h2 id="wacc-events">Diagnostic history</h2><p>Only Agentomise actions are recorded. This is not a checkout traffic trace. Snapshot reports and verification records stay on this site until replaced or uninstalled; catalogue findings are generated on demand.</p>';
		$events = EventLog::all();
		if ( ! $events ) {
			echo '<p>No diagnostic events retained.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">Time</th><th scope="col">Event</th><th scope="col">Counts</th></tr></thead><tbody>';
			foreach ( $events as $event ) {
				echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i T', $event['time'] ) ) . '</td><td>' . esc_html( $event['event'] ) . '</td><td><code>' . esc_html( wp_json_encode( $event['summary'] ) ) . '</code></td></tr>';
			}
			echo '</tbody></table>';
		}
		$this->button( 'clear_log', 'Clear diagnostic history' );
	}
}
