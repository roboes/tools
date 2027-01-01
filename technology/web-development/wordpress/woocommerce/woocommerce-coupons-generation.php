<?php

// WooCommerce - Automated course coupon system
// Last update: 2026-08-25


/*
Notes:
- Custom product gift card amount purchase: Adds a numerical input field to specific simple products that allows users to choose a gift card value integer with 1 step.
- Price overriding: Dynamically sets the product price in the cart to match the custom product gift card amount purchased by the user.
- Quantity restrictions: Forces the quantity of these products to exactly one per order and blocks users from adding multiple gift cards of the same type to the cart.
- Automated coupon creation: When an order is paid, it automatically generates a unique WooCommerce coupon code using a random character string and a specific prefix (e.g. KA-GIFT- or KA-TRAINING-).
- Smart coupon expiry: Sets all generated coupons to expire on December 31st of the third year following the purchase.
- Usage restrictions: Restricts coupons to specific products if configured (e.g., training courses), but allows them to be used by any customer at checkout.
- Coupon balance tracking: For "fixed amount" coupons, the system tracks the remaining balance. If a coupon is partially used, it calculates the new balance and allows the code to be used again by any user until the value reaches zero.
- Multiple redemptions: Native WooCommerce support allows customers to apply multiple gift card codes to a single order. The system iterates through all applied coupons to deduct balances accordingly.
- Native compatibility: Supports multiple gift cards per order and "split payments" (e.g. gift card + credit card) natively through WooCommerce's standard coupon and payment flow.
- Coupon usage tracking: Each coupon stores metadata including:
  (1) "_coupon_purchased_on_order_id": The order ID that generated the coupon.
  (2) Coupon amount is updated directly via set_amount() after each redemption to reflect current balance.
- Each order related to creation or redemption of a coupon stores metadata including:
  (1) "_coupon_code_{meta_suffix}": The generated coupon code.
  (2) "_coupon_expiry_timestamp_{meta_suffix}": Unix timestamp of coupon expiration date.
  (3) "_coupon_balance_processed": Flag indicating balance deduction was completed.
  (4) "_coupon_balance_deducted": Amount deducted per coupon code (shown in a warning order note if the order is cancelled or failed; the balance is then corrected manually).
- PDF generation & emailing: Creates a custom PDF gift card using the Dompdf library and emails it to the customer automatically upon payment.
- Multilingual support: Uses Polylang/WPML to detect the order language and provides all notifications, emails, and PDF text in either German or English.
*/

/*
// Manually generate training coupon (100%) - sends coupon email + PDF to customer
generate_coupon_on_purchase(input: [
    'name'       => 'Firstname Lastname',
    'email'      => 'email@website.com',
    'item_id'    => 44043, // Product variation ID
    'language'   => 'de',
    'note'       => '',
]);
*/

/*
// Manually generate a fixed cart discount (gift card) coupon - sends coupon email + PDF to customer
generate_coupon_on_purchase(input: [
    'name'     => 'Firstname Lastname',
    'email'    => 'email@website.com',
    'item_id'  => 44185, // Product variation ID
    'amount'   => 0,
    'language' => 'de',
    'note'     => '',
]);
*/

/*
// Manually resend the coupon email and PDF to the customer for a given coupon ID
$coupon_id = 44534;
$coupon    = new WC_Coupon($coupon_id);
$coupon_code = $coupon->get_code();

// Get the order the coupon was generated from
$order_id = $coupon->get_meta('_coupon_purchased_on_order_id');
$order    = $order_id ? wc_get_order($order_id) : null;

if (!$order) {
    echo "Error: Could not find order linked to coupon #{$coupon_id}.";
    return;
}

// Find the matching order item and config
$found = false;
foreach ($order->get_items() as $item) {
    $product_id  = $item->get_variation_id() ?: $item->get_product_id();
    $coupon_data = get_coupon_variation_validation($product_id);

    if (!$coupon_data) continue;

    $suffix = $coupon_data->config['meta_key_suffix'];

    // Confirm this is the right coupon type for this item (case-insensitive)
    if (strtoupper($item->get_meta('_coupon_code') ?: $order->get_meta('_coupon_code_' . $suffix)) !== strtoupper($coupon_code)) continue;

    $found = true;
    $product_parent_id      = wp_get_post_parent_id($product_id) ?: $product_id;
    $product_parent_name    = get_the_title($product_parent_id);
    $product_url            = get_permalink($product_parent_id);
    $language               = apply_filters('wpml_element_language_code', null, ['element_id' => $order_id, 'element_type' => 'post']) ?: 'de';
    $coupon_is_fixed_amount = $coupon_data->config['coupon_is_fixed_amount'];
    $coupon_amount_formatted = html_entity_decode(wp_strip_all_tags(wc_price(wc_prices_include_tax() ? (float) $item->get_total() + (float) $item->get_total_tax() : (float) $item->get_total())));

    $product_display_name = $coupon_is_fixed_amount
        ? ($language === 'de' ? $product_parent_name . ' im Wert von ' . $coupon_amount_formatted : $product_parent_name . ' with a value of ' . $coupon_amount_formatted)
        : ($language === 'de' ? 'Gutschein ' . $product_parent_name : 'Gift card ' . $product_parent_name);

    send_coupon_email(
        order: $order,
        product_parent_name: $product_parent_name,
        product_display_name: $product_display_name,
        product_url: $product_url,
        meta_suffix: $suffix,
        coupon_is_fixed_amount: $coupon_is_fixed_amount,
        coupon_amount_formatted: $coupon_amount_formatted,
        coupon_code: strtoupper($coupon_code),
        language: $language
    );

    echo "Success: Email with PDF resent for coupon " . strtoupper($coupon_code) . " (Order #{$order_id})";
    break;
}

if (!$found) echo "Error: Could not match coupon #{$coupon_id} to any item in Order #{$order_id}.";
*/



// Requires Dompdf 3.1.6 (https://github.com/dompdf/dompdf) installed via Composer:
// cd /home/website.com/public_html/wp-content/
// composer require dompdf/dompdf
use Dompdf\Dompdf;
use Dompdf\Options;

require_once WP_CONTENT_DIR . '/vendor/autoload.php';


if (function_exists('WC')) {

    function get_coupon_variation_validation(int $item_id): object|bool
    {
        // Settings
        $settings_coupon = [
            [
                'coupon_prefix'           => 'KA-TRAINING-',
                'meta_key_suffix'         => 'training_home_barista',
                'purchasable_ids'         => [44043, 44044], // Product IDs or product variation IDs that, when purchased, trigger the generation of a coupon
                'redeemable_ids'          => [22204, 31437], // Product IDs or product variation IDs to which the these coupons can be applied to
                'excluded_redeemable_ids' => [44043, 44044], // Product IDs or product variation IDs to which the these coupons can not be applied to
                'coupon_is_fixed_amount'  => false,
            ],
            [
                'coupon_prefix'           => 'KA-GIFT-',
                'meta_key_suffix'         => 'gift_card',
                'purchasable_ids'         => [44185, 44187],
                'redeemable_ids'          => [],
                'excluded_redeemable_ids' => [44185, 44187],
                'coupon_is_fixed_amount'  => true,
            ],
        ];

        foreach ($settings_coupon as $group) {
            if (in_array(needle: $item_id, haystack: $group['purchasable_ids'], strict: true)) {
                return (object) [
                    'config' => $group,
                ];
            }
        }

        return false;
    }


    if (!is_admin()) {

        // Force "Sold Individually" for coupon variations
        add_filter(hook_name: 'woocommerce_is_sold_individually', callback: function ($individually, $product) {

            $coupon_product = get_coupon_variation_validation(item_id: $product->get_id());

            if ($coupon_product) {
                return true;
            }

            return $individually;

        }, priority: 10, accepted_args: 2);

    }


    // Generate Coupon on Purchase
    add_action(hook_name: 'woocommerce_payment_complete', callback: 'generate_coupon_on_purchase', priority: 10, accepted_args: 1);
    add_action(hook_name: 'woocommerce_order_status_completed', callback: 'generate_coupon_on_purchase', priority: 10, accepted_args: 1);

    function generate_coupon_on_purchase(int|array $input): void
    {
        $is_manual = is_array($input);
        $order = null;
        $order_id = 0;

        if (!$is_manual) {
            $order_id = $input;
            $order = wc_get_order($order_id);
            if (!$order instanceof WC_Order) {
                return;
            }

            // Get order language (Polylang/WPML)
            $order_language = apply_filters('wpml_element_language_code', null, ['element_id' => $order->get_id(), 'element_type' => 'post']) ?: 'en';
            $customer_name  = "{$order->get_billing_first_name()} {$order->get_billing_last_name()}";
            $customer_email = $order->get_billing_email();
            $purchase_date  = $order->get_date_created();

            $items_to_process = [];
            foreach ($order->get_items() as $line_item) {
                $items_to_process[] = [
                    'id'        => $line_item->get_variation_id() ?: $line_item->get_product_id(),
                    // Amount paid for the line (gross if the shop prices include tax, same as the balance deduction)
                    'amount'    => wc_prices_include_tax() ? (float) $line_item->get_total() + (float) $line_item->get_total_tax() : (float) $line_item->get_total(),
                    'line_item' => $line_item,
                ];
            }
        } else {
            // Manual Input logic
            $customer_name  = $input['name'] ?? 'Valued Customer';
            $customer_email = $input['email'] ?? '';
            $order_language = $input['language'] ?? 'en';
            $purchase_date  = new DateTimeImmutable(datetime: 'now', timezone: wp_timezone());
            $items_to_process = [[
                'id'     => $input['item_id'],
                'amount' => $input['amount'] ?? 0,
                'note'   => $input['note'] ?? '',
            ]];
        }

        foreach ($items_to_process as $item) {
            $coupon_data = get_coupon_variation_validation(item_id: $item['id']);

            if ($coupon_data) {
                // Skip if a coupon was already generated for this order line (only for real orders)
                if ($order && $item['line_item']->get_meta('_coupon_code')) {
                    continue;
                }

                // Orders processed before per-line tracking: one coupon per type was generated
                if ($order && $order->get_meta('_coupon_code_' . $coupon_data->config['meta_key_suffix']) && $order->get_meta('_coupon_codes_per_line') !== 'yes') {
                    continue;
                }

                $config = $coupon_data->config;

                // Setup Data
                $random_part = strtoupper(string: wp_generate_password(length: 10, special_chars: false));
                $coupon_code = "{$config['coupon_prefix']}{$random_part}";
                $coupon_is_fixed_amount = (isset($config['coupon_is_fixed_amount']) && $config['coupon_is_fixed_amount'] === true);
                $coupon_amount = $item['amount'];
                $coupon_amount_formatted = html_entity_decode(wp_strip_all_tags(wc_price($coupon_amount)));
                $product_parent_id = wp_get_post_parent_id($item['id']) ?: $item['id'];
                $product_parent_name = get_the_title($product_parent_id);
                $product_url = get_permalink($product_parent_id);
                $description = "{$product_parent_name} - " . ($is_manual ? "Manually created" : "Purchased") . " on {$purchase_date->format('Y-m-d H:i:s')}" . ($order ? " (Order #{$order_id})" : " for {$customer_name}");

                // Create coupon
                $coupon = new WC_Coupon();
                $coupon->set_code(code: $coupon_code);

                if ($coupon_is_fixed_amount) {
                    // Fixed amount
                    $coupon->set_amount(amount: $coupon_amount);
                    $coupon->set_discount_type(discount_type: 'fixed_cart');
                    $coupon->set_usage_limit(usage_limit: 0); // Unlimited
                    $coupon->set_individual_use(is_individual_use: false);
                    if (class_exists('WooCommerce_Germanized')) {
                        $coupon->update_meta_data('is_voucher', 'yes');
                    }
                    if ($order_language == 'de') {
                        $product_display_name = $product_parent_name . ' im Wert von ' . $coupon_amount_formatted;
                    } else {
                        $product_display_name = $product_parent_name . ' with a value of ' . $coupon_amount_formatted;
                    }
                } else {
                    // 100% training gift card
                    $coupon->set_amount(amount: 100);
                    $coupon->set_discount_type(discount_type: 'percent');
                    $coupon->set_usage_limit(usage_limit: 1);
                    $coupon->set_limit_usage_to_x_items(limit_usage_to_x_items: 1); // Only discount 1 course item in the cart, even if multiple eligible courses are present
                    $coupon->set_individual_use(is_individual_use: false);
                    // if (class_exists('WooCommerce_Germanized')) {
                    //     $coupon->update_meta_data('is_voucher', 'no');
                    // }
                    if ($order_language == 'de') {
                        $product_display_name = 'Gutschein ' . $product_parent_name;
                    } else {
                        $product_display_name = 'Gift card ' . $product_parent_name;
                    }
                }

                $coupon->update_meta_data('_coupon_value_initial', (float)$coupon->get_amount());
                $coupon->set_description(description: $description);
                if ($order) {
                    $coupon->update_meta_data('_coupon_purchased_on_order_id', $order_id);
                } else {
                    $coupon->update_meta_data('_coupon_generated_manually', 'yes');
                    $coupon->update_meta_data('_coupon_generated_for_email', $customer_email);
                }
                $coupon->set_product_ids(product_ids: $config['redeemable_ids'] ?? []);
                $coupon->set_excluded_product_ids(excluded_product_ids: $config['excluded_redeemable_ids'] ?? []);

                $coupon_expiry_date = new DateTimeImmutable(datetime: ($purchase_date->format(format: 'Y') + 3) . '-12-31 23:59:59', timezone: wp_timezone());
                $coupon->set_date_expires(date: $coupon_expiry_date->getTimestamp());
                $coupon->save();

                if ($order) {
                    // Log to order line
                    $item['line_item']->update_meta_data('_coupon_code', $coupon_code);
                    $item['line_item']->save();

                    // Log to order
                    $order->update_meta_data('_coupon_codes_per_line', 'yes');
                    $order->update_meta_data('_coupon_code_' . $coupon_data->config['meta_key_suffix'], $coupon_code);
                    $order->update_meta_data('_coupon_expiry_timestamp_' . $coupon_data->config['meta_key_suffix'], $coupon_expiry_date->getTimestamp());
                    $order->save();
                    $order->add_order_note("Coupon created: {$coupon_code}. Valid for: {$product_parent_name}.");
                }

                // Send email
                send_coupon_email(order: $order, product_parent_name: $product_parent_name, product_display_name: $product_display_name, product_url: $product_url, meta_suffix: $coupon_data->config['meta_key_suffix'], coupon_is_fixed_amount: $coupon_is_fixed_amount, coupon_amount_formatted: $coupon_amount_formatted, coupon_code: $coupon_code, language: $order_language, manual_data: ['name' => $customer_name, 'email' => $customer_email, 'expiry' => $coupon_expiry_date->getTimestamp(), 'note' => $item['note'] ?? '']);
            }
        }
    }

    // Send coupon per email
    function send_coupon_email(?WC_Order $order, string $product_parent_name, string $product_display_name, string $product_url, string $meta_suffix, bool $coupon_is_fixed_amount, string $coupon_amount_formatted, string $coupon_code, string $language, array $manual_data = []): void
    {

        // Setup
        $customer_name  = $order ? $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() : $manual_data['name'];
        $customer_email = $order ? $order->get_billing_email() : $manual_data['email'];
        $expiry_ts      = $order ? $order->get_meta('_coupon_expiry_timestamp_' . $meta_suffix) : $manual_data['expiry'];
        $coupon_expiry_date = DateTimeImmutable::createFromFormat(format: 'U', datetime: (string)$expiry_ts, timezone: wp_timezone());

        $email_coupon_code_style = 'font-family: "Courier New", Courier, monospace;';

        $email_data = [
            'en' => [
                'subject' => get_option(option: 'blogname') . " - {$product_display_name}",
                'heading' => "{$product_display_name}",
                'body' => "Hello {$customer_name},<br><br>" . ($order ? "Thank you for your order! Your" : "Your") . " <strong>{$product_display_name}</strong> is now active.<br><br>Gift card code: <strong style='{$email_coupon_code_style}'>{$coupon_code}</strong>" .
                    ($coupon_is_fixed_amount ? "<br>Amount: <strong>" . $coupon_amount_formatted . "</strong>" : "") .
                    "<br>Valid until: <strong>{$coupon_expiry_date->format(format: get_option('date_format'))}</strong><br><br><a href='" . esc_url($product_url) . "'>Product information and legal notices</a><br><br>Simply use this coupon at checkout for your next booking." . (!empty($manual_data['note'] ?? '') ? "<br><br><small style='color: #666666;'>" . esc_html($manual_data['note']) . "</small>" : "") . ($coupon_is_fixed_amount ? "<br><br><br><small style='color: #666666;'>Multi-purpose voucher according to Section 3 (15) of the German VAT Act (UStG). VAT is only due upon redemption.</small>" : "")
            ],
            'de' => [
                'subject' => get_option(option: 'blogname') . " - {$product_display_name}",
                'heading' => "{$product_display_name}",
                'body' => "Hallo {$customer_name},<br><br>" . ($order ? "Vielen Dank für deine Bestellung! Dein" : "Dein") . " <strong>{$product_display_name}</strong> ist jetzt aktiv.<br><br>Gutscheincode: <strong style='{$email_coupon_code_style}'>{$coupon_code}</strong>" .
                    ($coupon_is_fixed_amount ? "<br>Wert: <strong>" . $coupon_amount_formatted . "</strong>" : "") .
                    "<br>Gültig bis: <strong>{$coupon_expiry_date->format(format: get_option('date_format'))}</strong><br><br><a href='" . esc_url($product_url) . "'>Produktinformationen und rechtliche Hinweise</a><br><br>Nutze diesen Gutschein einfach bei deiner nächsten Buchung im Warenkorb." . (!empty($manual_data['note'] ?? '') ? "<br><br><small style='color: #666666;'>" . esc_html($manual_data['note']) . "</small>" : "") . ($coupon_is_fixed_amount ? "<br><br><br><small style='color: #666666;'>Mehrzweckgutschein gemäß § 3 Abs. 15 UStG. Die Umsatzsteuer fällt erst bei Einlösung an.</small>" : "")
            ],
        ];

        $content = $email_data[$language] ?? $email_data['en'];
        $attachment_pdf_path = generate_gift_card_pdf(order: $order, product_parent_name: $product_parent_name, meta_suffix: $meta_suffix, coupon_is_fixed_amount: $coupon_is_fixed_amount, coupon_amount_formatted: $coupon_amount_formatted, language: $language, manual_data: $manual_data + ['code' => $coupon_code]);

        // Send email
        $mailer = WC()->mailer();
        $mailer->send(to: $customer_email, subject: $content['subject'], message: $mailer->wrap_message(email_heading: $content['heading'], message: $content['body']), headers: ["Content-Type: text/html; charset=UTF-8"], attachments: [$attachment_pdf_path]);

        if (file_exists($attachment_pdf_path)) {
            unlink($attachment_pdf_path);
        }
    }

    function generate_gift_card_pdf(?WC_Order $order, string $product_parent_name, string $meta_suffix, bool $coupon_is_fixed_amount, string $coupon_amount_formatted, string $language, array $manual_data = []): string
    {
        // Settings
        $background_path = wp_upload_dir()['basedir'] . '/background-1.jpg';
        $logo_path  = wp_upload_dir()['basedir'] . '/logo.svg';

        // Setup
        $purchase_date  = $order ? $order->get_date_created() : new DateTimeImmutable(datetime: 'now', timezone: wp_timezone());
        $site_url       = get_option(option: 'siteurl');
        $blog_name      = get_option(option: 'blogname');
        $coupon_code    = $manual_data['code'] ?? $order->get_meta('_coupon_code_' . $meta_suffix);
        $coupon_expiry_timestamp   = $order ? $order->get_meta('_coupon_expiry_timestamp_' . $meta_suffix) : $manual_data['expiry'];

        // Translations
        if ($language === 'de') {
            $text_for      = "Gutschein für den";
            $text_code     = "Gutscheincode";
            $text_title    = $coupon_is_fixed_amount ? "Online-Shop im Wert von " . $coupon_amount_formatted : $product_parent_name;
            $text_valid    = $coupon_is_fixed_amount ? "Dieser Gutschein hat einen Wert von <strong>{$coupon_amount_formatted}</strong> und ist im Online-Shop einlösbar" : "Dieser Gutschein ist gültig für ein <strong>{$product_parent_name}</strong>";
            $text_at       = $coupon_is_fixed_amount ? "von" : "bei";
            $text_bought   = $order ? "Gekauft am" : "Erstellt am";
            $text_until    = "Gültig bis";
            $text_redeem   = "Einlösbar unter";
            $text_tax      = "Mehrzweckgutschein gemäß § 3 Abs. 15 UStG. Die Umsatzsteuer fällt erst bei Einlösung an.";
        } else {
            $text_for      = "Gift card for the";
            $text_code     = "Gift card code";
            $text_title = $coupon_is_fixed_amount ? "online shop with a value of " . $coupon_amount_formatted : $product_parent_name;
            $text_valid    = $coupon_is_fixed_amount ? "This gift card has a value of <strong>{$coupon_amount_formatted}</strong> and is redeemable at the online shop" : "This gift card is valid for a <strong>{$product_parent_name}</strong>";
            $text_at       = "at";
            $text_bought   = $order ? "Purchased on" : "Created on";
            $text_until    = "Valid until";
            $text_redeem   = "Redeemable at";
            $text_tax      = "Multi-purpose voucher according to Section 3 (15) of the German VAT Act (UStG). VAT is only due upon redemption.";
        }

        // Setup Dompdf
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Helvetica');
        $dompdf = new Dompdf($options);

        // Convert background image to Base64
        $background_base64 = '';
        if (file_exists($background_path)) {
            $background_data = file_get_contents($background_path);
            $background_base64 = 'data:image/jpeg;base64,' . base64_encode($background_data);
        }

        // Convert logo image to Base64
        $logo_base64 = '';
        if (file_exists($logo_path)) {
            $logo_data = file_get_contents($logo_path);
            $logo_base64 = 'data:image/svg+xml;base64,' . base64_encode($logo_data);
        }

        ob_start();
        ?>
        <!DOCTYPE html>
        <html>
        <head>
            <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
            <style>
            @page {
                margin: 0;
            }

            body {
                margin: 0;
                padding: 0;
                font-family: 'Helvetica', sans-serif;
                background-color: #8a694e;
                color: #ffffff;
                line-height: 1.4;
            }

            /* Fold Mark Styling using CSS calc for A4 (297mm height) */
            .fold-mark {
                position: absolute;
                width: 12px;
                height: 1px;
                background-color: rgba(255, 255, 255, 0.25);
                z-index: 10;
            }

            .fold-mark.left {
                left: 0;
            }

            .fold-mark.right {
                right: 0;
            }

            .fold-mark.top-fold {
                top: calc(297mm / 3);
            }

            .fold-mark.bottom-fold {
                top: calc(297mm * 2 / 3);
            }

            .header-image-container {
                width: 100%;
                height: 440px;
                overflow: hidden;
                display: block;
            }

            .header-image {
                width: 100%;
                height: 440px;
            }

            .content {
                text-align: center;
                padding: 60px 60px 0 60px;
                position: relative;
            }

            .logo {
                width: 220px;
                margin-bottom: 50px;
            }

            .label {
                text-transform: uppercase;
                letter-spacing: 2px;
                font-size: 13px;
                opacity: 0.8;
                margin-bottom: 8px;
            }

            .gift-card-title {
                font-size: 34px;
                font-weight: bold;
                text-transform: uppercase;
                line-height: 1.1;
                margin-bottom: 30px;
            }

            .product-highlight {
                font-size: 20px;
                margin: 40px 0;
                border-top: 1px solid rgba(255, 255, 255, 0.3);
                border-bottom: 1px solid rgba(255, 255, 255, 0.3);
                padding: 12px 0;
                text-transform: uppercase;
                letter-spacing: 2px;
            }

            .coupon-container {
                background: rgba(0, 0, 0, 0.1);
                border: 2px dashed #ffffff;
                padding: 20px;
                margin: 20px auto;
                width: 80%;
            }

            .coupon-code {
                font-family: 'Courier', 'Courier New', monospace;
                font-size: 20px;
                font-weight: bold;
                letter-spacing: 2px;
                white-space: nowrap;
            }

            .meta-info {
                margin-top: 25px;
                font-size: 12px;
                color: rgba(255, 255, 255, 0.8);
            }

            .tax-info {
                margin-top: 20px;
                font-size: 10px;
                color: rgba(255, 255, 255, 0.6);
                font-style: italic;
                padding: 0 30px;
            }

            .footer-branding {
                position: absolute;
                bottom: 30px;
                width: 100%;
                text-align: center;
                font-size: 11px;
                opacity: 0.7;
            }

            a {
                color: #ffffff;
                text-decoration: none;
            }
            </style>
        </head>
        <body>
            <div class="fold-mark left top-fold"></div>
            <div class="fold-mark right top-fold"></div>
            <div class="fold-mark left bottom-fold"></div>
            <div class="fold-mark right bottom-fold"></div>
            <div class="header-image-container">
            <?php if (!empty($background_base64)): ?>
            <img src="<?php echo $background_base64; ?>" class="header-image"/>
            <?php endif; ?>
            </div>
            <div class="content">
            <?php if (!empty($logo_base64)): ?>
            <img src="<?php echo $logo_base64; ?>" class="logo"/>
            <?php endif; ?>
            <div class="label"><?php echo $text_for; ?></div>
            <div class="gift-card-title"><?php echo $text_title; ?></div>
            <div class="product-highlight"><?php echo esc_html($text_code); ?></div>
            <div style="font-size: 15px; margin-bottom: 20px"><?php echo $text_valid; ?> <?php echo $text_at; ?> <?php echo esc_html($blog_name); ?>.</div>
            <div class="coupon-container">
                <span class="coupon-code"> <?php echo esc_html($coupon_code); ?> </span>
            </div>
            <div class="meta-info">
                <?php echo esc_html($text_bought); ?>: <?php echo $purchase_date->format(format: 'd.m.Y'); ?> &nbsp; | &nbsp; <?php echo esc_html($text_until); ?>: <?php echo date('d.m.Y', (int)$coupon_expiry_timestamp); ?>
                <br />
                <?php echo esc_html($text_redeem); ?>
                <a
                href="
        <?php echo esc_url($site_url); ?>"
                >
                <?php echo esc_html($site_url); ?>
                </a>
            </div>
            <?php if ($coupon_is_fixed_amount) : ?>
            <div class="tax-info"><?php echo esc_html($text_tax); ?></div>
            <?php endif; ?>
            </div>
            <div class="footer-branding">
            <?php echo esc_html($blog_name); ?> <br />
            <?php echo esc_html($site_url); ?>
            </div>
        </body>
        </html>
        <?php
        $html = ob_get_clean();

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $folder_path = wp_upload_dir()['basedir'] . '/coupons';

        // Create the folder if it doesn't exist
        if (! file_exists($folder_path)) {
            wp_mkdir_p($folder_path);
        }

        $attachment_pdf_path = $folder_path . '/Gift-Card-' . $coupon_code . '.pdf';
        file_put_contents(filename: $attachment_pdf_path, data: $dompdf->output());

        return $attachment_pdf_path;

    }


    // Deducts used amount from coupon balance and tracks redemption history (immediately when the order is placed at checkout)
    add_action(hook_name: 'woocommerce_checkout_order_processed', callback: 'coupon_balance', priority: 10, accepted_args: 1);

    // Alternative (not used): deduct only when the order reaches a paid/placed status. Not used because orders paid by
    // "Direkte Banküberweisung" (BACS) need a manual payment check, so the gift card balance must be reserved already at checkout.
    // add_action(hook_name: 'woocommerce_order_status_on-hold', callback: 'coupon_balance', priority: 10, accepted_args: 1);
    // add_action(hook_name: 'woocommerce_order_status_processing', callback: 'coupon_balance', priority: 10, accepted_args: 1);
    // add_action(hook_name: 'woocommerce_order_status_completed', callback: 'coupon_balance', priority: 10, accepted_args: 1);

    // Cancelled or failed orders: only add a warning order note (the balance is corrected manually if needed)
    add_action(hook_name: 'woocommerce_order_status_cancelled', callback: 'coupon_balance_cancelled_warning', priority: 10, accepted_args: 1);
    add_action(hook_name: 'woocommerce_order_status_failed', callback: 'coupon_balance_cancelled_warning', priority: 10, accepted_args: 1);

    // Serializes balance updates across parallel requests (e.g. two orders using the same gift card at the same time)
    // Returns true if the lock was acquired (GET_LOCK returns 1, 0 on timeout and NULL on error)
    function coupon_balance_lock(bool $acquire, int $order_id = 0): bool
    {
        global $wpdb;

        if (!$acquire) {
            $wpdb->get_var("SELECT RELEASE_LOCK('coupon_balance')");
            return true;
        }

        $locked = (string) $wpdb->get_var("SELECT GET_LOCK('coupon_balance', 10)") === '1';

        // Continue without the lock (skipping would leave the balance unchanged), but make it visible so the balance can be checked
        if (!$locked) {
            error_log("coupon_balance: lock not acquired for order #{$order_id}, continuing without lock");
            $order = wc_get_order($order_id);
            // Only orders that used a gift card (fixed_cart coupon, same as the balance deduction) get the note
            $order_has_gift_card = $order && array_filter($order->get_coupon_codes(), static fn (string $code): bool => (new WC_Coupon($code))->get_discount_type() === 'fixed_cart');
            if ($order_has_gift_card) {
                $order->add_order_note('Gift card balance updated without database lock (lock not acquired). Please check the gift card balance.');
            }
        }

        return $locked;
    }

    // Loads the coupon bypassing cached values, so the balance read inside the lock is current
    function coupon_balance_coupon_load(string $coupon_code): ?WC_Coupon
    {
        $coupon_id = wc_get_coupon_id_by_code($coupon_code);
        if (!$coupon_id) {
            return null;
        }
        clean_post_cache($coupon_id);
        return new WC_Coupon($coupon_id);
    }

    function coupon_balance(int $order_id): void
    {
        $locked = coupon_balance_lock(acquire: true, order_id: $order_id);
        try {
            coupon_balance_deduct(order_id: $order_id);
        } finally {
            if ($locked) {
                coupon_balance_lock(acquire: false);
            }
        }
    }

    function coupon_balance_deduct(int $order_id): void
    {
        $order = wc_get_order($order_id);

        // Safety check: Prevents re-running if status changes
        if (!$order || $order->get_meta('_coupon_balance_processed') === 'yes') {
            return;
        }

        $coupons_applied = $order->get_coupon_codes();

        if (empty($coupons_applied)) {
            return;
        }

        $coupons_deducted = [];

        foreach ($coupons_applied as $coupon_code) {
            $coupon = coupon_balance_coupon_load(coupon_code: $coupon_code);
            if (!$coupon) {
                continue;
            }
            // Target all fixed_cart coupons
            if ($coupon->get_id() !== 0 && $coupon->get_discount_type() === 'fixed_cart') {
                // Get the specific discount this coupon provided in this order
                $discount_applied = 0;

                // Check if this is a Germanized voucher (stored as fee)
                if (class_exists('WooCommerce_Germanized') && $coupon->get_meta('is_voucher') === 'yes') {
                    // Germanized vouchers are stored as fees in the order
                    foreach ($order->get_fees() as $fee) {
                        // Match fee to coupon by checking the _code meta
                        if ($fee->get_meta('_is_voucher') === 'yes' && $fee->get_meta('_code') === $coupon_code) {
                            // Fee total is negative, so we need to make it positive
                            $discount_applied = abs((float) $fee->get_total());
                            break;
                        }
                    }
                } else {
                    // Standard WooCommerce coupon handling
                    foreach ($order->get_coupons() as $order_coupon) {
                        if (strcasecmp($order_coupon->get_code(), $coupon_code) === 0) {
                            // Use gross for gift cards if shop includes tax; otherwise use net
                            if (wc_prices_include_tax()) {
                                $discount_applied = (float) $order_coupon->get_discount() + (float) $order_coupon->get_discount_tax();
                            } else {
                                $discount_applied = (float) $order_coupon->get_discount();
                            }
                            break;
                        }
                    }
                }

                // Subtract balance
                $coupon_current_balance = (float) $coupon->get_amount();
                $coupon_new_balance = max(0, $coupon_current_balance - $discount_applied);
                $coupon->set_amount($coupon_new_balance);
                $coupons_deducted[$coupon_code] = ['amount' => $coupon_current_balance - $coupon_new_balance];

                // If the balance is now zero, set the limit to the current usage so it officially "expires" and can't be added to future carts
                if ($coupon_new_balance <= 0.01) {
                    // Include this order's usage if WooCommerce has not counted it yet
                    $coupon->set_usage_limit($coupon->get_usage_count() + ($order->get_data_store()->get_recorded_coupon_usage_counts($order) ? 0 : 1));
                }

                $coupon->save();
            }
        }

        // Lock the order so the balance is not subtracted again
        $order->update_meta_data('_coupon_balance_processed', 'yes');
        $order->update_meta_data('_coupon_balance_deducted', $coupons_deducted);
        $order->save();

    }

    function coupon_balance_cancelled_warning(int $order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $coupons_deducted = $order->get_meta('_coupon_balance_deducted');
        if (!is_array($coupons_deducted) || empty($coupons_deducted)) {
            return;
        }

        // The balance is not restored automatically (the order could still be paid later); correct it manually if needed
        foreach ($coupons_deducted as $coupon_code => $deduction) {
            if ((float) $deduction['amount'] <= 0) {
                continue;
            }
            $order->add_order_note("⚠️ Gift card {$coupon_code}: " . html_entity_decode(wp_strip_all_tags(wc_price($deduction['amount']))) . " was deducted from its balance. This order is now " . wc_get_order_status_name($order->get_status()) . ". If it is not paid, or the customer reorders without this discount, go to Marketing → Coupons → {$coupon_code}, add the amount back to Coupon amount and empty Usage limit per coupon (unlimited).");
        }
    }

    add_action(hook_name: 'woocommerce_cart_totals_after_order_total', callback: 'gift_card_balance_projected_display', priority: 10, accepted_args: 0);
    add_action(hook_name: 'woocommerce_review_order_after_order_total', callback: 'gift_card_balance_projected_display', priority: 10, accepted_args: 0);

    // Displays the projected remaining balance for gift cards on the cart and checkout pages
    function gift_card_balance_projected_display()
    {
        $browsing_language = (defined('ICL_LANGUAGE_CODE')) ? ICL_LANGUAGE_CODE : 'en';

        foreach (WC()->cart->get_applied_coupons() as $coupon_code) {
            $coupon = new WC_Coupon($coupon_code);

            // If it's not a fixed amount coupon, skip it immediately
            if ($coupon->get_discount_type() !== 'fixed_cart') {
                continue;
            }

            $coupon_balance_current = (float) $coupon->get_amount();
            $coupon_balance_deduction = 0;

            // Check if this is a Germanized voucher (stored as fee)
            if (class_exists('WooCommerce_Germanized') && $coupon->get_meta('is_voucher') === 'yes') {
                // Germanized vouchers are stored as fees, not as coupon discounts
                foreach (WC()->cart->get_fees() as $fee) {
                    if ($fee->id === 'voucher_' . $coupon_code) {
                        // Fee total is negative, so we need to make it positive
                        $coupon_balance_deduction = abs((float) $fee->total);
                        break;
                    }
                }
            } else {
                // Standard WooCommerce coupon handling
                if (wc_prices_include_tax()) {
                    $coupon_balance_deduction = (float) WC()->cart->get_coupon_discount_amount($coupon_code) + (float) WC()->cart->get_coupon_discount_tax_amount($coupon_code);
                } else {
                    $coupon_balance_deduction = (float) WC()->cart->get_coupon_discount_amount($coupon_code);
                }
            }

            $coupon_balance_remaining_after_purchase = $coupon_balance_current - $coupon_balance_deduction;

            // Add the coupon code to the label for clarity
            if ($browsing_language === 'de') {
                $label = 'Gutschein-Restguthaben nach Kauf (' . $coupon_code . ')';
            } else {
                $label = 'Gift Card balance after purchase (' . $coupon_code . ')';
            }

            echo '<tr class="gift-card-balance-info">
                <th>' . esc_html($label) . '</th>
                <td data-title="' . esc_attr($label) . '"><strong>' . wc_price($coupon_balance_remaining_after_purchase) . '</strong></td>
            </tr>';
        }
    }


    // Gift card product logic
    add_action(hook_name: 'woocommerce_before_add_to_cart_form', callback: 'add_custom_coupon_amount_field', priority: 10, accepted_args: 0);

    function add_custom_coupon_amount_field(): void
    {
        $product = wc_get_product();

        // Settings
        static $product_ids = [44185, 44187];
        $messages = [
            'en' => [
                'label' => 'Gift Card Amount',
                'range' => '€15,00 - €250,00',
                'error_empty' => 'Please enter a gift card amount between €15 and €250.',
                'error_range' => 'The gift card amount must be between €15 and €250.'
            ],
            'de' => [
                'label' => 'Gutscheinwert',
                'range' => '€15,00 - €250,00',
                'error_empty' => 'Bitte gib einen Gutscheinbetrag zwischen €15 und €250 ein.',
                'error_range' => 'Der Gutscheinbetrag muss zwischen €15 und €250 liegen.'
            ]
        ];

        if (!$product || !in_array($product->get_id(), $product_ids)) {
            return;
        }

        $browsing_language = defined('ICL_LANGUAGE_CODE') ? ICL_LANGUAGE_CODE : 'en';

        $text = $messages[$browsing_language] ?? $messages['en'];

        // Pull WooCommerce settings for JavaScript
        $currency_params = [
            'symbol'    => get_woocommerce_currency_symbol(),
            'pos'       => get_option('woocommerce_currency_pos'),
            'decimals'  => wc_get_price_decimals(),
            'locale'    => ($browsing_language === 'de' ? 'de-DE' : 'en-US')
        ];

        ?>
        <style>
            .coupon-amount-table {
                width: 80%;
                max-width: 80%;
                table-layout: fixed;
            }
            #coupon_amount {
                width: 100%;
                max-width: none;
                border: 1px solid #262626;
                border-radius: 0;
                padding: 8px 12px;
                background: transparent;
                color: #262626;
                font-family: 'Inter', sans-serif;
                font-size: 15px;
                box-sizing: border-box;
                text-align: center;
            }
            #coupon_amount:focus {
                outline: none;
                border-color: #262626;
            }
        </style>

        <!-- UI Styling: Mimics the "Variations Form" layout for single products to ensure design consistency with the theme's standard variable products -->
        <form class="variations_form cart" method="post" enctype="multipart/form-data">
            <table class="variations coupon-amount-table">
                <tbody>
                    <tr>
                        <th class="label"><label for="coupon_amount"><?php echo esc_html($text['label']); ?></label></th>
                        <td class="value">
                            <input type="number" id="coupon_amount" name="coupon_amount" min="15" max="250" step="1" value="" placeholder="<?php echo esc_attr($text['range']); ?>" required>
                        </td>
                    </tr>
                </tbody>
            </table>
        </form>

        <script type="text/javascript">
        jQuery(function($) {
            const params = <?php echo wp_json_encode($currency_params); ?>;
            const $input = $('#coupon_amount');
            const $button = $(".single_add_to_cart_button");
            const $wcForm = $('form.cart').not($input.closest('form'));

            // Add hidden field to the real WooCommerce form
            $wcForm.append('<input type="hidden" name="coupon_amount" id="coupon_amount_hidden" value="">');
            const $hiddenInput = $('#coupon_amount_hidden');

            const formatter = new Intl.NumberFormat(params.locale, {
                minimumFractionDigits: parseInt(params.decimals),
                maximumFractionDigits: parseInt(params.decimals)
            });

            function formatPrice(price) {
                const formatted = formatter.format(price);
                switch(params.pos) {
                    case "left": return params.symbol + formatted;
                    case "right": return formatted + params.symbol;
                    case "left_space": return params.symbol + " " + formatted;
                    case "right_space": return formatted + " " + params.symbol;
                    default: return params.symbol + formatted;
                }
            }

            // Round to nearest integer on input and sync to hidden field
            $input.on('input', function() {
                const val = parseFloat($(this).val());
                if (!isNaN(val)) {
                    const rounded = Math.round(val);
                    $(this).val(rounded);
                    $hiddenInput.val(rounded);
                } else {
                    $hiddenInput.val('');
                }
            });

            // Round on blur to ensure integer value
            $input.on('blur', function() {
                const val = parseFloat($(this).val());
                if (!isNaN(val)) {
                    const rounded = Math.round(val);
                    $(this).val(rounded);
                    $hiddenInput.val(rounded);
                }
            });

            // Sync on change as well
            $input.on('change', function() {
                $hiddenInput.val($(this).val());
            });

            function updateDisplay() {
                const val = parseFloat($input.val()) || 0;
                const qty = parseInt($('input[name="quantity"]').val(), 10) || 1;
                const totalPrice = val * qty;
                const formattedPrice = formatPrice(totalPrice)

                // Update the "Add to Cart" button
                $button.find('span[data-price]').remove();
                if (val > 0) {
                    $button.append('<span data-price> - ' + formattedPrice + '</span>');
                }

                // Update the Elementor "Price" widget
                const $priceDisplay = $('.elementor-widget-woocommerce-product-price .price .woocommerce-Price-amount bdi');

                if ($priceDisplay.length && val > 0) {
                    $priceDisplay.html(formattedPrice);
                } else if ($priceDisplay.length) {
                    // Reset to 0 if input is empty
                    $priceDisplay.html(formatPrice(0));
                }
            }

            $input.on('input change', updateDisplay);
            updateDisplay();
        });
        </script>
        <?php
    }

    // Validation with localized error messages
    add_filter(hook_name: 'woocommerce_add_to_cart_validation', callback: 'validate_custom_coupon_amount', priority: 10, accepted_args: 3);

    function validate_custom_coupon_amount(bool $passed, int $product_id, int $quantity): bool
    {

        // Settings
        static $product_ids = [44185, 44187];

        if (in_array($product_id, $product_ids)) {
            $browsing_language = defined('ICL_LANGUAGE_CODE') ? ICL_LANGUAGE_CODE : 'en';

            $messages = [
                'en' => [
                    'error_empty' => 'Please enter a gift card amount between €15 and €250.',
                    'error_range' => 'The gift card amount must be between €15 and €250.'
                ],
                'de' => [
                    'error_empty' => 'Bitte gib einen Gutscheinbetrag zwischen €15 und €250 ein.',
                    'error_range' => 'Der Gutscheinbetrag muss zwischen €15 und €250 liegen.'
                ]
            ];

            $text = $messages[$browsing_language] ?? $messages['en'];

            if (!isset($_POST['coupon_amount']) || $_POST['coupon_amount'] === '') {
                wc_add_notice($text['error_empty'], 'error');
                return false;
            }

            $amount = round(floatval($_POST['coupon_amount']));
            if ($amount < 15 || $amount > 250) {
                wc_add_notice($text['error_range'], 'error');
                return false;
            }

            // Update POST with rounded value
            $_POST['coupon_amount'] = $amount;
        }
        return $passed;
    }


    // Store amount in cart
    add_filter(hook_name: 'woocommerce_add_cart_item_data', callback: 'store_custom_coupon_amount', priority: 10, accepted_args: 3);

    function store_custom_coupon_amount(array $cart_item_data, int $product_id, int $variation_id): array
    {
        // Settings
        static $product_ids = [44185, 44187];

        if (in_array($product_id, $product_ids) && !empty($_POST['coupon_amount'])) {
            $cart_item_data['coupon_amount'] = round(floatval($_POST['coupon_amount']));
        }
        return $cart_item_data;
    }

    // Set price in cart
    add_filter(hook_name: 'woocommerce_add_cart_item', callback: 'set_custom_coupon_price', priority: 10, accepted_args: 1);

    function set_custom_coupon_price(array $cart_item): array
    {
        if (isset($cart_item['coupon_amount'])) {
            $cart_item['data']->set_price((float) $cart_item['coupon_amount']);
        }
        return $cart_item;
    }

    // Persist price
    add_action(hook_name: 'woocommerce_before_calculate_totals', callback: 'persist_custom_coupon_price_in_cart', priority: 10, accepted_args: 1);

    function persist_custom_coupon_price_in_cart(WC_Cart $cart): void
    {
        if ((is_admin() && !defined('DOING_AJAX')) || did_action('woocommerce_before_calculate_totals') >= 2) {
            return;
        }
        foreach ($cart->get_cart() as $cart_item) {
            if (isset($cart_item['coupon_amount'])) {
                $cart_item['data']->set_price((float) $cart_item['coupon_amount']);
            }
        }
    }

    // Gift card product: Disable the Ajax "Add to cart" behavior for gift card products in loop grids (e.g. Elementor)
    add_filter(hook_name: 'woocommerce_loop_add_to_cart_args', callback: function (array $args, WC_Product $product): array {

        static $product_ids = [44185, 44187];

        if (in_array($product->get_id(), $product_ids, strict: true)) {
            // Remove the ajax_add_to_cart class so WooCommerce doesn't fire the Ajax handler
            $args['class'] = str_replace('ajax_add_to_cart', '', $args['class'] ?? '');
        }

        return $args;

    }, priority: 10, accepted_args: 2);


    // Gift card product: Change the button label from "Add to cart" to "Select options" for gift card products in loop grids
    add_filter(hook_name: 'woocommerce_product_add_to_cart_text', callback: function (string $text, WC_Product $product): string {

        static $product_ids = [44185, 44187];

        if (in_array($product->get_id(), $product_ids, strict: true) && !is_product()) {
            $text = __('Select options', 'woocommerce');
        }

        return $text;

    }, priority: 10, accepted_args: 2);


    // Gift card product: Redirect the button link to the product page for gift card products in loop grids
    add_filter(hook_name: 'woocommerce_product_add_to_cart_url', callback: function (string $url, WC_Product $product): string {

        static $product_ids = [44185, 44187];

        if (in_array($product->get_id(), $product_ids, strict: true) && !is_product()) {
            $url = get_permalink($product->get_id());
        }

        return $url;

    }, priority: 10, accepted_args: 2);

}
