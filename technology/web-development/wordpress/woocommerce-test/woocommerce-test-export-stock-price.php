<?php

// WooCommerce Test - Export stock and price: Outputs a semicolon-separated list of simple products and variations with SKU, availability, weight, dimensions and price. Includes published, draft, pending and private products. Rows are sorted by product name, then variation.
// Last update: 2026-12-22

$weight_unit = get_option( 'woocommerce_weight_unit' );

$product_ids = wc_get_products( [
	'limit'  => -1,
	'status' => [ 'publish', 'draft', 'pending', 'private' ],
	'return' => 'ids',
] );

// Turn HTML entities (&euro; &times; &amp; &nbsp;) into normal characters
$plain_text = function( $val ) {
	return html_entity_decode( wp_strip_all_tags( (string) $val ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
};

$rows = [];

$add_row = function( $item, $parent_name = null, $variation_label = '-', $is_variation = false, $parent_published = true ) use ( $weight_unit, $plain_text, &$rows ) {
	$product_name = $parent_name ?: $item->get_name();
	$variation    = $is_variation ? ( $variation_label ?: $item->get_name() ) : '-';

	$available_published = ( $item->is_in_stock() && $item->get_status() === 'publish' && $parent_published ) ? 'yes' : 'no';
	$weight              = $item->get_weight() ? $item->get_weight() . ' ' . $weight_unit : '-';
	$dimensions          = $item->has_dimensions() ? wc_format_dimensions( $item->get_dimensions( false ) ) : '-';
	$price               = $item->get_price() !== '' ? wc_price( $item->get_price() ) : '-';

	$columns = [
		$product_name,
		$variation,
		$item->get_sku() ?: '-',
		$available_published,
		$weight,
		$dimensions,
		$price,
	];

	// Escape semicolons/quotes/newlines cleanly for CSV-style output
	$encoded = array_map( function( $val ) use ( $plain_text ) {
		$val = $plain_text( $val );
		if ( strpbrk( $val, ";\"\r\n" ) !== false ) {
			return '"' . str_replace( '"', '""', $val ) . '"';
		}
		return $val;
	}, $columns );

	$rows[] = [
		'name'         => mb_strtolower( $product_name ),
		'rank'         => $is_variation ? 1 : 0, // 0 = parent/simple first, 1 = variations after
		'variation'    => mb_strtolower( $variation ),
		'line'         => implode( ';', $encoded ),
	];
};

// Work in batches to limit database queries and memory use
foreach ( array_chunk( $product_ids, 200 ) as $chunk ) {
	_prime_post_caches( $chunk, true, true ); // Load posts, terms and meta in bulk

	foreach ( $chunk as $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			continue;
		}

		if ( $product->is_type( 'variable' ) ) {
			$parent_name = $product->get_name();

			// Optional: uncomment if you ever want the parent row back before its variations
			// $add_row( $product, $parent_name, '-', false );

			$parent_published = $product->get_status() === 'publish';
			$children         = $product->get_children();
			_prime_post_caches( $children, true, true );

			foreach ( $children as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation ) {
					continue;
				}

				$raw_attrs  = $variation->get_attributes(); // e.g. [ 'pa_color' => 'blue', 'pa_size' => 'l' ]
				$attr_pairs = [];

				foreach ( $raw_attrs as $taxonomy => $term_slug ) {
					if ( $term_slug === '' ) {
						$attr_pairs[] = wc_attribute_label( $taxonomy ) . ': Any';
						continue;
					}
					$term         = taxonomy_exists( $taxonomy ) ? get_term_by( 'slug', $term_slug, $taxonomy ) : null;
					$label        = wc_attribute_label( $taxonomy );
					$value        = $term ? $term->name : $term_slug;
					$attr_pairs[] = $label . ': ' . $value;
				}

				$attrs_list = implode( ', ', $attr_pairs );
				$add_row( $variation, $parent_name, $attrs_list, true, $parent_published );
			}
			continue;
		}

		$add_row( $product, null, '-', false );
	}

	if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
		wp_cache_flush_runtime();
	}
}

usort( $rows, function( $a, $b ) {
	return [ $a['name'], $a['rank'], $a['variation'] ]
		<=> [ $b['name'], $b['rank'], $b['variation'] ];
} );

echo implode( ';', [
	'product_name',
	'variation',
	'sku',
	'available',
	'weight',
	'dimensions',
	'price',
] ) . PHP_EOL;

foreach ( $rows as $row ) {
	echo $row['line'] . PHP_EOL;
}
