<?php
namespace Tgshop;

/** Розмова з покупцем: меню, пошук, каталог, картка товару, кошик, оформлення, замовлення. */
class Bot {
	const PHOTO_SIZE = 800;

	private static $placing = false;

	private $registry;
	private $api;
	private $shop;
	private $store;
	private $config;
	private $texts = array();
	private $texts_code = '';

	private $user = array();
	private $chat_id = 0;
	private $message_id = 0;
	private $message_is_text = false;
	private $callback_id = '';
	private $toast = '';

	public function __construct($registry) {
		$this->registry = $registry;
		$this->config = $registry->get('config');
		$this->api = new Api($this->config->get('module_tgshop_token'), new \Log('tgshop.log'));
		$this->shop = new Shop($registry);

		$registry->get('load')->model('extension/module/tgshop');
		$this->store = $registry->get('model_extension_module_tgshop');
	}

	/* ================= вхід ================= */

	public function handle($update) {
		if (isset($update['inline_query'])) {
			$this->inline($update['inline_query']);
			return;
		}

		if (isset($update['callback_query'])) {
			$query = $update['callback_query'];

			if (empty($query['message']['chat']['id']) || $query['message']['chat']['type'] != 'private') {
				return;
			}

			$this->callback_id = $query['id'];
			$this->message_id = (int)$query['message']['message_id'];
			$this->message_is_text = isset($query['message']['text']);

			$this->session($query['message']['chat']['id'], $query['from'], function() use ($query) {
				$this->onCallback(isset($query['data']) ? (string)$query['data'] : '');
			});

			return;
		}

		if (isset($update['message']['chat']['id'])) {
			$message = $update['message'];

			if ($this->managerReply($message) || $message['chat']['type'] != 'private' || empty($message['from'])) {
				return;
			}

			$this->session($message['chat']['id'], $message['from'], function() use ($message) {
				$this->onMessage($message);
			});
		}
	}

	/** Один покупець — один запит за раз: подвійне натискання не створить двох замовлень */
	private function session($chat_id, $from, $action) {
		$this->chat_id = $chat_id;

		if (!$this->store->lock($chat_id)) {
			$this->answer();
			return;
		}

		try {
			$user = $this->store->getUser($chat_id);

			if (!$user) {
				$user = $this->store->addUser($chat_id, $from, $this->guessLanguage(isset($from['language_code']) ? $from['language_code'] : ''), $this->defaultCurrency());
			}

			if ($user && !$user['blocked']) {
				$this->user = $user;
				$this->applyUser();

				if (!$this->flood()) {
					$action();
				}

				$this->store->saveUser($this->user);
			}
		} catch (\Throwable $e) {
			$this->shop->report('bot', $e);
			$this->send($this->t('error'), $this->menu());
		}

		$this->answer();
		$this->shop->clearCart();
		$this->store->unlock($chat_id);
	}

	private function applyUser() {
		$languages = $this->shop->languages();

		if (!isset($languages[$this->user['language']])) {
			$this->user['language'] = $this->config->get('config_language');
		}

		$currencies = $this->shop->currencies();

		if (!isset($currencies[$this->user['currency']])) {
			$this->user['currency'] = $this->defaultCurrency();
		}

		$group_id = 0;

		if ($this->user['customer_id']) {
			$customer = $this->config->get('module_tgshop_link') ? $this->shop->customer($this->user['customer_id']) : array();

			if ($customer) {
				$group_id = $customer['customer_group_id'];
			} else {
				$this->user['customer_id'] = 0;
			}
		}

		$this->shop->setContext($this->user['language'], $this->user['currency'], $group_id);
		$this->useLanguage($this->user['language']);
	}

	private function guessLanguage($code) {
		$code = strtolower(substr($code, 0, 2));

		foreach ($this->shop->languages() as $language) {
			if ($code !== '' && strtolower(substr($language['code'], 0, 2)) == $code) {
				return $language['code'];
			}
		}

		return $this->config->get('config_language');
	}

	private function defaultCurrency() {
		$currency = (string)$this->config->get('module_tgshop_currency');
		$currencies = $this->shop->currencies();

		return isset($currencies[$currency]) ? $currency : $this->config->get('config_currency');
	}

	private function flood() {
		$now = time();
		$window = isset($this->user['data']['rate']) ? $this->user['data']['rate'] : array(0, 0);

		if ($now - $window[0] >= 10) {
			$window = array($now, 0);
		}

		$window[1]++;
		$this->user['data']['rate'] = $window;

		return $window[1] > 40;
	}

	/* ================= повідомлення ================= */

	private function onMessage($message) {
		$text = isset($message['text']) ? trim($message['text']) : '';
		$state = explode(':', $this->user['state']);

		if (isset($message['contact'])) {
			$this->onContact($message);
			return;
		}

		if ($text !== '' && $this->menuCommand($text)) {
			return;
		}

		if ($state[0] == 'support') {
			$this->supportSend($message);
			return;
		}

		if ($text === '') {
			$this->send($this->t('only_text'), $this->menu());
			return;
		}

		switch ($state[0]) {
			case 'name':
				$this->inputName($text);
				break;
			case 'phone':
				$this->inputPhone($text);
				break;
			case 'email':
				$this->inputEmail($text);
				break;
			case 'city':
				$this->inputCity($text);
				break;
			case 'branch':
				$this->user['data']['branch_q'] = utf8_substr($text, 0, 60);
				$this->askBranch(0);
				break;
			case 'address':
				$this->inputAddress($text);
				break;
			case 'comment':
				$this->user['data']['co']['comment'] = $this->store->text($text, 500);
				$this->nextStep();
				break;
			case 'coupon':
				$this->inputCoupon($text);
				break;
			case 'option':
				$this->inputOption($state, $text);
				break;
			default:
				$this->search($text);
		}
	}

	/** Команди та кнопки головного меню працюють з будь-якого місця розмови */
	private function menuCommand($text) {
		$command = '';
		$argument = '';

		if ($text[0] == '/') {
			$parts = preg_split('/\s+/', $text, 2);
			$command = strtolower(preg_replace('/@.*$/', '', substr($parts[0], 1)));
			$argument = isset($parts[1]) ? trim($parts[1]) : '';

			// Так приходить товар, вибраний у живому пошуку
			if (preg_match('/^p(\d{1,10})$/', $command, $match)) {
				$this->user['state'] = '';
				$this->product((int)$match[1], 0);

				return true;
			}
		} else {
			foreach (array('search', 'catalog', 'cart', 'orders', 'support', 'settings', 'cancel') as $key) {
				if ($this->isMenuText($key, $text)) {
					$command = $key;
				}
			}
		}

		$known = array('start', 'menu', 'search', 'catalog', 'cart', 'orders', 'support', 'help', 'settings', 'lang', 'cancel');

		if (!in_array($command, $known)) {
			return false;
		}

		$this->user['state'] = '';

		switch ($command) {
			case 'start':
				$this->start($argument);
				break;
			case 'search':
				$argument !== '' ? $this->search($argument) : $this->askSearch();
				break;
			case 'catalog':
				$this->catalog(0, 0);
				break;
			case 'cart':
				$this->cart(0);
				break;
			case 'orders':
				$this->orders(0);
				break;
			case 'support':
				$this->support(0);
				break;
			case 'settings':
			case 'lang':
				$this->settings();
				break;
			case 'help':
				$this->send($this->t('help'), $this->menu());
				break;
			default:
				$this->send($this->t('menu_title'), $this->menu());
		}

		return true;
	}

	private function isMenuText($key, $text) {
		foreach ($this->shop->languages() as $code => $language) {
			$texts = $this->loadTexts($code);

			if (isset($texts['menu_' . $key]) && $texts['menu_' . $key] === $text) {
				return true;
			}
		}

		return false;
	}

	private function onCallback($data) {
		$p = explode(':', $data);
		$arg = function($i) use ($p) {
			return isset($p[$i]) ? (int)$p[$i] : 0;
		};

		// Незавершене введення скасовується, щойно покупець натиснув іншу кнопку
		if ($p[0] != 'noop') {
			$this->user['state'] = '';
		}

		switch ($p[0]) {
			case 'menu':
				$this->send($this->t('menu_title'), $this->menu());
				break;
			case 'cat':
				$this->catalog($arg(1), $arg(2));
				break;
			case 'cp':
				$this->categoryProducts($arg(1), $arg(2));
				break;
			case 's':
				$this->searchPage($arg(1));
				break;
			case 'sort':
				$this->changeSort(isset($p[1]) ? $p[1] : '');
				break;
			case 'p':
				$this->product($arg(1), $this->clampQuantity($arg(2)));
				break;
			case 'q':
				$this->productRefresh($arg(1), $this->clampQuantity($arg(2)));
				break;
			case 'desc':
				$this->description($arg(1));
				break;
			case 'photos':
				$this->photos($arg(1));
				break;
			case 'del':
				$this->deleteMessage();
				break;
			case 'opt':
				$this->optionValues($arg(1), $arg(2), $this->clampQuantity($arg(3)));
				break;
			case 'ov':
				$this->optionPick($arg(1), $arg(2), $arg(3), $this->clampQuantity($arg(4)));
				break;
			case 'add':
				$this->addToCart($arg(1), $this->clampQuantity($arg(2)));
				break;
			case 'cart':
				$this->cart($arg(1));
				break;
			case 'cq':
				$this->cartQuantity($arg(1), $arg(2), $arg(3));
				break;
			case 'cclr':
				$this->cartClear($arg(1));
				break;
			case 'coupon':
				$this->coupon(isset($p[1]) ? $p[1] : '');
				break;
			case 'k':
				$this->checkout($p);
				break;
			case 'orders':
				$this->orders($arg(1));
				break;
			case 'order':
				$this->order($arg(1));
				break;
			case 'repeat':
				$this->repeat($arg(1));
				break;
			case 'ask':
				$this->support($arg(1));
				break;
			case 'lang':
				$this->changeLanguage(isset($p[1]) ? $p[1] : '');
				break;
			case 'cur':
				$this->changeCurrency(isset($p[1]) ? $p[1] : '');
				break;
		}
	}

	private function clampQuantity($quantity) {
		return max(0, min(9999, $quantity));
	}

	/* ================= меню ================= */

	private function start($argument) {
		$welcome = $this->config->get('module_tgshop_welcome');
		$language_id = (int)$this->config->get('config_language_id');
		$text = is_array($welcome) && !empty($welcome[$language_id]) ? $this->h($this->decode($welcome[$language_id])) : $this->t('welcome', $this->h($this->decode($this->config->get('config_name'))));

		if (preg_match('/^p(\d{1,10})$/', $argument, $match)) {
			$this->send($text, $this->menu());
			$this->product((int)$match[1], 0);
		} elseif (preg_match('/^c(\d{1,10})$/', $argument, $match)) {
			$this->send($text, $this->menu());
			$this->catalog((int)$match[1], 0);
		} else {
			$this->send($text, $this->menu());
			$this->send($this->t('start_hint'), array('inline_keyboard' => array(
				array(array('text' => $this->t('menu_catalog'), 'callback_data' => 'cat:0:0')),
				array(array('text' => $this->t('search_live'), 'switch_inline_query_current_chat' => ''))
			)));
		}
	}

	private function menu() {
		return array(
			'keyboard' => array(
				array(array('text' => $this->t('menu_search')), array('text' => $this->t('menu_catalog'))),
				array(array('text' => $this->t('menu_cart')), array('text' => $this->t('menu_orders'))),
				array(array('text' => $this->t('menu_support')), array('text' => $this->t('menu_settings')))
			),
			'resize_keyboard' => true,
			'is_persistent'   => true,
			'input_field_placeholder' => $this->t('placeholder')
		);
	}

	private function settings() {
		$rows = array();
		$languages = $this->shop->languages();
		$currencies = $this->shop->currencies();

		if (count($languages) > 1) {
			$row = array();

			foreach ($languages as $code => $language) {
				$row[] = array('text' => ($code == $this->user['language'] ? '✅ ' : '') . $language['name'], 'callback_data' => 'lang:' . $code);
			}

			$rows = array_chunk($row, 2);
		}

		if (count($currencies) > 1) {
			$row = array();

			foreach ($currencies as $code => $currency) {
				$row[] = array('text' => ($code == $this->user['currency'] ? '✅ ' : '') . $code, 'callback_data' => 'cur:' . $code);
			}

			$rows = array_merge($rows, array_chunk($row, 4));
		}

		$this->show($this->t('settings_title'), $rows);
	}

	private function changeLanguage($code) {
		if (array_key_exists($code, $this->shop->languages())) {
			$this->user['language'] = $code;
			unset($this->user['data']['co']['shipping'], $this->user['data']['co']['payment']);
			$this->applyUser();
			$this->settings();
			$this->send($this->t('language_changed'), $this->menu());
		}
	}

	private function changeCurrency($code) {
		if (array_key_exists($code, $this->shop->currencies())) {
			$this->user['currency'] = $code;
			$this->applyUser();
			$this->settings();
			$this->toast = $this->t('currency_changed', $code);
		}
	}

	/* ================= пошук і каталог ================= */

	private function askSearch() {
		$this->send($this->t('search_ask'), array('inline_keyboard' => array(array(array('text' => $this->t('search_live'), 'switch_inline_query_current_chat' => '')))));
	}

	private function search($text) {
		$this->user['data']['list'] = array('q' => utf8_substr($text, 0, 100), 'sort' => 'rel', 'stock' => 0);
		$this->searchPage(0);
	}

	private function pageSize() {
		$size = (int)$this->config->get('module_tgshop_limit');

		return $size >= 4 && $size <= 10 ? $size : 8;
	}

	private function searchPage($page) {
		$list = $this->listState();

		if (!isset($list['q'])) {
			$this->askSearch();
			return;
		}

		$size = $this->pageSize();
		$result = $this->shop->search($list['q'], $list['sort'], $list['stock'], $page * $size, $size);

		if (!$result['total']) {
			$rows = $list['stock'] ? array(array(array('text' => $this->t('show_all_stock'), 'callback_data' => 'sort:stock'))) : array(
				array(array('text' => $this->t('menu_catalog'), 'callback_data' => 'cat:0:0')),
				array(array('text' => $this->t('ask_manager'), 'callback_data' => 'ask:0'))
			);

			$this->show($this->t('search_empty', $this->h($list['q'])), $rows);
			return;
		}

		$this->user['data']['list']['page'] = $page;
		$this->productList($this->t('search_found', $this->h($list['q']), $result['total']), $result, $page, 's:', array());
	}

	private function listState() {
		$list = isset($this->user['data']['list']) ? $this->user['data']['list'] : array();

		return $list + array('sort' => 'rel', 'stock' => 0);
	}

	private function catalog($category_id, $page) {
		$category = $category_id ? $this->shop->category($category_id) : array();

		if ($category_id && !$category) {
			$this->show($this->t('category_gone'), array(array(array('text' => $this->t('menu_catalog'), 'callback_data' => 'cat:0:0'))));
			return;
		}

		$children = array_values($this->shop->categories($category_id));

		if ($category_id && !$children) {
			$this->categoryProducts($category_id, 0);
			return;
		}

		$size = 12;
		$pages = max(1, (int)ceil(count($children) / $size));
		$page = max(0, min($page, $pages - 1));
		$rows = array();
		$row = array();

		foreach (array_slice($children, $page * $size, $size) as $child) {
			$name = $this->decode($child['name']);
			$button = array('text' => $this->cut($name, 60), 'callback_data' => 'cat:' . $child['category_id'] . ':0');

			// Короткі назви по дві в рядок, довгі окремо, щоб текст не обрізався
			if (utf8_strlen($name) > 18) {
				if ($row) {
					$rows[] = $row;
					$row = array();
				}

				$rows[] = array($button);
			} else {
				$row[] = $button;

				if (count($row) == 2) {
					$rows[] = $row;
					$row = array();
				}
			}
		}

		if ($row) {
			$rows[] = $row;
		}

		$rows = array_merge($rows, $this->pager($page, $pages, 'cat:' . $category_id . ':'));

		if ($category_id) {
			$rows[] = array(array('text' => $this->t('all_products'), 'callback_data' => 'cp:' . $category_id . ':0'));
			$rows[] = array(array('text' => $this->t('back'), 'callback_data' => 'cat:' . (int)$category['parent_id'] . ':0'));
		}

		$this->show($category ? '📂 <b>' . $this->h($this->decode($category['name'])) . '</b>' : $this->t('catalog_title'), $rows);
	}

	private function categoryProducts($category_id, $page) {
		$category = $this->shop->category($category_id);

		if (!$category) {
			$this->catalog($category_id, 0);
			return;
		}

		$list = $this->listState();

		if (!isset($list['cat']) || $list['cat'] != $category_id) {
			$list = array('cat' => $category_id, 'sort' => 'rel', 'stock' => 0);
		}

		$list['page'] = $page;
		$this->user['data']['list'] = $list;

		$size = $this->pageSize();
		$result = $this->shop->categoryProducts($category_id, $list['sort'], $list['stock'], $page * $size, $size);
		$back = array(array(array('text' => $this->t('back'), 'callback_data' => 'cat:' . (int)$category['parent_id'] . ':0')));

		if (!$result['total']) {
			if ($list['stock']) {
				array_unshift($back, array(array('text' => $this->t('show_all_stock'), 'callback_data' => 'sort:stock')));
			}

			$this->show($this->t('category_empty', $this->h($this->decode($category['name']))), $back);
			return;
		}

		$this->productList($this->t('category_found', $this->h($this->decode($category['name'])), $result['total']), $result, $page, 'cp:' . $category_id . ':', $back);
	}

	private function changeSort($what) {
		$list = $this->listState();

		if ($what == 'stock') {
			$list['stock'] = $list['stock'] ? 0 : 1;
		} elseif (in_array($what, array('rel', 'cheap', 'dear', 'new'))) {
			$list['sort'] = $what;
		}

		$this->user['data']['list'] = $list;

		if (isset($list['cat'])) {
			$this->categoryProducts($list['cat'], 0);
		} else {
			$this->searchPage(0);
		}
	}

	private function productList($title, $result, $page, $prefix, $footer) {
		$size = $this->pageSize();
		$list = $this->listState();
		$lines = array($title, '');
		$buttons = array();
		$number = $page * $size;

		foreach ($result['ids'] as $product_id) {
			$number++;
			$product = $this->shop->product($product_id);

			if (!$product) {
				continue;
			}

			$lines[] = '<b>' . $number . '.</b> ' . $this->h($this->cut($this->decode($product['name']), 120));
			$lines[] = '     ' . $this->priceLine($product) . ' · ' . $this->stockLine($product);
			$buttons[] = array('text' => (string)$number, 'callback_data' => 'p:' . $product_id . ':0');
		}

		$lines[] = '';
		$lines[] = $this->t('pick_number');

		$rows = array_chunk($buttons, 4);
		$rows = array_merge($rows, $this->pager($page, (int)ceil($result['total'] / $size), $prefix));

		$sorts = array('rel', 'cheap', 'dear', 'new');
		$next = $sorts[(array_search($list['sort'], $sorts) + 1) % count($sorts)];

		$rows[] = array(
			array('text' => '🔃 ' . $this->t('sort_' . $list['sort']), 'callback_data' => 'sort:' . $next),
			array('text' => ($list['stock'] ? '✅ ' : '▫️ ') . $this->t('only_stock'), 'callback_data' => 'sort:stock')
		);

		$this->show(implode("\n", $lines), array_merge($rows, $footer));
	}

	private function pager($page, $pages, $prefix) {
		if ($pages < 2) {
			return array();
		}

		return array(array(
			$page > 0 ? array('text' => '⬅️', 'callback_data' => $prefix . ($page - 1)) : array('text' => '·', 'callback_data' => 'noop'),
			array('text' => ($page + 1) . ' / ' . $pages, 'callback_data' => 'noop'),
			$page < $pages - 1 ? array('text' => '➡️', 'callback_data' => $prefix . ($page + 1)) : array('text' => '·', 'callback_data' => 'noop')
		));
	}

	private function priceLine($product) {
		if (!$this->shop->priceVisible($this->user['customer_id'])) {
			return $this->t('price_login');
		}

		if ((float)$product['price'] <= 0) {
			return $this->t('price_request');
		}

		list($price, $old) = $this->shop->price($product);

		return '<b>' . $this->h($price) . '</b>' . ($old !== '' ? ' <s>' . $this->h($old) . '</s>' : '');
	}

	private function stockLine($product) {
		if ($product['quantity'] > 0) {
			return $this->t('in_stock');
		}

		return '⏳ ' . $this->h($this->decode($product['stock_status'] ? $product['stock_status'] : $this->t('no_stock')));
	}

	/** Живий пошук: покупець пише «@бот запит» і одразу бачить товари */
	private function inline($query) {
		if (!$this->config->get('module_tgshop_inline')) {
			$this->api->call('answerInlineQuery', array('inline_query_id' => $query['id'], 'results' => array(), 'cache_time' => 300));
			return;
		}

		$user = $this->store->getUser($query['from']['id']);

		if (!$user) {
			$user = array('language' => $this->guessLanguage(isset($query['from']['language_code']) ? $query['from']['language_code'] : ''), 'currency' => $this->defaultCurrency(), 'customer_id' => 0, 'blocked' => 0, 'data' => array());
		}

		if ($user['blocked']) {
			return;
		}

		// Чужі ціни в кеш Telegram не потраплять: відповідь особиста
		$this->user = $user;
		$this->applyUser();

		$private = isset($query['chat_type']) && $query['chat_type'] == 'sender';
		$offset = max(0, (int)$query['offset']);
		$size = 15;
		$text = trim($query['query']);
		$found = utf8_strlen($text) >= 2 ? $this->shop->search(utf8_substr($text, 0, 100), 'rel', 0, $offset, $size) : array('total' => 0, 'ids' => array());
		$results = array();

		foreach ($found['ids'] as $product_id) {
			$product = $this->shop->product($product_id);

			if (!$product) {
				continue;
			}

			$name = $this->decode($product['name']);
			$price = html_entity_decode(strip_tags($this->priceLine($product)), ENT_QUOTES, 'UTF-8');
			$stock = html_entity_decode(strip_tags($this->stockLine($product)), ENT_QUOTES, 'UTF-8');

			$item = array(
				'type'        => 'article',
				'id'          => 'p' . $product_id,
				'title'       => $this->cut($name, 100),
				'description' => $price . ' · ' . $stock,
				'input_message_content' => array(
					'message_text' => $private ? '/p' . $product_id : '<b>' . $this->h($name) . "</b>\n" . $this->priceLine($product) . ' · ' . $this->stockLine($product),
					'parse_mode'   => 'HTML'
				)
			);

			if (!$private && $this->config->get('module_tgshop_username')) {
				$item['reply_markup'] = array('inline_keyboard' => array(array(array('text' => $this->t('open_in_bot'), 'url' => 'https://t.me/' . $this->config->get('module_tgshop_username') . '?start=p' . $product_id))));
			}

			$thumb = $this->shop->imageUrl($product['image'], 200);

			if (strpos($thumb, 'https://') === 0) {
				$item['thumbnail_url'] = $thumb;
			}

			$results[] = $item;
		}

		$this->api->call('answerInlineQuery', array(
			'inline_query_id' => $query['id'],
			'results'         => $results,
			'cache_time'      => 60,
			'is_personal'     => true,
			'next_offset'     => $offset + $size < $found['total'] ? (string)($offset + $size) : ''
		));
	}

	/* ================= картка товару ================= */

	private function startQuantity($product, $quantity) {
		return max(1, (int)$product['minimum'], $quantity);
	}

	private function product($product_id, $quantity) {
		$product = $this->shop->product($product_id);

		if (!$product) {
			$this->send($this->t('product_gone'), $this->menu());
			return;
		}

		if (!$quantity) {
			unset($this->user['data']['opts']);
			$this->user['data']['opts'] = array($product_id => $this->defaultOptions($product_id));
		}

		$quantity = $this->startQuantity($product, $quantity);
		$images = $this->shop->images($product);
		$caption = $this->productText($product, $quantity);
		$markup = array('inline_keyboard' => $this->productButtons($product, $quantity, count($images)));

		if (!$images || !$this->sendPhoto($images[0], $caption, $markup)) {
			$this->send($caption, $markup);
		}
	}

	private function productRefresh($product_id, $quantity) {
		$product = $this->shop->product($product_id);

		if (!$product) {
			$this->toast = $this->t('product_gone_short');
			return;
		}

		if ($quantity < max(1, (int)$product['minimum'])) {
			$this->toast = $this->t('minimum_short', max(1, (int)$product['minimum']));
		}

		$quantity = $this->startQuantity($product, $quantity);

		$this->editCard($this->productText($product, $quantity), $this->productButtons($product, $quantity, count($this->shop->images($product))));
	}

	private function editCard($text, $rows) {
		$params = array('chat_id' => $this->chat_id, 'message_id' => $this->message_id, 'parse_mode' => 'HTML', 'reply_markup' => array('inline_keyboard' => $rows));

		if ($this->message_is_text) {
			$this->api->call('editMessageText', $params + array('text' => $text, 'disable_web_page_preview' => true));
		} else {
			$this->api->call('editMessageCaption', $params + array('caption' => $text));
		}
	}

	private function productText($product, $quantity) {
		$lines = array('<b>' . $this->h($this->cut($this->decode($product['name']), 250)) . '</b>', '');
		$lines[] = '💰 ' . $this->priceLine($product);
		$lines[] = '📦 ' . $this->stockLine($product);

		if ($product['model'] !== '') {
			$lines[] = $this->t('model') . ': <code>' . $this->h($this->decode($product['model'])) . '</code>';
		}

		if ($product['manufacturer']) {
			$lines[] = $this->t('manufacturer') . ': ' . $this->h($this->decode($product['manufacturer']));
		}

		if ($product['minimum'] > 1) {
			$lines[] = $this->t('minimum', (int)$product['minimum']);
		}

		$options = $this->shop->options($product['product_id']);

		if ($options) {
			$lines[] = '';
			$chosen = $this->chosen($product['product_id']);

			foreach ($options as $id => $option) {
				$value = $this->optionText($option, isset($chosen[$id]) ? $chosen[$id] : null);
				$lines[] = ($option['required'] && $value === '' ? '❗️ ' : '▫️ ') . $this->h($this->decode($option['name'])) . ': <b>' . ($value === '' ? $this->t('not_chosen') : $this->h($value)) . '</b>';
			}
		}

		return implode("\n", $lines);
	}

	private function productButtons($product, $quantity, $images) {
		$id = $product['product_id'];
		$rows = array();
		$chosen = $this->chosen($id);

		foreach ($this->shop->options($id) as $option_id => $option) {
			$value = $this->optionText($option, isset($chosen[$option_id]) ? $chosen[$option_id] : null);
			$rows[] = array(array('text' => $this->cut('⚙️ ' . $this->decode($option['name']) . ($value !== '' ? ': ' . $value : ''), 60), 'callback_data' => 'opt:' . $id . ':' . $option_id . ':' . $quantity));
		}

		if ($this->shop->canBuy($product) && $this->shop->priceVisible($this->user['customer_id'])) {
			$rows[] = array(
				array('text' => '➖', 'callback_data' => 'q:' . $id . ':' . ($quantity - 1)),
				array('text' => $this->t('pieces', $quantity), 'callback_data' => 'noop'),
				array('text' => '➕', 'callback_data' => 'q:' . $id . ':' . ($quantity + 1)),
				array('text' => '+10', 'callback_data' => 'q:' . $id . ':' . ($quantity + 10))
			);
			$rows[] = array(array('text' => $this->t('add_to_cart'), 'callback_data' => 'add:' . $id . ':' . $quantity));
		}

		$row = array(array('text' => $this->t('description'), 'callback_data' => 'desc:' . $id));

		if ($images > 1) {
			$row[] = array('text' => $this->t('more_photos', $images), 'callback_data' => 'photos:' . $id);
		}

		$rows[] = $row;
		$rows[] = array(array('text' => $this->t('ask_product'), 'callback_data' => 'ask:' . $id), array('text' => $this->t('close'), 'callback_data' => 'del'));

		return $rows;
	}

	private function description($product_id) {
		$product = $this->shop->product($product_id);

		if (!$product) {
			$this->toast = $this->t('product_gone_short');
			return;
		}

		$lines = array('<b>' . $this->h($this->decode($product['name'])) . '</b>');

		foreach ($this->shop->attributes($product_id) as $group) {
			$lines[] = '';
			$lines[] = '<b>' . $this->h($this->decode($group['name'])) . '</b>';

			foreach ($group['attribute'] as $attribute) {
				$lines[] = '• ' . $this->h($this->decode($attribute['name'])) . ': ' . $this->h($this->cut($this->shop->plain($attribute['text']), 200));
			}
		}

		$head = $this->cutLines($lines, 2200);
		$text = $this->shop->plain($product['description']);
		$link = $this->registry->get('url')->link('product/product', 'product_id=' . $product_id);
		$body = $head . "\n\n" . ($text !== '' ? $this->h($this->cut($text, 1500)) : $this->t('no_description'));

		$rows = array(array(array('text' => $this->t('close'), 'callback_data' => 'del')));

		if (strpos($link, 'https://') === 0) {
			array_unshift($rows, array(array('text' => $this->t('open_site'), 'url' => str_replace('&amp;', '&', $link))));
		}

		$this->send($body, array('inline_keyboard' => $rows));
	}

	private function photos($product_id) {
		$product = $this->shop->product($product_id);

		if (!$product) {
			return;
		}

		$this->answer();

		foreach (array_slice($this->shop->images($product), 1, 5) as $image) {
			$this->sendPhoto($image, '', array());
		}
	}

	/* ---------- опції товару ---------- */

	private function chosen($product_id) {
		return isset($this->user['data']['opts'][$product_id]) ? $this->user['data']['opts'][$product_id] : array();
	}

	/** Якщо в обов'язковій опції лишився один варіант, вибираємо його за покупця */
	private function defaultOptions($product_id) {
		$chosen = array();

		foreach ($this->shop->options($product_id) as $id => $option) {
			if ($option['required'] && count($option['values']) == 1 && in_array($option['type'], array('select', 'radio'))) {
				$chosen[$id] = (int)key($option['values']);
			}
		}

		return $chosen;
	}

	private function optionText($option, $value) {
		if ($value === null || $value === '' || $value === array()) {
			return '';
		}

		if ($option['values']) {
			$names = array();

			foreach ((array)$value as $id) {
				if (isset($option['values'][$id])) {
					$names[] = $this->decode($option['values'][$id]['name']);
				}
			}

			return implode(', ', $names);
		}

		return is_string($value) ? $value : '';
	}

	private function optionValues($product_id, $option_id, $quantity) {
		$product = $this->shop->product($product_id);
		$options = $this->shop->options($product_id);

		if (!$product || !isset($options[$option_id])) {
			$this->toast = $this->t('product_gone_short');
			return;
		}

		$option = $options[$option_id];

		if ($option['type'] == 'file') {
			$this->toast = $this->t('option_file');
			return;
		}

		if (!in_array($option['type'], array('select', 'radio', 'checkbox'))) {
			$this->user['state'] = 'option:' . $product_id . ':' . $option_id . ':' . $quantity;
			$hint = $option['type'] == 'date' ? 'option_date' : ($option['type'] == 'time' ? 'option_time' : ($option['type'] == 'datetime' ? 'option_datetime' : 'option_text'));
			$this->send($this->t($hint, $this->h($this->decode($option['name']))));
			return;
		}

		$chosen = $this->chosen($product_id);
		$selected = isset($chosen[$option_id]) ? (array)$chosen[$option_id] : array();
		$rows = array();

		foreach (array_slice($option['values'], 0, 40, true) as $id => $value) {
			$text = (in_array($id, $selected) ? '✅ ' : '') . $this->decode($value['name']);

			if ((float)$value['price'] > 0 && $this->shop->priceVisible($this->user['customer_id'])) {
				// Валюта товару може відрізнятися від валюти магазину
				$price = $this->optionPrice($product, $value['price']);
				$text .= ' (' . $value['price_prefix'] . $price . ')';
			}

			$rows[] = array(array('text' => $this->cut($text, 60), 'callback_data' => 'ov:' . $product_id . ':' . $option_id . ':' . $id . ':' . $quantity));
		}

		$rows[] = array(array('text' => $this->t('back_to_product'), 'callback_data' => 'q:' . $product_id . ':' . $quantity));

		$this->editCard('<b>' . $this->h($this->decode($product['name'])) . "</b>\n\n" . $this->t($rows && $option['values'] ? 'option_choose' : 'option_none', $this->h($this->decode($option['name']))), $rows);
	}

	private function optionPrice($product, $price) {
		$currency = $this->registry->get('currency');

		if (isset($product['currency_id']) && is_callable(array($currency, 'getCodeOrDefault'))) {
			$price = $currency->convert($price, $currency->getCodeOrDefault($product['currency_id']), $this->config->get('config_currency'));
		}

		return $this->shop->money($this->registry->get('tax')->calculate($price, $product['tax_class_id'], $this->config->get('config_tax') ? 'P' : false));
	}

	private function optionPick($product_id, $option_id, $value_id, $quantity) {
		$options = $this->shop->options($product_id);

		if (!isset($options[$option_id]['values'][$value_id])) {
			$this->toast = $this->t('option_gone');
			$this->productRefresh($product_id, $quantity);
			return;
		}

		$chosen = $this->chosen($product_id);

		if ($options[$option_id]['type'] == 'checkbox') {
			$selected = isset($chosen[$option_id]) ? (array)$chosen[$option_id] : array();
			$selected = in_array($value_id, $selected) ? array_values(array_diff($selected, array($value_id))) : array_merge($selected, array($value_id));
			$chosen[$option_id] = $selected;

			if (!$selected) {
				unset($chosen[$option_id]);
			}

			$this->user['data']['opts'][$product_id] = $chosen;
			$this->optionValues($product_id, $option_id, $quantity);
			return;
		}

		$chosen[$option_id] = $value_id;
		$this->user['data']['opts'][$product_id] = $chosen;
		$this->productRefresh($product_id, $quantity);
	}

	private function inputOption($state, $text) {
		$product_id = isset($state[1]) ? (int)$state[1] : 0;
		$option_id = isset($state[2]) ? (int)$state[2] : 0;
		$options = $this->shop->options($product_id);

		if (!isset($options[$option_id])) {
			$this->user['state'] = '';
			$this->send($this->t('product_gone'), $this->menu());
			return;
		}

		$formats = array('date' => 'Y-m-d', 'time' => 'H:i', 'datetime' => 'Y-m-d H:i');
		$type = $options[$option_id]['type'];
		$value = $this->store->text($text, 255);

		if (isset($formats[$type])) {
			$inputs = array('date' => 'd.m.Y', 'time' => 'H:i', 'datetime' => 'd.m.Y H:i');
			$date = \DateTime::createFromFormat($inputs[$type], $text);

			if (!$date || $date->format($inputs[$type]) != $text) {
				$this->send($this->t('option_' . $type, $this->h($this->decode($options[$option_id]['name']))));
				return;
			}

			$value = $date->format($formats[$type]);
		}

		if ($value === '') {
			$this->send($this->t('only_text'));
			return;
		}

		$this->user['state'] = '';
		$this->user['data']['opts'][$product_id][$option_id] = $value;
		$this->product($product_id, max(1, isset($state[3]) ? (int)$state[3] : 1));
	}

	/* ================= кошик ================= */

	private function addToCart($product_id, $quantity) {
		$product = $this->shop->product($product_id);

		if (!$product) {
			$this->toast = $this->t('product_gone_short');
			return;
		}

		if (!$this->shop->canBuy($product) || !$this->shop->priceVisible($this->user['customer_id'])) {
			$this->toast = $this->t('cannot_buy');
			return;
		}

		$options = $this->shop->options($product_id);
		$chosen = array_intersect_key($this->chosen($product_id), $options);

		foreach ($options as $id => $option) {
			if (isset($chosen[$id]) && $option['values'] && $this->optionText($option, $chosen[$id]) === '') {
				unset($chosen[$id]);
			}

			if ($option['required'] && (!isset($chosen[$id]) || $chosen[$id] === array())) {
				if ($option['type'] == 'file') {
					$this->toast = $this->t('option_file');
				} else {
					$this->toast = $this->t('option_required', $this->decode($option['name']));
					$this->optionValues($product_id, $id, max(1, $quantity));
				}

				return;
			}
		}

		$quantity = $this->startQuantity($product, $quantity);

		$this->store->addCart($this->chat_id, $product_id, $quantity, $chosen);

		$count = array_sum(array_column($this->store->getCart($this->chat_id), 'quantity'));
		$this->toast = $this->t('added', $quantity);

		$rows = $this->productButtons($product, $quantity, count($this->shop->images($product)));
		$rows[] = array(array('text' => $this->t('go_cart', $count), 'callback_data' => 'cart:0'));

		$this->editCard($this->productText($product, $quantity) . "\n\n" . $this->t('added_line', $quantity), $rows);
	}

	private function fill() {
		$rows = $this->store->getCart($this->chat_id);
		$items = $this->shop->fillCart($rows);
		$alive = array_column($items, 'row_id');
		$lost = 0;

		foreach ($rows as $row) {
			if (!in_array($row['id'], $alive)) {
				$this->store->updateCart($this->chat_id, $row['id'], 0);
				$lost++;
			}
		}

		return array($items, $lost);
	}

	private function cart($page) {
		list($items, $lost) = $this->fill();

		if (!$items) {
			$this->show(($lost ? $this->t('cart_lost') . "\n\n" : '') . $this->t('cart_empty'), array(array(array('text' => $this->t('menu_catalog'), 'callback_data' => 'cat:0:0'))));
			return;
		}

		$checkout = $this->draft();
		unset($checkout['shipping'], $checkout['payment']);
		$this->shop->prepareSession($checkout);

		$size = 6;
		$pages = (int)ceil(count($items) / $size);
		$page = max(0, min($page, $pages - 1));
		$lines = array($this->t('cart_title'), '');
		$rows = array();
		$number = $page * $size;

		if ($lost) {
			$lines[] = $this->t('cart_lost');
			$lines[] = '';
		}

		foreach (array_slice($items, $page * $size, $size) as $item) {
			$number++;
			$lines[] = '<b>' . $number . '.</b> ' . $this->h($this->cut($this->decode($item['name']), 120)) . ($item['stock'] ? '' : ' ' . $this->t('stock_mark'));

			foreach ($item['option'] as $option) {
				$lines[] = '     <i>' . $this->h($this->decode($option['name']) . ': ' . $this->cut($this->decode($option['value']), 60)) . '</i>';
			}

			$lines[] = '     ' . $this->t('pieces', $item['quantity']) . ' × ' . $this->h($this->shop->money($item['price_tax'])) . ' = <b>' . $this->h($this->shop->money($item['price_tax'] * $item['quantity'])) . '</b>';

			$rows[] = array(
				array('text' => $number . '. ➖', 'callback_data' => 'cq:' . $item['row_id'] . ':' . ($item['quantity'] - 1) . ':' . $page),
				array('text' => $this->t('pieces', $item['quantity']), 'callback_data' => 'p:' . $item['product_id'] . ':0'),
				array('text' => '➕', 'callback_data' => 'cq:' . $item['row_id'] . ':' . ($item['quantity'] + 1) . ':' . $page),
				array('text' => '🗑', 'callback_data' => 'cq:' . $item['row_id'] . ':0:' . $page)
			);
		}

		$lines[] = '';
		$summary = $this->shop->totals();
		$lines = array_merge($lines, $this->totalLines($summary['totals']));

		foreach ($this->shop->cartProblems($items) as $problem) {
			$lines[] = $this->problemText($problem);
		}

		$rows = array_merge($rows, $this->pager($page, $pages, 'cart:'));
		$row = array(array('text' => $this->t('clear_cart'), 'callback_data' => 'cclr:0'));

		if ($this->shop->couponEnabled()) {
			$row[] = !empty($checkout['coupon']) ? array('text' => $this->t('coupon_remove', $checkout['coupon']), 'callback_data' => 'coupon:x') : array('text' => $this->t('coupon'), 'callback_data' => 'coupon');
		}

		$rows[] = $row;
		$rows[] = array(array('text' => $this->t('checkout'), 'callback_data' => 'k:start'));

		$this->show(implode("\n", $lines), $rows);
	}

	private function totalLines($totals) {
		$lines = array();

		foreach ($totals as $total) {
			$lines[] = ($total['code'] == 'total' ? '<b>' : '') . $this->h($this->shop->plain($total['title'])) . ': ' . $this->h($this->shop->money($total['value'])) . ($total['code'] == 'total' ? '</b>' : '');
		}

		return $lines;
	}

	private function problemText($problem) {
		return $problem[0] == 'stock' ? $this->t('problem_stock', $this->h($this->decode($problem[1]))) : $this->t('problem_minimum', $this->h($this->decode($problem[1])), $problem[2]);
	}

	private function cartQuantity($cart_id, $quantity, $page) {
		if ($quantity > 0) {
			foreach ($this->store->getCart($this->chat_id) as $row) {
				if ($row['id'] == $cart_id) {
					$product = $this->shop->product($row['product_id']);

					if ($product && $quantity < (int)$product['minimum']) {
						// Менше за мінімум: попередимо, але кошик не змінимо
						$this->toast = $this->t('minimum_short', (int)$product['minimum']);
						$quantity = (int)$product['minimum'];
					}
				}
			}
		}

		$this->store->updateCart($this->chat_id, $cart_id, $quantity);
		$this->cart($page);
	}

	private function cartClear($confirmed) {
		if (!$confirmed) {
			$this->show($this->t('clear_question'), array(array(
				array('text' => $this->t('yes_clear'), 'callback_data' => 'cclr:1'),
				array('text' => $this->t('no'), 'callback_data' => 'cart:0')
			)));

			return;
		}

		$this->store->clearCart($this->chat_id);
		unset($this->user['data']['co']['coupon']);
		$this->cart(0);
	}

	private function coupon($action) {
		if ($action == 'x') {
			unset($this->user['data']['co']['coupon']);
			$this->cart(0);
			return;
		}

		$this->user['state'] = 'coupon';
		$this->send($this->t('coupon_ask'), array('inline_keyboard' => array(array(array('text' => $this->t('back'), 'callback_data' => 'cart:0')))));
	}

	private function inputCoupon($text) {
		$this->fill();

		if ($this->shop->couponValid($text)) {
			$this->user['data']['co']['coupon'] = $text;
			$this->user['state'] = '';
			$this->send($this->t('coupon_ok'), $this->menu());
			$this->cart(0);
		} else {
			$this->send($this->t('coupon_bad'), array('inline_keyboard' => array(array(array('text' => $this->t('back'), 'callback_data' => 'cart:0')))));
		}
	}

	/* ================= оформлення ================= */

	private function draft() {
		return isset($this->user['data']['co']) ? $this->user['data']['co'] : array();
	}

	private function checkout($p) {
		$action = isset($p[1]) ? $p[1] : '';
		$value = isset($p[2]) ? $p[2] : '';

		switch ($action) {
			case 'start':
				$this->checkoutStart();
				break;
			case 'saved':
				$coupon = isset($this->user['data']['co']['coupon']) ? $this->user['data']['co']['coupon'] : '';
				$this->user['data']['co'] = $this->user['profile'];

				if ($coupon !== '') {
					$this->user['data']['co']['coupon'] = $coupon;
				}

				$this->nextStep();
				break;
			case 'new':
				$this->user['data']['co'] = array_intersect_key($this->draft(), array('coupon' => 1));
				$this->nextStep();
				break;
			case 'go':
				$this->nextStep();
				break;
			case 'ship':
				$this->pickShipping($value);
				break;
			case 'zone':
				$this->pickZone((int)$value);
				break;
			case 'city':
				$this->pickCity($value);
				break;
			case 'bp':
				$this->askBranch((int)$value);
				break;
			case 'br':
				$this->pickBranch($value);
				break;
			case 'pay':
				$this->pickPayment($value);
				break;
			case 'skip':
				if ($value == 'comment') {
					$this->user['data']['co']['comment'] = '';
				} elseif ($value == 'email') {
					$this->user['data']['co']['email'] = '';
				}

				$this->nextStep();
				break;
			case 'edit':
				$this->editStep($value);
				break;
			case 'ok':
				$this->place($value);
				break;
			case 'stop':
				$this->show($this->t('checkout_paused'), array(array(array('text' => $this->t('menu_cart'), 'callback_data' => 'cart:0'))));
				break;
		}
	}

	private function checkoutStart() {
		list($items, $lost) = $this->fill();

		if (!$items || $lost) {
			$this->cart(0);
			return;
		}

		$problems = $this->shop->cartProblems($items);

		if ($problems) {
			$lines = array($this->t('fix_cart'));

			foreach ($problems as $problem) {
				$lines[] = $this->problemText($problem);
			}

			$this->show(implode("\n", $lines), array(array(array('text' => $this->t('menu_cart'), 'callback_data' => 'cart:0'))));
			return;
		}

		$minimum = (float)$this->config->get('module_tgshop_min_total');

		if ($minimum > 0 && $this->registry->get('cart')->getSubTotal() < $minimum) {
			$this->show($this->t('min_total', $this->h($this->shop->money($minimum))), array(array(array('text' => $this->t('menu_cart'), 'callback_data' => 'cart:0'))));
			return;
		}

		$draft = $this->draft();

		if (empty($draft['firstname']) && !empty($this->user['profile']['firstname'])) {
			$profile = $this->user['profile'];
			$lines = array($this->t('use_saved'), '', '👤 ' . $this->h($profile['lastname'] . ' ' . $profile['firstname']), '📱 ' . $this->h($profile['phone']));

			if (!empty($profile['shipping']['title'])) {
				$lines[] = '🚚 ' . $this->h($profile['shipping']['title']);
			}

			if (!empty($profile['city'])) {
				$lines[] = '📍 ' . $this->h($profile['city'] . (!empty($profile['address']) ? ', ' . $profile['address'] : ''));
			}

			$this->show(implode("\n", $lines), array(
				array(array('text' => $this->t('yes_use'), 'callback_data' => 'k:saved')),
				array(array('text' => $this->t('enter_new'), 'callback_data' => 'k:new'))
			));

			return;
		}

		$this->nextStep();
	}

	/** Питає перше, чого ще бракує; коли є все — показує підсумок */
	private function nextStep() {
		$checkout = $this->draft();

		if (empty($checkout['firstname']) || empty($checkout['lastname'])) {
			$this->user['state'] = 'name';
			$this->ask($this->t('ask_name'));
			return;
		}

		if (empty($checkout['phone'])) {
			$this->user['state'] = 'phone';
			$this->send($this->t('ask_phone'), array(
				'keyboard' => array(
					array(array('text' => $this->t('share_phone'), 'request_contact' => true)),
					array(array('text' => $this->t('menu_cancel')))
				),
				'resize_keyboard'   => true,
				'one_time_keyboard' => true,
				'input_field_placeholder' => '+380XXXXXXXXX'
			));
			return;
		}

		$email = $this->config->get('module_tgshop_email');

		if ($email && !isset($checkout['email']) || $email == 'required' && empty($checkout['email'])) {
			$this->user['state'] = 'email';
			$this->ask($this->t('ask_email'), $email == 'required' ? array() : array(array(array('text' => $this->t('skip'), 'callback_data' => 'k:skip:email'))));
			return;
		}

		list($items) = $this->fill();

		if (!$items) {
			$this->cart(0);
			return;
		}

		if ($this->registry->get('cart')->hasShipping()) {
			if (empty($checkout['shipping'])) {
				$this->askShipping();
				return;
			}

			$needs = $this->shop->shippingNeeds($checkout['shipping']['code']);

			if ($needs) {
				if (empty($checkout['city'])) {
					$this->askCity();
					return;
				}

				if ($needs != 'address' && empty($checkout['city_ref'])) {
					$this->askCity();
					return;
				}

				if (empty($checkout['zone_id'])) {
					$this->askZone();
					return;
				}

				if (empty($checkout['address'])) {
					if ($needs == 'address') {
						$this->user['state'] = 'address';
						$this->ask($this->t('ask_address'));
					} else {
						$this->user['data']['branch_q'] = '';
						$this->askBranch(0);
					}

					return;
				}
			}
		}

		if (empty($checkout['payment'])) {
			$this->askPayment();
			return;
		}

		if (!isset($checkout['comment'])) {
			$this->user['state'] = 'comment';
			$this->ask($this->t('ask_comment'), array(array(array('text' => $this->t('no_comment'), 'callback_data' => 'k:skip:comment'))));
			return;
		}

		$this->confirm();
	}

	private function editStep($what) {
		$fields = array(
			'name'    => array('firstname', 'lastname'),
			'phone'   => array('phone'),
			'email'   => array('email'),
			'ship'    => array('shipping', 'address'),
			'city'    => array('city', 'city_ref', 'zone_id', 'address'),
			'pay'     => array('payment'),
			'comment' => array('comment')
		);

		if (isset($fields[$what])) {
			foreach ($fields[$what] as $field) {
				unset($this->user['data']['co'][$field]);
			}
		}

		$this->nextStep();
	}

	/** Питання оформлення з кнопкою паузи */
	private function ask($text, $rows = array()) {
		$rows[] = array(array('text' => $this->t('stop_checkout'), 'callback_data' => 'k:stop'));
		$this->show($text, $rows);
	}

	private function inputName($text) {
		$text = $this->store->text(preg_replace('/\s+/u', ' ', $text), 100);

		if (!preg_match('/^([\p{L}\'’ʼ`.-]+) ([\p{L}\'’ʼ`. -]+)$/u', $text, $match) || utf8_strlen($match[1]) > 32 || utf8_strlen($match[2]) > 32) {
			$this->send($this->t('bad_name'));
			return;
		}

		$this->user['data']['co']['lastname'] = $match[1];
		$this->user['data']['co']['firstname'] = $match[2];
		$this->user['state'] = '';
		$this->nextStep();
	}

	private function onContact($message) {
		$own = isset($message['contact']['user_id']) && $message['contact']['user_id'] == $message['from']['id'];
		$phone = $this->phone($message['contact']['phone_number']);

		if ($phone === '' || $this->user['state'] != 'phone') {
			$this->send($this->t($phone === '' ? 'bad_phone' : 'menu_title'), $this->menu());
			return;
		}

		// Прив'язуємо обліковий запис лише за номером, який підтвердив сам Telegram
		if ($own && $this->config->get('module_tgshop_link') && !$this->user['customer_id']) {
			$customer_id = $this->shop->findCustomerByPhone($phone);

			if ($customer_id) {
				$this->user['customer_id'] = $customer_id;
				$this->applyUser();
				$this->send($this->t('customer_linked'));
			}
		}

		$this->savePhone($phone);
	}

	private function inputPhone($text) {
		$phone = $this->phone($text);

		if ($phone === '') {
			$this->send($this->t('bad_phone'));
			return;
		}

		$this->savePhone($phone);
	}

	private function savePhone($phone) {
		$this->user['data']['co']['phone'] = $phone;
		$this->user['state'] = '';
		$this->send($this->t('phone_saved', $this->h($phone)), $this->menu());
		$this->nextStep();
	}

	private function phone($text) {
		if (preg_match('/[^\d\s()+.-]/', $text)) {
			return '';
		}

		$digits = preg_replace('/\D/', '', $text);

		if (preg_match('/^0\d{9}$/', $digits)) {
			return '+38' . $digits;
		}

		if (preg_match('/^80\d{9}$/', $digits)) {
			return '+3' . $digits;
		}

		if (preg_match('/^380\d+$/', $digits) && strlen($digits) != 12) {
			return '';
		}

		return preg_match('/^[1-9]\d{9,14}$/', $digits) ? '+' . $digits : '';
	}

	private function inputEmail($text) {
		if (utf8_strlen($text) > 96 || !filter_var($text, FILTER_VALIDATE_EMAIL)) {
			$this->send($this->t('bad_email'));
			return;
		}

		$this->user['data']['co']['email'] = $text;
		$this->user['state'] = '';
		$this->nextStep();
	}

	/* ---------- доставка ---------- */

	private function shippingMethods() {
		$methods = $this->shop->shippingMethods($this->draft(), $this->config->get('module_tgshop_shippings'));
		$session = $this->registry->get('session');

		// Вага й розміри кошика потрібні для вибору відділень у наступних запитах
		if (isset($session->data['shippingdata'])) {
			$this->user['data']['sd'] = $session->data['shippingdata'];
		}

		return $methods;
	}

	private function askShipping() {
		$this->answer();
		$methods = $this->shippingMethods();

		if (!$methods) {
			$this->ask($this->t('no_shipping'), array(array(array('text' => $this->t('ask_manager'), 'callback_data' => 'ask:0'))));
			return;
		}

		$rows = array();
		$map = array();

		foreach (array_values($methods) as $i => $method) {
			$map[$i] = $method['code'];
			$rows[] = array(array('text' => $this->cut($this->methodText($method), 60), 'callback_data' => 'k:ship:' . $i));
		}

		$this->user['data']['ship_map'] = $map;
		$this->ask($this->t('ask_shipping'), $rows);
	}

	private function methodText($method) {
		return $method['title'] . ($method['text'] !== '' && $method['cost'] > 0 ? ' — ' . $method['text'] : '');
	}

	private function pickShipping($index) {
		$map = isset($this->user['data']['ship_map']) ? $this->user['data']['ship_map'] : array();
		$this->answer();
		$this->fill();
		$methods = $this->shippingMethods();

		if (!isset($map[$index]) || !isset($methods[$map[$index]])) {
			unset($this->user['data']['co']['shipping']);
			$this->nextStep();
			return;
		}

		$this->user['data']['co']['shipping'] = $methods[$map[$index]];
		unset($this->user['data']['co']['address'], $this->user['data']['co']['payment']);
		$this->nextStep();
	}

	private function cityLabel($city) {
		return $city['name'] . ($city['area'] ? ' (' . $city['area'] . ')' : '');
	}

	private function askCity() {
		$this->user['state'] = 'city';
		$rows = array();

		if ($this->shop->hasCities()) {
			foreach ($this->shop->popularCities() as $city) {
				$rows[] = array('text' => $city['name'], 'callback_data' => 'k:city:' . $city['Ref']);
			}
		}

		$this->ask($this->t('ask_city'), array_chunk($rows, 3));
	}

	private function inputCity($text) {
		$text = $this->store->text($text, 60);

		if (utf8_strlen($text) < 2) {
			$this->send($this->t('ask_city'));
			return;
		}

		if (!$this->shop->hasCities()) {
			$this->user['data']['co']['city'] = $text;
			$this->user['state'] = '';
			$this->nextStep();
			return;
		}

		$cities = $this->shop->cities($text, 10);

		if (!$cities) {
			$this->send($this->t('city_not_found', $this->h($text)));
			return;
		}

		if (count($cities) == 1) {
			$this->saveCity($cities[0]);
			return;
		}

		$rows = array();

		foreach ($cities as $city) {
			$rows[] = array(array('text' => $this->cut($this->cityLabel($city), 60), 'callback_data' => 'k:city:' . $city['Ref']));
		}

		$this->ask($this->t('choose_city'), $rows);
	}

	private function pickCity($ref) {
		$city = $this->shop->hasCities() ? $this->shop->city($ref) : array();

		if ($city) {
			$this->saveCity($city);
		} else {
			$this->askCity();
		}
	}

	private function saveCity($city) {
		$this->user['data']['co']['city'] = $city['name'];
		$this->user['data']['co']['city_ref'] = $city['Ref'];
		$this->user['data']['co']['zone_id'] = $this->shop->zoneByArea($city['area_uk']);
		unset($this->user['data']['co']['address']);
		$this->user['state'] = '';
		$this->nextStep();
	}

	private function askZone() {
		$rows = array();

		foreach ($this->shop->zones() as $zone) {
			$rows[] = array('text' => $this->cut($this->decode($zone['name']), 40), 'callback_data' => 'k:zone:' . $zone['zone_id']);
		}

		if (!$rows) {
			$this->user['data']['co']['zone_id'] = (int)$this->config->get('config_zone_id');

			if ($this->user['data']['co']['zone_id']) {
				$this->nextStep();
			}

			return;
		}

		$this->ask($this->t('ask_zone'), array_chunk($rows, 2));
	}

	private function pickZone($zone_id) {
		foreach ($this->shop->zones() as $zone) {
			if ($zone['zone_id'] == $zone_id) {
				$this->user['data']['co']['zone_id'] = $zone_id;
			}
		}

		$this->nextStep();
	}

	private function askBranch($page) {
		$checkout = $this->draft();

		if (empty($checkout['city_ref']) || empty($checkout['shipping'])) {
			$this->nextStep();
			return;
		}

		$this->user['state'] = 'branch';

		if (isset($this->user['data']['sd'])) {
			$this->registry->get('session')->data['shippingdata'] = $this->user['data']['sd'];
		}

		$kind = $this->shop->shippingNeeds($checkout['shipping']['code']);
		$query = isset($this->user['data']['branch_q']) ? $this->user['data']['branch_q'] : '';
		$size = 6;
		$result = $this->shop->departments($checkout['city_ref'], $kind, $query, $page * $size, $size);
		$change = array(array('text' => $this->t('change_city'), 'callback_data' => 'k:edit:city'), array('text' => $this->t('change_shipping'), 'callback_data' => 'k:edit:ship'));

		if (!$result['total']) {
			$this->ask($this->t($query === '' ? 'no_branches' : 'branch_not_found', $this->h($checkout['city'])), array($change));
			return;
		}

		$lines = array($this->t($kind == 'poshtomat' ? 'ask_poshtomat' : 'ask_branch', $this->h($checkout['city'])), '');
		$rows = array();
		$buttons = array();
		$number = $page * $size;

		foreach ($result['rows'] as $row) {
			$number++;
			$name = $this->decode($row['name']);
			$lines[] = '<b>' . $number . ')</b> ' . $this->h($this->cut($name, 200));
			// На кнопці — номер відділення, якщо він є в назві
			$label = preg_match('/№\s*(\d+)/u', $name, $match) ? '№' . $match[1] : $number . ')';
			$buttons[] = array('text' => $label, 'callback_data' => 'k:br:' . $row['Ref']);
		}

		$rows = array_merge(array_chunk($buttons, 3), $this->pager($page, (int)ceil($result['total'] / $size), 'k:bp:'));
		$rows[] = $change;

		$this->ask(implode("\n", $lines), $rows);
	}

	private function pickBranch($ref) {
		$checkout = $this->draft();
		$branch = $this->shop->hasCities() ? $this->shop->department($ref) : array();

		if ($branch && !empty($checkout['city_ref']) && $branch['CityRef'] == $checkout['city_ref']) {
			$this->user['data']['co']['address'] = $this->decode($branch['name']);
		}

		$this->nextStep();
	}

	private function inputAddress($text) {
		$text = $this->store->text($text, 128);

		if (utf8_strlen($text) < 5) {
			$this->send($this->t('bad_address'));
			return;
		}

		$this->user['data']['co']['address'] = $text;
		$this->user['state'] = '';
		$this->nextStep();
	}

	/* ---------- оплата й підтвердження ---------- */

	private function paymentMethods() {
		$checkout = $this->draft();
		$this->shop->prepareSession($checkout);
		$summary = $this->shop->totals();
		$allowed = $this->config->get('module_tgshop_payments');
		$methods = $this->shop->paymentMethods($checkout, $summary['total']);

		if (is_array($allowed) && $allowed) {
			$methods = array_intersect_key($methods, array_flip($allowed));
		}

		return $methods;
	}

	private function askPayment() {
		$methods = $this->paymentMethods();

		if (!$methods) {
			$this->ask($this->t('no_payment'), array(array(array('text' => $this->t('ask_manager'), 'callback_data' => 'ask:0'))));
			return;
		}

		$rows = array();

		foreach ($methods as $code => $method) {
			$rows[] = array(array('text' => $this->cut($method['title'], 60), 'callback_data' => 'k:pay:' . $code));
		}

		$this->ask($this->t('ask_payment'), $rows);
	}

	private function pickPayment($code) {
		$this->fill();
		$methods = $this->paymentMethods();

		if (isset($methods[$code])) {
			$this->user['data']['co']['payment'] = $methods[$code];
		}

		$this->nextStep();
	}

	/** Перераховує доставку й оплату для остаточної адреси. false — щось стало недоступним */
	private function recheck() {
		$checkout = $this->draft();
		$ok = true;

		if ($this->registry->get('cart')->hasShipping()) {
			$methods = $this->shippingMethods();

			if (!empty($checkout['shipping']) && isset($methods[$checkout['shipping']['code']])) {
				$this->user['data']['co']['shipping'] = $methods[$checkout['shipping']['code']];
			} else {
				unset($this->user['data']['co']['shipping']);
				$ok = false;
			}
		} else {
			unset($this->user['data']['co']['shipping']);
		}

		if ($ok) {
			$methods = $this->paymentMethods();

			if (empty($checkout['payment']) || !isset($methods[$checkout['payment']['code']])) {
				unset($this->user['data']['co']['payment']);
				$ok = false;
			}
		}

		return $ok;
	}

	private function confirm() {
		$this->answer();

		if (!$this->recheck()) {
			$this->send($this->t('method_gone'));
			$this->nextStep();
			return;
		}

		$checkout = $this->draft();
		$this->shop->prepareSession($checkout);
		$items = $this->registry->get('cart')->getProducts();
		$summary = $this->shop->totals();
		$token = substr(md5(uniqid(mt_rand(), true)), 0, 12);
		$this->user['data']['co']['token'] = $token;

		$lines = array($this->t('confirm_title'), '');

		foreach (array_slice($items, 0, 15) as $item) {
			$lines[] = '• ' . $this->h($this->cut($this->decode($item['name']), 90)) . ' — ' . $this->t('pieces', $item['quantity']);
		}

		if (count($items) > 15) {
			$lines[] = $this->t('and_more', count($items) - 15);
		}

		$lines[] = '';
		$lines[] = '👤 ' . $this->h($checkout['lastname'] . ' ' . $checkout['firstname']);
		$lines[] = '📱 ' . $this->h($checkout['phone']);

		if (!empty($checkout['email'])) {
			$lines[] = '✉️ ' . $this->h($checkout['email']);
		}

		if (!empty($checkout['shipping'])) {
			$lines[] = '🚚 ' . $this->h($checkout['shipping']['title']);

			if ($this->shop->shippingNeeds($checkout['shipping']['code'])) {
				$lines[] = '📍 ' . $this->h($checkout['city'] . ', ' . $checkout['address']);
			}
		}

		$lines[] = '💳 ' . $this->h($checkout['payment']['title']);

		if ($checkout['comment'] !== '') {
			$lines[] = '💬 ' . $this->h($checkout['comment']);
		}

		$lines[] = '';
		$lines = array_merge($lines, $this->totalLines($summary['totals']));

		$this->show(implode("\n", $lines), array(
			array(array('text' => $this->t('confirm_button'), 'callback_data' => 'k:ok:' . $token)),
			array(array('text' => $this->t('edit_name'), 'callback_data' => 'k:edit:name'), array('text' => $this->t('edit_phone'), 'callback_data' => 'k:edit:phone')),
			array(array('text' => $this->t('edit_shipping'), 'callback_data' => 'k:edit:ship'), array('text' => $this->t('edit_payment'), 'callback_data' => 'k:edit:pay')),
			array(array('text' => $this->t('edit_comment'), 'callback_data' => 'k:edit:comment'), array('text' => $this->t('menu_cart'), 'callback_data' => 'cart:0'))
		));
	}

	private function place($token) {
		$checkout = $this->draft();

		if (empty($checkout['token']) || $checkout['token'] !== $token) {
			$this->toast = $this->t('old_button');
			return;
		}

		if ($this->store->recentOrders($this->chat_id) >= 10) {
			$this->show($this->t('too_many_orders'), array());
			return;
		}

		$this->answer();
		list($items, $lost) = $this->fill();

		if (!$items || $lost || $this->shop->cartProblems($items)) {
			$this->checkoutStart();
			return;
		}

		$before = $this->totalFor($checkout);

		if (!$this->recheck()) {
			$this->send($this->t('method_gone'));
			$this->nextStep();
			return;
		}

		$checkout = $this->draft();

		// Ціна чи доставка змінилися, поки покупець думав: показуємо новий підсумок
		if (abs($this->totalFor($checkout) - $before) > 0.005) {
			$this->send($this->t('total_changed'));
			$this->confirm();
			return;
		}

		$this->show($this->t('placing'), array());

		if (empty($checkout['email'])) {
			$fallback = trim((string)$this->config->get('module_tgshop_fallback_email'));
			$checkout['email'] = $fallback !== '' ? $fallback : $this->config->get('config_email');
		}

		$checkout += array('city' => '', 'address' => '');
		$note = 'Telegram' . ($this->user['username'] !== '' ? ' @' . $this->user['username'] : ' id ' . $this->user['chat_id']);
		$comment = $checkout['comment'];
		$checkout['comment'] = trim($comment . "\n" . $note);

		self::$placing = true;
		$order_id = $this->shop->createOrder($this->user, $checkout);

		if (!$order_id) {
			self::$placing = false;
			$this->send($this->t('error'), $this->menu());
			return;
		}

		// Одразу фіксуємо результат: навіть якщо далі щось обірветься, друге замовлення не з'явиться
		$this->store->addOrder($order_id, $this->chat_id);
		$this->store->clearCart($this->chat_id);

		$profile = $this->draft();
		unset($profile['token'], $profile['coupon'], $profile['comment']);
		$this->user['profile'] = $profile;
		unset($this->user['data']['co'], $this->user['data']['ship_map'], $this->user['data']['sd'], $this->user['data']['branch_q']);
		$this->store->saveUser($this->user);

		$finished = false;
		$chat_id = $this->chat_id;
		$api = $this->api;
		$fallback_text = $this->t('order_done', $order_id);

		register_shutdown_function(function() use (&$finished, $api, $chat_id, $fallback_text) {
			if (!$finished) {
				$api->call('sendMessage', array('chat_id' => $chat_id, 'text' => $fallback_text, 'parse_mode' => 'HTML'));
			}
		});

		$code = $checkout['payment']['code'];
		$text = $this->t('order_done', $order_id);
		$rows = array(array(array('text' => $this->t('order_open'), 'callback_data' => 'order:' . $order_id)));

		if ($this->shop->isOffline($code)) {
			if ($this->shop->confirmOrder($order_id, $code)) {
				$this->store->setOrderStatus($order_id, $this->shop->orderStatus($order_id));
			}

			if ($code == 'bank_transfer') {
				$bank = $this->shop->plain(nl2br((string)$this->config->get('payment_bank_transfer_bank' . $this->config->get('config_language_id'))));

				if ($bank !== '') {
					$text .= "\n\n" . $this->t('bank_details') . "\n" . $this->h($this->cut($bank, 1500));
				}
			}
		} else {
			$text = $this->t('order_pay', $order_id);
			array_unshift($rows, array(array('text' => $this->t('pay_button'), 'url' => $this->payLink($order_id))));
		}

		self::$placing = false;
		$finished = true;

		$this->show($text, $rows);
		$this->notifyManagers($order_id);
	}

	private function totalFor($checkout) {
		$this->shop->prepareSession($checkout);
		$summary = $this->shop->totals();

		return $summary['total'];
	}

	public function payKey($order_id) {
		return hash_hmac('sha256', 'pay:' . (int)$order_id, (string)$this->config->get('module_tgshop_secret'));
	}

	private function payLink($order_id) {
		return HTTPS_SERVER . 'index.php?route=extension/module/tgshop/pay&order_id=' . (int)$order_id . '&key=' . $this->payKey($order_id);
	}

	public function payTexts($order) {
		$username = (string)$this->config->get('module_tgshop_username');

		return array(
			'title'   => $this->t('pay_title', $order['order_id']),
			'amount'  => $this->t('pay_amount', $this->shop->money($order['total'], $order['currency_code'], $order['currency_value'])),
			'method'  => $this->decode($order['payment_method']),
			'done'    => $order['order_status_id'] ? $this->t('pay_done') : '',
			'missing' => $this->t('pay_missing'),
			'bot'     => $username !== '' ? 'https://t.me/' . $username : '',
			'text_bot' => $this->t('open_in_bot'),
			'text_continue' => $this->t('pay_continue'),
			'shop'    => $this->decode($this->config->get('config_name')),
			'lang'    => substr($this->texts_code, 0, 2)
		);
	}

	/* ================= замовлення ================= */

	private function orders($page) {
		$size = 6;
		$result = $this->store->getOrders($this->chat_id, $this->user['customer_id'], $page * $size, $size);

		if (!$result['total']) {
			$this->show($this->t('orders_empty'), array(array(array('text' => $this->t('menu_catalog'), 'callback_data' => 'cat:0:0'))));
			return;
		}

		$rows = array();

		foreach ($result['rows'] as $order) {
			$rows[] = array(array(
				'text' => '№' . $order['order_id'] . ' · ' . date('d.m.Y', strtotime($order['date_added'])) . ' · ' . $this->shop->money($order['total'], $order['currency_code'], $order['currency_value']),
				'callback_data' => 'order:' . $order['order_id']
			));
		}

		$rows = array_merge($rows, $this->pager($page, (int)ceil($result['total'] / $size), 'orders:'));

		$this->show($this->t('orders_title'), $rows);
	}

	private function order($order_id) {
		$order = $this->store->ownsOrder($order_id, $this->chat_id, $this->user['customer_id']) ? $this->shop->order($order_id) : array();

		if (!$order) {
			$this->toast = $this->t('order_gone');
			return;
		}

		$waiting = !$order['order_status_id'];
		$lines = array($this->t('order_title', $order_id, date('d.m.Y H:i', strtotime($order['date_added']))));
		$lines[] = $this->t('order_status', $this->h($waiting ? $this->t('waiting_payment') : $this->shop->statusName($order['order_status_id'])));
		$lines[] = '';

		foreach (array_slice($this->shop->orderProducts($order_id), 0, 20) as $product) {
			$lines[] = '• ' . $this->h($this->cut($this->decode($product['name']), 90)) . ' — ' . $this->t('pieces', $product['quantity']) . ' × ' . $this->h($this->shop->money($product['price'] + $product['tax'], $order['currency_code'], $order['currency_value']));

			foreach ($product['option'] as $option) {
				$lines[] = '     <i>' . $this->h($this->decode($option['name']) . ': ' . $this->cut($this->decode($option['value']), 60)) . '</i>';
			}
		}

		$lines[] = '';

		if ($order['shipping_method']) {
			$lines[] = '🚚 ' . $this->h($this->decode($order['shipping_method']));

			if ($order['shipping_city']) {
				$lines[] = '📍 ' . $this->h($this->decode($order['shipping_city'] . ', ' . $order['shipping_address_1']));
			}
		}

		$lines[] = '💳 ' . $this->h($this->decode($order['payment_method']));
		$lines[] = '';

		foreach ($this->shop->orderTotals($order_id) as $total) {
			$lines[] = ($total['code'] == 'total' ? '<b>' : '') . $this->h($this->shop->plain($total['title'])) . ': ' . $this->h($this->shop->money($total['value'], $order['currency_code'], $order['currency_value'])) . ($total['code'] == 'total' ? '</b>' : '');
		}

		$rows = array();

		if ($waiting && !$this->shop->isOffline($order['payment_code']) && $this->store->getOrder($order_id)) {
			$rows[] = array(array('text' => $this->t('pay_button'), 'url' => $this->payLink($order_id)));
		}

		$rows[] = array(array('text' => $this->t('repeat_order'), 'callback_data' => 'repeat:' . $order_id));
		$rows[] = array(array('text' => $this->t('back'), 'callback_data' => 'orders:0'));

		$this->show($this->cutLines($lines, 3900), $rows);
	}

	/** Повертає товари замовлення в кошик, пропускаючи ті, яких уже немає */
	private function repeat($order_id) {
		if (!$this->store->ownsOrder($order_id, $this->chat_id, $this->user['customer_id'])) {
			$this->toast = $this->t('order_gone');
			return;
		}

		$added = 0;
		$skipped = 0;

		foreach ($this->shop->orderProducts($order_id) as $row) {
			$product = $this->shop->product($row['product_id']);
			$option = array();
			$valid = $product && $this->shop->canBuy($product);

			if ($valid) {
				$options = $this->shop->options($row['product_id']);

				foreach ($row['option'] as $old) {
					$id = (int)$old['product_option_id'];
					$value = (int)$old['product_option_value_id'];

					if (!isset($options[$id]) || ($options[$id]['values'] && !isset($options[$id]['values'][$value]))) {
						$valid = false;
					} elseif ($options[$id]['type'] == 'checkbox') {
						$option[$id][] = $value;
					} else {
						$option[$id] = $options[$id]['values'] ? $value : $this->decode($old['value']);
					}
				}

				foreach ($options as $id => $current) {
					if ($current['required'] && !isset($option[$id])) {
						$valid = false;
					}
				}
			}

			if ($valid) {
				$this->store->addCart($this->chat_id, $row['product_id'], max((int)$product['minimum'], (int)$row['quantity']), $option);
				$added++;
			} else {
				$skipped++;
			}
		}

		$this->toast = $this->t($skipped ? 'repeat_partly' : 'repeat_ok', $added, $skipped);
		$this->cart(0);
	}

	/** Викликається подією магазину, коли змінюється статус замовлення */
	public function orderChanged($order_id, $status_id, $comment) {
		if (self::$placing || !$status_id) {
			return;
		}

		$link = $this->store->getOrder($order_id);

		if (!$link || (int)$link['status_id'] == $status_id && $comment === '') {
			return;
		}

		$user = $this->store->getUser($link['chat_id']);

		if (!$user || $user['blocked']) {
			return;
		}

		$this->store->setOrderStatus($order_id, $status_id);
		$this->useLanguage($user['language']);

		$languages = $this->shop->languages();
		$language_id = isset($languages[$user['language']]) ? $languages[$user['language']]['language_id'] : 0;
		$text = $this->t('status_changed', $order_id, $this->h($this->shop->statusName($status_id, $language_id)));

		if ($comment !== '') {
			$text .= "\n\n" . $this->h($this->cut($this->shop->plain($comment), 1500));
		}

		// Зміна статусу в адмінці не повинна чекати на Telegram довше кількох секунд
		$api = new Api($this->config->get('module_tgshop_token'), new \Log('tgshop.log'), 6);
		$api->call('sendMessage', array(
			'chat_id'      => $link['chat_id'],
			'text'         => $text,
			'parse_mode'   => 'HTML',
			'reply_markup' => array('inline_keyboard' => array(array(array('text' => $this->t('order_open'), 'callback_data' => 'order:' . $order_id))))
		));
	}

	/* ================= менеджери ================= */

	private function managers() {
		return array_values(array_filter(array_map('trim', explode(',', (string)$this->config->get('module_tgshop_managers'))), function($id) {
			return preg_match('/^-?\d+$/', $id);
		}));
	}

	private function notifyManagers($order_id) {
		if (!$this->config->get('module_tgshop_manager_orders')) {
			return;
		}

		$order = $this->shop->order($order_id);

		foreach ($this->managers() as $manager) {
			$this->api->call('sendMessage', array(
				'chat_id'    => $manager,
				'parse_mode' => 'HTML',
				'text'       => $this->t('manager_order', $order_id, $this->h($order['lastname'] . ' ' . $order['firstname']), $this->h($order['telephone']), $this->h($this->shop->money($order['total'], $order['currency_code'], $order['currency_value']))) . "\n\n#tg" . $this->chat_id
			));
		}
	}

	private function support($product_id) {
		$lines = array($this->t('support_title'));
		$phone = trim((string)$this->config->get('config_telephone'));
		$open = trim($this->shop->plain(nl2br((string)$this->config->get('config_open'))));

		if ($phone !== '') {
			$lines[] = '📞 ' . $this->h($this->decode($phone));
		}

		if ($open !== '') {
			$lines[] = '🕘 ' . $this->h($open);
		}

		if ($this->managers()) {
			$this->user['state'] = 'support';
			$this->user['data']['ask'] = $product_id;
			$lines[] = '';

			$product = $product_id ? $this->shop->product($product_id) : array();
			$lines[] = $product ? $this->t('support_product', $this->h($this->decode($product['name']))) : $this->t('support_ask');
		}

		$this->send(implode("\n", $lines), $this->menu());
	}

	private function supportSend($message) {
		$product_id = isset($this->user['data']['ask']) ? (int)$this->user['data']['ask'] : 0;
		$product = $product_id ? $this->shop->product($product_id) : array();
		$sent = false;

		$header = $this->t('manager_question', $this->h($this->user['name'])) . ($this->user['username'] !== '' ? ' @' . $this->h($this->user['username']) : '');

		if ($product) {
			$header .= "\n🔧 " . $this->h($this->decode($product['name'])) . ' [' . $this->h($this->decode($product['model'])) . ']';
		}

		$header .= "\n" . $this->t('manager_hint') . "\n#tg" . $this->chat_id;

		foreach ($this->managers() as $manager) {
			$result = $this->api->call('sendMessage', array('chat_id' => $manager, 'text' => $header, 'parse_mode' => 'HTML'));

			if (!empty($result['ok'])) {
				$copy = $this->api->call('copyMessage', array('chat_id' => $manager, 'from_chat_id' => $this->chat_id, 'message_id' => $message['message_id'], 'reply_to_message_id' => $result['result']['message_id']));
				$sent = $sent || !empty($copy['ok']);
			}
		}

		$this->send($this->t($sent ? 'support_sent' : 'support_failed'), $this->menu());

		// Стан лишається: покупець може дописати ще одне повідомлення
		if (!$sent) {
			$this->user['state'] = '';
		}
	}

	/** Відповідь менеджера на повідомлення з міткою #tg<id> іде покупцеві */
	private function managerReply($message) {
		if (empty($message['reply_to_message']) || !in_array((string)$message['chat']['id'], $this->managers(), true)) {
			return false;
		}

		$source = isset($message['reply_to_message']['text']) ? $message['reply_to_message']['text'] : '';

		if (empty($message['reply_to_message']['from']['is_bot']) || !preg_match('/#tg(\d{1,19})\s*$/', $source, $match)) {
			return false;
		}

		$user = $this->store->getUser($match[1]);

		if (!$user) {
			return false;
		}

		$this->useLanguage($user['language']);
		$this->api->call('sendMessage', array(
			'chat_id'      => $match[1],
			'text'         => $this->t('manager_answer'),
			'parse_mode'   => 'HTML',
			'reply_markup' => array('inline_keyboard' => array(array(array('text' => $this->t('answer_manager'), 'callback_data' => 'ask:0'))))
		));
		$result = $this->api->call('copyMessage', array('chat_id' => $match[1], 'from_chat_id' => $message['chat']['id'], 'message_id' => $message['message_id']));

		$this->api->call('sendMessage', array('chat_id' => $message['chat']['id'], 'text' => !empty($result['ok']) ? '✅' : '❌', 'reply_to_message_id' => $message['message_id']));

		return true;
	}

	/* ================= надсилання ================= */

	private function send($text, $markup = array()) {
		$params = array('chat_id' => $this->chat_id, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true);

		if ($markup) {
			$params['reply_markup'] = $markup;
		}

		return $this->api->call('sendMessage', $params);
	}

	/** Оновлює повідомлення, під яким натиснули кнопку, а якщо це неможливо — надсилає нове */
	private function show($text, $rows) {
		if ($this->message_id && $this->message_is_text) {
			$result = $this->api->call('editMessageText', array(
				'chat_id'      => $this->chat_id,
				'message_id'   => $this->message_id,
				'text'         => $text,
				'parse_mode'   => 'HTML',
				'disable_web_page_preview' => true,
				'reply_markup' => array('inline_keyboard' => $rows)
			));

			if (!empty($result['ok']) || strpos(isset($result['description']) ? $result['description'] : '', 'not modified') !== false) {
				return;
			}
		}

		$this->send($text, $rows ? array('inline_keyboard' => $rows) : array());
	}

	private function sendPhoto($image, $caption, $markup) {
		$key = $image . '|' . @filemtime(DIR_IMAGE . $image) . '|' . self::PHOTO_SIZE . '|' . (int)$this->config->get('module_tgshop_photo_version');
		$params = array('chat_id' => $this->chat_id);

		if ($caption !== '') {
			$params += array('caption' => $caption, 'parse_mode' => 'HTML');
		}

		if ($markup) {
			$params['reply_markup'] = $markup;
		}

		$file_id = $this->store->getFile($key);

		if ($file_id !== '') {
			$result = $this->api->call('sendPhoto', $params + array('photo' => $file_id));

			if (!empty($result['ok'])) {
				return true;
			}

			$this->store->deleteFile($key);
		}

		list($path, $temporary) = $this->shop->imageFile($image, self::PHOTO_SIZE);

		if ($path === '') {
			return false;
		}

		$result = $this->api->call('sendPhoto', $params, array('photo' => $path));

		if ($temporary) {
			@unlink($path);
		}

		if (!empty($result['ok']) && !empty($result['result']['photo'])) {
			$photo = end($result['result']['photo']);
			$this->store->setFile($key, $photo['file_id']);
		}

		return !empty($result['ok']);
	}

	private function deleteMessage() {
		$result = $this->api->call('deleteMessage', array('chat_id' => $this->chat_id, 'message_id' => $this->message_id));

		// Повідомлення старші за 48 годин Telegram не видаляє: приберемо хоча б кнопки
		if (empty($result['ok'])) {
			$this->api->call('editMessageReplyMarkup', array('chat_id' => $this->chat_id, 'message_id' => $this->message_id));
		}
	}

	private function answer() {
		if ($this->callback_id !== '') {
			$params = array('callback_query_id' => $this->callback_id);

			if ($this->toast !== '') {
				$params['text'] = $this->cut($this->toast, 190);
			}

			$this->api->call('answerCallbackQuery', $params);
			$this->callback_id = '';
			$this->toast = '';
		}
	}

	/* ================= тексти ================= */

	public function useLanguage($code) {
		$this->texts = $this->loadTexts($code);
		$this->texts_code = $code;
	}

	private function loadTexts($code) {
		static $cache = array();

		if (!isset($cache[$code])) {
			$cache[$code] = array();

			// Повний набір англійською, поверх нього — мова покупця
			foreach (array('en-gb', $code) as $directory) {
				$file = DIR_LANGUAGE . $directory . '/extension/module/tgshop.php';

				if (preg_match('/^[A-Za-z_-]+$/', $directory) && is_file($file)) {
					$_ = array();
					require($file);
					$cache[$code] = array_merge($cache[$code], $_);
				}
			}
		}

		return $cache[$code];
	}

	private function t($key) {
		$text = isset($this->texts[$key]) ? $this->texts[$key] : $key;
		$args = array_slice(func_get_args(), 1);

		return $args ? vsprintf($text, $args) : $text;
	}

	private function h($text) {
		return htmlspecialchars((string)$text, ENT_NOQUOTES, 'UTF-8');
	}

	private function decode($text) {
		return trim(html_entity_decode((string)$text, ENT_QUOTES, 'UTF-8'));
	}

	private function cut($text, $length) {
		return utf8_strlen($text) > $length ? rtrim(utf8_substr($text, 0, $length - 1)) . '…' : $text;
	}

	/** Обрізає цілими рядками, щоб не розірвати HTML-теги */
	private function cutLines($lines, $length) {
		$result = '';

		foreach ($lines as $line) {
			if (utf8_strlen($result) + utf8_strlen($line) + 2 > $length) {
				return $result . "\n…";
			}

			$result .= ($result === '' ? '' : "\n") . $line;
		}

		return $result;
	}
}
