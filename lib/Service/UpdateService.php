<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Liest Nachrichten an die Bots (getUpdates), ohne dass der Server aus dem Internet erreichbar sein muss:
 * Verbinden von Konten, Freigeben und Ablehnen per Knopf, Stimmen bei Umfragen.
 */
class UpdateService {
	private const ALLOWED = ['message', 'channel_post', 'callback_query', 'poll', 'message_reaction', 'message_reaction_count'];
	private const REJECT_MARK = 'Grund für die Ablehnung';

	public function __construct(
		private TelegramClient $telegram,
		private TelegramLinkService $links,
		private PostService $posts,
		private PostMapper $postMapper,
		private PollService $polls,
		private ChannelMapper $channelMapper,
		private AccessService $access,
		private StatsService $stats,
		private SightingService $sightings,
		private LivestreamService $streams,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{bots:int,updates:int,errors:string[]}
	 */
	public function poll(): array {
		$stats = ['bots' => 0, 'updates' => 0, 'errors' => []];
		foreach ($this->links->bots() as $botId => $bot) {
			$stats['bots']++;
			$key = 'tg_offset_' . $botId;
			$offset = (int)$this->config->getAppValue(Application::APP_ID, $key, '0');
			// Nach einer Woche ohne Updates beginnt Telegram die Nummern neu (zufällig). Dann ohne
			// Offset abfragen: Telegram liefert nur unbestätigte Updates, es geht nichts verloren.
			$lastAt = (int)$this->config->getAppValue(Application::APP_ID, $key . '_at', '0');
			if ($offset > 0 && time() - $lastAt > 6 * 86400) {
				$offset = 0;
			}
			try {
				$updates = $this->telegram->call($bot['token'], 'getUpdates', [
					'offset' => $offset > 0 ? $offset : null,
					'timeout' => 0,
					'limit' => 100,
					'allowed_updates' => self::ALLOWED,
				]);
				$this->webhookState($bot['channelIds'], null);
			} catch (TelegramException $e) {
				if ($e->getCode() === 409) {
					$this->webhookState($bot['channelIds'], 'Für den Bot ist ein Webhook eingerichtet. Freigabe per Knopf, Verbinden und Umfrage-Ergebnisse funktionieren erst, wenn er entfernt ist (deleteWebhook).');
				}
				$stats['errors'][] = $e->getMessage();
				continue;
			}
			foreach ((array)$updates as $update) {
				$offset = max($offset, (int)$update['update_id'] + 1);
				$stats['updates']++;
				try {
					$this->handle((string)$botId, $bot, $update);
				} catch (\Throwable $e) {
					$this->logger->warning('Telegram-Planer: Update nicht verarbeitet: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
				}
			}
			if ($updates !== [] && $updates !== null) {
				$this->config->setAppValue(Application::APP_ID, $key . '_at', (string)time());
			}
			$this->config->setAppValue(Application::APP_ID, $key, (string)$offset);
		}
		return $stats;
	}

	private function webhookState(array $channelIds, ?string $warning): void {
		foreach ($channelIds as $id) {
			$this->channelMapper->mergeState((int)$id, ['webhookWarning' => $warning]);
		}
	}

	private function handle(string $botId, array $bot, array $update): void {
		if (isset($update['poll'])) {
			$this->polls->updateFromTelegram($update['poll']);
			return;
		}
		if (isset($update['message_reaction_count'])) {
			$this->stats->reactionCount((array)$update['message_reaction_count']);
			return;
		}
		if (isset($update['message_reaction'])) {
			$this->stats->reactionChange((array)$update['message_reaction']);
			return;
		}
		if (isset($update['callback_query'])) {
			$this->callback($botId, $bot['token'], $update['callback_query']);
			return;
		}
		// Livestream geplant / gestartet / beendet (Systemnachricht im Kanal oder in der Gruppe)
		$service = $update['channel_post'] ?? $update['message'] ?? null;
		if (is_array($service) && ($service['chat']['type'] ?? '') !== 'private' && $this->streams->fromTelegram($service)) {
			return;
		}
		$msg = $update['message'] ?? null;
		if (!is_array($msg) || ($msg['chat']['type'] ?? '') !== 'private') {
			return;
		}
		$chatId = (string)$msg['chat']['id'];
		$text = trim((string)($msg['text'] ?? ''));
		$name = trim(($msg['from']['first_name'] ?? '') . ' ' . ($msg['from']['last_name'] ?? '')) ?: (string)($msg['from']['username'] ?? '');

		if (preg_match('#^/start(?:@\w+)?\s+([A-Za-z0-9]{10,64})$#', $text, $m)) {
			$userId = $this->links->confirm($botId, $m[1], $chatId, $name);
			$this->reply($bot['token'], $chatId, $userId !== null
				? '✅ Verbunden mit dem Nextcloud-Konto <b>' . TelegramHtml::escape($this->access->displayName($userId)) . '</b>. Hier kommen ab jetzt Hinweise aus dem Telegram-Planer, Bitten um Freigabe mit Knöpfen und Kommentare. Mit /stop trennst du die Verbindung.'
				: 'Der Link ist abgelaufen oder ungültig. Bitte in Nextcloud unter „Einstellungen → Telegram“ einen neuen Link erzeugen.');
			return;
		}
		if (preg_match('#^/stop\b#', $text)) {
			$userId = $this->links->unlinkChat($botId, $chatId);
			$this->reply($bot['token'], $chatId, $userId !== null ? 'Verbindung getrennt. Du bekommst hier keine Hinweise mehr.' : 'Es besteht keine Verbindung.');
			return;
		}

		// Antwort auf die Frage nach dem Ablehnungsgrund
		$replyTo = (string)($msg['reply_to_message']['text'] ?? '');
		if ($text !== '' && str_contains($replyTo, self::REJECT_MARK) && preg_match('/#P(\d+)/', $replyTo, $m)) {
			$userId = $this->links->userForChat($botId, $chatId);
			if ($userId === null) {
				$this->reply($bot['token'], $chatId, 'Bitte zuerst in Nextcloud verbinden.');
				return;
			}
			try {
				$post = $this->posts->reject((int)$m[1], $userId, $text);
				$this->reply($bot['token'], $chatId, '❌ „' . TelegramHtml::escape($post->getTitle()) . '“ abgelehnt. Die Person wurde benachrichtigt.');
			} catch (\Throwable $e) {
				$this->reply($bot['token'], $chatId, 'Nicht abgelehnt: ' . TelegramHtml::escape($e->getMessage()));
			}
			return;
		}

		if ($this->links->userForChat($botId, $chatId) === null) {
			$this->reply($bot['token'], $chatId, 'Dieser Bot sendet Hinweise aus dem Telegram-Planer. Zum Verbinden in Nextcloud unter „Einstellungen → Telegram“ den Link öffnen.');
		}
	}

	private function callback(string $botId, string $token, array $q): void {
		$data = (string)($q['data'] ?? '');
		$chatId = (string)($q['from']['id'] ?? '');
		$userId = $this->links->userForChat($botId, $chatId);
		if (preg_match('/^sg:(\d+):(\d+):(y|n)$/', $data, $sg)) {
			if ($userId === null) {
				$this->answer($token, $q['id'], 'Bitte zuerst in Nextcloud verbinden.', true);
				return;
			}
			try {
				$text = $this->sightings->answerFromTelegram((int)$sg[1], (int)$sg[2], $sg[3] === 'y', $userId, $q, $token);
			} catch (\Throwable $e) {
				$text = mb_substr('Nicht gespeichert: ' . $e->getMessage(), 0, 190);
			}
			$this->answer($token, $q['id'], $text, true);
			return;
		}
		if (!preg_match('/^(ap|rj):(\d+):(\d+):(\d+)$/', $data, $m)) {
			$this->answer($token, $q['id'], '');
			return;
		}
		if ($userId === null) {
			$this->answer($token, $q['id'], 'Bitte zuerst in Nextcloud verbinden.', true);
			return;
		}
		[, $action, $postId, $stage, $updatedAt] = $m;
		try {
			$post = $this->postMapper->findById((int)$postId);
		} catch (\Throwable) {
			$this->answer($token, $q['id'], 'Den Post gibt es nicht mehr.', true);
			$this->closeButtons($token, $q, 'Post gelöscht');
			return;
		}
		if ($post->getApproval() !== Post::PENDING || (int)($post->getApprovalStage() ?? 0) !== (int)$stage || (int)$post->getUpdatedAt() !== (int)$updatedAt) {
			$state = match ($post->getApproval()) {
				Post::APPROVED => 'ist bereits freigegeben',
				Post::REJECTED => 'wurde abgelehnt',
				default => 'wurde inzwischen geändert oder ist in einer anderen Stufe – bitte in Nextcloud ansehen',
			};
			$this->answer($token, $q['id'], 'Der Post ' . $state . '.', true);
			$this->closeButtons($token, $q, 'Nicht mehr aktuell');
			return;
		}
		if ($action === 'ap') {
			try {
				$saved = $this->posts->approve((int)$postId, $userId);
				$done = $saved->getApproval() === Post::APPROVED;
				$this->answer($token, $q['id'], $done ? 'Freigegeben.' : 'Stufe freigegeben.');
				$this->closeButtons($token, $q, ($done ? '✅ Freigegeben' : '☑️ Stufe freigegeben') . ' von ' . $this->access->displayName($userId));
			} catch (\Throwable $e) {
				$this->answer($token, $q['id'], mb_substr($e->getMessage(), 0, 190), true);
			}
			return;
		}
		// Ablehnen: Grund per Antwort erfragen
		$this->answer($token, $q['id'], 'Bitte den Grund als Antwort schreiben.');
		$this->telegram->call($token, 'sendMessage', [
			'chat_id' => $chatId,
			'text' => self::REJECT_MARK . ' von „' . $post->getTitle() . '“ #P' . $post->getId() . ':',
			'reply_markup' => ['force_reply' => true, 'input_field_placeholder' => 'Was soll geändert werden?'],
		]);
	}

	private function closeButtons(string $token, array $q, string $note): void {
		$msg = $q['message'] ?? null;
		if (!is_array($msg)) {
			return;
		}
		try {
			$this->telegram->call($token, 'editMessageReplyMarkup', [
				'chat_id' => $msg['chat']['id'],
				'message_id' => $msg['message_id'],
				'reply_markup' => ['inline_keyboard' => [[['text' => $note, 'callback_data' => 'noop']]]],
			]);
		} catch (\Throwable) {
		}
	}

	private function answer(string $token, string $id, string $text, bool $alert = false): void {
		try {
			$this->telegram->call($token, 'answerCallbackQuery', ['callback_query_id' => $id, 'text' => $text !== '' ? $text : null, 'show_alert' => $alert ?: null]);
		} catch (\Throwable) {
		}
	}

	private function reply(string $token, string $chatId, string $html): void {
		try {
			$this->telegram->call($token, 'sendMessage', ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML']);
		} catch (\Throwable $e) {
			$this->logger->info('Telegram-Planer: Antwort nicht gesendet: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
	}
}
