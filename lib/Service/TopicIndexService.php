<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCA\TelegramPlaner\Telegram\TelegramHtml;

/**
 * Angepinntes Inhaltsverzeichnis: gesendete Posts nach Themen mit Links, aktualisiert sich nach jedem Versand.
 */
class TopicIndexService {
	private const PER_TOPIC = 8;

	public function __construct(
		private LogEntryMapper $log,
		private ChannelMapper $channelMapper,
		private ChannelService $channels,
		private TelegramClient $telegram,
	) {
	}

	public function enabled(Channel $channel): bool {
		return !empty(($channel->option('index') ?? [])['enabled']);
	}

	/**
	 * Text des Verzeichnisses.
	 */
	public function build(Channel $channel): string {
		$title = trim((string)(($channel->option('index') ?? [])['title'] ?? '')) ?: '📚 Inhaltsverzeichnis';
		$groups = [];
		foreach ($this->log->findSent($channel->getId(), 0, time() + 60, true) as $entry) {
			$topics = json_decode((string)$entry->getTopics(), true) ?: [];
			$ids = json_decode((string)$entry->getMessageIds(), true) ?: [$entry->getMessageId()];
			$link = TextTools::messageLink($entry->getChatId(), isset($ids[0]) ? (int)$ids[0] : null);
			foreach ($topics as $topic) {
				$groups[$topic][] = [
					'title' => (string)$entry->getPostTitle(),
					'link' => $link,
					'date' => date('d.m.Y', $entry->getSentAt()),
				];
			}
		}
		uksort($groups, 'strnatcasecmp');
		$lines = ['<b>' . TelegramHtml::escape($title) . '</b>'];
		foreach ($groups as $topic => $entries) {
			$lines[] = '';
			$lines[] = '<b>' . TelegramHtml::escape((string)$topic) . '</b>';
			foreach (array_slice(array_reverse($entries), 0, self::PER_TOPIC) as $e) {
				$label = TelegramHtml::escape($e['title']);
				$lines[] = '• ' . ($e['link'] !== null ? '<a href="' . htmlspecialchars($e['link'], ENT_QUOTES, 'UTF-8') . '">' . $label . '</a>' : $label) . ' (' . $e['date'] . ')';
			}
		}
		if (count($lines) === 1) {
			$lines[] = '';
			$lines[] = 'Noch keine Beiträge mit Themen.';
		}
		// Telegram erlaubt 4096 Zeichen: von hinten kürzen
		while (count($lines) > 3 && TelegramHtml::visibleLength(implode("\n", $lines)) > 4000) {
			array_pop($lines);
		}
		return implode("\n", $lines);
	}

	/**
	 * Verzeichnis senden (beim ersten Mal anpinnen) oder bearbeiten.
	 *
	 * @throws TelegramException|ValidationException
	 */
	public function refresh(Channel $channel): int {
		$token = $this->channels->getToken($channel);
		$text = $this->build($channel);
		$state = $channel->getStateArray();
		$messageId = isset($state['indexMessageId']) ? (int)$state['indexMessageId'] : null;
		if ($messageId !== null) {
			try {
				$this->telegram->call($token, 'editMessageText', [
					'chat_id' => $channel->getChatId(),
					'message_id' => $messageId,
					'text' => $text,
					'parse_mode' => 'HTML',
					'link_preview_options' => ['is_disabled' => true],
				]);
				return $messageId;
			} catch (TelegramException $e) {
				$m = strtolower($e->getMessage());
				if (str_contains($m, 'not modified')) {
					return $messageId;
				}
				if (!str_contains($m, 'not found') && !str_contains($m, 'message to edit')) {
					throw $e;
				}
			}
		}
		$sent = $this->telegram->call($token, 'sendMessage', [
			'chat_id' => $channel->getChatId(),
			'message_thread_id' => $channel->getThreadId(),
			'text' => $text,
			'parse_mode' => 'HTML',
			'disable_notification' => true,
			'link_preview_options' => ['is_disabled' => true],
		]);
		$messageId = (int)$sent['message_id'];
		try {
			$this->telegram->call($token, 'pinChatMessage', ['chat_id' => $channel->getChatId(), 'message_id' => $messageId, 'disable_notification' => true]);
		} catch (TelegramException) {
			// ohne Anpinnrecht bleibt das Verzeichnis eine normale Nachricht
		}
		$this->channelMapper->mergeState($channel->getId(), ['indexMessageId' => $messageId]);
		return $messageId;
	}
}
