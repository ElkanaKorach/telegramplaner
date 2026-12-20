<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\CrescentVisibility;
use OCA\TelegramPlaner\Schedule\Location;
use OCA\TelegramPlaner\Schedule\MoonPhases;
use OCA\TelegramPlaner\Schedule\ScheduleEngine;
use OCA\TelegramPlaner\Schedule\SunTimes;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\IURLGenerator;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Neumond-Sichtung bestätigen: Am Abend der Prognose fragt der Bot die zuständigen Personen per Knopf,
 * ob die erste Sichel gesehen wurde. „Ja“ löst die Posts „nach bestätigter Sichtung“ aus,
 * „Nein“ verschiebt die Frage auf den nächsten Abend.
 *
 * Ablauf je Kanal und Neumond (Zeile in tgp_sightings):
 *  open → asked (Frage ist raus) → seen | declined (für diesen Abend) → asked … → expired
 */
class SightingService {
	public const TABLE = 'tgp_sightings';
	public const DEFAULTS = ['enabled' => false, 'askMinutes' => 30, 'maxEvenings' => 2, 'confirmers' => []];
	/** Bleibt eine Frage bis zum Nachmittag des Folgetags unbeantwortet, gilt der Abend als „nicht gesehen“ */
	private const ANSWER_HOURS = 20;

	public function __construct(
		private Store $store,
		private ChannelMapper $channelMapper,
		private ChannelService $channels,
		private LocationResolver $locations,
		private SettingsService $settings,
		private AccessService $access,
		private TelegramClient $telegram,
		private TelegramLinkService $links,
		private PostMapper $posts,
		private ScheduleEngine $engine,
		private INotificationManager $notifications,
		private IURLGenerator $url,
		private LoggerInterface $logger,
	) {
	}

	// ---- Einstellungen -------------------------------------------------------------

	public function settings(?Channel $channel): array {
		$raw = $channel?->option('sighting');
		return (is_array($raw) ? $raw : []) + self::DEFAULTS;
	}

	/**
	 * @throws ValidationException
	 */
	public function normalize(Channel $channel, mixed $in): ?array {
		if (!is_array($in) || empty($in['enabled'])) {
			return is_array($in) && $in !== [] ? ['enabled' => false] + $this->clean($in) : null;
		}
		if ($this->locations->forChannel((int)$channel->getId(), $channel->getUserId()) === null) {
			throw new ValidationException('Für die Neumond-Sichtung braucht der Kanal einen Standort (Kanal-Einstellungen oder persönliche Einstellungen).');
		}
		return ['enabled' => true] + $this->clean($in);
	}

	private function clean(array $in): array {
		$confirmers = [];
		foreach ((array)($in['confirmers'] ?? []) as $uid) {
			$uid = trim((string)$uid);
			if ($uid !== '') {
				$confirmers[] = mb_substr($uid, 0, 64);
			}
		}
		return [
			'askMinutes' => max(0, min(180, (int)($in['askMinutes'] ?? 30))),
			'maxEvenings' => max(1, min(3, (int)($in['maxEvenings'] ?? 2))),
			'confirmers' => array_values(array_unique(array_slice($confirmers, 0, 20))),
		];
	}

	/** Wer gefragt wird: eingestellte Personen, sonst Eigentümer und alle mit dem Recht „Freigeben“. */
	public function confirmers(Channel $channel): array {
		$own = $this->settings($channel)['confirmers'];
		$allowed = $this->access->usersWithRole($channel, AccessService::EDITOR);
		if (is_array($own) && $own !== []) {
			return array_values(array_intersect($own, $allowed));
		}
		return $this->access->usersWithRole($channel, AccessService::MODERATOR);
	}

	public function mayConfirm(Channel $channel, string $userId): bool {
		return in_array($userId, $this->confirmers($channel), true)
			|| AccessService::atLeast($this->access->roleFor($channel, $userId), AccessService::MODERATOR);
	}

	private function tz(Channel $channel): DateTimeZone {
		return new DateTimeZone($this->settings->getUserTimezone($channel->getUserId()));
	}

	private function location(Channel $channel): ?Location {
		return $this->locations->forChannel((int)$channel->getId(), $channel->getUserId());
	}

	// ---- Ablauf --------------------------------------------------------------------

	/**
	 * Jede Minute: fällige Fragen stellen, unbeantwortete abschließen.
	 *
	 * @return int gesendete Fragen
	 */
	public function tick(int $now): int {
		$asked = 0;
		foreach ($this->channelMapper->findAllChannels() as $channel) {
			$cfg = $this->settings($channel);
			if (empty($cfg['enabled'])) {
				continue;
			}
			try {
				$asked += $this->tickChannel($channel, $cfg, $now);
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Neumond-Sichtung für „' . $channel->getName() . '“: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
		return $asked;
	}

	/** Zeile des aktuellen Neumonds anlegen bzw. laden. */
	public function current(Channel $channel, int $now): ?array {
		$location = $this->location($channel);
		if ($location === null) {
			return null;
		}
		$conj = CrescentVisibility::lastNewMoon($now);
		$row = $this->store->one(self::TABLE, ['channel_id' => (int)$channel->getId(), 'conjunction' => $conj]);
		if ($row !== null) {
			return $row;
		}
		$first = CrescentVisibility::firstEvening($conj, $location->latitude, $location->longitude, $this->tz($channel));
		try {
			$id = $this->store->insert(self::TABLE, [
				'channel_id' => (int)$channel->getId(),
				'conjunction' => $conj,
				'predicted_day' => $first['days'],
				'status' => 'open',
				'asks' => 0,
				'created_at' => $now,
				'updated_at' => $now,
			]);
		} catch (\Throwable) {
			return $this->store->one(self::TABLE, ['channel_id' => (int)$channel->getId(), 'conjunction' => $conj]);
		}
		return $this->store->one(self::TABLE, ['id' => $id]);
	}

	private function tickChannel(Channel $channel, array $cfg, int $now): int {
		$row = $this->current($channel, $now);
		if ($row === null || in_array($row['status'], ['seen', 'expired'], true)) {
			return 0;
		}
		$id = (int)$row['id'];
		if ($row['status'] === 'asked') {
			if ($now < $this->askTime($channel, (int)$row['asked_day'], $cfg) + self::ANSWER_HOURS * 3600) {
				return 0;
			}
			// keine Antwort: wie „nicht gesehen“
			$this->closeQuestions($channel, $row, '⏳ Keine Antwort – ' . $this->shortDate((int)$row['asked_day']));
			$this->store->update(self::TABLE, ['id' => $id], ['status' => 'declined', 'messages' => null, 'updated_at' => $now]);
			$row['status'] = 'declined';
		}
		$day = $row['asked_day'] === null ? (int)$row['predicted_day'] : (int)$row['asked_day'] + 1;
		if ((int)$row['asks'] >= (int)$cfg['maxEvenings']) {
			$this->expire($channel, $row, $now);
			return 0;
		}
		$at = $this->askTime($channel, $day, $cfg);
		if ($now < $at) {
			return 0;
		}
		if ($now > $at + self::ANSWER_HOURS * 3600) {
			// Abend verpasst (z. B. Server aus): als gefragt zählen, nächster Abend
			$this->store->update(self::TABLE, ['id' => $id], ['asked_day' => $day, 'asks' => (int)$row['asks'] + 1, 'status' => 'declined', 'updated_at' => $now]);
			return 0;
		}
		$this->ask($channel, $row, $day, $now);
		return 1;
	}

	private function askTime(Channel $channel, int $day, array $cfg): int {
		$location = $this->location($channel);
		$sunset = $location !== null ? SunTimes::event($day, $location->latitude, $location->longitude, SunTimes::SUNSET) : null;
		$base = $sunset ?? CivilDate::localTimestamp($day, 18, 0, $this->tz($channel));
		return $base + (int)$cfg['askMinutes'] * 60;
	}

	private function ask(Channel $channel, array $row, int $day, int $now): void {
		$location = $this->location($channel);
		$evening = $location !== null ? CrescentVisibility::evening($day, $location->latitude, $location->longitude, (int)$row['conjunction']) : null;
		$tz = $this->tz($channel);
		$lines = [
			'🌙 <b>Neumond-Sichtung</b> – ' . TelegramHtml::escape($channel->getName()),
			'Wurde heute Abend (' . $this->shortDate($day) . ') die erste Mondsichel gesehen?',
		];
		if ($evening !== null) {
			$details = [];
			if ($evening['sunset'] !== null) {
				$details[] = 'Sonnenuntergang ' . $this->clock((int)$evening['sunset'], $tz);
			}
			if ($evening['moonset'] !== null) {
				$details[] = 'Monduntergang ' . $this->clock((int)$evening['moonset'], $tz);
			}
			$lines[] = '<i>Prognose: ' . TelegramHtml::escape((string)$evening['label']) . ($details !== [] ? ' · ' . implode(', ', $details) : '') . '</i>';
		}
		$lines[] = '<a href="' . htmlspecialchars($this->url->linkToRouteAbsolute('telegramplaner.page.indexview', ['view' => 'calendar']), ENT_QUOTES, 'UTF-8') . '">Im Telegram-Planer öffnen</a>';
		$tag = 'sg:' . (int)$row['id'] . ':' . $day;
		$markup = ['inline_keyboard' => [[
			['text' => '🌙 Ja, gesehen', 'callback_data' => $tag . ':y'],
			['text' => '☁️ Nein', 'callback_data' => $tag . ':n'],
		]]];

		$messages = [];
		$users = $this->confirmers($channel);
		try {
			$token = $this->channels->getToken($channel);
			foreach ($this->links->chatsFor($users, TelegramLinkService::botId($token)) as $chatId) {
				try {
					$sent = $this->telegram->call($token, 'sendMessage', [
						'chat_id' => $chatId,
						'text' => implode("\n", $lines),
						'parse_mode' => 'HTML',
						'link_preview_options' => ['is_disabled' => true],
						'reply_markup' => $markup,
					]);
					if (isset($sent['message_id'])) {
						$messages[] = ['chat' => (string)$chatId, 'id' => (int)$sent['message_id']];
					}
				} catch (\Throwable $e) {
					$this->logger->info('Telegram-Planer: Frage zur Sichtung nicht zugestellt: ' . $e->getMessage(), ['app' => Application::APP_ID]);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->info('Telegram-Planer: Bot für die Sichtung nicht verfügbar: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], [
			'status' => 'asked',
			'asked_day' => $day,
			'asks' => (int)$row['asks'] + 1,
			'messages' => $messages !== [] ? json_encode($messages) : null,
			'updated_at' => $now,
		]);
		$this->notify($channel, $users, 'sighting_question', ['date' => $this->shortDate($day)]);
	}

	private function expire(Channel $channel, array $row, int $now): void {
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['status' => 'expired', 'updated_at' => $now]);
		$this->notify($channel, $this->confirmers($channel), 'sighting_expired', [
			'date' => $row['asked_day'] !== null ? $this->shortDate((int)$row['asked_day']) : $this->shortDate((int)$row['predicted_day']),
		]);
		$this->sendText($channel, '🌙 <b>Neumond-Sichtung</b> – ' . TelegramHtml::escape($channel->getName()) . "\n"
			. 'Bisher wurde keine Sichtung bestätigt. Ich frage nicht weiter. Eine spätere Sichtung lässt sich im Telegram-Planer unter „Kalender“ eintragen.');
	}

	// ---- Antworten -----------------------------------------------------------------

	/**
	 * Antwort per Knopf in Telegram.
	 *
	 * @return string Text für die kurze Rückmeldung in Telegram
	 */
	public function answerFromTelegram(int $id, int $day, bool $seen, string $userId, array $query, string $token): string {
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		if ($row === null) {
			return 'Diese Frage gibt es nicht mehr.';
		}
		try {
			$channel = $this->channels->getById((int)$row['channel_id']);
		} catch (NotFoundException) {
			return 'Den Kanal gibt es nicht mehr.';
		}
		if (!$this->mayConfirm($channel, $userId)) {
			return 'Du darfst die Sichtung für diesen Kanal nicht bestätigen.';
		}
		if ($row['status'] !== 'asked' || (int)$row['asked_day'] !== $day) {
			return match ($row['status']) {
				'seen' => 'Die Sichtung ist bereits bestätigt.',
				default => 'Diese Frage ist nicht mehr offen.',
			};
		}
		if ($seen) {
			$this->confirm($channel, $id, $day, $userId, null, true);
			return 'Danke! Der neue Monat ist eingetragen.';
		}
		$this->decline($channel, $id, $day, $userId);
		return 'Danke, ich frage morgen Abend wieder.';
	}

	/**
	 * Sichtung bestätigen.
	 *
	 * @throws ValidationException
	 */
	public function confirm(Channel $channel, int $id, int $day, string $userId, ?int $monthNo, bool $trigger): array {
		$row = $this->store->one(self::TABLE, ['id' => $id, 'channel_id' => (int)$channel->getId()]);
		if ($row === null) {
			throw new ValidationException('Diese Sichtung gibt es nicht.');
		}
		// Abende vom Neumond bis fünf Tage danach (oder der Abend, für den gefragt wurde)
		$conjDay = CivilDate::daysOf((int)$row['conjunction'], $this->tz($channel));
		if ($day < $conjDay || $day > max($conjDay + 5, (int)($row['asked_day'] ?? 0))) {
			throw new ValidationException('Das Datum passt nicht zu diesem Neumond.');
		}
		if ($monthNo === null) {
			$prev = $this->store->one(self::TABLE, ['channel_id' => (int)$channel->getId(), 'status' => 'seen', 'conjunction' => ['<', (int)$row['conjunction']]], ['conjunction' => 'DESC']);
			if ($prev !== null && $prev['month_no'] !== null) {
				$p = (int)$prev['month_no'];
				$monthNo = $p >= 12 ? 1 : $p + 1;
			}
		} elseif ($monthNo < 1 || $monthNo > 13) {
			throw new ValidationException('Der Monat muss zwischen 1 und 13 liegen.');
		}
		$now = time();
		$this->closeQuestions($channel, $row, '✅ Sichel gesehen – bestätigt von ' . $this->access->displayName($userId));
		$this->store->update(self::TABLE, ['id' => $id], [
			'status' => 'seen',
			'seen_day' => $day,
			'asked_day' => $row['asked_day'] ?? $day,
			'month_no' => $monthNo,
			'confirmed_by' => $userId,
			'confirmed_at' => $now,
			'messages' => null,
			'updated_at' => $now,
		]);
		$this->dismiss($channel);
		$triggered = $trigger ? $this->triggerPosts($channel, $day, $now) : 0;
		$this->notify($channel, array_diff($this->confirmers($channel), [$userId]), 'sighting_seen', [
			'date' => $this->shortDate($day),
			'by' => $this->access->displayName($userId),
		]);
		return ['triggered' => $triggered];
	}

	/** „Nicht gesehen“ für einen Abend: nächster Abend wird gefragt (oder Ende). */
	public function decline(Channel $channel, int $id, int $day, string $userId): void {
		$row = $this->store->one(self::TABLE, ['id' => $id, 'channel_id' => (int)$channel->getId()]);
		if ($row === null) {
			return;
		}
		$this->closeQuestions($channel, $row, '☁️ Nicht gesehen (' . $this->shortDate($day) . ') – ' . $this->access->displayName($userId));
		$this->store->update(self::TABLE, ['id' => $id], [
			'status' => 'declined', 'asked_day' => $day, 'messages' => null, 'updated_at' => time(),
		]);
		$this->dismiss($channel);
		if ((int)$row['asks'] >= (int)$this->settings($channel)['maxEvenings']) {
			$this->expire($channel, array_merge($row, ['asked_day' => $day]), time());
		}
	}

	/**
	 * Bestätigung zurücknehmen: noch nicht gesendete Posts „nach bestätigter Sichtung“ warten wieder.
	 */
	public function reset(Channel $channel, int $id): void {
		$row = $this->store->one(self::TABLE, ['id' => $id, 'channel_id' => (int)$channel->getId()]);
		if ($row === null) {
			return;
		}
		$this->store->update(self::TABLE, ['id' => $id], [
			'status' => 'declined', 'seen_day' => null, 'month_no' => null, 'confirmed_by' => null, 'confirmed_at' => null, 'updated_at' => time(),
		]);
		foreach ($this->posts->findByChannels([(int)$channel->getId()]) as $post) {
			if (($post->getScheduleArray()['type'] ?? '') === 'sighting' && $post->getNextRun() !== null && $post->getNextRun() > time()) {
				$this->posts->setNextRun((int)$post->getId(), null);
			}
		}
	}

	/** Monat einer bestätigten Sichtung korrigieren. */
	public function setMonth(Channel $channel, int $id, ?int $monthNo): void {
		if ($monthNo !== null && ($monthNo < 1 || $monthNo > 13)) {
			throw new ValidationException('Der Monat muss zwischen 1 und 13 liegen.');
		}
		$this->store->update(self::TABLE, ['id' => $id, 'channel_id' => (int)$channel->getId()], ['month_no' => $monthNo, 'updated_at' => time()]);
	}

	/**
	 * Posts „nach bestätigter Sichtung“ des Kanals einplanen.
	 */
	public function triggerPosts(Channel $channel, int $seenDay, int $now): int {
		$count = 0;
		foreach ($this->posts->findByChannels([(int)$channel->getId()]) as $post) {
			$s = $post->getScheduleArray();
			if (($s['type'] ?? '') !== 'sighting' || !$post->getEnabled()) {
				continue;
			}
			try {
				$ts = $this->engine->sightingTime($s, $seenDay, $this->locations->forPost($post), $now);
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Post „' . $post->getTitle() . '“ nach der Sichtung nicht einplanbar: ' . $e->getMessage(), ['app' => Application::APP_ID]);
				continue;
			}
			// Zeitpunkt schon vorbei (späte Bestätigung): jetzt senden, aber nichts, was mehr als einen Tag zurückläge
			if ($ts < $now) {
				if ($ts < $now - 86400) {
					continue;
				}
				$ts = $now;
			}
			$this->posts->setNextRun((int)$post->getId(), $ts);
			$count++;
		}
		return $count;
	}

	// ---- Anzeige -------------------------------------------------------------------

	/**
	 * Stand für die Ansicht „Kalender“.
	 */
	public function overview(Channel $channel, string $userId): array {
		$now = time();
		$cfg = $this->settings($channel);
		$tz = $this->tz($channel);
		$location = $this->location($channel);
		$current = $location !== null ? $this->current($channel, $now) : null;
		$history = [];
		foreach ($this->store->select(self::TABLE, ['channel_id' => (int)$channel->getId()], ['conjunction' => 'DESC'], 8) as $row) {
			$history[] = $this->present($row, $tz);
		}
		$next = null;
		if ($location !== null) {
			$conj = MoonPhases::next(MoonPhases::NEW, $now);
			$first = CrescentVisibility::firstEvening($conj, $location->latitude, $location->longitude, $tz);
			$next = ['conjunction' => $conj, 'date' => CivilDate::format($first['days']), 'label' => $first['evening']['label']];
		}
		$waiting = [];
		foreach ($this->posts->findByChannels([(int)$channel->getId()]) as $post) {
			if (($post->getScheduleArray()['type'] ?? '') === 'sighting') {
				$waiting[] = ['id' => $post->getId(), 'title' => $post->getTitle(), 'enabled' => (bool)$post->getEnabled(),
					'nextRun' => $post->getNextRun(), 'summary' => $this->engine->summary($post->getScheduleArray())];
			}
		}
		$users = $this->confirmers($channel);
		try {
			$linked = $this->links->chatsFor($users, TelegramLinkService::botId($this->channels->getToken($channel)));
		} catch (\Throwable) {
			$linked = [];
		}
		return [
			'settings' => $cfg,
			'hasLocation' => $location !== null,
			'current' => $current !== null ? $this->present($current, $tz) : null,
			'next' => $next,
			'history' => $history,
			'posts' => $waiting,
			'confirmers' => array_map(fn ($uid) => ['id' => $uid, 'name' => $this->access->displayName($uid), 'telegram' => isset($linked[$uid])], $users),
			'mayConfirm' => $this->mayConfirm($channel, $userId),
		];
	}

	private function present(array $row, DateTimeZone $tz): array {
		$conjDay = CivilDate::daysOf((int)$row['conjunction'], $tz);
		$days = [];
		for ($d = $conjDay; $d <= $conjDay + 3; $d++) {
			$days[] = CivilDate::format($d);
		}
		return [
			'id' => (int)$row['id'],
			'conjunction' => (int)$row['conjunction'],
			'predicted' => CivilDate::format((int)$row['predicted_day']),
			'status' => (string)$row['status'],
			'askedDay' => $row['asked_day'] !== null ? CivilDate::format((int)$row['asked_day']) : null,
			'asks' => (int)$row['asks'],
			'seenDay' => $row['seen_day'] !== null ? CivilDate::format((int)$row['seen_day']) : null,
			'monthNo' => $row['month_no'] !== null ? (int)$row['month_no'] : null,
			'confirmedBy' => $row['confirmed_by'] !== null ? $this->access->displayName((string)$row['confirmed_by']) : null,
			'confirmedAt' => $row['confirmed_at'] !== null ? (int)$row['confirmed_at'] : null,
			'choices' => $days,
		];
	}

	// ---- Hilfen --------------------------------------------------------------------

	private function closeQuestions(Channel $channel, array $row, string $note): void {
		$messages = json_decode((string)($row['messages'] ?? ''), true);
		if (!is_array($messages) || $messages === []) {
			return;
		}
		try {
			$token = $this->channels->getToken($channel);
		} catch (\Throwable) {
			return;
		}
		foreach ($messages as $m) {
			try {
				$this->telegram->call($token, 'editMessageReplyMarkup', [
					'chat_id' => $m['chat'],
					'message_id' => (int)$m['id'],
					'reply_markup' => ['inline_keyboard' => [[['text' => mb_substr($note, 0, 60), 'callback_data' => 'noop']]]],
				]);
			} catch (\Throwable) {
			}
		}
	}

	private function sendText(Channel $channel, string $html): void {
		try {
			$token = $this->channels->getToken($channel);
		} catch (\Throwable) {
			return;
		}
		foreach ($this->links->chatsFor($this->confirmers($channel), TelegramLinkService::botId($token)) as $chatId) {
			try {
				$this->telegram->call($token, 'sendMessage', ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML']);
			} catch (\Throwable) {
			}
		}
	}

	/** Hinweis in Nextcloud (ohne Telegram – dort kommt die Frage mit Knöpfen). */
	private function notify(Channel $channel, array $userIds, string $subject, array $params): void {
		foreach (array_unique($userIds) as $uid) {
			try {
				$n = $this->notifications->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($uid)
					->setDateTime(new \DateTime())
					->setObject('sighting', (string)$channel->getId())
					->setSubject($subject, $params + ['channel' => $channel->getName()]);
				$this->notifications->notify($n);
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Hinweis zur Sichtung nicht gespeichert: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}

	private function dismiss(Channel $channel): void {
		try {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)->setObject('sighting', (string)$channel->getId())->setSubject('sighting_question');
			$this->notifications->markProcessed($n);
		} catch (\Throwable) {
		}
	}

	private function shortDate(int $days): string {
		[$y, $m, $d] = CivilDate::fromDays($days);
		$wd = ScheduleEngine::WEEKDAYS[CivilDate::weekday($days)];
		return $wd . ', ' . $d . '. ' . ScheduleEngine::MONTHS[$m] . ' ' . $y;
	}

	private function clock(int $ts, DateTimeZone $tz): string {
		return (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('H:i');
	}

	public function deleteChannel(int $channelId): void {
		$this->store->delete(self::TABLE, ['channel_id' => $channelId]);
	}
}
