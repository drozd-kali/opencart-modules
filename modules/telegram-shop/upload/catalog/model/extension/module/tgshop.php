<?php
/**
 * Власні таблиці бота: покупці, їхні кошики, зв'язок із замовленнями.
 * Таблиць магазину ця модель не змінює.
 */
class ModelExtensionModuleTgshop extends Model {
	/** true, якщо цей update_id ще не оброблявся (Telegram повторює надсилання після збоїв) */
	public function firstTime($update_id) {
		$this->db->query("INSERT IGNORE INTO " . DB_PREFIX . "tgshop_update SET update_id = '" . $this->int($update_id) . "', date_added = NOW()");

		$first = $this->db->countAffected() > 0;

		if ($first && mt_rand(1, 100) == 1) {
			$this->db->query("DELETE FROM " . DB_PREFIX . "tgshop_update WHERE date_added < DATE_SUB(NOW(), INTERVAL 3 DAY)");
		}

		return $first;
	}

	public function lock($chat_id) {
		$query = $this->db->query("SELECT GET_LOCK('" . $this->lockName($chat_id) . "', 20) AS locked");

		return !empty($query->row['locked']);
	}

	public function unlock($chat_id) {
		$this->db->query("SELECT RELEASE_LOCK('" . $this->lockName($chat_id) . "')");
	}

	private function lockName($chat_id) {
		return substr(md5(DB_DATABASE . DB_PREFIX), 0, 8) . '_tgshop_' . $this->int($chat_id);
	}

	public function getUser($chat_id) {
		$row = $this->db->query("SELECT * FROM " . DB_PREFIX . "tgshop_user WHERE chat_id = '" . $this->int($chat_id) . "'")->row;

		if ($row) {
			$row['data'] = $this->decode($row['data']);
			$row['profile'] = $this->decode($row['profile']);
		}

		return $row;
	}

	public function addUser($chat_id, $from, $language, $currency) {
		$this->db->query("INSERT IGNORE INTO " . DB_PREFIX . "tgshop_user SET chat_id = '" . $this->int($chat_id) . "', username = '" . $this->db->escape($this->text(isset($from['username']) ? $from['username'] : '', 64)) . "', name = '" . $this->db->escape($this->text(trim((isset($from['first_name']) ? $from['first_name'] : '') . ' ' . (isset($from['last_name']) ? $from['last_name'] : '')), 128)) . "', language = '" . $this->db->escape($language) . "', currency = '" . $this->db->escape($currency) . "', customer_id = '0', state = '', data = '{}', profile = '{}', blocked = '0', date_added = NOW(), date_active = NOW()");

		return $this->getUser($chat_id);
	}

	public function saveUser($user) {
		$this->db->query("UPDATE " . DB_PREFIX . "tgshop_user SET language = '" . $this->db->escape($user['language']) . "', currency = '" . $this->db->escape($user['currency']) . "', customer_id = '" . (int)$user['customer_id'] . "', state = '" . $this->db->escape($user['state']) . "', data = '" . $this->db->escape(json_encode($user['data'])) . "', profile = '" . $this->db->escape(json_encode($user['profile'])) . "', date_active = NOW() WHERE chat_id = '" . $this->int($user['chat_id']) . "'");
	}

	/* ---------- кошик ---------- */

	public function getCart($chat_id) {
		$rows = $this->db->query("SELECT * FROM " . DB_PREFIX . "tgshop_cart WHERE chat_id = '" . $this->int($chat_id) . "' ORDER BY cart_id ASC")->rows;
		$cart = array();

		foreach ($rows as $row) {
			$cart[] = array(
				'id'         => (int)$row['cart_id'],
				'product_id' => (int)$row['product_id'],
				'quantity'   => (int)$row['quantity'],
				'option'     => $this->decode($row['option'])
			);
		}

		return $cart;
	}

	public function addCart($chat_id, $product_id, $quantity, $option) {
		ksort($option);
		$json = json_encode($option);
		$hash = md5($json);

		$this->db->query("INSERT INTO " . DB_PREFIX . "tgshop_cart SET chat_id = '" . $this->int($chat_id) . "', product_id = '" . (int)$product_id . "', option_hash = '" . $hash . "', `option` = '" . $this->db->escape($json) . "', quantity = '" . (int)$quantity . "', date_added = NOW() ON DUPLICATE KEY UPDATE quantity = LEAST(quantity + VALUES(quantity), 9999)");
	}

	public function updateCart($chat_id, $cart_id, $quantity) {
		if ($quantity > 0) {
			$this->db->query("UPDATE " . DB_PREFIX . "tgshop_cart SET quantity = '" . min(9999, (int)$quantity) . "' WHERE cart_id = '" . (int)$cart_id . "' AND chat_id = '" . $this->int($chat_id) . "'");
		} else {
			$this->db->query("DELETE FROM " . DB_PREFIX . "tgshop_cart WHERE cart_id = '" . (int)$cart_id . "' AND chat_id = '" . $this->int($chat_id) . "'");
		}
	}

	public function clearCart($chat_id) {
		$this->db->query("DELETE FROM " . DB_PREFIX . "tgshop_cart WHERE chat_id = '" . $this->int($chat_id) . "'");
	}

	/* ---------- замовлення ---------- */

	public function addOrder($order_id, $chat_id) {
		$this->db->query("INSERT IGNORE INTO " . DB_PREFIX . "tgshop_order SET order_id = '" . (int)$order_id . "', chat_id = '" . $this->int($chat_id) . "', status_id = '0', date_added = NOW()");
	}

	public function getOrder($order_id) {
		return $this->db->query("SELECT * FROM " . DB_PREFIX . "tgshop_order WHERE order_id = '" . (int)$order_id . "'")->row;
	}

	public function setOrderStatus($order_id, $status_id) {
		$this->db->query("UPDATE " . DB_PREFIX . "tgshop_order SET status_id = '" . (int)$status_id . "' WHERE order_id = '" . (int)$order_id . "'");
	}

	public function recentOrders($chat_id) {
		return (int)$this->db->query("SELECT COUNT(*) AS total FROM " . DB_PREFIX . "tgshop_order WHERE chat_id = '" . $this->int($chat_id) . "' AND date_added > DATE_SUB(NOW(), INTERVAL 1 HOUR)")->row['total'];
	}

	public function getOrders($chat_id, $customer_id, $start, $limit) {
		$where = $this->orderWhere($chat_id, $customer_id);

		return array(
			'total' => (int)$this->db->query("SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "order` o WHERE " . $where)->row['total'],
			'rows'  => $this->db->query("SELECT o.order_id, o.order_status_id, o.total, o.currency_code, o.currency_value, o.date_added, o.payment_code FROM `" . DB_PREFIX . "order` o WHERE " . $where . " ORDER BY o.order_id DESC LIMIT " . (int)$start . "," . (int)$limit)->rows
		);
	}

	public function ownsOrder($order_id, $chat_id, $customer_id) {
		return $this->db->query("SELECT o.order_id FROM `" . DB_PREFIX . "order` o WHERE o.order_id = '" . (int)$order_id . "' AND " . $this->orderWhere($chat_id, $customer_id))->num_rows > 0;
	}

	private function orderWhere($chat_id, $customer_id) {
		$own = "o.order_id IN (SELECT t.order_id FROM " . DB_PREFIX . "tgshop_order t WHERE t.chat_id = '" . $this->int($chat_id) . "')";

		return $customer_id ? "(" . $own . " OR (o.customer_id = '" . (int)$customer_id . "' AND o.order_status_id > 0))" : $own;
	}

	/* ---------- фото: повторне надсилання за file_id ---------- */

	public function getFile($key) {
		$query = $this->db->query("SELECT file_id FROM " . DB_PREFIX . "tgshop_file WHERE hash = '" . md5($key) . "'");

		return $query->num_rows ? $query->row['file_id'] : '';
	}

	public function setFile($key, $file_id) {
		$this->db->query("REPLACE INTO " . DB_PREFIX . "tgshop_file SET hash = '" . md5($key) . "', file_id = '" . $this->db->escape($file_id) . "', date_added = NOW()");
	}

	public function deleteFile($key) {
		$this->db->query("DELETE FROM " . DB_PREFIX . "tgshop_file WHERE hash = '" . md5($key) . "'");
	}

	/* ---------- допоміжне ---------- */

	/** База магазину приймає лише трибайтові символи UTF-8, тож емодзі прибираємо */
	public function text($value, $length) {
		$value = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', (string)$value);
		$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$value);

		return utf8_substr(trim($value), 0, $length);
	}

	/** Ідентифікатори Telegram довші за 32 біти */
	private function int($value) {
		return preg_match('/^-?\d{1,19}$/', (string)$value) ? (string)$value : '0';
	}

	private function decode($json) {
		$data = json_decode($json, true);

		return is_array($data) ? $data : array();
	}
}
