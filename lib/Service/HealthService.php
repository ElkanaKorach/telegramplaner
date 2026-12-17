<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Telegram\TelegramClient;

/**
 * Tägliche Kanal-Prüfung: gilt der Bot-Token, ist der Bot noch Administrator, hat er die nötigen Rechte?
 */
class HealthService {
	public function __construct(
		private ChannelService $channels,
		private ChannelMapper $channelMapper,
		private PostMapper $posts,
		private TelegramClient $telegram,
		private AccessService $access,
		private NotificationService $notifications,
	) {
	}

	public function checkAll(): int {
		$n = 0;
		foreach ($this->channelMapper->findAllChannels() as $channel) {
			$this->check($channel, true);
			$n++;
		}
		return $n;
	}

	/**
	 * @return array{ok:bool,checkedAt:int,problems:string[],warnings:string[]}
	 */
	public function check(Channel $channel, bool $notify): array {
		$problems = [];
		$warnings = [];
		try {
			$token = $this->channels->getToken($channel);
			$info = $this->channels->check($token, $channel->getChatId(), $channel->getThreadId());
			$m = $info['member'];
			if ($m['status'] !== '' && !$m['canPost']) {
				$problems[] = 'Der Bot darf im Kanal nicht mehr senden. Bitte als Administrator mit „Nachrichten senden“ hinzufügen.';
			}
			$posts = array_filter($this->posts->findByChannels([$channel->getId()]), static fn ($p) => $p->getEnabled());
			$needsPin = $channel->option('index') !== null || array_filter($posts, static fn ($p) => $p->getPin()) !== [];
			$needsEdit = array_filter($posts, static fn ($p) => !empty(($p->option('live') ?? [])['enabled'])) !== [];
			$needsDelete = array_filter($posts, static fn ($p) => (int)$p->option('deleteAfter', 0) > 0) !== [];
			if ($m['status'] !== '' && $m['canPost']) {
				if ($needsPin && !$m['canPin']) {
					$warnings[] = 'Zum Anpinnen fehlt dem Bot das Recht dazu (bei Kanälen „Nachrichten bearbeiten“).';
				}
				if ($needsEdit && !$m['canEdit']) {
					$warnings[] = 'Für sich aktualisierende Countdowns fehlt dem Bot das Recht „Nachrichten bearbeiten“.';
				}
				if ($needsDelete && !$m['canDelete']) {
					$warnings[] = 'Zum automatischen Löschen fehlt dem Bot das Recht „Nachrichten löschen“.';
				}
			}
			foreach ($info['warnings'] as $w) {
				if (!str_starts_with($w, 'Hinweis:')) {
					$warnings[] = $w;
				}
			}
			try {
				$hook = $this->telegram->call($token, 'getWebhookInfo');
				if (!empty($hook['url'])) {
					$warnings[] = 'Für den Bot ist ein Webhook eingerichtet (' . parse_url((string)$hook['url'], PHP_URL_HOST) . '). Freigabe per Knopf und Umfrage-Ergebnisse funktionieren dann nicht.';
				}
			} catch (\Throwable) {
			}
		} catch (ValidationException $e) {
			$problems[] = $e->getMessage();
		} catch (\Throwable $e) {
			$problems[] = 'Prüfung fehlgeschlagen: ' . $e->getMessage();
		}

		$health = ['ok' => $problems === [], 'checkedAt' => time(), 'problems' => $problems, 'warnings' => array_values(array_unique($warnings))];
		$before = $channel->getStateArray()['health'] ?? null;
		$this->channelMapper->mergeState($channel->getId(), ['health' => $health]);

		if ($notify) {
			$recipients = $this->access->usersWithRole($channel, AccessService::MODERATOR);
			if ($problems !== [] && (($before['problems'] ?? []) !== $problems)) {
				$this->notifications->notifyChannel($recipients, 'channel_problem', ['problems' => implode(' ', $problems)], $channel);
			} elseif ($problems === [] && !empty($before['problems'])) {
				$this->notifications->notifyChannel($recipients, 'channel_ok', [], $channel);
			}
		}
		return $health;
	}
}
