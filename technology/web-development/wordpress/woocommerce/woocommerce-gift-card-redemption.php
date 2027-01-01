<?php
// WooCommerce - Gift Card Redemption
// Last update: 2026-12-14


// Add these lines to wp-config.php file (both are required, see technology/google/apps-script/woocommerce-gift-card-redemption.js)
// Web app URL: Apps Script → Deploy → Manage deployments → Web app URL
// define('GOOGLE_APPS_SCRIPT_GIFT_CARD', 'https://script.google.com/macros/s/.../exec');
// Shared secret: Apps Script → Project Settings → Script Properties → value of "shared_secret"
// define('GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET', '');

/*
// Manually send training confirmation email
$product_id       = 22204;
$customer_email   = 'email@website.com';
$customer_name    = 'Customer Name';
$own_portafilter  = 'Mit';
$appointment_date = '2026-09-19';
$appointment_time = '14:30';
$product_quantity = 1;
$language         = 'de';
$order_notes      = '';

$variation_id = find_variation_id(
   product_id: $product_id,
   appointment_date: $appointment_date,
   appointment_time: $appointment_time,
   own_portafilter: $own_portafilter
);

if ($variation_id > 0) {

   $inserted_date = (new DateTimeImmutable('now', wp_timezone()))->format('Y-m-d H:i:s');
   $product_name  = normalize_product_name(wc_get_product($product_id)->get_name());
   $portafilter   = normalize_portafilter($own_portafilter);

   send_training_confirmation_email(
       product_id: $product_id,
       customer_email: $customer_email,
       customer_name: $customer_name,
       product_variation_own_portafilter_machine: $own_portafilter,
       product_variation_appointment_date: $appointment_date,
       product_variation_appointment_time: $appointment_time,
       product_quantity: $product_quantity,
       language: $language,
       order_notes: $order_notes,
   );

   reduce_variation_stock(variation_id: $variation_id, quantity: $product_quantity);

   send_to_google_sheets(data_array: [
       $inserted_date,
       $appointment_date,
       $appointment_time,
       $product_name,
       $product_quantity,
       $portafilter,
       '', // Order ID (not applicable)
       '', // Gift Card ID (not applicable)
       $customer_name,
       $customer_email,
       '', // Phone (not applicable)
       $order_notes,
   ]);

   echo "Email sent, stock reduced by {$product_quantity}, row added to Google Sheets.\n";

} else {
   echo "Variation not found for product {$product_id} / {$appointment_date} {$appointment_time} / {$own_portafilter}\n";
}
*/

if (function_exists('WC')) {

    add_action(hook_name: 'woocommerce_order_status_completed', callback: 'order_completed_gift_card_redemption_tools', priority: 10, accepted_args: 1);
    add_action(hook_name: 'wpcf7_mail_sent', callback: 'cf7_gift_card_redemption_tools', priority: 10, accepted_args: 1);
    add_filter(hook_name: 'wpcf7_validate', callback: 'cf7_gift_card_redemption_validate', priority: 20, accepted_args: 2);

    if (!is_admin()) {
        add_action(hook_name: 'woocommerce_before_add_to_cart_button', callback: 'woocommerce_add_gift_card_checkbox', priority: 10, accepted_args: 1);
        add_action(hook_name: 'wp_footer', callback: 'cf7_prefill_script_add', priority: 10, accepted_args: 1);
    }

    function normalize_product_name(string $name): string
    {
        $name = preg_replace('/Kaffeetraining /', '', $name);
        $name = preg_replace('/Coffee Training /', '', (string) $name);
        $name = preg_replace('/Homebarista/', 'Home Barista', (string) $name);
        $name = preg_replace('/Show-Rösten/', 'Show Roasting', (string) $name);
        return  preg_replace('/Sensorik-Basics/', 'Sensory Basics', (string) $name);
    }

    function normalize_portafilter(string $value): string
    {
        $value = preg_replace('/Mit/', 'With', $value);
        return  preg_replace('/Ohne/', 'Without', (string) $value);
    }

    function reduce_variation_stock(int $variation_id, int $quantity): void
    {
        if ($variation_id <= 0 || $quantity <= 0) {
            return;
        }
        $variation = wc_get_product($variation_id);
        if ($variation instanceof WC_Product && $variation->exists() && $variation->get_manage_stock()) {
            $new_stock = max(0, (int) $variation->get_stock_quantity() - $quantity);
            wc_update_product_stock($variation->get_id(), $new_stock, 'set');
        }
    }

    function woocommerce_add_gift_card_checkbox(): void
    {

        if (is_product()) {

            $product = wc_get_product(get_the_ID());
            if (!$product instanceof WC_Product) {
                return;
            }

            // Settings
            $product_ids = [22204, 31437];
            $product_variation_ids_exception = [44043, 44044];

            if (in_array($product->get_id(), $product_ids, strict: true)) {

                $messages = [
                    'gift-card-online' => [
                        'en' => 'I would like to redeem an online gift card.',
                        'de' => 'Ich möchte einen Online-Gutschein einlösen.',
                    ],
                    'gift-card-on-site' => [
                        'en' => 'I would like to redeem a gift card (purchased on-site).',
                        'de' => 'Ich möchte eine Gutschein-Karte (vor Ort gekauft) einlösen.',
                    ],
                ];

                // Get current language (Polylang/WPML)
                $browsing_language = defined('ICL_LANGUAGE_CODE') ? ICL_LANGUAGE_CODE : 'en';

                if ($browsing_language === 'de') {
                    $cf7_url = site_url('/de/gutschein-einlosen/');
                } elseif ($browsing_language === 'en') {
                    $cf7_url = site_url('/en/gift-card-redemption/');
                } else {
                    $cf7_url = site_url('/en/gift-card-redemption/');
                }

                $html = '<style>
                            .woocommerce div.product form.cart .single_variation_wrap .woocommerce-variation-add-to-cart { margin-top: 30px; }
                        </style>';

                // "Gift Card Online" checkbox
                $html .= '<div class="gift-card-online-checkbox" style="margin-bottom: 10px;">
                            <label style="cursor: pointer;">
                                <input type="checkbox" name="checkbox_online_gift_card" id="checkbox_online_gift_card" />
                                <span style="line-height: 20px;">' . ($messages['gift-card-online'][$browsing_language] ?? $messages['gift-card-online']['en']) . '</span>
                            </label>
                        </div>';

                // "Gift Card On-site" checkbox
                $html .= '<div class="gift-card-on-site-checkbox" style="margin-bottom: 10px;">
                            <label style="cursor: pointer;">
                                <input type="checkbox" name="checkbox_gift_card" id="checkbox_gift_card" />
                                <span style="line-height: 20px;">' . ($messages['gift-card-on-site'][$browsing_language] ?? $messages['gift-card-on-site']['en']) . '</span>
                            </label>
                        </div>';

                $html .= '<script>
                    jQuery(document).ready(function($) {
                        const $onlineContainer = $(".gift-card-online-checkbox");
                        const $giftCardContainer = $(".gift-card-on-site-checkbox");
                        const $giftCardInput = $("#checkbox_gift_card");
                        const $onlineInput = $("#checkbox_online_gift_card");
                        const productVariationIdsException = ' . json_encode($product_variation_ids_exception) . ';

                        // Hide/Show both for training variations
                        $(document).on("found_variation", "form.cart", function(event, variation) {
                            if (productVariationIdsException.includes(variation.variation_id)) {
                                $giftCardContainer.hide();
                                $onlineContainer.hide();
                                $giftCardInput.prop("checked", false);
                                $onlineInput.prop("checked", false);
                            } else {
                                $giftCardContainer.show();
                                $onlineContainer.show();
                            }
                        });

                        $(document).on("reset_data", "form.cart", function() {
                            $giftCardContainer.show();
                            $onlineContainer.show();
                        });

                        // Position checkboxes after variation info
                        const $singleVariation = $(".woocommerce-variation.single_variation");
                        if ($singleVariation.length) {
                            $singleVariation.after($giftCardContainer);
                            $singleVariation.after($onlineContainer);
                        }

                        // Mutual exclusion (select only one)
                        $giftCardInput.on("change", function() {
                            if ($(this).prop("checked")) $onlineInput.prop("checked", false);
                        });

                        $onlineInput.on("change", function() {
                            if ($(this).prop("checked")) $giftCardInput.prop("checked", false);
                        });

                        // Form submission logic
                        $("form.cart").on("submit", function(event) {
                            // Legal check
                            if ($("#checkbox_legal_warning").length && !$("#checkbox_legal_warning").prop("checked")) {
                                event.preventDefault();
                                return;
                            }

                            // If "Gift Card On-site" is checked, redirect to CF7
                            if ($giftCardInput.is(":visible") && $giftCardInput.prop("checked")) {
                                event.preventDefault();

                                const productId = ' . (int) $product->get_id() . ';
                                const productVariationId = $("input[name=\'variation_id\']").val();
                                const productQuantity = $("input[name=\'quantity\']").val();

                                let cf7Url = "' . esc_js(esc_url($cf7_url)) . '?product_id=" + productId;
                                cf7Url += "&product_variation_id=" + encodeURIComponent(productVariationId);
                                cf7Url += "&product_quantity=" + encodeURIComponent(productQuantity);

                                window.location.href = cf7Url;
                            }

                        });
                    });
                </script>';

                echo $html;
            }
        }

    }


    function cf7_prefill_script_add(): void
    {
        if (is_page(['gift-card-redemption', 'gutschein-einlosen'])) {

            // Get URL parameters
            $product_id = filter_input(INPUT_GET, 'product_id', FILTER_VALIDATE_INT, ['flags' => FILTER_NULL_ON_FAILURE]) ?? 0;
            $product_variation_id = filter_input(INPUT_GET, 'product_variation_id', FILTER_VALIDATE_INT, ['flags' => FILTER_NULL_ON_FAILURE]) ?? 0;
            $product_quantity = filter_input(INPUT_GET, 'product_quantity', FILTER_SANITIZE_NUMBER_INT) ?? '';

            // Get product name
            $product_name = $product_id ? get_the_title($product_id) : '';

            // Initialize variables for additional attributes
            $product_variation_name = '';
            $product_variation_appointment = '';
            $product_variation_own_portafilter_machine = '';

            // Get variation name and additional attributes
            if ($product_variation_id) {
                $product_variation = new WC_Product_Variation($product_variation_id);
                $attributes = $product_variation->get_variation_attributes();
                $attribute_names = [];

                foreach ($attributes as $attribute => $value) {
                    $taxonomy = str_replace('attribute_', '', $attribute);
                    $term = get_term_by('slug', $value, $taxonomy);

                    if ($term) {
                        $attribute_names[] = $term->name;
                    } else {
                        $attribute_names[] = $value;
                    }

                    // Check for specific attributes
                    if ($taxonomy === 'termin') {
                        $product_variation_appointment = $term ? $term->name : $value;
                    }
                    if ($taxonomy === 'pa_training-own-portafilter') {
                        $product_variation_own_portafilter_machine = $term ? $term->name : $value;
                    }
                }

                $product_variation_name = implode(' - ', $attribute_names);
            }

            ?>
            <script>
            jQuery(document).ready(function($) {
                setTimeout(function() {

                    // Log the values to the console
                    // console.log('Product ID:', $('#product-id').val());
                    // console.log('Product Name:', $('#product-name').val());
                    // console.log('Product Variation ID:', $('#product-variation-id').val());
                    // console.log('Product Variation Name:', $('#product-variation-name').val());
                    // console.log('Product Quantity:', $('#quantity').val());
                    // console.log('Product Variation Appointment:', $('#product-variation-appointment').val());
                    // console.log('Product Variation Own Portafilter Machine:', $('#product-variation-own-portafilter-machine').val());

                    // Populate form fields
                    $('#product-id').val('<?php echo esc_js($product_id); ?>');
                    $('#product-name').val('<?php echo esc_js($product_name); ?>');
                    $('#product-variation-id').val('<?php echo esc_js($product_variation_id); ?>');
                    $('#product-variation-name').val('<?php echo esc_js($product_variation_name); ?>');
                    $('#product-quantity').val('<?php echo esc_js($product_quantity); ?>');
                    $('#product-variation-appointment').val('<?php echo esc_js($product_variation_appointment); ?>').prop('readonly', true);
                    $('#product-variation-own-portafilter-machine').val('<?php echo esc_js($product_variation_own_portafilter_machine); ?>').prop('readonly', true);
                }, 500);
            });
            </script>
            <?php
        }
    }


    // Server-side validation of the gift card redemption form (client-side checks can be bypassed)
    function gift_card_redemption_validation_error(array $data): string
    {
        // Settings (same as woocommerce_add_gift_card_checkbox)
        $product_ids = [22204, 31437];
        $product_variation_ids_exception = [44043, 44044];

        $product_id = (int) ($data['product-id'] ?? 0);
        $product_variation_id = (int) ($data['product-variation-id'] ?? 0);
        $product_quantity = (int) ($data['product-quantity'] ?? 0);
        $gift_card_id = strtoupper(trim((string) ($data['gift-card-id'] ?? '')));

        if (str_starts_with($gift_card_id, 'KA-')) {
            return 'gift_card_invalid';
        }

        $variation = $product_variation_id > 0 ? wc_get_product($product_variation_id) : null;
        if (
            !in_array($product_id, $product_ids, strict: true)
            || in_array($product_variation_id, $product_variation_ids_exception, strict: true)
            || !$variation instanceof WC_Product_Variation
            || $variation->get_parent_id() !== $product_id
        ) {
            return 'product_invalid';
        }

        if ($product_quantity < 1 || ($variation->get_manage_stock() && $product_quantity > (int) $variation->get_stock_quantity())) {
            return 'quantity_invalid';
        }

        return '';
    }


    function cf7_gift_card_redemption_validate(WPCF7_Validation $result, array $tags): WPCF7_Validation
    {
        // Array of form IDs to handle
        $form_ids = [38604, 38645];

        $contact_form = WPCF7_ContactForm::get_current();
        $submission = WPCF7_Submission::get_instance();
        if (!$contact_form || !$submission || empty($tags) || !in_array((int) $contact_form->id(), $form_ids, strict: true)) {
            return $result;
        }

        $error = gift_card_redemption_validation_error($submission->get_posted_data());
        if ($error === '') {
            return $result;
        }

        $messages = [
            'gift_card_invalid' => [
                'en' => 'This gift card cannot be redeemed here.',
                'de' => 'Dieser Gutschein kann hier nicht eingelöst werden.',
            ],
            'product_invalid' => [
                'en' => 'The selected training is invalid. Please select the training again on the product page.',
                'de' => 'Das ausgewählte Training ist ungültig. Bitte wähle das Training erneut auf der Produktseite aus.',
            ],
            'quantity_invalid' => [
                'en' => 'The selected quantity is not available.',
                'de' => 'Die ausgewählte Menge ist nicht verfügbar.',
            ],
        ];
        $browsing_language = (int) $contact_form->id() === 38604 ? 'de' : 'en';

        // Attach the error to the gift card field if present, otherwise to the first field
        $error_tag = $tags[array_key_first($tags)];
        foreach ($tags as $tag) {
            if ($tag->name === 'gift-card-id') {
                $error_tag = $tag;
                break;
            }
        }

        $result->invalidate($error_tag, $messages[$error][$browsing_language]);

        return $result;
    }


    function cf7_gift_card_redemption_tools(WPCF7_ContactForm $contact_form): void
    {
        // Array of form IDs to handle
        $form_ids = [38604, 38645];

        // Get the current form ID
        $form_id = (int) $contact_form->id();

        // Validate form ID
        if (!in_array($form_id, $form_ids, strict: true)) {
            return;
        }

        // Get current language from form ID
        if ($form_id === 38604) {
            $browsing_language = 'de';
        } elseif ($form_id === 38645) {
            $browsing_language = 'en';
        } else {
            $browsing_language = 'en';
        }

        // Extract form data
        $submission = WPCF7_Submission::get_instance();
        if ($submission) {
            $data = $submission->get_posted_data();

            if (gift_card_redemption_validation_error($data) !== '') {
                return;
            }

            $product_id = (int) ($data['product-id'] ?? 0);
            $product_variation_id = (int) ($data['product-variation-id'] ?? 0);
            $product_quantity = (int) ($data['product-quantity'] ?? 0);
            $product_name = (string) ($data['product-name'] ?? '');
            $product_variation_appointment = (string) ($data['product-variation-appointment'] ?? '');
            $product_variation_own_portafilter_machine = (string) ($data['product-variation-own-portafilter-machine'] ?? '');
            $gift_card_id = (string) ($data['gift-card-id'] ?? '');
            $customer_name = (string) ($data['customer-name'] ?? '');
            $customer_email = (string) ($data['customer-email'] ?? '');
            $customer_phone = (string) ($data['customer-phone'] ?? '');
            $customer_order_notes = (string) ($data['customer-order-notes'] ?? '');

            // Extract date and time from product-variation-appointment
            $product_variation_appointment_datetime = explode(' - ', $product_variation_appointment);
            $product_variation_appointment_date = isset($product_variation_appointment_datetime[0]) ? date('Y-m-d', strtotime($product_variation_appointment_datetime[0])) : '';
            $product_variation_appointment_time = $product_variation_appointment_datetime[1] ?? '';

            // Get the current date and time (date of submission)
            $inserted_date = (new DateTimeImmutable(datetime: 'now', timezone: wp_timezone()))->format('Y-m-d H:i:s');

            // Send training confirmation per email
            send_training_confirmation_email(product_id: $product_id, customer_email: $customer_email, customer_name: $customer_name, product_variation_own_portafilter_machine: $product_variation_own_portafilter_machine, product_variation_appointment_date: $product_variation_appointment_date, product_variation_appointment_time: $product_variation_appointment_time, product_quantity: $product_quantity, language: $browsing_language, order_notes: $customer_order_notes);

            // Reduce stock
            reduce_variation_stock(variation_id: $product_variation_id, quantity: $product_quantity);

            // Prepare data for Google Sheets (normalise to English)
            $data_array = [
                $inserted_date,
                $product_variation_appointment_date,
                $product_variation_appointment_time,
                normalize_product_name($product_name),
                $product_quantity,
                normalize_portafilter($product_variation_own_portafilter_machine),
                '', // Order ID (not applicable in this context)
                $gift_card_id,
                $customer_name,
                $customer_email,
                $customer_phone,
                $customer_order_notes,
            ];

            // Send data to Google Sheets
            send_to_google_sheets(data_array: $data_array);
        }
    }


    function order_completed_gift_card_redemption_tools($order_id, $send_training_confirmation_email_skip = false): void
    {
        if (!$order_id) {
            return;
        }

        // Settings
        $product_ids = [22204, 31437, 17739, 31438, 47630, 47633];
        $product_variation_ids_exception = [44043, 44044];

        // Get the order object
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return;
        }

        // Get current language (Polylang/WPML)
        $browsing_language = defined('ICL_LANGUAGE_CODE') ? ICL_LANGUAGE_CODE : 'en';

        // Initialize an empty array to hold product data
        $data_array = [];

        // Loop through each item in the order
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$product instanceof WC_Product) {
                continue;
            }

            $product_id = (int) $item->get_product_id();  // Get the parent product ID
            $product_variation_id = (int) $item->get_variation_id();  // Get the variation ID if it exists

            if (in_array($product_variation_id, $product_variation_ids_exception, true)) {
                continue;
            }

            // Check if the parent product ID is in the array of specified product IDs
            if (!in_array($product_id, $product_ids, strict: true)) {
                continue; // Skip this product if it's not in the specified list
            }

            $product_name = (wc_get_product($product_id) ?: $product)->get_name();
            $product_quantity = (int) $item->get_quantity();

            // Initialize variables for variation attributes
            $product_variation_appointment = '';
            $product_variation_own_portafilter_machine = '';

            // Check if the item is a product variation
            if ($product_variation_id) {
                $variation = new WC_Product_Variation($product_variation_id);
                $attributes = $variation->get_variation_attributes();

                foreach ($attributes as $attribute => $value) {
                    $taxonomy = str_replace('attribute_', '', $attribute);
                    $term = get_term_by('slug', $value, $taxonomy);

                    // Check for specific attributes
                    if ($taxonomy === 'termin') {
                        $product_variation_appointment = $term ? $term->name : $value;
                    }
                    if ($taxonomy === 'pa_training-own-portafilter') {
                        $product_variation_own_portafilter_machine = $term ? $term->name : $value;
                    }
                }
            }

            // Extract date and time from product-variation-appointment
            $product_variation_appointment_datetime = explode(' - ', $product_variation_appointment);
            $product_variation_appointment_date = isset($product_variation_appointment_datetime[0]) ? date('Y-m-d', strtotime($product_variation_appointment_datetime[0])) : '';
            $product_variation_appointment_time = $product_variation_appointment_datetime[1] ?? '';

            // Get customer details
            $customer_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
            $customer_email = $order->get_billing_email();
            $customer_phone = $order->get_billing_phone();
            $customer_order_notes = $order->get_customer_note();

            // Get the current date and time (date of order completion)
            $inserted_date = (new DateTimeImmutable(datetime: 'now', timezone: wp_timezone()))->format('Y-m-d H:i:s');

            // Send training confirmation per email
            if (!$send_training_confirmation_email_skip) {
                send_training_confirmation_email(product_id: $product_id, customer_email: $customer_email, customer_name: $customer_name, product_variation_own_portafilter_machine: $product_variation_own_portafilter_machine, product_variation_appointment_date: $product_variation_appointment_date, product_variation_appointment_time: $product_variation_appointment_time, product_quantity: $product_quantity, language: (function_exists('pll_get_post_language') ? pll_get_post_language($product_id, 'slug') : '') ?: 'en');
            }

            // Prepare data for Google Sheets (normalise to English)
            $data_array = [
                $inserted_date,
                $product_variation_appointment_date,
                $product_variation_appointment_time,
                normalize_product_name($product_name),
                $product_quantity,
                normalize_portafilter($product_variation_own_portafilter_machine),
                (string)$order_id,
                '', // Gift Card ID (not applicable in this context)
                $customer_name,
                $customer_email,
                $customer_phone,
                $customer_order_notes,
            ];

            // Send data to Google Sheets
            send_to_google_sheets(data_array: $data_array);

        }
    }


    function send_to_google_sheets(array $data_array): void
    {

        // Check if constants are defined
        if (!defined('GOOGLE_APPS_SCRIPT_GIFT_CARD') || !defined('GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET')) {
            error_log('GOOGLE_APPS_SCRIPT_GIFT_CARD or GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET constant is not defined');
            return;
        }

        $web_app_url = GOOGLE_APPS_SCRIPT_GIFT_CARD;

        $response = wp_remote_post($web_app_url, [
            'method' => 'POST',
            'body' => json_encode([
                'inserted_date' => $data_array[0],
                'product_variation_appointment_date' => $data_array[1],
                'product_variation_appointment_time' => $data_array[2],
                'product_name' => $data_array[3],
                'product_quantity' => $data_array[4],
                'product_variation_own_portafilter_machine' => $data_array[5],
                'order_number' => $data_array[6],
                'gift_card_id' => $data_array[7],
                'customer_name' => $data_array[8],
                'customer_email' => $data_array[9],
                'customer_phone' => $data_array[10],
                'customer_order_notes' => $data_array[11],
                'secret' => GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET,
            ], JSON_THROW_ON_ERROR),
            'headers' => [
                'Content-Type' => 'application/json'
            ]
        ]);

        if (is_wp_error($response)) {
            error_log('Error sending data to Google Apps Script: ' . $response->get_error_message());
        } elseif (trim(wp_remote_retrieve_body($response)) !== 'Success') {
            error_log('Google Apps Script did not accept the data: ' . wp_remote_retrieve_body($response));
        }
    }

    function send_training_confirmation_email(int $product_id, string $customer_email, string $customer_name, string $product_variation_own_portafilter_machine, string $product_variation_appointment_date, string $product_variation_appointment_time, int $product_quantity, string $language = 'en', string $order_notes = ''): void
    {

        // Retrieve custom meta for training location
        $product = wc_get_product($product_id);
        if (!$product instanceof WC_Product) {
            return;
        }

        $product_name = $product->get_name();

        $product_training_location = $product->get_meta('product_training_location', true);
        if (!$product_training_location) {
            $product_training_location = 'Address Location';
        }

        // Settings
        $messages = [
            'subject' => [
                'en' => 'Confirmation of your booking at ' . get_option(option: 'blogname'),
                'de' => 'Bestätigung deiner Buchung bei ' . get_option(option: 'blogname'),
            ],
            'heading' => [
                'en' => 'Thank you for your booking',
                'de' => 'Vielen Dank für deine Buchung',
            ],
            'body' => [
                'en' => 'Hello ' . esc_html($customer_name) . ',<br><br>You have successfully registered for the following training:<br><br><strong>Training:</strong> ' . (!empty($product_variation_own_portafilter_machine) ? $product_name . ' (Own portafilter machine: ' . esc_html($product_variation_own_portafilter_machine) . ')' : $product_name) . '<br>' . '<strong>Date:</strong> ' . DateTimeImmutable::createFromFormat(format: 'Y-m-d', datetime: $product_variation_appointment_date, timezone: wp_timezone())->format(get_option(option: 'date_format')) . '<br><strong>Time:</strong> ' . esc_html($product_variation_appointment_time) . '<br><strong>Quantity:</strong> ' . $product_quantity . '<br><strong>Location:</strong> ' . $product_training_location . (!empty($order_notes) ? '<br><strong>Notes:</strong> ' . esc_html($order_notes) : '') . ($product_variation_own_portafilter_machine === 'Mit' ? '<br><br><strong>Important:</strong> Please remember to bring your grinder and tamper!<br>' : '') . '<br><br><a href="' . get_permalink($product_id) . '">Product information and legal notice</a><br><br>Thank you for registering!',
                'de' => 'Hallo ' . esc_html($customer_name) . ',<br><br>Du hast dich erfolgreich für das folgende Training angemeldet:<br><br><strong>Training:</strong> ' . (!empty($product_variation_own_portafilter_machine) ? $product_name . ' (Eigene Siebträgermaschine: ' . esc_html($product_variation_own_portafilter_machine) . ')' : $product_name) . '<br>' . '<strong>Datum:</strong> ' . DateTimeImmutable::createFromFormat(format: 'Y-m-d', datetime: $product_variation_appointment_date, timezone: wp_timezone())->format(get_option(option: 'date_format')) . '<br><strong>Uhrzeit:</strong> ' . esc_html($product_variation_appointment_time) . '<br><strong>Menge:</strong> ' . $product_quantity . '<br><strong>Ort:</strong> ' . $product_training_location . (!empty($order_notes) ? '<br><strong>Hinweise:</strong> ' . esc_html($order_notes) : '') . ($product_variation_own_portafilter_machine === 'Mit' ? '<br><br><strong>Wichtig:</strong> Bitte bringe unbedingt deine Mühle und deinen Tamper mit!<br>' : '') . '<br><br><a href="' . get_permalink($product_id) . '">Produktinformationen und rechtliche Hinweise</a><br><br>Vielen Dank für deine Anmeldung!',
            ],
        ];

        // Fall back to English for languages without texts
        if (!isset($messages['subject'][$language])) {
            $language = 'en';
        }

        // Retrieve custom meta for training duration
        $product_training_duration_minutes = $product->get_meta('product_training_duration_minutes', true);
        if ($product_training_duration_minutes && is_numeric($product_training_duration_minutes)) {
            $product_training_duration_minutes = (int) $product_training_duration_minutes;
        } else {
            $product_training_duration_minutes = 60;
        }

        // Generate the .ics content
        $ics_content = calendar_event_ics_generator(product_name: $product_name, product_training_location: $product_training_location, product_variation_appointment_date: $product_variation_appointment_date, product_variation_appointment_time: $product_variation_appointment_time, appointment_duration: $product_training_duration_minutes, calendar_notification: 2880, timezone: wp_timezone_string());

        // Create a unique temporary folder
        $temp_folder = sys_get_temp_dir() . '/' . sanitize_title($product_name) . '-' . wp_generate_uuid4();

        // Create the .ics file inside the unique temporary folder and attach it to the email
        $ics_attachment = $temp_folder . '/' . sanitize_title($product_name) . '.ics';
        $attachments = [];
        if (wp_mkdir_p($temp_folder) && file_put_contents($ics_attachment, $ics_content) !== false) {
            $attachments = [$ics_attachment];
        } else {
            error_log('Could not create the .ics attachment in ' . $temp_folder);
        }

        // Email headers
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . get_option(option: 'woocommerce_email_from_name') . ' <' . get_option(option: 'woocommerce_email_from_address') . '>'
        ];

        // Send email, then remove the temporary file and folder (also if sending fails)
        try {
            $mailer = WC()->mailer();
            $mailer->send(to: $customer_email, subject: $messages['subject'][$language], message: $mailer->wrap_message(email_heading: $messages['heading'][$language], message: $messages['body'][$language]), headers: $headers, attachments: $attachments);
        } finally {
            if (is_file($ics_attachment)) {
                unlink($ics_attachment);
            }
            if (is_dir($temp_folder)) {
                rmdir($temp_folder);
            }
        }
    }


    // Generate the .ics calendar event content without saving to a file
    function calendar_event_ics_generator(string $product_name, string $product_training_location, string $product_variation_appointment_date, string $product_variation_appointment_time, int $appointment_duration = 60, int $calendar_notification = 2880, string $timezone = 'UTC'): string
    {

        // Escape text values (RFC 5545, section 3.3.11)
        $escape = static fn (string $text): string => str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $text);

        // Fold lines longer than 75 octets without splitting multibyte characters (RFC 5545, section 3.1)
        $fold = static function (string $line): string {
            $folded = '';
            $limit = 75;
            while (strlen($line) > $limit) {
                $cut = $limit;
                while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                    $cut--;
                }
                $folded .= substr($line, 0, $cut) . "\r\n ";
                $line = substr($line, $cut);
                $limit = 74;
            }
            return $folded . $line;
        };

        // Define the start and end times for the event, converted to UTC (no VTIMEZONE definition needed)
        $start_time = new DateTimeImmutable(datetime: $product_variation_appointment_date . ' ' . $product_variation_appointment_time, timezone: new DateTimeZone($timezone));
        $end_time = $start_time->modify("+$appointment_duration minutes");
        $utc = new DateTimeZone('UTC');

        // ICS format content
        $ics_lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//WordPress//Training Booking//EN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . wp_generate_uuid4(),
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'ORGANIZER;CN="' . str_replace('"', '', get_option('blogname')) . '":mailto:' . get_option(option: 'woocommerce_email_from_address'),
            'SUMMARY:' . $escape($product_name),
            'DTSTART:' . $start_time->setTimezone($utc)->format('Ymd\THis\Z'),
            'DTEND:' . $end_time->setTimezone($utc)->format('Ymd\THis\Z'),
            // 'DESCRIPTION:' . $escape("Course registration for {$product_name}"),
            'LOCATION:' . $escape($product_training_location),
            'STATUS:CONFIRMED',
            'SEQUENCE:0',
            'BEGIN:VALARM',
            'TRIGGER:-PT' . $calendar_notification . 'M',
            'ACTION:DISPLAY',
            'DESCRIPTION:Reminder',
            'END:VALARM',
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map($fold, $ics_lines)) . "\r\n";
    }


    // Schedule cron job to sync missing orders to Google Sheets
    add_action(hook_name: 'init', callback: function (): void {

        if (!wp_next_scheduled(hook: 'cron_job_sync_missing_trainings_to_google_sheets', args: [])) {

            // Settings
            $start_datetime = new DateTimeImmutable(datetime: 'next sunday 04:00:00', timezone: wp_timezone());

            wp_schedule_event(timestamp: $start_datetime->getTimestamp(), recurrence: 'weekly', hook: 'cron_job_sync_missing_trainings_to_google_sheets', args: [], wp_error: false);

        }

    }, priority: 10, accepted_args: 0);


    add_action(hook_name: 'cron_job_sync_missing_trainings_to_google_sheets', callback: 'sync_missing_trainings_to_google_sheets', priority: 10, accepted_args: 0);

    function sync_missing_trainings_to_google_sheets(): void
    {
        global $wpdb;

        // Settings
        $product_ids = [22204, 31437, 17739, 31438, 47630, 47633];
        $product_variation_ids_exception = [44043, 44044];

        // Get all existing order numbers from Google Sheets in one call
        $existing_order_ids = get_all_order_ids_from_google_sheets();
        if ($existing_order_ids === false) {
            error_log('Failed to fetch existing order IDs from Google Sheets');
            return;
        }

        error_log('Found ' . count($existing_order_ids) . ' existing orders in Google Sheets');

        // Get all completed orders from the last 3 months using wpdb (HPOS compatible)
        $order_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT o.id
            FROM {$wpdb->prefix}wc_orders o
            INNER JOIN {$wpdb->prefix}woocommerce_order_items oi ON o.id = oi.order_id
            INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id
            WHERE o.status = 'wc-completed'
            AND o.date_created_gmt >= %s
            AND oim.meta_key = '_product_id'
            AND oim.meta_value IN (" . implode(',', array_fill(0, count($product_ids), '%d')) . ")
            ORDER BY o.id ASC",
            array_merge([date('Y-m-d H:i:s', strtotime('-3 months'))], $product_ids)
        ));

        error_log('Found ' . count($order_ids) . ' potential orders from WooCommerce');

        $synced = 0;
        $skipped = 0;

        foreach ($order_ids as $order_id) {
            $order_id_str = (string)$order_id;

            // Skip if already in Google Sheets (local array check - super fast!)
            if (in_array($order_id_str, $existing_order_ids, true)) {
                $skipped++;
                continue;
            }

            // Load order and validate
            $order = wc_get_order($order_id);
            if (!$order) {
                continue;
            }

            // Check if order has valid training products (not exception variations)
            $has_valid_training_product = false;
            foreach ($order->get_items() as $item) {
                $product_id = $item->get_product_id();
                $variation_id = $item->get_variation_id();

                // Skip if it's an exception variation
                if (in_array($variation_id, $product_variation_ids_exception, true)) {
                    continue;
                }

                if (in_array($product_id, $product_ids, true)) {
                    $has_valid_training_product = true;
                    break;
                }
            }

            if (!$has_valid_training_product) {
                continue;
            }

            // Sync to Google Sheets
            order_completed_gift_card_redemption_tools(order_id: $order_id, send_training_confirmation_email_skip: true);
            $synced++;
            error_log("Synced order: $order_id");

            // Small delay to avoid overwhelming Google Sheets API
            sleep(1);
        }

        error_log("Sync complete: $synced synced, $skipped already existed");
    }

    function get_all_order_ids_from_google_sheets(): array|false
    {
        if (!defined('GOOGLE_APPS_SCRIPT_GIFT_CARD') || !defined('GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET')) {
            error_log('GOOGLE_APPS_SCRIPT_GIFT_CARD or GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET constant is not defined');
            return false;
        }

        $url = add_query_arg('action', 'getAllOrderNumbers', GOOGLE_APPS_SCRIPT_GIFT_CARD);
        $url = add_query_arg('secret', rawurlencode(GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET), $url);
        $response = wp_remote_get($url, ['timeout' => 30]);

        if (is_wp_error($response)) {
            error_log('Error fetching order IDs from Google Sheets: ' . $response->get_error_message());
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        $order_ids = json_decode($body, true);

        if (!is_array($order_ids)) {
            error_log('Invalid response from Google Sheets: ' . $body);
            return false;
        }

        return $order_ids;
    }

    function find_variation_id(int $product_id, string $appointment_date, string $appointment_time, string $own_portafilter): int
    {
        $product = wc_get_product($product_id);
        if (!$product instanceof WC_Product_Variable) {
            return 0;
        }

        foreach ($product->get_children() as $variation_id) {
            $variation = new WC_Product_Variation($variation_id);
            $attributes = $variation->get_variation_attributes();

            $variation_appointment = '';
            $variation_portafilter = '';

            foreach ($attributes as $attribute => $value) {
                $taxonomy = str_replace('attribute_', '', $attribute);
                $term = get_term_by('slug', $value, $taxonomy);
                $term_name = $term ? $term->name : $value;

                if ($taxonomy === 'termin') {
                    $variation_appointment = $term_name;
                }
                if ($taxonomy === 'pa_training-own-portafilter') {
                    $variation_portafilter = $term_name;
                }
            }

            $matches_appointment = str_contains($variation_appointment, DateTimeImmutable::createFromFormat('Y-m-d', $appointment_date)->format('d.m.Y')) && str_contains($variation_appointment, $appointment_time);
            $matches_portafilter = $variation_portafilter === $own_portafilter;

            if ($matches_appointment && $matches_portafilter) {
                $stock = $variation->get_manage_stock()
                ? (int) $variation->get_stock_quantity()
                : 'stock management disabled';

                echo "Found variation ID {$variation_id} - stock: {$stock}\n";

                return $variation_id;
            }
        }

        return 0;
    }

}
