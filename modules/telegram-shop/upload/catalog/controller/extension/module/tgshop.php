<?php
class ControllerExtensionModuleTgshop extends Controller {
	/** Сюди Telegram надсилає повідомлення покупців */
	public function webhook() {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');

		$secret = (string)$this->config->get('module_tgshop_secret');
		$header = isset($this->request->server['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']) ? (string)$this->request->server['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] : '';

		if ($this->request->server['REQUEST_METHOD'] != 'POST' || $secret === '' || !hash_equals($secret, $header)) {
			$this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 403 Forbidden');
			$this->response->setOutput('{"ok":false}');

			return;
		}

		$update = json_decode(file_get_contents('php://input'), true);

		if ($this->config->get('module_tgshop_status') && is_array($update) && isset($update['update_id'])) {
			ignore_user_abort(true);
			ob_start();

			$this->dropSessionRow();

			try {
				$this->load->model('extension/module/tgshop');

				if ($this->model_extension_module_tgshop->firstTime($update['update_id'])) {
					$bot = new Tgshop\Bot($this->registry);
					$bot->handle($update);
				}
			} catch (\Throwable $e) {
				$log = new Log('tgshop.log');
				$log->write('webhook: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
			}

			// Сторонні модулі могли щось вивести або змінити відповідь
			ob_end_clean();
		}

		$this->session->data = array();
		$this->response->setOutput('{"ok":true}');
	}

	/** Сторінка онлайн-оплати: показує форму того самого модуля оплати, що й сайт */
	public function pay() {
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';

		$this->response->addHeader('Cache-Control: no-store');
		$this->response->addHeader('X-Robots-Tag: noindex, nofollow');

		$bot = new Tgshop\Bot($this->registry);

		$this->load->model('extension/module/tgshop');
		$this->load->model('checkout/order');

		$link = $this->config->get('module_tgshop_status') ? $this->model_extension_module_tgshop->getOrder($order_id) : array();
		$order = $link && hash_equals($bot->payKey($order_id), $key) ? $this->model_checkout_order->getOrder($order_id) : array();

		if (!$order) {
			$this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 404 Not Found');
			$this->response->setOutput('Not found');

			return;
		}

		$user = $this->model_extension_module_tgshop->getUser($link['chat_id']);
		$bot->useLanguage($user ? $user['language'] : $this->config->get('config_language'));

		$data = $bot->payTexts($order);
		$data['form'] = '';
		$data['start'] = '';
		$data['base'] = $this->request->server['HTTPS'] ? $this->config->get('config_ssl') : $this->config->get('config_url');

		// Перший захід лише ставить cookie сесії, а форма приходить на POST: такі запити не кешуються
		if ($this->request->server['REQUEST_METHOD'] != 'POST') {
			$data['start'] = 'index.php?route=extension/module/tgshop/pay&order_id=' . $order_id . '&key=' . $key;
			$this->response->setOutput($this->load->view('extension/module/tgshop_pay', $data));

			return;
		}

		$code = $order['payment_code'];

		if (!$order['order_status_id'] && preg_match('/^[a-z0-9_]+$/', $code) && $this->config->get('payment_' . $code . '_status')) {
			$this->session->data['order_id'] = $order_id;
			$this->session->data['currency'] = $order['currency_code'];
			$this->session->data['payment_method'] = array('code' => $code, 'title' => $order['payment_method'], 'terms' => '', 'sort_order' => 0);

			$form = $this->load->controller('extension/payment/' . $code);
			$data['form'] = is_string($form) ? $form : '';
		}

		$this->response->setOutput($this->load->view('extension/module/tgshop_pay', $data));
	}

	/** Подія catalog/model/checkout/order/addOrderHistory/after: сповіщає покупця про новий статус */
	public function history(&$route, &$args, &$output) {
		if (!$this->config->get('module_tgshop_status') || !$this->config->get('module_tgshop_notify') || empty($args[0])) {
			return;
		}

		try {
			$bot = new Tgshop\Bot($this->registry);
			$bot->orderChanged((int)$args[0], isset($args[1]) ? (int)$args[1] : 0, !empty($args[3]) && isset($args[2]) ? (string)$args[2] : '');
		} catch (\Throwable $e) {
			$log = new Log('tgshop.log');
			$log->write('history: ' . $e->getMessage());
		}
	}

	/** Запити Telegram не мають cookie, тож кожен створив би зайвий рядок у таблиці сесій */
	private function dropSessionRow() {
		$db = $this->db;
		$session_id = $this->session->getId();

		register_shutdown_function(function() use ($db, $session_id) {
			try {
				$db->query("DELETE FROM " . DB_PREFIX . "session WHERE session_id = '" . $db->escape($session_id) . "'");
				$db->query("DELETE FROM " . DB_PREFIX . "cart WHERE session_id = '" . $db->escape($session_id) . "'");
			} catch (\Throwable $e) {
			}
		});
	}
}
