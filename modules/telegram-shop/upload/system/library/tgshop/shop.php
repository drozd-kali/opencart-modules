<?php
namespace Tgshop;

/**
 * Міст між ботом і магазином. Ціни, підсумки, доставка, оплата й замовлення беруться
 * зі штатних моделей OpenCart, тож діють усі встановлені модулі та їхні події.
 */
class Shop {
	private $registry;
	private $columns = array();
	private $tables = array();

	public function __construct($registry) {
		$this->registry = $registry;
	}

	public function __get($key) {
		return $this->registry->get($key);
	}

	/* ---------- контекст покупця ---------- */

	public function languages() {
		$this->load->model('localisation/language');

		$result = array();

		foreach ($this->model_localisation_language->getLanguages() as $language) {
			if (!isset($language['status']) || $language['status']) {
				$result[$language['code']] = $language;
			}
		}

		return $result;
	}

	public function currencies() {
		$this->load->model('localisation/currency');

		$result = array();

		foreach ($this->model_localisation_currency->getCurrencies() as $currency) {
			if ($currency['status']) {
				$result[$currency['code']] = $currency;
			}
		}

		return $result;
	}

	public function setContext($language_code, $currency_code, $customer_group_id) {
		$languages = $this->languages();

		if (isset($languages[$language_code])) {
			$language = new \Language($language_code);
			$language->load($language_code);

			$this->registry->set('language', $language);
			$this->config->set('config_language_id', $languages[$language_code]['language_id']);
			$this->config->set('config_language', $language_code);
			$this->session->data['language'] = $language_code;
		}

		$this->session->data['currency'] = $currency_code;

		if ($customer_group_id) {
			$this->config->set('config_customer_group_id', (int)$customer_group_id);
		}
	}

	public function findCustomerByPhone($phone) {
		$digits = substr(preg_replace('/\D/', '', $phone), -9);

		if (strlen($digits) < 9) {
			return 0;
		}

		$clean = "telephone";

		foreach (array(' ', '-', '(', ')', '+') as $char) {
			$clean = "REPLACE(" . $clean . ", '" . $char . "', '')";
		}

		$query = $this->db->query("SELECT customer_id FROM " . DB_PREFIX . "customer WHERE status = '1' AND " . $clean . " LIKE '%" . $this->db->escape($digits) . "' LIMIT 2");

		// Збіг має бути єдиним, інакше незрозуміло, чий це обліковий запис
		return $query->num_rows == 1 ? (int)$query->row['customer_id'] : 0;
	}

	public function customer($customer_id) {
		if (!$customer_id) {
			return array();
		}

		return $this->db->query("SELECT customer_id, customer_group_id, firstname, lastname, email, telephone FROM " . DB_PREFIX . "customer WHERE customer_id = '" . (int)$customer_id . "' AND status = '1'")->row;
	}

	/* ---------- каталог і пошук ---------- */

	public function categories($parent_id) {
		$this->load->model('catalog/category');

		return $this->model_catalog_category->getCategories((int)$parent_id);
	}

	public function category($category_id) {
		$this->load->model('catalog/category');

		return $this->model_catalog_category->getCategory((int)$category_id);
	}

	/**
	 * Пошук за назвою (усіма мовами), моделлю, артикулом, штрихкодом.
	 * Умови поступово послаблюються, доки щось не знайдеться.
	 */
	public function search($text, $sort, $in_stock, $start, $limit) {
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		$words = array_slice(array_values(array_filter(preg_split('/[\s,;]+/u', $text), 'strlen')), 0, 8);

		if (!$words) {
			return array('total' => 0, 'ids' => array());
		}

		$attempts = array(array($words, 'AND'));

		$stems = array();

		foreach ($words as $word) {
			$length = utf8_strlen($word);
			$stems[] = ($length > 5 && preg_match('/^\p{L}+$/u', $word)) ? utf8_substr($word, 0, $length - 2) : $word;
		}

		if ($stems != $words) {
			$attempts[] = array($stems, 'AND');
		}

		$switched = array_map(array($this, 'switchLayout'), $words);

		if ($switched != $words) {
			$attempts[] = array($switched, 'AND');
		}

		if (count($words) > 1) {
			$attempts[] = array($stems, 'OR');
		}

		foreach ($attempts as $attempt) {
			$result = $this->findProducts($this->searchSql($attempt[0], $attempt[1]), $this->relevanceSql($attempt[0], implode(' ', $attempt[0])), $sort, $in_stock, $start, $limit);

			if ($result['total']) {
				return $result;
			}
		}

		return array('total' => 0, 'ids' => array());
	}

	public function categoryProducts($category_id, $sort, $in_stock, $start, $limit) {
		$where = "p.product_id IN (SELECT p2c.product_id FROM " . DB_PREFIX . "product_to_category p2c LEFT JOIN " . DB_PREFIX . "category_path cp ON (cp.category_id = p2c.category_id) WHERE cp.path_id = '" . (int)$category_id . "')";

		return $this->findProducts($where, "0", $sort, $in_stock, $start, $limit);
	}

	private function searchSql($words, $glue) {
		$parts = array();

		foreach ($words as $word) {
			$like = "'%" . $this->like($word) . "%'";
			$fields = array('pd.name', 'pd.tag', 'p.model', 'p.sku', 'p.mpn', 'p.ean', 'p.upc');
			$or = array();

			foreach ($fields as $field) {
				$or[] = $field . " LIKE " . $like;
			}

			$parts[] = "(" . implode(" OR ", $or) . ")";
		}

		return "(" . implode(" " . $glue . " ", $parts) . ")";
	}

	private function relevanceSql($words, $phrase) {
		$phrase_sql = $this->db->escape(htmlspecialchars($phrase, ENT_COMPAT, 'UTF-8'));

		$sql = "(p.model = '" . $phrase_sql . "' OR p.sku = '" . $phrase_sql . "') * 100 + (pd.name LIKE '" . $this->like($phrase) . "%') * 20 + (pd.name LIKE '%" . $this->like($phrase) . "%') * 10";

		foreach ($words as $word) {
			$sql .= " + (pd.name LIKE '%" . $this->like($word) . "%')";
		}

		return $sql;
	}

	private function like($word) {
		// Назви в базі зберігаються з HTML-сутностями, як їх зберігає адмінка
		$word = htmlspecialchars($word, ENT_COMPAT, 'UTF-8');

		return str_replace(array('%', '_'), array('\\%', '\\_'), $this->db->escape($word));
	}

	private function findProducts($where, $relevance, $sort, $in_stock, $start, $limit) {
		$from = " FROM " . DB_PREFIX . "product p"
			. " INNER JOIN " . DB_PREFIX . "product_to_store p2s ON (p2s.product_id = p.product_id AND p2s.store_id = '" . (int)$this->config->get('config_store_id') . "')"
			. " INNER JOIN " . DB_PREFIX . "product_description pd ON (pd.product_id = p.product_id)";

		$price = "p.price";

		if ($this->hasColumn('product', 'currency_id')) {
			$from .= " LEFT JOIN " . DB_PREFIX . "currency cur ON (cur.currency_id = p.currency_id)";
			$price = "p.price / COALESCE(NULLIF(cur.value, 0), 1)";
		}

		$from .= " WHERE p.status = '1' AND p.date_available <= NOW() AND " . $where;

		if ($in_stock) {
			$from .= " AND p.quantity > 0";
		}

		$orders = array(
			'rel'   => "relevance DESC, in_stock DESC, sort_order ASC, title ASC",
			'cheap' => "price_sort ASC, title ASC",
			'dear'  => "price_sort DESC, title ASC",
			'new'   => "date_sort DESC, p.product_id DESC"
		);

		$order = isset($orders[$sort]) ? $orders[$sort] : $orders['rel'];

		$total = $this->db->query("SELECT COUNT(DISTINCT p.product_id) AS total" . $from)->row['total'];
		$ids = array();

		if ($total) {
			$query = $this->db->query("SELECT p.product_id, MAX(" . $relevance . ") AS relevance, MAX(p.quantity > 0) AS in_stock, MAX(p.sort_order) AS sort_order, MIN(pd.name) AS title, MAX(" . $price . ") AS price_sort, MAX(p.date_added) AS date_sort" . $from . " GROUP BY p.product_id ORDER BY " . $order . ", p.product_id ASC LIMIT " . (int)$start . "," . (int)$limit);

			foreach ($query->rows as $row) {
				$ids[] = (int)$row['product_id'];
			}
		}

		return array('total' => (int)$total, 'ids' => $ids);
	}

	/** Запит, набраний у чужій розкладці: «ауккщдш» -> «ferroli», «gjljd;edfx» -> «подовжувач» */
	private function switchLayout($word) {
		static $to_latin = null, $to_cyrillic = null;

		if ($to_latin === null) {
			$latin = preg_split('//u', "qwertyuiop[]asdfghjkl;'zxcvbnm,.", -1, PREG_SPLIT_NO_EMPTY);
			$cyrillic = preg_split('//u', "йцукенгшщзхїфівапролджєячсмитьбю", -1, PREG_SPLIT_NO_EMPTY);
			$to_latin = array_combine($cyrillic, $latin);
			$to_latin['ы'] = 's';
			$to_latin['э'] = "'";
			$to_latin['ъ'] = ']';
			$to_cyrillic = array_combine($latin, $cyrillic);
		}

		$word = utf8_strtolower($word);

		if (preg_match('/^[a-z\[\];\',.]+$/', $word)) {
			return strtr($word, $to_cyrillic);
		}

		if (preg_match('/^\p{Cyrillic}+$/u', $word)) {
			return strtr($word, $to_latin);
		}

		return $word;
	}

	public function product($product_id) {
		$this->load->model('catalog/product');

		$product = $this->model_catalog_product->getProduct((int)$product_id);

		return $product ? $product : array();
	}

	public function priceVisible($customer_id) {
		return !$this->config->get('config_customer_price') || $customer_id;
	}

	/** Повертає [ціна текстом, стара ціна текстом або '', числова ціна] */
	public function price($product) {
		$tax = $this->config->get('config_tax');
		$price = $this->tax->calculate((float)$product['price'], $product['tax_class_id'], $tax);
		$old = '';

		if (!empty($product['special']) && (float)$product['special'] > 0) {
			$old = $this->money($price);
			$price = $this->tax->calculate((float)$product['special'], $product['tax_class_id'], $tax);
		}

		return array($this->money($price), $old, $price);
	}

	public function money($value, $currency = '', $rate = '') {
		$text = $this->currency->format($value, $currency ? $currency : $this->session->data['currency'], $rate);

		return trim(html_entity_decode(strip_tags((string)$text), ENT_QUOTES, 'UTF-8'));
	}

	public function canBuy($product) {
		return (float)$product['price'] > 0 && ($product['quantity'] > 0 || $this->config->get('config_stock_checkout'));
	}

	public function options($product_id) {
		$this->load->model('catalog/product');

		$result = array();

		foreach ($this->model_catalog_product->getProductOptions((int)$product_id) as $option) {
			$values = array();

			foreach ((array)$option['product_option_value'] as $value) {
				if (!$value['subtract'] || $value['quantity'] > 0) {
					$values[$value['product_option_value_id']] = $value;
				}
			}

			$option['values'] = $values;
			$result[$option['product_option_id']] = $option;
		}

		return $result;
	}

	public function attributes($product_id) {
		$this->load->model('catalog/product');

		return $this->model_catalog_product->getProductAttributes((int)$product_id);
	}

	/** Шляхи до фото товару всередині image/. Перше — головне. */
	public function images($product) {
		$images = array();

		if (!empty($product['image'])) {
			$images[] = $this->watermarkPath($product['product_id'], $product['image'], false);
		}

		$this->load->model('catalog/product');

		foreach ($this->model_catalog_product->getProductImages($product['product_id']) as $image) {
			if ($image['image']) {
				$images[] = $this->watermarkPath($product['product_id'], $image['image'], true);
			}
		}

		return $images;
	}

	/** Модуль WaterMark розпізнає фото товару за шляхом-посиланням, тож просимо його створити такий шлях */
	private function watermarkPath($product_id, $image, $additional) {
		if (!$this->config->get('module_iwatermark_status') || !is_file(DIR_APPLICATION . 'model/extension/module/iwatermark.php') || preg_match('~/\d+-\d+/\d+/(main|additional)/~', $image)) {
			return $image;
		}

		try {
			$this->load->model('extension/module/iwatermark');

			$linked = $this->model_extension_module_iwatermark->imageSymlinkLinkImage($product_id, $image, $additional, false);

			if ($linked && is_file(DIR_IMAGE . $linked)) {
				return $linked;
			}
		} catch (\Throwable $e) {
			// Без водяного знака, але з фото
		}

		return $image;
	}

	/** Адреса зменшеного фото: обробка йде штатною моделлю, тож діє й водяний знак */
	public function imageUrl($image, $size) {
		if (!$image || !is_file(DIR_IMAGE . $image)) {
			return '';
		}

		$this->load->model('tool/image');

		return (string)$this->model_tool_image->resize($image, $size, $size);
	}

	/** Локальний JPEG для надсилання в Telegram; [шлях, чи тимчасовий] */
	public function imageFile($image, $size) {
		$url = $this->imageUrl($image, $size);

		if ($url === '') {
			return array('', false);
		}

		$position = strpos($url, 'image/');
		$path = $position === false ? '' : DIR_IMAGE . rawurldecode(substr($url, $position + 6));

		if ($path === '' || !is_file($path)) {
			$path = DIR_IMAGE . $image;
		}

		$info = @getimagesize($path);

		if (!$info || filesize($path) > 9 * 1024 * 1024) {
			return array('', false);
		}

		if ($info[2] == IMAGETYPE_JPEG) {
			return array($path, false);
		}

		// PNG із прозорістю та WebP переводимо в JPEG на білому тлі
		$source = @imagecreatefromstring(file_get_contents($path));

		if (!$source) {
			return array('', false);
		}

		$canvas = imagecreatetruecolor(imagesx($source), imagesy($source));
		imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
		imagecopy($canvas, $source, 0, 0, 0, 0, imagesx($source), imagesy($source));

		$temp = tempnam(sys_get_temp_dir(), 'tgs');
		imagejpeg($canvas, $temp, 88);
		imagedestroy($source);
		imagedestroy($canvas);

		return array($temp, true);
	}

	/* ---------- кошик ---------- */

	/**
	 * Переносить кошик бота в штатний кошик на час запиту. Повертає рядки бота з цінами магазину.
	 * Сесія випадкова й одноразова, тож кошики відвідувачів сайту не зачіпаються.
	 */
	public function fillCart($rows) {
		// Lightning показує роботам порожній кошик; цей запит прийшов від покупця
		$GLOBALS['light_bot'] = false;

		$this->cart->clear();

		foreach ($rows as $row) {
			$this->cart->add($row['product_id'], $row['quantity'], $this->clean($row['option']));
		}

		$ids = array();

		$query = $this->db->query("SELECT cart_id FROM " . DB_PREFIX . "cart WHERE session_id = '" . $this->db->escape($this->session->getId()) . "' ORDER BY cart_id ASC");

		foreach ($query->rows as $i => $row) {
			if (isset($rows[$i])) {
				$ids[$row['cart_id']] = $rows[$i]['id'];
			}
		}

		$items = array();

		foreach ($this->cart->getProducts() as $product) {
			if (isset($ids[$product['cart_id']])) {
				$product['row_id'] = $ids[$product['cart_id']];
				$product['price_tax'] = $this->tax->calculate($product['price'], $product['tax_class_id'], $this->config->get('config_tax'));
				$items[] = $product;
			}
		}

		return $items;
	}

	public function clearCart() {
		$this->cart->clear();
	}

	/** Перевірки, які сайт робить перед оформленням: [тип, товар, потрібна кількість] */
	public function cartProblems($items) {
		$problems = array();
		$quantities = array();

		foreach ($items as $item) {
			$quantities[$item['product_id']] = (isset($quantities[$item['product_id']]) ? $quantities[$item['product_id']] : 0) + $item['quantity'];
		}

		foreach ($items as $item) {
			if (!$item['stock'] && !$this->config->get('config_stock_checkout')) {
				$problems[] = array('stock', $item['name'], 0);
			}

			if ($item['minimum'] > $quantities[$item['product_id']]) {
				$problems[] = array('minimum', $item['name'], $item['minimum']);
			}
		}

		return $problems;
	}

	public function totals() {
		$this->load->model('setting/extension');

		$totals = array();
		$taxes = $this->cart->getTaxes();
		$total = 0;

		$total_data = array('totals' => &$totals, 'taxes' => &$taxes, 'total' => &$total);

		$results = $this->model_setting_extension->getExtensions('total');
		$sort_order = array();

		foreach ($results as $key => $value) {
			$sort_order[$key] = (int)$this->config->get('total_' . $value['code'] . '_sort_order');
		}

		array_multisort($sort_order, SORT_ASC, $results);

		foreach ($results as $result) {
			if ($this->config->get('total_' . $result['code'] . '_status')) {
				$this->load->model('extension/total/' . $result['code']);
				$this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
			}
		}

		$sort_order = array();

		foreach ($totals as $key => $value) {
			$sort_order[$key] = (int)$value['sort_order'];
		}

		array_multisort($sort_order, SORT_ASC, $totals);

		return array('totals' => $totals, 'total' => $total);
	}

	public function couponEnabled() {
		return (bool)$this->config->get('total_coupon_status');
	}

	public function couponValid($code) {
		$this->load->model('extension/total/coupon');

		return (bool)$this->model_extension_total_coupon->getCoupon($code);
	}

	/* ---------- доставка ---------- */

	public function address($checkout) {
		$this->load->model('localisation/country');
		$this->load->model('localisation/zone');

		$country_id = (int)$this->config->get('config_country_id');
		$zone_id = !empty($checkout['zone_id']) ? (int)$checkout['zone_id'] : (int)$this->config->get('config_zone_id');
		$country = $this->model_localisation_country->getCountry($country_id);
		$zone = $this->model_localisation_zone->getZone($zone_id);

		return array(
			'firstname'      => isset($checkout['firstname']) ? $checkout['firstname'] : '',
			'lastname'       => isset($checkout['lastname']) ? $checkout['lastname'] : '',
			'company'        => '',
			'address_1'      => isset($checkout['address']) ? $checkout['address'] : '',
			'address_2'      => '',
			'postcode'       => '',
			'city'           => isset($checkout['city']) ? $checkout['city'] : '',
			'zone_id'        => $zone_id,
			'zone'           => $zone ? $zone['name'] : '',
			'zone_code'      => $zone ? $zone['code'] : '',
			'country_id'     => $country_id,
			'country'        => $country ? $country['name'] : '',
			'iso_code_2'     => $country ? $country['iso_code_2'] : '',
			'iso_code_3'     => $country ? $country['iso_code_3'] : '',
			'address_format' => $country ? $country['address_format'] : '',
			'custom_field'   => array()
		);
	}

	public function prepareSession($checkout) {
		$address = $this->address($checkout);

		$this->tax->unsetRates();
		$this->tax->setShippingAddress($address['country_id'], $address['zone_id']);
		$this->tax->setPaymentAddress($address['country_id'], $address['zone_id']);
		$this->tax->setStoreAddress($this->config->get('config_country_id'), $this->config->get('config_zone_id'));

		$this->session->data['shipping_address'] = $address;
		$this->session->data['payment_address'] = $address;

		foreach (array('shipping_method' => 'shipping', 'payment_method' => 'payment') as $key => $source) {
			if (!empty($checkout[$source])) {
				$this->session->data[$key] = $checkout[$source];
			} else {
				unset($this->session->data[$key]);
			}
		}

		if (!empty($checkout['coupon'])) {
			$this->session->data['coupon'] = $checkout['coupon'];
		} else {
			unset($this->session->data['coupon']);
		}

		return $address;
	}

	/** Способи доставки: code => [code, title, cost, tax_class_id, text] */
	/** $allowed — коди модулів доставки, вибрані в налаштуваннях; порожньо означає всі */
	public function shippingMethods($checkout, $allowed = array()) {
		$address = $this->prepareSession($checkout);

		$this->load->model('setting/extension');

		$groups = array();

		foreach ($this->model_setting_extension->getExtensions('shipping') as $result) {
			if (!$this->config->get('shipping_' . $result['code'] . '_status')) {
				continue;
			}

			if ($allowed && is_array($allowed) && !in_array($result['code'], $allowed)) {
				continue;
			}

			try {
				$this->load->model('extension/shipping/' . $result['code']);
				$quote = $this->{'model_extension_shipping_' . $result['code']}->getQuote($address);
			} catch (\Throwable $e) {
				$this->report('shipping ' . $result['code'], $e);
				continue;
			}

			if ($quote && !empty($quote['quote']) && empty($quote['error'])) {
				$groups[] = $quote;
			}
		}

		usort($groups, function($a, $b) {
			return (int)$a['sort_order'] - (int)$b['sort_order'];
		});

		$methods = array();

		foreach ($groups as $group) {
			foreach ($group['quote'] as $quote) {
				$methods[$quote['code']] = array(
					'code'         => $quote['code'],
					'title'        => $this->plain($quote['title']),
					'cost'         => (float)$quote['cost'],
					'tax_class_id' => isset($quote['tax_class_id']) ? $quote['tax_class_id'] : 0,
					'text'         => isset($quote['text']) ? $this->plain($quote['text']) : ''
				);
			}
		}

		return $methods;
	}

	/** Що треба запитати для способу доставки: '', 'department', 'poshtomat' або 'address' */
	public function shippingNeeds($code) {
		$parts = explode('.', $code);

		if ($parts[0] == 'pickup') {
			return '';
		}

		if ($parts[0] == 'novaposhta' && isset($parts[1]) && in_array($parts[1], array('department', 'poshtomat')) && $this->hasCities()) {
			return $parts[1];
		}

		return 'address';
	}

	public function hasCities() {
		return $this->hasTable('novaposhta_cities') && $this->hasTable('novaposhta_departments')
			&& $this->db->query("SELECT 1 FROM " . DB_PREFIX . "novaposhta_cities LIMIT 1")->num_rows > 0;
	}

	private function descriptionField() {
		return strpos((string)$this->config->get('config_language'), 'ru') === 0 ? 'DescriptionRu' : 'Description';
	}

	public function cities($text, $limit) {
		$field = $this->descriptionField();
		$text = $this->db->escape(str_replace(array('%', '_'), '', $text));

		$query = $this->db->query("SELECT Ref, `" . $field . "` AS name, `Description` AS name_uk, `Area" . $field . "` AS area, `AreaDescription` AS area_uk FROM " . DB_PREFIX . "novaposhta_cities WHERE `Description` LIKE '" . $text . "%' OR `DescriptionRu` LIKE '" . $text . "%' ORDER BY (`Description` = '" . $text . "' OR `DescriptionRu` = '" . $text . "') DESC, CHAR_LENGTH(`Description`) ASC, `Description` ASC LIMIT " . (int)$limit);

		return $query->rows;
	}

	public function popularCities() {
		$names = array('Київ', 'Харків', 'Дніпро', 'Одеса', 'Львів', 'Запоріжжя');
		$field = $this->descriptionField();

		$query = $this->db->query("SELECT Ref, `" . $field . "` AS name, `Description` AS name_uk, `Area" . $field . "` AS area, `AreaDescription` AS area_uk FROM " . DB_PREFIX . "novaposhta_cities WHERE `Description` IN ('" . implode("','", $names) . "')");

		$found = array();

		foreach ($query->rows as $row) {
			$found[$row['name_uk']] = $row;
		}

		$result = array();

		foreach ($names as $name) {
			if (isset($found[$name])) {
				$result[] = $found[$name];
			}
		}

		return $result;
	}

	public function city($ref) {
		$field = $this->descriptionField();

		return $this->db->query("SELECT Ref, `" . $field . "` AS name, `Description` AS name_uk, `Area" . $field . "` AS area, `AreaDescription` AS area_uk FROM " . DB_PREFIX . "novaposhta_cities WHERE Ref = '" . $this->db->escape($ref) . "' LIMIT 1")->row;
	}

	/** Відділення або поштомати міста з тими самими фільтрами, що в налаштуваннях модуля Нової Пошти */
	public function departments($city_ref, $kind, $text, $start, $limit) {
		$field = $this->descriptionField();
		$settings = (array)$this->config->get('shipping_novaposhta');
		$method = isset($settings['shipping_methods'][$kind]) ? $settings['shipping_methods'][$kind] : array();

		$where = " WHERE `CityRef` = '" . $this->db->escape($city_ref) . "'";

		if ($kind == 'poshtomat') {
			$where .= " AND `CategoryOfWarehouse` = 'Postomat'";
		} else {
			if (!empty($settings['shipping_methods']['poshtomat']['status'])) {
				$where .= " AND `CategoryOfWarehouse` <> 'Postomat'";
			}

			foreach (array('department_types' => 'TypeOfWarehouse', 'department_statuses' => 'WarehouseStatus') as $key => $column) {
				if (!empty($method[$key]) && is_array($method[$key])) {
					$where .= " AND `" . $column . "` IN ('" . implode("','", array_map(array($this->db, 'escape'), $method[$key])) . "')";
				}
			}
		}

		$limits = isset($this->session->data['shippingdata']) ? $this->session->data['shippingdata'] : array();

		if (!empty($method['filter_weight']) && isset($limits['cart_weight'])) {
			$weight = (float)$limits['cart_weight'];
			$where .= " AND (`TotalMaxWeightAllowed` >= '" . $weight . "' OR (`TotalMaxWeightAllowed` = 0 AND (`PlaceMaxWeightAllowed` >= '" . $weight . "' OR `PlaceMaxWeightAllowed` = 0)))";
		}

		if (!empty($method['filter_dimensions']) && isset($limits['length'])) {
			foreach (array('length', 'width', 'height') as $side) {
				$where .= " AND `ReceivingLimitationsOnDimensions_" . $side . "` >= '" . (float)$limits[$side] . "'";
			}
		}

		if ($text !== '') {
			if (ctype_digit($text)) {
				$exact = $where . " AND `Number` = '" . (int)$text . "'";

				if ($this->db->query("SELECT 1 FROM " . DB_PREFIX . "novaposhta_departments" . $exact . " LIMIT 1")->num_rows) {
					$where = $exact;
					$text = '';
				}
			}

			if ($text !== '') {
				$like = $this->db->escape(str_replace(array('%', '_'), '', $text));
				$where .= " AND (`Description` LIKE '%" . $like . "%' OR `DescriptionRu` LIKE '%" . $like . "%')";
			}
		}

		$total = $this->db->query("SELECT COUNT(*) AS total FROM " . DB_PREFIX . "novaposhta_departments" . $where)->row['total'];
		$rows = $this->db->query("SELECT Ref, `" . $field . "` AS name FROM " . DB_PREFIX . "novaposhta_departments" . $where . " ORDER BY `Number` + 0 ASC LIMIT " . (int)$start . "," . (int)$limit)->rows;

		return array('total' => (int)$total, 'rows' => $rows);
	}

	public function department($ref) {
		return $this->db->query("SELECT Ref, CityRef, `" . $this->descriptionField() . "` AS name FROM " . DB_PREFIX . "novaposhta_departments WHERE Ref = '" . $this->db->escape($ref) . "' LIMIT 1")->row;
	}

	/** Область магазину (oc_zone) за назвою області Нової Пошти */
	public function zoneByArea($area) {
		$this->load->model('localisation/zone');

		$needle = $this->zoneKey($area);

		if ($needle !== '') {
			foreach ($this->model_localisation_zone->getZonesByCountryId((int)$this->config->get('config_country_id')) as $zone) {
				if ($this->zoneKey($zone['name']) === $needle) {
					return (int)$zone['zone_id'];
				}
			}
		}

		return (int)$this->config->get('config_zone_id');
	}

	public function zones() {
		$this->load->model('localisation/zone');

		return $this->model_localisation_zone->getZonesByCountryId((int)$this->config->get('config_country_id'));
	}

	private function zoneKey($name) {
		// Латиниця, схожа на кирилицю, трапляється в довідниках
		$name = strtr(utf8_strtolower(html_entity_decode($name, ENT_QUOTES, 'UTF-8')), array('i' => 'і', 'a' => 'а', 'o' => 'о', 'e' => 'е', 'c' => 'с', 'p' => 'р', 'x' => 'х'));
		$name = preg_replace('/(область|обл\.?)/u', '', $name);

		return utf8_substr(preg_replace('/[^\p{L}]/u', '', $name), 0, 6);
	}

	/* ---------- оплата й замовлення ---------- */

	public function paymentMethods($checkout, $total) {
		$address = $this->prepareSession($checkout);

		$this->load->model('setting/extension');

		$methods = array();

		foreach ($this->model_setting_extension->getExtensions('payment') as $result) {
			if (!$this->config->get('payment_' . $result['code'] . '_status')) {
				continue;
			}

			try {
				$this->load->model('extension/payment/' . $result['code']);
				$method = $this->{'model_extension_payment_' . $result['code']}->getMethod($address, $total);
			} catch (\Throwable $e) {
				$this->report('payment ' . $result['code'], $e);
				continue;
			}

			if ($method) {
				$methods[] = array(
					'code'       => $method['code'],
					'title'      => $this->plain($method['title']),
					'sort_order' => (int)$method['sort_order']
				);
			}
		}

		usort($methods, function($a, $b) {
			return $a['sort_order'] - $b['sort_order'];
		});

		$result = array();

		foreach ($methods as $method) {
			$result[$method['code']] = $method;
		}

		return $result;
	}

	/** Оплата без переходу на платіжну сторінку: замовлення підтверджується одразу */
	public function isOffline($code) {
		return in_array($code, array('cod', 'bank_transfer', 'cheque', 'free_checkout'));
	}

	/**
	 * Текст покупця зберігається з HTML-сутностями, як дані з форм сайту (Request::clean):
	 * адмінка й листи виводять його без додаткового екранування.
	 */
	private function clean($value) {
		if (is_array($value)) {
			return array_map(array($this, 'clean'), $value);
		}

		return is_string($value) ? htmlspecialchars($value, ENT_COMPAT, 'UTF-8') : $value;
	}

	public function createOrder($user, $checkout) {
		$checkout = $this->clean($checkout);
		$address = $this->prepareSession($checkout);
		$summary = $this->totals();

		$data = array(
			'invoice_prefix' => $this->config->get('config_invoice_prefix'),
			'store_id'       => (int)$this->config->get('config_store_id'),
			'store_name'     => $this->config->get('config_name'),
			'store_url'      => $this->config->get('config_store_id') ? $this->config->get('config_url') : ($this->config->get('config_secure') ? HTTPS_SERVER : HTTP_SERVER),
			'customer_id'       => (int)$user['customer_id'],
			'customer_group_id' => (int)$this->config->get('config_customer_group_id'),
			'firstname'      => $checkout['firstname'],
			'lastname'       => $checkout['lastname'],
			'email'          => $checkout['email'],
			'telephone'      => $checkout['phone'],
			'custom_field'   => array(),
			'comment'        => $checkout['comment'],
			'total'          => $summary['total'],
			'totals'         => $summary['totals'],
			'affiliate_id'   => 0,
			'commission'     => 0,
			'marketing_id'   => 0,
			'tracking'       => '',
			'language_id'    => (int)$this->config->get('config_language_id'),
			'currency_id'    => $this->currency->getId($this->session->data['currency']),
			'currency_code'  => $this->session->data['currency'],
			'currency_value' => $this->currency->getValue($this->session->data['currency']),
			'ip'             => isset($this->request->server['REMOTE_ADDR']) ? $this->request->server['REMOTE_ADDR'] : '',
			'forwarded_ip'   => '',
			'user_agent'     => 'Telegram Shop Bot',
			'accept_language' => '',
			'products'       => array(),
			'vouchers'       => array()
		);

		foreach (array('payment', 'shipping') as $type) {
			foreach (array('firstname', 'lastname', 'company', 'address_1', 'address_2', 'city', 'postcode', 'country', 'country_id', 'zone', 'zone_id', 'address_format', 'custom_field') as $key) {
				$data[$type . '_' . $key] = $address[$key];
			}

			$data[$type . '_method'] = isset($checkout[$type]['title']) ? $checkout[$type]['title'] : '';
			$data[$type . '_code'] = isset($checkout[$type]['code']) ? $checkout[$type]['code'] : '';
		}

		foreach ($this->cart->getProducts() as $product) {
			$options = array();

			foreach ($product['option'] as $option) {
				$options[] = array(
					'product_option_id'       => $option['product_option_id'],
					'product_option_value_id' => $option['product_option_value_id'],
					'option_id'               => $option['option_id'],
					'option_value_id'         => $option['option_value_id'],
					'name'                    => $option['name'],
					'value'                   => $option['value'],
					'type'                    => $option['type']
				);
			}

			$data['products'][] = array(
				'product_id' => $product['product_id'],
				'name'       => $product['name'],
				'model'      => $product['model'],
				'option'     => $options,
				'download'   => $product['download'],
				'quantity'   => $product['quantity'],
				'subtract'   => $product['subtract'],
				'price'      => $product['price'],
				'total'      => $product['total'],
				'tax'        => $this->tax->getTax($product['price'], $product['tax_class_id']),
				'reward'     => $product['reward']
			);
		}

		if (!$data['products']) {
			return 0;
		}

		$this->load->model('checkout/order');

		return (int)$this->model_checkout_order->addOrder($data);
	}

	/**
	 * Підтверджує замовлення тим самим контролером оплати, що й сайт (склад, листи, події модулів).
	 * Збій сторонньої події не повинен губити замовлення, тому є два запасні шляхи.
	 */
	public function confirmOrder($order_id, $code) {
		$this->session->data['order_id'] = $order_id;

		try {
			$this->load->controller('extension/payment/' . $code . '/confirm');
		} catch (\Throwable $e) {
			$this->report('confirm ' . $code, $e);
		}

		if ($this->orderStatus($order_id)) {
			return true;
		}

		$status_id = (int)$this->config->get('payment_' . $code . '_order_status_id');

		if (!$status_id) {
			$status_id = (int)$this->config->get('config_order_status_id');
		}

		try {
			$this->load->model('checkout/order');
			$this->model_checkout_order->addOrderHistory($order_id, $status_id);
		} catch (\Throwable $e) {
			$this->report('history', $e);
		}

		if (!$this->orderStatus($order_id) && class_exists('ModelCheckoutOrder', false)) {
			// Напряму, без подій: лист чи інший модуль зламався, але замовлення має з'явитися в адмінці
			try {
				$model = new \ModelCheckoutOrder($this->registry);
				$model->addOrderHistory($order_id, $status_id);
			} catch (\Throwable $e) {
				$this->report('history direct', $e);
			}
		}

		return (bool)$this->orderStatus($order_id);
	}

	public function orderStatus($order_id) {
		$query = $this->db->query("SELECT order_status_id FROM `" . DB_PREFIX . "order` WHERE order_id = '" . (int)$order_id . "'");

		return $query->num_rows ? (int)$query->row['order_status_id'] : 0;
	}

	public function order($order_id) {
		$this->load->model('checkout/order');

		$order = $this->model_checkout_order->getOrder((int)$order_id);

		return $order ? $order : array();
	}

	public function orderProducts($order_id) {
		$products = $this->db->query("SELECT * FROM " . DB_PREFIX . "order_product WHERE order_id = '" . (int)$order_id . "' ORDER BY order_product_id ASC")->rows;

		foreach ($products as $i => $product) {
			$products[$i]['option'] = $this->db->query("SELECT * FROM " . DB_PREFIX . "order_option WHERE order_id = '" . (int)$order_id . "' AND order_product_id = '" . (int)$product['order_product_id'] . "'")->rows;
		}

		return $products;
	}

	public function orderTotals($order_id) {
		return $this->db->query("SELECT * FROM " . DB_PREFIX . "order_total WHERE order_id = '" . (int)$order_id . "' ORDER BY sort_order ASC")->rows;
	}

	public function statusName($status_id, $language_id = 0) {
		$query = $this->db->query("SELECT name FROM " . DB_PREFIX . "order_status WHERE order_status_id = '" . (int)$status_id . "' AND language_id = '" . (int)($language_id ? $language_id : $this->config->get('config_language_id')) . "'");

		return $query->num_rows ? $query->row['name'] : '';
	}

	/* ---------- допоміжне ---------- */

	public function plain($html) {
		$text = html_entity_decode((string)$html, ENT_QUOTES, 'UTF-8');
		$text = preg_replace('~<(br|/p|/div|/li|/h\d|/tr)[^>]*>~i', "\n", $text);
		$text = str_replace('<li>', '• ', $text);
		$text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
		$text = str_replace("\xC2\xA0", ' ', $text);
		$text = preg_replace("/[ \t]+/", ' ', str_replace("\r", '', $text));

		return trim(preg_replace("/\n\s*\n+/", "\n", $text));
	}

	public function report($where, $e) {
		$log = new \Log('tgshop.log');
		$log->write($where . ': ' . $e->getMessage() . ' in ' . str_replace(DIR_SYSTEM, '', $e->getFile()) . ':' . $e->getLine());
	}

	private function hasTable($name) {
		if (!isset($this->tables[$name])) {
			$this->tables[$name] = $this->db->query("SHOW TABLES LIKE '" . str_replace('_', '\\_', DB_PREFIX . $name) . "'")->num_rows > 0;
		}

		return $this->tables[$name];
	}

	private function hasColumn($table, $column) {
		$key = $table . '.' . $column;

		if (!isset($this->columns[$key])) {
			$this->columns[$key] = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . $table . "` LIKE '" . $this->db->escape($column) . "'")->num_rows > 0;
		}

		return $this->columns[$key];
	}
}
