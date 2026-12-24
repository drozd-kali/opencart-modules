<?php
// Menu
$_['menu_search']   = '🔎 Search';
$_['menu_catalog']  = '📂 Catalog';
$_['menu_cart']     = '🛒 Cart';
$_['menu_orders']   = '📦 My orders';
$_['menu_support']  = '💬 Help';
$_['menu_settings'] = '⚙️ Settings';
$_['menu_cancel']   = '✖️ Cancel';
$_['menu_title']    = 'Main menu. Choose an action or type what you are looking for.';
$_['placeholder']   = 'Name, model or SKU';
$_['welcome']       = 'Welcome to <b>%s</b>! Here you can find products, place an order and track its status.';
$_['start_hint']    = 'Type a product name, model or SKU, or open the catalog.';
$_['help']          = "<b>How to use the bot</b>\n\n🔎 To find a product, just type its name, model or SKU.\n📂 The catalog groups products by category.\n🛒 Add products to the cart and press “Checkout”.\n📦 See order status in “My orders”.\n💬 Write to a manager through “Help”.\n\n/start — start over\n/catalog — catalog\n/cart — cart\n/orders — orders";
$_['error']         = 'Something went wrong. Please try again in a minute.';
$_['only_text']     = 'Please send text.';
$_['back']          = '⬅️ Back';
$_['close']         = '✖️ Close';
$_['no']            = 'No';
$_['skip']          = 'Skip';
$_['open_in_bot']   = 'Open in the bot';

// Settings
$_['settings_title']   = 'Choose language and currency:';
$_['language_changed'] = 'Language changed to English.';
$_['currency_changed'] = 'Currency: %s';

// Search and catalog
$_['search_ask']      = "Type a name, model or SKU.\n\nOr press the button to see products as you type.";
$_['search_live']     = '⚡️ Live search';
$_['search_found']    = '🔎 Results for “<b>%s</b>”: %d';
$_['search_empty']    = 'Nothing found for “<b>%s</b>”. Try a shorter query or the SKU.';
$_['catalog_title']   = '📂 <b>Catalog</b>';
$_['all_products']    = '📋 All products in this section';
$_['category_found']  = '📂 <b>%s</b>, products: %d';
$_['category_empty']  = 'There are no products in “<b>%s</b>” right now.';
$_['category_gone']   = 'This section no longer exists.';
$_['pick_number']     = 'Press a product number to open it:';
$_['sort_rel']        = 'Best match first';
$_['sort_cheap']      = 'Cheapest first';
$_['sort_dear']       = 'Most expensive first';
$_['sort_new']        = 'Newest first';
$_['only_stock']      = 'In stock';
$_['show_all_stock']  = 'Show all products';

// Product
$_['price_login']     = 'Log in to see the price';
$_['price_request']   = 'Price on request';
$_['in_stock']        = '✅ In stock';
$_['no_stock']        = 'Out of stock';
$_['model']           = 'Model';
$_['manufacturer']    = 'Brand';
$_['minimum']         = 'Minimum order: %d pcs';
$_['minimum_short']   = 'Minimum: %d pcs';
$_['pieces']          = '%d pcs';
$_['add_to_cart']     = '🛒 Add to cart';
$_['added']           = 'Added to cart: %d pcs';
$_['added_line']      = '✅ Added to cart: %d pcs';
$_['go_cart']         = '🛒 Go to cart (%d)';
$_['cannot_buy']      = 'This product cannot be ordered right now.';
$_['description']     = '📄 Description';
$_['no_description']  = 'No description yet.';
$_['more_photos']     = '🖼 Photos (%d)';
$_['ask_product']     = '💬 Ask';
$_['open_site']       = '🌐 Open on the website';
$_['product_gone']    = 'This product is no longer available.';
$_['product_gone_short'] = 'Product is no longer available';
$_['not_chosen']      = 'not selected';
$_['option_choose']   = 'Choose: <b>%s</b>';
$_['option_none']     = '<b>%s</b>: no options available right now';
$_['option_required'] = 'Choose first: %s';
$_['option_gone']     = 'This option is no longer available';
$_['option_text']     = 'Type a value for “<b>%s</b>”:';
$_['option_date']     = '“<b>%s</b>”: type a date, for example 25.12.2026';
$_['option_time']     = '“<b>%s</b>”: type a time, for example 14:30';
$_['option_datetime'] = '“<b>%s</b>”: type a date and time, for example 25.12.2026 14:30';
$_['option_file']     = 'This product needs a file. Order it on the website or write to a manager.';
$_['back_to_product'] = '⬅️ Back to product';

// Cart
$_['cart_title']      = '🛒 <b>Your cart</b>';
$_['cart_empty']      = 'Your cart is empty.';
$_['cart_lost']       = '⚠️ Some products were removed because they are no longer available.';
$_['stock_mark']      = '⚠️ <i>not enough in stock</i>';
$_['problem_stock']   = '⚠️ “%s”: not enough in stock. Reduce the quantity or remove the product.';
$_['problem_minimum'] = '⚠️ “%s”: minimum order is %d pcs';
$_['clear_cart']      = '🗑 Clear';
$_['clear_question']  = 'Remove all products from the cart?';
$_['yes_clear']       = 'Yes, clear';
$_['coupon']          = '🏷 Promo code';
$_['coupon_remove']   = '✖️ Promo code %s';
$_['coupon_ask']      = 'Type your promo code:';
$_['coupon_ok']       = 'Promo code applied.';
$_['coupon_bad']      = 'This promo code is not valid. Check it and type it again.';
$_['checkout']        = '✅ Checkout';
$_['fix_cart']        = 'Fix the cart before checkout:';
$_['min_total']       = 'Minimum order amount: <b>%s</b>.';

// Checkout
$_['use_saved']       = 'Use the details from your last order?';
$_['yes_use']         = '✅ Yes, use them';
$_['enter_new']       = '✏️ Enter new ones';
$_['stop_checkout']   = '✖️ Stop checkout';
$_['checkout_paused'] = 'Checkout paused. Your products are still in the cart.';
$_['ask_name']        = 'Type the recipient’s last name and first name. Example: <i>Smith John</i>';
$_['bad_name']        = 'Last name and first name are needed, separated by a space. Example: <i>Smith John</i>';
$_['ask_phone']       = 'Send your phone number with the button below or type it.';
$_['share_phone']     = '📱 Send my number';
$_['bad_phone']       = 'This does not look like a phone number. Example: <i>+380 67 123 45 67</i>';
$_['phone_saved']     = 'Phone: <b>%s</b>';
$_['customer_linked'] = 'We found your website account: your prices apply and orders will appear in your account.';
$_['ask_email']       = 'Type your e-mail to receive the order by mail.';
$_['bad_email']       = 'Check the e-mail. Example: <i>name@gmail.com</i>';
$_['ask_shipping']    = '🚚 Choose a delivery method:';
$_['no_shipping']     = 'No delivery is available for this cart. Write to a manager for help.';
$_['ask_city']        = '📍 Type the name of your city or village:';
$_['choose_city']     = 'Choose your location. If it is not listed, type a longer name.';
$_['city_not_found']  = 'Could not find “%s”. The first letters are enough.';
$_['ask_zone']        = 'Choose a region:';
$_['ask_branch']      = "📍 <b>%s</b>. Choose a branch with a button, or type its number or street:";
$_['ask_poshtomat']   = "📍 <b>%s</b>. Choose a parcel locker with a button, or type its number or street:";
$_['no_branches']     = 'There are no suitable branches in “%s”. Change the city or the delivery method.';
$_['branch_not_found'] = 'Nothing found in “%s”. Type another number or street.';
$_['change_city']     = '📍 Another city';
$_['change_shipping'] = '🚚 Other delivery';
$_['ask_address']     = 'Type the delivery address: street, building, apartment.';
$_['bad_address']     = 'The address is too short. Include the street and building number.';
$_['ask_payment']     = '💳 Choose a payment method:';
$_['no_payment']      = 'No payment method is available. Write to a manager for help.';
$_['ask_comment']     = 'Add a comment to the order? Type it or skip.';
$_['no_comment']      = 'No comment';
$_['method_gone']     = 'The chosen delivery or payment method is no longer available. Please choose again.';
$_['total_changed']   = 'The order total has changed. Please check it again.';
$_['confirm_title']   = '<b>Check your order</b>';
$_['and_more']        = '… and more products: %d';
$_['confirm_button']  = '✅ Confirm order';
$_['edit_name']       = '✏️ Recipient';
$_['edit_phone']      = '✏️ Phone';
$_['edit_shipping']   = '✏️ Delivery';
$_['edit_payment']    = '✏️ Payment';
$_['edit_comment']    = '✏️ Comment';
$_['old_button']      = 'This button no longer works';
$_['too_many_orders'] = 'Too many orders in one hour. Write to a manager through “Help”.';
$_['placing']         = '⏳ Placing your order…';
$_['order_done']      = "🎉 Thank you! Order <b>#%s</b> has been accepted.\n\nA manager will contact you if anything needs to be clarified.";
$_['bank_details']    = '<b>Bank details</b>';

// Online payment
$_['order_pay']       = "Order <b>#%s</b> has been created and is waiting for payment.\n\nPress the button to open the secure payment page.";
$_['pay_button']      = '💳 Pay';
$_['pay_continue']    = 'Continue to payment';
$_['pay_title']       = 'Payment for order #%s';
$_['pay_amount']      = 'Amount due: %s';
$_['pay_done']        = 'This order has already been accepted. No further payment is needed.';
$_['pay_missing']     = 'This payment method is unavailable right now. Write to us in the bot.';

// Orders
$_['orders_title']    = '📦 <b>My orders</b>';
$_['orders_empty']    = 'No orders yet.';
$_['order_title']     = '📦 <b>Order #%s</b> of %s';
$_['order_status']    = 'Status: <b>%s</b>';
$_['order_open']      = '📦 Order details';
$_['order_gone']      = 'Order not found';
$_['waiting_payment'] = 'waiting for payment';
$_['repeat_order']    = '🔁 Order again';
$_['repeat_ok']       = 'Products added to the cart';
$_['repeat_partly']   = 'Added: %d. Unavailable products: %d.';
$_['status_changed']  = '📦 Order <b>#%s</b>: new status “<b>%s</b>”.';

// Help
$_['support_title']   = '💬 <b>Help</b>';
$_['ask_manager']     = '💬 Write to a manager';
$_['support_ask']     = 'Type your question and a manager will reply in this chat. You can send a photo.';
$_['support_product'] = "Type your question about “<b>%s</b>” and a manager will reply in this chat. You can send a photo.";
$_['support_sent']    = 'Sent to a manager. The reply will arrive here. To search for products again, press “Search”.';
$_['support_failed']  = 'The message could not be delivered. Please call us.';
$_['manager_answer']  = '💬 <b>Reply from the manager:</b>';
$_['answer_manager']  = '✍️ Reply to the manager';
$_['manager_question'] = '❓ Question from <b>%s</b>';
$_['manager_hint']    = 'To answer, use “Reply” on this very message.';
$_['manager_order']   = "🛒 New Telegram order <b>#%s</b>\n👤 %s\n📱 %s\n💰 %s";
