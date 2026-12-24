<?php
namespace Tgshop;

/**
 * Клієнт Telegram Bot API. Ніколи не кидає винятків: помилка повертається як ['ok' => false, ...].
 */
class Api {
	private $token;
	private $url;
	private $log;
	private $timeout;

	public function __construct($token, $log = null, $timeout = 15) {
		$this->token = trim((string)$token);
		$this->log = $log;
		$this->timeout = (int)$timeout;
		// TGSHOP_API_URL потрібна лише для локальних тестів
		$this->url = defined('TGSHOP_API_URL') ? TGSHOP_API_URL : 'https://api.telegram.org';
	}

	public function call($method, $params = array(), $files = array()) {
		if ($this->token === '') {
			return array('ok' => false, 'error_code' => 0, 'description' => 'empty token');
		}

		$curl = curl_init($this->url . '/bot' . $this->token . '/' . $method);

		// Саме перед POSTFIELDS: пізніше ця опція скасувала б надсилання файлу
		curl_setopt($curl, CURLOPT_POST, true);

		if ($files) {
			foreach ($params as $key => $value) {
				if (is_array($value)) {
					$params[$key] = json_encode($value, JSON_UNESCAPED_UNICODE);
				} elseif (is_bool($value)) {
					$params[$key] = $value ? 'true' : 'false';
				}
			}

			foreach ($files as $key => $path) {
				$params[$key] = new \CURLFile($path, 'image/jpeg', 'photo.jpg');
			}

			curl_setopt($curl, CURLOPT_POSTFIELDS, $params);
		} else {
			curl_setopt($curl, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
			curl_setopt($curl, CURLOPT_POSTFIELDS, $params ? json_encode($params, JSON_UNESCAPED_UNICODE) : '{}');
		}

		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($curl, CURLOPT_TIMEOUT, $this->timeout);

		$body = curl_exec($curl);
		$error = curl_error($curl);
		curl_close($curl);

		$result = $body ? json_decode($body, true) : null;

		if (!is_array($result)) {
			$result = array('ok' => false, 'error_code' => 0, 'description' => $error ? $error : 'bad response');
		}

		if (empty($result['ok'])) {
			$description = isset($result['description']) ? $result['description'] : '';

			// Звичайні ситуації, які не є помилками модуля
			$quiet = strpos($description, 'not modified') !== false
				|| strpos($description, 'query is too old') !== false
				|| strpos($description, 'message to delete not found') !== false
				|| strpos($description, 'bot was blocked') !== false;

			if (!$quiet && $this->log) {
				// Токен у журнал не потрапляє
				$this->log->write($method . ': ' . str_replace($this->token, '***', $description));
			}
		}

		return $result;
	}
}
