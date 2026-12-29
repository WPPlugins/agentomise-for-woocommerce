<?php
namespace AgentCommerceCompanion\Shopping;

use AgentCommerceCompanion\ProductAccess;

defined( 'ABSPATH' ) || exit;

final class Catalog {
	const LIMIT = 20;
	const MAX_ITEMS = 20;
	const MAX_QUANTITY = 99;

	public static function public_product( $product ) {
		if ( ! $product || $product->get_status() !== 'publish' || ProductAccess::excluded( $product ) ) {
			return false;
		}
		$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		return $parent && $parent->get_status() === 'publish' && $parent->get_catalog_visibility() !== 'hidden' && get_post_field( 'post_password', $parent->get_id() ) === '';
	}

	public static function query_search( $args, $vars ) {
		if ( isset( $vars['wacc_search'] ) ) {
			$args['s'] = $vars['wacc_search'];
			$args['has_password'] = false;
		}
		if ( ! empty( $vars['wacc_agent_catalog'] ) ) {
			$args['meta_query'][] = array( 'relation' => 'OR', array( 'key' => ProductAccess::META, 'compare' => 'NOT EXISTS' ), array( 'key' => ProductAccess::META, 'value' => 'yes', 'compare' => '!=' ) );
		}
		return $args;
	}

	public static function search( $query, $page ) {
		$args = array( 'status' => 'publish', 'type' => array( 'simple', 'variable' ), 'visibility' => $query !== '' ? 'search' : 'catalog', 'limit' => self::LIMIT, 'page' => $page, 'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC', 'wacc_search' => $query, 'wacc_agent_catalog' => true );
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( self::class, 'query_search' ), 10, 2 );
		try {
			$result = wc_get_products( $args );
		} finally {
			remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( self::class, 'query_search' ), 10 );
		}
		$items = array();
		foreach ( $result->products as $product ) {
			if ( self::public_product( $product ) ) {
				$items[] = self::serialize( $product );
			}
		}
		return array( 'products' => $items, 'page' => $page, 'pages' => (int) $result->max_num_pages, 'total' => (int) $result->total );
	}

	public static function variations( $parent, $page ) {
		if ( ! self::public_product( $parent ) ) { return array( 'products' => array(), 'page' => $page, 'pages' => 0, 'total' => 0 ); }
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( self::class, 'query_search' ), 10, 2 );
		try {
			$result = wc_get_products( array( 'type' => 'variation', 'parent' => $parent->get_id(), 'status' => 'publish', 'limit' => self::LIMIT, 'page' => $page, 'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC', 'wacc_agent_catalog' => true ) );
		} finally {
			remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( self::class, 'query_search' ), 10 );
		}
		$products = array();
		foreach ( $result->products as $product ) {
			if ( self::public_product( $product ) ) {
				$products[] = self::serialize( $product );
			}
		}
		return array( 'products' => $products, 'page' => $page, 'pages' => (int) $result->max_num_pages, 'total' => (int) $result->total );
	}

	public static function exact_variation( $product ) {
		if ( ! $product->is_type( 'variation' ) ) {
			return true;
		}
		$parent = wc_get_product( $product->get_parent_id() );
		$attrs = $product->get_attributes();
		return $parent && count( $attrs ) === count( $parent->get_variation_attributes() ) && ! in_array( '', $attrs, true );
	}

	public static function serialize( $product ) {
		$attrs = array();
		if ( $product->is_type( 'variation' ) ) {
			$attrs = $product->get_attributes();
		} else {
			foreach ( $product->get_attributes() as $attribute ) {
				if ( $attribute->get_visible() || $attribute->get_variation() ) {
					$attrs[ $attribute->get_name() ] = $attribute->is_taxonomy() ? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) ) : $attribute->get_options();
				}
			}
		}
		$amount = $product->get_price();
		return array(
			'id' => $product->get_id(), 'parent_id' => $product->get_parent_id(), 'type' => $product->get_type(),
			'name' => wp_strip_all_tags( $product->get_name() ), 'sku' => $product->get_sku(),
			'description' => wp_html_excerpt( wp_strip_all_tags( $product->get_short_description() ?: $product->get_description() ), 2000, '…' ),
			'url' => get_permalink( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() ),
			'attributes' => (object) $attrs, 'in_stock' => $product->is_in_stock(),
			'can_add' => ! $product->is_type( 'variable' ) && in_array( $product->get_type(), array( 'simple', 'variation' ), true ) && $product->is_purchasable() && $product->is_in_stock() && self::exact_variation( $product ),
			'price' => array( 'amount' => $amount === '' ? null : wc_format_decimal( $amount, wc_get_price_decimals() ), 'currency' => get_woocommerce_currency(), 'tax_basis' => wc_prices_include_tax() ? 'including_base_tax' : 'excluding_tax', 'is_minimum' => $product->is_type( 'variable' ), 'final_at_checkout' => true ),
		);
	}

	/** Canonical exact IDs and quantities only; no client prices, attributes or metadata. */
	public static function validate_items( $input ) {
		if ( ! is_array( $input ) || count( $input ) > self::MAX_ITEMS || array_values( $input ) !== $input ) {
			return new \WP_Error( 'wacc_items', 'Items must be a list with at most 20 entries.', array( 'status' => 400 ) );
		}
		$items = array();
		$seen = array();
		foreach ( $input as $item ) {
			if ( ! is_array( $item ) || array_diff( array_keys( $item ), array( 'product_id', 'quantity' ) ) || ! isset( $item['product_id'], $item['quantity'] ) || ! is_int( $item['product_id'] ) || ! is_int( $item['quantity'] ) || $item['product_id'] < 1 || $item['quantity'] < 1 || $item['quantity'] > self::MAX_QUANTITY || isset( $seen[ $item['product_id'] ] ) ) {
				return new \WP_Error( 'wacc_items', 'Use unique positive integer product IDs and quantities between 1 and 99; no extra item fields.', array( 'status' => 400 ) );
			}
			$product = wc_get_product( $item['product_id'] );
			if ( ! self::public_product( $product ) ) {
				return new \WP_Error( 'wacc_product', 'A selected product is unavailable.', array( 'status' => 409 ) );
			}
			if ( ! in_array( $product->get_type(), array( 'simple', 'variation' ), true ) || ! self::exact_variation( $product ) ) {
				return new \WP_Error( 'wacc_variant_required', 'Select an exact supported simple product or variation. Wildcard variations and custom product types require normal store checkout.', array( 'status' => 400 ) );
			}
			if ( ! $product->is_purchasable() || ! $product->is_in_stock() || ! $product->has_enough_stock( $item['quantity'] ) || ( $product->is_sold_individually() && $item['quantity'] !== 1 ) ) {
				return new \WP_Error( 'wacc_stock', 'A selected product cannot be purchased in that quantity.', array( 'status' => 409 ) );
			}
			$seen[ $item['product_id'] ] = true;
			$items[] = array( 'product_id' => $item['product_id'], 'quantity' => $item['quantity'] );
		}
		return $items;
	}
}
