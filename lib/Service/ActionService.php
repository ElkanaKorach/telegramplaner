<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\Location;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use Psr\Log\LoggerInterface;

/**
 * Geplante Aktionen an gesendeten Nachrichten: löschen, Countdown aktualisieren, Umfrage beenden.
 */
class ActionService {
	private const TABLE = 'tgp_actions';
	public const DELETE = 'delete';
	public const LIVE = 'live';
	public const STOP_POLL = 'stop_poll';
	/** Telegram erlaubt Bots das Löschen nur innerhalb von 48 Stunden */
	public const MAX_DELETE_MINUTES = 47 * 60;

	public function __construct(
		private Store $store,
		private ChannelService $channels,
		private TelegramClient $telegram,
		private CountdownService $countdown,
		private PollService $polls,
		private LoggerInterface $logger,
	) {
	}

	public function schedule(string $kind, int $channelId, ?int $postId, string $chatId, ?int $messageId, int $dueAt, array $payload = [], ?int $until = null): void {
		$this->store->insert(self::TABLE, [
			'kind' => $kind,
			'channel_id' => $channelId,
			'post_id' => $postId,
			'chat_id' => $chatId,
			'message_id' => $messageId,
			'due_at' => $dueAt,
			'until_at' => $until,
			'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
			'attempts' => 0,
			'created_at' => time(),
		]);
	}

	/** Anstehende Aktionen eines Posts (für die Anzeige) */
	public function pendingForPost(int $postId): array {
		return array_map(static fn ($r) => [
			'kind' => $r['kind'],
			'dueAt' => (int)$r['due_at'],
			'until' => $r['until_at'] !== null ? (int)$r['until_at'] : null,
		], $this->store->select(self::TABLE, ['post_id' => $postId], ['due_at' => 'ASC']));
	}

	public function cancelForPost(int $postId): void {
		$this->store->delete(self::TABLE, ['post_id' => $postId]);
	}

	/**
	 * @return int Anzahl erledigter Aktionen
	 */
	public function runDue(int $now): int {
		$done = 0;
		foreach ($this->store->select(self::TABLE, ['due_at' => ['<=', $now]], ['due_at' => 'ASC'], 50) as $row) {
			$id = (int)$row['id'];
			$payload = json_decode((string)$row['payload'], true) ?: [];
			try {
				$channel = $this->channels->getById((int)$row['channel_id']);
				$token = $this->channels->getToken($channel);
			} catch (\Throwable) {
				$this->store->delete(self::TABLE, ['id' => $id]);
				continue;
			}
			try {
				switch ($row['kind']) {
					case self::DELETE:
						foreach ((array)($payload['messageIds'] ?? [$row['message_id']]) as $mid) {
							try {
								$this->telegram->call($token, 'deleteMessage', ['chat_id' => $row['chat_id'], 'message_id' => (int)$mid]);
							} catch (TelegramException $e) {
								if (!$this->gone($e)) {
									throw $e;
								}
							}
						}
						$this->store->delete(self::TABLE, ['id' => $id]);
						break;

					case self::STOP_POLL:
						try {
							$poll = $this->telegram->call($token, 'stopPoll', ['chat_id' => $row['chat_id'], 'message_id' => (int)$row['message_id']]);
							if (is_array($poll)) {
								$this->polls->updateFromTelegram($poll + ['is_closed' => true]);
							}
						} catch (TelegramException $e) {
							if (!$this->gone($e) && !str_contains(strtolower($e->getMessage()), 'closed')) {
								throw $e;
							}
						}
						if (isset($payload['pollRow'])) {
							$this->polls->markClosed((int)$payload['pollRow']);
						}
						$this->store->delete(self::TABLE, ['id' => $id]);
						break;

					case self::LIVE:
						$this->live($row, $payload, $token, $now);
						break;

					default:
						$this->store->delete(self::TABLE, ['id' => $id]);
				}
				$done++;
			} catch (\Throwable $e) {
				$attempts = (int)$row['attempts'] + 1;
				if ($attempts >= 5 || ($e instanceof TelegramException && !$e->isRetryable())) {
					$this->logger->info('Telegram-Planer: Aktion ' . $row['kind'] . ' aufgegeben: ' . $e->getMessage(), ['app' => 'telegramplaner']);
					$this->store->delete(self::TABLE, ['id' => $id]);
				} else {
					$this->store->update(self::TABLE, ['id' => $id], [
						'attempts' => $attempts,
						'due_at' => $now + 60 * $attempts,
						'last_error' => mb_substr($e->getMessage(), 0, 500),
					]);
				}
			}
		}
		return $done;
	}

	/**
	 * Countdown-Nachricht neu berechnen und bearbeiten.
	 */
	private function live(array $row, array $p, string $token, int $now): void {
		$until = (int)($row['until_at'] ?? $now);
		$final = $now >= $until;
		$location = isset($p['lat'], $p['lon']) ? new Location((float)$p['lat'], (float)$p['lon']) : null;
		if ($final && ($p['finalText'] ?? '') !== '') {
			$text = $p['parseMode'] === 'HTML' ? TelegramHtml::sanitize((string)$p['finalText']) : (string)$p['finalText'];
		} else {
			$text = $this->countdown->apply((string)$p['template'], min($now, $until), $location, (string)($p['timezone'] ?? 'Europe/Berlin'), $p['eventStart'] ?? null)['text'];
		}
		$params = [
			'chat_id' => $row['chat_id'],
			'message_id' => (int)$row['message_id'],
			'parse_mode' => $p['parseMode'] ?? null,
			'reply_markup' => $p['replyMarkup'] ?? null,
		];
		if (!empty($p['caption'])) {
			$params['caption'] = $text;
			$method = 'editMessageCaption';
		} else {
			$params['text'] = $text;
			if (!empty($p['disablePreview'])) {
				$params['link_preview_options'] = ['is_disabled' => true];
			}
			$method = 'editMessageText';
		}
		try {
			$this->telegram->call($token, $method, $params);
		} catch (TelegramException $e) {
			$msg = strtolower($e->getMessage());
			if ($this->gone($e)) {
				$this->store->delete(self::TABLE, ['id' => (int)$row['id']]);
				return;
			}
			if (!str_contains($msg, 'not modified')) {
				throw $e;
			}
		}
		if ($final) {
			$this->store->delete(self::TABLE, ['id' => (int)$row['id']]);
			return;
		}
		$next = min($until, $now + 60 * max(5, (int)($p['interval'] ?? 15)));
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['due_at' => $next, 'attempts' => 0, 'last_error' => null]);
	}

	private function gone(TelegramException $e): bool {
		$m = strtolower($e->getMessage());
		return str_contains($m, 'not found') || str_contains($m, "can't be deleted") || str_contains($m, 'message to edit');
	}
}
