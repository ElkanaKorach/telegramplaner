<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Telegram;

use OCA\TelegramPlaner\Service\SettingsService;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Schlanker Client für die Telegram-Bot-API (https://core.telegram.org/bots/api).
 */
class TelegramClient {
	public function __construct(
		private IClientService $clientService,
		private SettingsService $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Ruft eine API-Methode auf und gibt das Feld „result“ zurück.
	 *
	 * @param array<string,mixed> $params
	 * @param array<string,array{stream:resource,filename:string}> $files Datei-Uploads (Feldname => Datei)
	 * @throws TelegramException
	 */
	public function call(string $token, string $method, array $params = [], array $files = []): mixed {
		if (!preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $token)) {
			throw new TelegramException('Der Bot-Token hat ein ungültiges Format. Er sieht aus wie „123456789:AA…“ und kommt von @BotFather.');
		}

		$base = rtrim($this->settings->getApiBase(), '/');
		$url = $base . '/bot' . $token . '/' . $method;
		$options = [
			'timeout' => $files === [] ? 30 : 300,
			'connect_timeout' => 15,
			'http_errors' => false,
			'headers' => ['Accept' => 'application/json'],
		];
		if ($this->settings->isCustomApiBase()) {
			$options['nextcloud'] = ['allow_local_address' => true];
		}

		$params = array_filter($params, static fn ($v) => $v !== null);
		if ($files === []) {
			$options['json'] = $params === [] ? new \stdClass() : $params;
		} else {
			$multipart = [];
			foreach ($params as $name => $value) {
				if (is_bool($value)) {
					$value = $value ? 'true' : 'false';
				} elseif (is_array($value)) {
					$value = json_encode($value, JSON_UNESCAPED_UNICODE);
				}
				$multipart[] = ['name' => $name, 'contents' => (string)$value];
			}
			foreach ($files as $field => $file) {
				$multipart[] = ['name' => $field, 'contents' => $file['stream'], 'filename' => $file['filename']];
			}
			$options['multipart'] = $multipart;
		}

		try {
			$response = $this->clientService->newClient()->post($url, $options);
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram API nicht erreichbar: ' . $this->redact($e->getMessage(), $token), ['app' => 'telegramplaner']);
			throw new TelegramException('Telegram ist nicht erreichbar: ' . $this->redact($e->getMessage(), $token), true, null, 0, $e);
		}

		$status = $response->getStatusCode();
		$body = (string)$response->getBody();
		$data = json_decode($body, true);

		if (is_array($data) && ($data['ok'] ?? false) === true) {
			return $data['result'] ?? null;
		}

		$description = is_array($data) ? (string)($data['description'] ?? '') : '';
		$retryAfter = is_array($data) && isset($data['parameters']['retry_after']) ? (int)$data['parameters']['retry_after'] : null;
		$code = is_array($data) ? (int)($data['error_code'] ?? $status) : $status;

		$message = $this->translateError($code, $description);
		$retryable = $code === 429 || $code >= 500 || $status >= 500 || !is_array($data);
		throw new TelegramException($message, $retryable, $retryAfter, $code);
	}

	private function translateError(int $code, string $description): string {
		$d = strtolower($description);
		$hint = match (true) {
			$code === 401 => 'Der Bot-Token ist ungültig oder wurde widerrufen.',
			$code === 404 => 'Der Bot-Token ist ungültig.',
			str_contains($d, 'chat not found') => 'Der Kanal wurde nicht gefunden. Prüfe die Chat-ID und ob der Bot Mitglied bzw. Administrator ist.',
			str_contains($d, 'bot was kicked') => 'Der Bot wurde aus dem Kanal entfernt.',
			str_contains($d, 'not enough rights') || str_contains($d, 'need administrator rights') => 'Dem Bot fehlen Rechte im Kanal. Er muss Administrator mit dem Recht „Nachrichten senden“ sein.',
			str_contains($d, 'bot is not a member') => 'Der Bot ist kein Mitglied des Kanals.',
			str_contains($d, "can't parse entities") => 'Die Formatierung ist fehlerhaft (HTML). Bitte Tags im Text prüfen.',
			str_contains($d, 'message is too long') => 'Der Text ist zu lang (höchstens 4096 Zeichen).',
			str_contains($d, 'caption is too long') => 'Die Bildunterschrift ist zu lang (höchstens 1024 Zeichen).',
			str_contains($d, 'file is too big') || $code === 413 => 'Die Datei ist zu groß für die Telegram-Bot-API.',
			str_contains($d, 'wrong file identifier') || str_contains($d, 'failed to get http url content') => 'Die Datei konnte von Telegram nicht verarbeitet werden.',
			str_contains($d, 'image_process_failed') || str_contains($d, 'photo_invalid_dimensions') => 'Das Bild konnte nicht verarbeitet werden (Format oder Seitenverhältnis).',
			$code === 429 => 'Zu viele Anfragen an Telegram – es wird später erneut versucht.',
			default => '',
		};
		$technical = $description !== '' ? $description : 'HTTP ' . $code;
		return $hint !== '' ? $hint . ' (' . $technical . ')' : 'Telegram meldet einen Fehler: ' . $technical;
	}

	private function redact(string $text, string $token): string {
		return str_replace($token, '***', $text);
	}
}
