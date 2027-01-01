<?php

// WooCommerce - Set all products belonging to a specific list of category names to "Out of Stock"
// Last update: 2024-06-21


function function_product_set_out_of_stock_run()
{

    // Settings
    $product_categories = ['Specialty Coffees', 'Spezialitätenkaffees'];


    $products = new WP_Query(['post_type' => 'product', 'posts_per_page' => -1, 'tax_query' => [['taxonomy' => 'product_cat', 'field' => 'name', 'terms' => $product_categories]]]);

    if ($products->have_posts()) {
        while ($products->have_posts()) {
            $products->the_post();
            $product = wc_get_product(get_the_ID());
            if ($product) {
                // Stock status is recalculated on save for variable and stock-managed products (parent first, as variations can use the parent's stock)
                $items = $product->is_type('variable') ? array_merge([$product], array_filter(array_map('wc_get_product', $product->get_children()))) : [$product];
                foreach ($items as $item) {
                    if ($item->get_manage_stock()) {
                        $item->set_stock_quantity(0);
                    }
                    $item->set_stock_status('outofstock');
                    $item->save();
                }
            }
        }
        wp_reset_postdata();
    }
}


function_product_set_out_of_stock_run();
