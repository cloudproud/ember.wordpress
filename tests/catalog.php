<?php

$product = new WC_Product_Simple();
$product->set_name('Synthetic product');
$product->set_regular_price('10');
$product->set_status('publish');
$product->set_virtual(true);
update_option('fixture_product', $product->save());
foreach (['cart', 'checkout'] as $page) {
    if (wc_get_page_id($page) < 1) {
        $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $page,
            'post_content' => "[woocommerce_{$page}]"]);
        update_option("woocommerce_{$page}_page_id", $id);
    }
}
echo wp_json_encode(['product' => $product->get_id(), 'cart' => wc_get_page_id('cart'), 'checkout' => wc_get_page_id('checkout')]);
