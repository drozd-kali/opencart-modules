<?php
class ModelExtensionModuleTgshop extends Model {
	private $tables = array('user', 'cart', 'order', 'update', 'file');

	public function install() {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tgshop_user` (
			`chat_id` bigint(20) NOT NULL,
			`username` varchar(64) NOT NULL DEFAULT '',
			`name` varchar(128) NOT NULL DEFAULT '',
			`language` varchar(8) NOT NULL DEFAULT '',
			`currency` varchar(3) NOT NULL DEFAULT '',
			`customer_id` int(11) NOT NULL DEFAULT '0',
			`state` varchar(64) NOT NULL DEFAULT '',
			`data` mediumtext NOT NULL,
			`profile` text NOT NULL,
			`blocked` tinyint(1) NOT NULL DEFAULT '0',
			`date_added` datetime NOT NULL,
			`date_active` datetime NOT NULL,
			PRIMARY KEY (`chat_id`),
			KEY `date_active` (`date_active`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tgshop_cart` (
			`cart_id` int(11) NOT NULL AUTO_INCREMENT,
			`chat_id` bigint(20) NOT NULL,
			`product_id` int(11) NOT NULL,
			`option_hash` char(32) NOT NULL,
			`option` text NOT NULL,
			`quantity` int(11) NOT NULL,
			`date_added` datetime NOT NULL,
			PRIMARY KEY (`cart_id`),
			UNIQUE KEY `item` (`chat_id`,`product_id`,`option_hash`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tgshop_order` (
			`order_id` int(11) NOT NULL,
			`chat_id` bigint(20) NOT NULL,
			`status_id` int(11) NOT NULL DEFAULT '0',
			`date_added` datetime NOT NULL,
			PRIMARY KEY (`order_id`),
			KEY `chat_id` (`chat_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tgshop_update` (
			`update_id` bigint(20) NOT NULL,
			`date_added` datetime NOT NULL,
			PRIMARY KEY (`update_id`),
			KEY `date_added` (`date_added`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tgshop_file` (
			`hash` char(32) NOT NULL,
			`file_id` varchar(255) NOT NULL,
			`date_added` datetime NOT NULL,
			PRIMARY KEY (`hash`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci");
	}

	public function uninstall() {
		foreach ($this->tables as $table) {
			$this->db->query("DROP TABLE IF EXISTS `" . DB_PREFIX . "tgshop_" . $table . "`");
		}
	}

	public function installed() {
		return $this->db->query("SHOW TABLES LIKE '" . str_replace('_', '\\_', DB_PREFIX . 'tgshop_user') . "'")->num_rows > 0;
	}

	public function stats() {
		return array(
			'users'  => (int)$this->db->query("SELECT COUNT(*) AS total FROM " . DB_PREFIX . "tgshop_user")->row['total'],
			'active' => (int)$this->db->query("SELECT COUNT(*) AS total FROM " . DB_PREFIX . "tgshop_user WHERE date_active > DATE_SUB(NOW(), INTERVAL 7 DAY)")->row['total'],
			'orders' => (int)$this->db->query("SELECT COUNT(*) AS total FROM " . DB_PREFIX . "tgshop_order t INNER JOIN `" . DB_PREFIX . "order` o ON (o.order_id = t.order_id) WHERE o.order_status_id > 0")->row['total'],
			'unpaid' => (int)$this->db->query("SELECT COUNT(*) AS total FROM " . DB_PREFIX . "tgshop_order t INNER JOIN `" . DB_PREFIX . "order` o ON (o.order_id = t.order_id) WHERE o.order_status_id = 0")->row['total']
		);
	}

	public function users($limit) {
		return $this->db->query("SELECT u.chat_id, u.username, u.name, u.blocked, u.date_active, (SELECT COUNT(*) FROM " . DB_PREFIX . "tgshop_order t WHERE t.chat_id = u.chat_id) AS orders FROM " . DB_PREFIX . "tgshop_user u ORDER BY u.date_active DESC LIMIT " . (int)$limit)->rows;
	}

	public function block($chat_id, $blocked) {
		if (preg_match('/^\d{1,19}$/', $chat_id)) {
			$this->db->query("UPDATE " . DB_PREFIX . "tgshop_user SET blocked = '" . (int)$blocked . "' WHERE chat_id = '" . $chat_id . "'");
		}
	}
}
