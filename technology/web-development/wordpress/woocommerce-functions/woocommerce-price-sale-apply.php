<?php

// WooCommerce - Apply sales price to multiple products
// Last update: 2026-01-15


if (function_exists('WC')) {

    function woocommerce_sale_price_update($product_id, $start_date, $end_date, $discount_percentage, $round_precision)
    {
        // Start and end dates
        $start_date = (new DateTimeImmutable(datetime: $start_date, timezone: wp_timezone()));
        $end_date = (new DateTimeImmutable(datetime: $end_date, timezone: wp_timezone()))->modify('+1 day');

        $product = wc_get_product($product_id);
        $regular_price = $product->get_regular_price();

        // Skip products without a regular price
        if ($regular_price === '') {
            echo 'Product skipped (no regular price): ' . $product->get_id() . ' - ' . $product->get_name() . ' (' . $product->get_slug() . ')<br>';
            return;
        }

        // Set sale start and end dates with time zone consideration
        $product->set_date_on_sale_from($start_date->getTimestamp());
        $product->set_date_on_sale_to($end_date->getTimestamp());

        // Calculate sale price
        $sale_price = $regular_price * (1 - $discount_percentage);

        // Round sale price to the specified number of decimal places
        $sale_price = round($sale_price, $round_precision);

        // Update sale price (WC_Product API keeps _price and lookup table in sync)
        $product->set_sale_price($sale_price);
        $product->save();

        echo 'Product price updated: ' . $product->get_id() . ' - ' . $product->get_name() . ' (' . $product->get_slug() . ')<br>';
        echo 'Regular Price: ' . $regular_price . '<br>';
        echo 'Sale Price: ' . $sale_price . '<br>';
        echo 'Sale Start Date: ' . $start_date->format('Y-m-d') . '<br>';
        echo 'Sale End Date: ' . $end_date->modify('-1 day')->format('Y-m-d') . '<br><br>';
    }


    function woocommerce_sale_price_apply()
    {

        // Settings
        $category_slugs = ['specialty-coffees-de'];
        $product_ids_except = [];
        $start_date = '2024-07-19';
        $end_date = '2024-07-22';
        $discount_percentage = 0.2;
        $round_precision = 1;

        // Convert $category_slugs to IDs
        $category_ids = [];
        foreach ($category_slugs as $slug) {
            $term = get_term_by('slug', $slug, 'product_cat');
            if ($term) {
                $category_ids[] = $term->term_id;
            }
        }

        $products = get_posts(['post_type' => 'product', 'posts_per_page' => -1, 'tax_query' => [['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $category_ids, 'operator' => 'IN']]]);

        foreach ($products as $product) {
            $product_id = $product->ID;

            // Skip if product ID is in the exclusion list
            if (in_array($product_id, $product_ids_except)) {
                echo 'Product skipped: ' . $product->ID . ' - ' . $product->post_title . ' (' . $product->post_name . ')<br>';
                continue;
            }

            // Process product and its variations
            $product_obj = wc_get_product($product_id);

            if ($product_obj->is_type('variable')) {
                $variations = $product_obj->get_children();
                foreach ($variations as $variation_id) {
                    woocommerce_sale_price_update($variation_id, $start_date, $end_date, $discount_percentage, $round_precision);
                }
            } else {
                woocommerce_sale_price_update($product_id, $start_date, $end_date, $discount_percentage, $round_precision);
            }
        }
    }



    // Execute the function
    woocommerce_sale_price_apply();

}
