<?php
$_['heading_title']      = 'Telegram Shop';
$_['text_extension']     = 'Extensions';
$_['text_success']       = 'Settings saved.';

$_['tab_connect']        = 'Connection';
$_['tab_shop']           = 'Storefront';
$_['tab_order']          = 'Orders';
$_['tab_manager']        = 'Managers';
$_['tab_users']          = 'Customers';
$_['tab_log']            = 'Log';

$_['help_connect']       = '1. Create a bot in <b>@BotFather</b> with /newbot. Use a separate bot, not the one that sends you order notifications.<br>2. Paste the token below, enable the module and press Save.<br>3. Press Connect.';
$_['entry_status']       = 'Status';
$_['entry_token']        = 'Bot token';
$_['help_token']         = 'The saved token is not shown here. Leave the field empty to keep it.';
$_['text_token_saved']   = 'Token saved';
$_['text_token_empty']   = 'Paste the token from @BotFather';
$_['entry_connection']   = 'Telegram connection';
$_['text_state_on']      = 'Connected';
$_['text_state_off']     = 'Not connected';
$_['button_connect']     = 'Connect';
$_['button_check']       = 'Check';
$_['button_disconnect']  = 'Disconnect';
$_['entry_keep']         = 'After the module is uninstalled';
$_['text_keep']          = 'Keep bot customers and their carts';
$_['text_drop']          = 'Delete all bot data (shop orders stay)';

$_['entry_welcome']      = 'Greeting';
$_['text_welcome_default'] = 'Leave empty for the standard greeting';
$_['entry_currency']     = 'Default currency';
$_['help_currency']      = 'Customers can change it in the bot settings.';
$_['entry_limit']        = 'Products per list page';
$_['entry_inline']       = 'Live search';
$_['help_inline']        = 'Shows products while the customer types. To make it work, send /setinline to @BotFather for this bot.';
$_['entry_photos']       = 'Product photos';
$_['button_photos']      = 'Send photos again';
$_['help_photos']        = 'Telegram remembers photos already sent. Press this after changing the watermark.';

$_['entry_payments']     = 'Payment methods in the bot';
$_['help_payments']      = 'All other rules (totals, zones, statuses) come from the payment and delivery modules themselves.';
$_['entry_shippings']    = 'Delivery methods in the bot';
$_['help_shippings']     = 'This choice applies only to the bot. Delivery on the website is not affected.';
$_['text_unverified']    = 'not tested with the bot';
$_['entry_min_total']    = 'Minimum order amount';
$_['help_min_total']     = 'In the base shop currency. Leave empty for no limit.';
$_['entry_email']        = 'Customer e-mail';
$_['text_email_off']     = 'Do not ask';
$_['text_email_optional'] = 'Ask, can be skipped';
$_['text_email_required'] = 'Required';
$_['entry_fallback']     = 'E-mail when the customer gives none';
$_['help_fallback']      = 'OpenCart needs an address for every order. If empty, the shop e-mail is used, so the customer letter comes to you.';
$_['entry_link']         = 'Recognise website customers by phone';
$_['help_link']          = 'When a customer sends their number with the button, the bot looks up their account: group prices apply and all their orders are visible in the bot. Enable it only if customer phones in the database are genuine: the website does not verify them.';
$_['entry_notify']       = 'Notify the customer when the status changes';

$_['entry_managers']     = 'Manager chat IDs';
$_['help_managers']      = 'Customer questions arrive here. Answer them with “Reply”. @userinfobot shows your ID. A manager must press Start in the bot first; for a group, add the bot to it. Separate several IDs with commas.';
$_['entry_manager_orders'] = 'Send new orders to managers';
$_['help_manager_orders'] = 'Keep this off if another module already sends order notifications, so you do not get them twice.';

$_['text_stat_users']    = 'Customers';
$_['text_stat_active']   = 'Active in 7 days';
$_['text_stat_orders']   = 'Orders';
$_['text_stat_unpaid']   = 'Awaiting payment';
$_['column_name']        = 'Customer';
$_['column_orders']      = 'Orders';
$_['column_active']      = 'Last active';
$_['button_block']       = 'Block';
$_['button_unblock']     = 'Unblock';
$_['text_no_users']      = 'Nobody has used the bot yet';
$_['text_log_empty']     = 'No errors.';
$_['button_clear_log']   = 'Clear log';

$_['text_connected']     = 'Bot @%s is connected.';
$_['text_enable']        = 'The module is disabled: enable it and save so the bot starts answering.';
$_['text_inline_off']    = 'Live search is not allowed yet: send /setinline to @BotFather.';
$_['text_disconnected']  = 'Bot disconnected.';
$_['text_works']         = 'The connection works. Messages in the queue: %d.';
$_['text_not_connected'] = 'The bot is not connected to this website. Press Connect.';
$_['text_last_error']    = 'Telegram could not reach the website on %s: %s';
$_['text_photos_reset']  = 'Done: photos will be sent again.';
$_['text_busy']          = 'This bot is already connected to another address: %s. If you continue, it will stop working there. Continue?';

$_['error_permission']   = 'You do not have permission to modify this module.';
$_['error_form']         = 'Check the fields marked in red on all tabs.';
$_['error_token']        = 'A token looks like 123456789:AA… Copy it from @BotFather in full.';
$_['error_token_empty']  = 'Save the bot token first.';
$_['error_https']        = 'Telegram only works with HTTPS websites.';
$_['error_telegram']     = 'Telegram returned an error: %s';
$_['error_managers']     = 'Enter numbers separated by commas, for example 123456789, -1001234567890.';
$_['error_email']        = 'Check the e-mail.';
$_['error_number']       = 'Enter a number.';
$_['error_payments']     = 'Choose at least one payment method.';
$_['error_shippings']    = 'Choose at least one delivery method.';
