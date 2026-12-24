<?php
class ControllerExtensionModuleTgshop extends Controller {
	private $error = array();

	/** Способи оплати, які перевірено з ботом */
	private $verified = array('cod', 'bank_transfer', 'cheque', 'free_checkout', 'wayforpay', 'liqpay');

	/** Способи доставки, які після встановлення в боті вимкнено */
	private $hidden = array('pickup');

	private $defaults = array(
		'module_tgshop_status'         => 0,
		'module_tgshop_token'          => '',
		'module_tgshop_secret'         => '',
		'module_tgshop_username'       => '',
		'module_tgshop_connected'      => 0,
		'module_tgshop_currency'       => '',
		'module_tgshop_welcome'        => array(),
		'module_tgshop_limit'          => 8,
		'module_tgshop_inline'         => 1,
		'module_tgshop_min_total'      => '',
		'module_tgshop_payments'       => array(),
		'module_tgshop_shippings'      => array(),
		'module_tgshop_email'          => 'optional',
		'module_tgshop_fallback_email' => '',
		'module_tgshop_link'           => 0,
		'module_tgshop_notify'         => 1,
		'module_tgshop_managers'       => '',
		'module_tgshop_manager_orders' => 0,
		'module_tgshop_photo_version'  => 1,
		'module_tgshop_keep_data'      => 1
	);

	public function index() {
		$this->load->language('extension/module/tgshop');
		$this->document->setTitle($this->language->get('heading_title'));

		$this->load->model('setting/setting');
		$this->load->model('extension/module/tgshop');

		// Файли могли завантажити без натискання «Встановити»
		$this->model_extension_module_tgshop->install();

		$settings = $this->settings();

		if ($this->request->server['REQUEST_METHOD'] == 'POST') {
			$settings = $this->fromPost($settings);

			if ($this->validate($settings)) {
				$this->model_setting_setting->editSetting('module_tgshop', $settings);
				$this->session->data['success'] = $this->language->get('text_success');
				$this->response->redirect($this->link('extension/module/tgshop'));
			}
		}

		$data = array();

		foreach ($settings as $key => $value) {
			$data[str_replace('module_tgshop_', '', $key)] = $value;
		}

		// Токен і секрет на сторінку не виводимо
		$data['has_token'] = $settings['module_tgshop_token'] !== '';
		unset($data['token'], $data['secret']);

		$data['error'] = $this->error;
		$data['success'] = isset($this->session->data['success']) ? $this->session->data['success'] : '';
		unset($this->session->data['success']);

		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->link('common/dashboard')),
			array('text' => $this->language->get('text_extension'), 'href' => $this->link('marketplace/extension', 'type=module')),
			array('text' => $this->language->get('heading_title'), 'href' => $this->link('extension/module/tgshop'))
		);

		$data['action'] = $this->link('extension/module/tgshop');
		$data['cancel'] = $this->link('marketplace/extension', 'type=module');
		$data['url_connect'] = $this->link('extension/module/tgshop/connect');
		$data['url_disconnect'] = $this->link('extension/module/tgshop/disconnect');
		$data['url_check'] = $this->link('extension/module/tgshop/check');
		$data['url_block'] = $this->link('extension/module/tgshop/block');
		$data['url_photos'] = $this->link('extension/module/tgshop/photos');
		$data['url_log'] = $this->link('extension/module/tgshop/clearlog');

		$this->load->model('localisation/language');
		$data['languages'] = $this->model_localisation_language->getLanguages();

		$this->load->model('localisation/currency');
		$data['currencies'] = array();

		foreach ($this->model_localisation_currency->getCurrencies() as $currency) {
			if ($currency['status']) {
				$data['currencies'][] = $currency['code'];
			}
		}

		$data['payment_methods'] = $this->payments();
		$data['shipping_methods'] = $this->methods('shipping');
		$data['stats'] = $this->model_extension_module_tgshop->stats();
		$data['users'] = $this->model_extension_module_tgshop->users(20);
		$data['log'] = $this->tail(DIR_LOGS . 'tgshop.log', 20000);
		$data['https'] = strpos($this->webhookUrl(), 'https://') === 0;

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/module/tgshop', $data));
	}

	public function install() {
		$this->load->model('extension/module/tgshop');
		$this->load->model('setting/setting');
		$this->load->model('setting/event');

		$this->model_extension_module_tgshop->install();

		$this->model_setting_event->deleteEventByCode('tgshop');
		$this->model_setting_event->addEvent('tgshop', 'catalog/model/checkout/order/addOrderHistory/after', 'extension/module/tgshop/history');

		$settings = $this->defaults;
		$settings['module_tgshop_secret'] = bin2hex(random_bytes(24));
		$settings['module_tgshop_currency'] = $this->currency->has('UAH') ? 'UAH' : $this->config->get('config_currency');

		foreach ($this->payments() as $payment) {
			if ($payment['verified']) {
				$settings['module_tgshop_payments'][] = $payment['code'];
			}
		}

		foreach ($this->methods('shipping') as $shipping) {
			if (!in_array($shipping['code'], $this->hidden)) {
				$settings['module_tgshop_shippings'][] = $shipping['code'];
			}
		}

		$this->model_setting_setting->editSetting('module_tgshop', $settings);
	}

	public function uninstall() {
		$this->load->model('extension/module/tgshop');
		$this->load->model('setting/setting');
		$this->load->model('setting/event');

		if ($this->config->get('module_tgshop_token')) {
			$this->api($this->config->get('module_tgshop_token'))->call('deleteWebhook');
		}

		$this->model_setting_event->deleteEventByCode('tgshop');
		$this->model_setting_setting->deleteSetting('module_tgshop');

		if (!$this->config->get('module_tgshop_keep_data')) {
			$this->model_extension_module_tgshop->uninstall();
		}

		$this->load->model('user/user_group');

		foreach (array('access', 'modify') as $type) {
			$this->model_user_user_group->removePermission($this->user->getGroupId(), $type, 'extension/module/tgshop');
		}
	}

	/* ---------- кнопки сторінки ---------- */

	public function connect() {
		$this->ajax(function() {
			$settings = $this->settings();

			if ($settings['module_tgshop_token'] === '') {
				return array('error' => $this->language->get('error_token_empty'));
			}

			$url = $this->webhookUrl();

			if (strpos($url, 'https://') !== 0 && !defined('TGSHOP_API_URL')) {
				return array('error' => $this->language->get('error_https'));
			}

			$api = $this->api($settings['module_tgshop_token']);
			$me = $api->call('getMe');

			if (empty($me['ok'])) {
				return array('error' => sprintf($this->language->get('error_telegram'), $me['description']));
			}

			// Бот, який уже комусь служить, не перехоплюємо мовчки
			$info = $api->call('getWebhookInfo');
			$current = isset($info['result']['url']) ? $info['result']['url'] : '';

			if ($current !== '' && $current !== $url && empty($this->request->post['force'])) {
				return array('confirm' => sprintf($this->language->get('text_busy'), $current));
			}

			$result = $api->call('setWebhook', array(
				'url'             => $url,
				'secret_token'    => $settings['module_tgshop_secret'],
				'allowed_updates' => array('message', 'callback_query', 'inline_query'),
				'max_connections' => 10,
				'drop_pending_updates' => true
			));

			if (empty($result['ok'])) {
				return array('error' => sprintf($this->language->get('error_telegram'), $result['description']));
			}

			$this->commands($api);

			$settings['module_tgshop_username'] = $me['result']['username'];
			$settings['module_tgshop_connected'] = 1;
			$this->model_setting_setting->editSetting('module_tgshop', $settings);

			$text = sprintf($this->language->get('text_connected'), $me['result']['username']);

			if (!$settings['module_tgshop_status']) {
				$text .= ' ' . $this->language->get('text_enable');
			}

			if ($settings['module_tgshop_inline'] && empty($me['result']['supports_inline_queries'])) {
				$text .= ' ' . $this->language->get('text_inline_off');
			}

			return array('success' => $text);
		});
	}

	public function disconnect() {
		$this->ajax(function() {
			$settings = $this->settings();
			$result = $this->api($settings['module_tgshop_token'])->call('deleteWebhook');

			if (empty($result['ok'])) {
				return array('error' => sprintf($this->language->get('error_telegram'), $result['description']));
			}

			$settings['module_tgshop_connected'] = 0;
			$this->model_setting_setting->editSetting('module_tgshop', $settings);

			return array('success' => $this->language->get('text_disconnected'));
		});
	}

	public function check() {
		$this->ajax(function() {
			$settings = $this->settings();
			$info = $this->api($settings['module_tgshop_token'])->call('getWebhookInfo');

			if (empty($info['ok'])) {
				return array('error' => sprintf($this->language->get('error_telegram'), $info['description']));
			}

			$info = $info['result'];

			if (empty($info['url']) || $info['url'] !== $this->webhookUrl()) {
				return array('error' => $this->language->get('text_not_connected'));
			}

			// Стара помилка, після якої все пішло добре, лишається в цьому полі, тож дивимося на свіжі
			if (!empty($info['last_error_date']) && time() - $info['last_error_date'] < 600) {
				return array('error' => sprintf($this->language->get('text_last_error'), date('d.m.Y H:i', $info['last_error_date']), $info['last_error_message']));
			}

			return array('success' => sprintf($this->language->get('text_works'), $info['pending_update_count']));
		});
	}

	public function block() {
		$this->ajax(function() {
			$this->load->model('extension/module/tgshop');
			$this->model_extension_module_tgshop->block(isset($this->request->post['chat_id']) ? (string)$this->request->post['chat_id'] : '', !empty($this->request->post['blocked']));

			return array('reload' => true);
		});
	}

	/** Після зміни водяного знака фото треба надіслати в Telegram заново */
	public function photos() {
		$this->ajax(function() {
			$settings = $this->settings();
			$settings['module_tgshop_photo_version'] = (int)$settings['module_tgshop_photo_version'] + 1;
			$this->model_setting_setting->editSetting('module_tgshop', $settings);

			return array('success' => $this->language->get('text_photos_reset'));
		});
	}

	public function clearlog() {
		$this->ajax(function() {
			if (is_file(DIR_LOGS . 'tgshop.log')) {
				file_put_contents(DIR_LOGS . 'tgshop.log', '');
			}

			return array('reload' => true);
		});
	}

	/* ---------- допоміжне ---------- */

	private function ajax($action) {
		$this->load->language('extension/module/tgshop');
		$this->load->model('setting/setting');

		if ($this->request->server['REQUEST_METHOD'] != 'POST' || !$this->user->hasPermission('modify', 'extension/module/tgshop')) {
			$json = array('error' => $this->language->get('error_permission'));
		} else {
			$json = $action();
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	private function settings() {
		$settings = array_merge($this->defaults, array_intersect_key($this->model_setting_setting->getSetting('module_tgshop'), $this->defaults));

		if ($settings['module_tgshop_secret'] === '') {
			$settings['module_tgshop_secret'] = bin2hex(random_bytes(24));
		}

		return $settings;
	}

	private function fromPost($settings) {
		$post = $this->request->post;

		foreach (array('status', 'inline', 'link', 'notify', 'manager_orders', 'keep_data') as $key) {
			$settings['module_tgshop_' . $key] = empty($post[$key]) ? 0 : 1;
		}

		foreach (array('currency', 'min_total', 'email', 'fallback_email', 'managers') as $key) {
			$settings['module_tgshop_' . $key] = isset($post[$key]) && is_string($post[$key]) ? trim($post[$key]) : '';
		}

		$settings['module_tgshop_min_total'] = str_replace(',', '.', $settings['module_tgshop_min_total']);
		$settings['module_tgshop_limit'] = isset($post['limit']) ? max(4, min(10, (int)$post['limit'])) : 8;
		$settings['module_tgshop_welcome'] = isset($post['welcome']) && is_array($post['welcome']) ? $post['welcome'] : array();
		$settings['module_tgshop_payments'] = isset($post['payments']) && is_array($post['payments']) ? array_values($post['payments']) : array();
		$settings['module_tgshop_shippings'] = isset($post['shippings']) && is_array($post['shippings']) ? array_values($post['shippings']) : array();

		$token = isset($post['token']) ? trim($post['token']) : '';

		if ($token !== '' && $token !== $settings['module_tgshop_token']) {
			$settings['module_tgshop_token'] = $token;
			$settings['module_tgshop_username'] = '';
			$settings['module_tgshop_connected'] = 0;
			// file_id чужого бота не підходять новому
			$settings['module_tgshop_photo_version'] = (int)$settings['module_tgshop_photo_version'] + 1;
		}

		return $settings;
	}

	private function validate($settings) {
		if (!$this->user->hasPermission('modify', 'extension/module/tgshop')) {
			$this->error['warning'] = $this->language->get('error_permission');
		}

		if ($settings['module_tgshop_token'] !== '' && !preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $settings['module_tgshop_token'])) {
			$this->error['token'] = $this->language->get('error_token');
		}

		if ($settings['module_tgshop_managers'] !== '' && !preg_match('/^\s*-?\d+(\s*,\s*-?\d+)*\s*$/', $settings['module_tgshop_managers'])) {
			$this->error['managers'] = $this->language->get('error_managers');
		}

		if ($settings['module_tgshop_fallback_email'] !== '' && !filter_var($settings['module_tgshop_fallback_email'], FILTER_VALIDATE_EMAIL)) {
			$this->error['fallback_email'] = $this->language->get('error_email');
		}

		if ($settings['module_tgshop_min_total'] !== '' && !is_numeric($settings['module_tgshop_min_total'])) {
			$this->error['min_total'] = $this->language->get('error_number');
		}

		if (!$settings['module_tgshop_payments']) {
			$this->error['payments'] = $this->language->get('error_payments');
		}

		if (!$settings['module_tgshop_shippings'] && $this->methods('shipping')) {
			$this->error['shippings'] = $this->language->get('error_shippings');
		}

		if ($this->error && !isset($this->error['warning'])) {
			$this->error['warning'] = $this->language->get('error_form');
		}

		return !$this->error;
	}

	private function payments() {
		$methods = $this->methods('payment');

		foreach ($methods as $i => $method) {
			$methods[$i]['verified'] = in_array($method['code'], $this->verified);
		}

		return $methods;
	}

	/** Увімкнені в магазині способи оплати ('payment') або доставки ('shipping') */
	private function methods($type) {
		$this->load->model('setting/extension');

		$methods = array();

		foreach ($this->model_setting_extension->getInstalled($type) as $code) {
			if (!$this->config->get($type . '_' . $code . '_status')) {
				continue;
			}

			$this->load->language('extension/' . $type . '/' . $code, 'tgshop_' . $type);

			$methods[] = array(
				'code' => $code,
				'name' => strip_tags($this->language->get('tgshop_' . $type)->get('heading_title'))
			);
		}

		return $methods;
	}

	private function commands($api) {
		$this->load->model('localisation/language');

		$texts = array(
			'uk' => array('catalog' => 'Каталог товарів', 'search' => 'Пошук товару', 'cart' => 'Кошик', 'orders' => 'Мої замовлення', 'support' => 'Написати менеджеру', 'settings' => 'Мова та валюта', 'help' => 'Як користуватися ботом'),
			'ru' => array('catalog' => 'Каталог товаров', 'search' => 'Поиск товара', 'cart' => 'Корзина', 'orders' => 'Мои заказы', 'support' => 'Написать менеджеру', 'settings' => 'Язык и валюта', 'help' => 'Как пользоваться ботом'),
			'en' => array('catalog' => 'Product catalog', 'search' => 'Find a product', 'cart' => 'Cart', 'orders' => 'My orders', 'support' => 'Write to a manager', 'settings' => 'Language and currency', 'help' => 'How to use the bot')
		);

		$default = substr((string)$this->config->get('config_language'), 0, 2);

		foreach (array_merge(array($default), array_keys($texts)) as $i => $code) {
			if (!isset($texts[$code])) {
				$code = 'uk';
			}

			$commands = array();

			foreach ($texts[$code] as $command => $description) {
				$commands[] = array('command' => $command, 'description' => $description);
			}

			$params = array('commands' => $commands, 'scope' => array('type' => 'all_private_chats'));

			// Перший набір — для всіх інших мов
			if ($i > 0) {
				$params['language_code'] = $code;
			}

			$api->call('setMyCommands', $params);
		}
	}

	private function api($token) {
		return new Tgshop\Api($token, new Log('tgshop.log'));
	}

	private function webhookUrl() {
		return (defined('HTTPS_CATALOG') ? HTTPS_CATALOG : HTTP_CATALOG) . 'index.php?route=extension/module/tgshop/webhook';
	}

	private function link($route, $args = '') {
		return html_entity_decode($this->url->link($route, 'user_token=' . $this->session->data['user_token'] . ($args ? '&' . $args : ''), true), ENT_QUOTES, 'UTF-8');
	}

	private function tail($file, $length) {
		if (!is_file($file) || !filesize($file)) {
			return '';
		}

		$text = file_get_contents($file, false, null, max(0, filesize($file) - $length));

		return function_exists('mb_convert_encoding') ? mb_convert_encoding($text, 'UTF-8', 'UTF-8') : $text;
	}
}
