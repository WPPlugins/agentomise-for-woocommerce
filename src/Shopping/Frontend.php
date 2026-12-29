<?php
namespace AgentCommerceCompanion\Shopping;

defined( 'ABSPATH' ) || exit;

final class Frontend {
	public function register() {
		add_action( 'template_redirect', array( $this, 'route' ), 0 );
		add_shortcode( 'agent_commerce_shop', array( $this, 'shortcode' ) );
		add_action( 'wp_head', array( $this, 'discovery_link' ) );
	}

	public function discovery_link() {
		if ( Api::available() === true ) {
			echo '<link rel="alternate" type="application/json" title="MCP server connection" href="' . esc_url( \AgentCommerceCompanion\Commerce\Discovery::url() ) . '">' . "\n";
			echo '<link rel="alternate" type="application/json" title="Agent shopping capabilities" href="' . esc_url( rest_url( Api::NS . '/capabilities' ) ) . '">' . "\n";
		}
	}

	public static function head( $title ) {
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		echo '<!doctype html><html ';
		language_attributes();
		echo '><head><meta charset="' . esc_attr( get_option( 'blog_charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>' . esc_html( $title ) . '</title>';
		wp_enqueue_style( 'wacc-shop', plugins_url( 'assets/shop.css', WACC_FILE ), array(), WACC_VERSION );
		// Print only our registered handle: confirmation pages must not load theme analytics.
		wp_styles()->do_items( array( 'wacc-shop' ) );
		echo '</head><body>';
	}

	public function route() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public GET routing/review only; Handoff::page verifies the browser-bound nonce before POST mutations.
		if ( isset( $_GET['wacc_checkout'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reject malformed bearer secrets below; never transform credentials into a different valid token.
			$token = is_string( $_GET['wacc_checkout'] ) ? wp_unslash( $_GET['wacc_checkout'] ) : '';
			$token = preg_match( '/^[a-f0-9]{64}$/D', $token ) ? $token : '';
			( new Handoff() )->page( $token );
		}
		if ( isset( $_GET['wacc_shop'] ) ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex' );
			self::head( 'Shop with your AI agent | Agentomise' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() contains fixed HTML and contextually escapes every dynamic value.
			echo $this->markup();
			wp_enqueue_script( 'wacc-shop', plugins_url( 'assets/shop.js', WACC_FILE ), array(), WACC_VERSION, false );
			wp_scripts()->do_items( array( 'wacc-shop' ) );
			echo '</body></html>';
			exit;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	public function shortcode() {
		wp_enqueue_style( 'wacc-shop', plugins_url( 'assets/shop.css', WACC_FILE ), array(), WACC_VERSION );
		wp_enqueue_script( 'wacc-shop', plugins_url( 'assets/shop.js', WACC_FILE ), array(), WACC_VERSION, true );
		return $this->markup();
	}

	public function markup() {
		$available = Api::available();
		if ( is_wp_error( $available ) ) {
			return '<main class="wacc-shop"><h1>Agent shopping</h1><p>' . esc_html( $available->get_error_message() ) . '</p></main>';
		}
		$mode_notice = \AgentCommerceCompanion\Settings::status() === 'browse' ? '<p role="status">Browse only: explore products here. Agent cart changes and purchases are currently unavailable.</p>' : '';
		return '<main class="wacc-shop" data-wacc-browse-only="' . ( \AgentCommerceCompanion\Settings::status() === 'browse' ? 'true' : 'false' ) . '" data-wacc-api="' . esc_url( rest_url( Api::NS . '/' ) ) . '">
			<header><p class="wacc-eyebrow">' . esc_html( get_bloginfo( 'name' ) ) . '</p><h1>Find your next purchase</h1><p>Search the catalogue, choose an exact size or variant, and review your selection before paying securely at checkout.</p></header>
			' . $mode_notice . '<form class="wacc-search"><label>Search products<input name="search" type="search" maxlength="150" placeholder="Search the catalogue"></label><button type="submit">Search</button></form>
			<p class="wacc-status" role="status" aria-live="polite"></p>
			<div class="wacc-layout"><section aria-label="Products"><div class="wacc-products"></div><button class="wacc-more" type="button" hidden>Load more products</button></section>
			<aside><h2>Your selection</h2><div class="wacc-cart"><p>Your selection is empty.</p></div><p class="wacc-note">Your final total, including shipping, applicable tax and discounts, is confirmed at checkout.</p><button class="wacc-checkout" type="button" disabled>Review and checkout</button><p class="wacc-note">Your selection stays on this page. Reloading starts a new selection.</p></aside></div>
			<noscript>Enable JavaScript to use this shopping page, or visit the normal store.</noscript>
		</main>';
	}
}
