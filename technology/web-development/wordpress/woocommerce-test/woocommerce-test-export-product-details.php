<?php

// WooCommerce Test - Export product details: Outputs one semicolon-separated row per product (published, draft, pending and private) with its name, descriptions, coffee ACF fields and the "product_type" meta value. Rows are sorted naturally by product name. Variations are not listed.
// Last update: 2026-12-22

$acf_fields = [
	'product_coffee_variety',
	'product_coffee_type',
	'product_coffee_weight',
	'product_coffee_aroma',
	'product_coffee_acidity',
	'product_coffee_grading',
	'product_coffee_grading_sca',
	'product_coffee_brewing_method',
	'product_coffee_brewing_method_image',
	'product_coffee_strength_image',
	'product_coffee_plantation_altitude',
	'product_coffee_origin_farm',
	'product_coffee_origin',
	'product_coffee_origin_image',
	'product_coffee_processing_method',
];

$sanitize_cell = function( $val ) {
	// Multi-value fields (checkbox, multi-select) are arrays: join them
	if ( is_array( $val ) ) {
		$val = implode( ', ', array_filter( $val, 'is_scalar' ) );
	}
	$val = is_scalar( $val ) ? (string) $val : '';
	$val = html_entity_decode( wp_strip_all_tags( $val ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$val = trim( (string) preg_replace( '/\s+/u', ' ', $val ) );
	$val = str_replace( ';', ',', $val );
	if ( $val === '' ) {
		return '-';
	}
	// Quote values containing quotes, so they cannot break the columns
	return strpos( $val, '"' ) !== false ? '"' . str_replace( '"', '""', $val ) . '"' : $val;
};

$product_ids = wc_get_products( [
	'limit'  => -1,
	'status' => [ 'publish', 'draft', 'pending', 'private' ],
	'return' => 'ids',
] );

$rows = [];

// Work in batches to limit database queries and memory use
foreach ( array_chunk( $product_ids, 200 ) as $chunk ) {
	_prime_post_caches( $chunk, true, true ); // Load posts, terms and meta in bulk

	foreach ( $chunk as $id ) {
		$product = wc_get_product( $id );
		if ( ! $product ) {
			continue;
		}

		$row = [
			$id,
			$sanitize_cell( $product->get_name() ),
			$sanitize_cell( $product->get_short_description() ),
			$sanitize_cell( $product->get_description() ),
		];

		foreach ( $acf_fields as $field ) {
			$raw   = function_exists( 'get_field' ) ? get_field( $field, $id, false ) : get_post_meta( $id, $field, true );
			$row[] = $sanitize_cell( $raw );
		}

		$row[] = $sanitize_cell( get_post_meta( $id, 'product_type', true ) );

		$rows[] = [ 'name' => $product->get_name(), 'line' => implode( ';', $row ) ];
	}

	if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
		wp_cache_flush_runtime();
	}
}

usort( $rows, function( $a, $b ) {
	return strnatcasecmp( $a['name'], $b['name'] );
} );

echo implode( ';', array_merge(
	[ 'product_id', 'name', 'short_description', 'description' ],
	$acf_fields,
	[ 'product_type' ]
) ) . PHP_EOL;

foreach ( $rows as $row ) {
	echo $row['line'] . PHP_EOL;
}
