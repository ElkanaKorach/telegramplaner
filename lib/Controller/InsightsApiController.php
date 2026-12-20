<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use DateTimeZone;
use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\Parasha;
use OCA\TelegramPlaner\Service\AccessService;
use OCA\TelegramPlaner\Service\CalendarService;
use OCA\TelegramPlaner\Service\ChannelService;
use OCA\TelegramPlaner\Service\FeedService;
use OCA\TelegramPlaner\Service\ReportService;
use OCA\TelegramPlaner\Service\SettingsService;
use OCA\TelegramPlaner\Service\SightingService;
use OCA\TelegramPlaner\Service\StatsService;
use OCA\TelegramPlaner\Service\ValidationException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Auswertung, biblischer Kalender (Sichtung, Parascha, Zählung) und Wochenbericht.
 */
class InsightsApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private ChannelService $channels,
		private AccessService $access,
		private StatsService $stats,
		private SightingService $sightings,
		private CalendarService $calendar,
		private ReportService $reports,
		private FeedService $feeds,
		private SettingsService $settings,
	) {
		parent::__construct($request, $logger, $userId);
	}

	// ---- Auswertung -----------------------------------------------------------------

	#[NoAdminRequired]
	public function stats(int $channelId, int $days = 90): JSONResponse {
		return $this->handle(fn () => $this->stats->overview($this->channels->get($channelId, $this->userId), $days));
	}

	#[NoAdminRequired]
	public function bestTime(int $channelId): JSONResponse {
		return $this->handle(fn () => $this->stats->bestHint($this->channels->get($channelId, $this->userId)));
	}

	/** Abonnenten sofort abfragen (z. B. direkt nach dem Update, ohne auf den Hintergrundjob zu warten). */
	#[NoAdminRequired]
	public function refreshMembers(): JSONResponse {
		return $this->handle(fn () => ['channels' => $this->stats->recordMembers(true)]);
	}

	// ---- Kalender -------------------------------------------------------------------

	#[NoAdminRequired]
	public function calendar(int $channelId): JSONResponse {
		return $this->handle(function () use ($channelId) {
			$channel = $this->channels->get($channelId, $this->userId);
			$tz = new DateTimeZone($this->settings->getUserTimezone($this->userId));
			$today = CivilDate::daysOf(time(), $tz);
			$plan = $this->calendar->plan($channel);
			$omerStart = $this->calendar->omerStart(null, $channel, null);
			return [
				'channelId' => $channelId,
				'canEdit' => $this->access->roleFor($channel, $this->userId) === AccessService::OWNER,
				'sighting' => $this->sightings->overview($channel, $this->userId),
				'parasha' => [
					'plan' => $plan,
					'upcoming' => $this->calendar->parashaList($plan, $today, 6),
					'names' => Parasha::NAMES,
					'pairs' => array_map(static fn (int $i) => ['first' => $i, 'label' => Parasha::name([$i, $i + 1])], Parasha::PAIRS),
				],
				'omer' => [
					'start' => $omerStart !== null ? CivilDate::format($omerStart) : null,
					'end' => $omerStart !== null ? CivilDate::format($omerStart + CalendarService::OMER_DAYS - 1) : null,
					'today' => $omerStart !== null && $today >= $omerStart && $today < $omerStart + CalendarService::OMER_DAYS
						? CalendarService::omerSentence($today - $omerStart + 1) : null,
				],
			];
		});
	}

	/** Vorschau eines (noch nicht gespeicherten) Leseplans. */
	#[NoAdminRequired]
	public function parashaPreview(): JSONResponse {
		return $this->handle(function () {
			$plan = Parasha::normalizePlan($this->request->getParam('plan', []));
			$tz = new DateTimeZone($this->settings->getUserTimezone($this->userId));
			$from = CivilDate::parse((string)$this->request->getParam('from', '')) ?? CivilDate::daysOf(time(), $tz);
			return ['upcoming' => $this->calendar->parashaList($plan, $from, max(1, min(60, (int)$this->request->getParam('count', 8))))];
		});
	}

	#[NoAdminRequired]
	public function sightingConfirm(int $channelId, int $id): JSONResponse {
		return $this->handle(function () use ($channelId, $id) {
			$channel = $this->confirmable($channelId);
			$day = CivilDate::parse((string)$this->request->getParam('date', ''));
			if ($day === null) {
				throw new ValidationException('Bitte das Datum des Abends angeben.');
			}
			$month = $this->request->getParam('monthNo');
			$result = $this->sightings->confirm($channel, $id, $day, $this->userId,
				$month === null || $month === '' ? null : (int)$month, (bool)$this->request->getParam('trigger', true));
			return $result + ['sighting' => $this->sightings->overview($channel, $this->userId)];
		});
	}

	#[NoAdminRequired]
	public function sightingDecline(int $channelId, int $id): JSONResponse {
		return $this->handle(function () use ($channelId, $id) {
			$channel = $this->confirmable($channelId);
			$day = CivilDate::parse((string)$this->request->getParam('date', ''));
			if ($day === null) {
				throw new ValidationException('Bitte das Datum des Abends angeben.');
			}
			$this->sightings->decline($channel, $id, $day, $this->userId);
			return ['sighting' => $this->sightings->overview($channel, $this->userId)];
		});
	}

	#[NoAdminRequired]
	public function sightingReset(int $channelId, int $id): JSONResponse {
		return $this->handle(function () use ($channelId, $id) {
			$channel = $this->confirmable($channelId);
			$this->sightings->reset($channel, $id);
			return ['sighting' => $this->sightings->overview($channel, $this->userId)];
		});
	}

	#[NoAdminRequired]
	public function sightingMonth(int $channelId, int $id): JSONResponse {
		return $this->handle(function () use ($channelId, $id) {
			$channel = $this->confirmable($channelId);
			$month = $this->request->getParam('monthNo');
			$this->sightings->setMonth($channel, $id, $month === null || $month === '' ? null : (int)$month);
			return ['sighting' => $this->sightings->overview($channel, $this->userId)];
		});
	}

	private function confirmable(int $channelId): Channel {
		$channel = $this->channels->get($channelId, $this->userId);
		if (!$this->sightings->mayConfirm($channel, $this->userId)) {
			throw new ValidationException('Du darfst die Sichtung für diesen Kanal nicht bestätigen.');
		}
		return $channel;
	}

	// ---- Wochenbericht --------------------------------------------------------------

	#[NoAdminRequired]
	public function report(): JSONResponse {
		return $this->handle(fn () => $this->reports->settingsFor($this->userId));
	}

	#[NoAdminRequired]
	public function saveReport(): JSONResponse {
		return $this->handle(function () {
			$this->reports->saveSettings($this->userId, $this->body());
			return $this->reports->settingsFor($this->userId);
		});
	}

	/** Bericht sofort senden (zum Ausprobieren). */
	#[NoAdminRequired]
	public function sendReport(): JSONResponse {
		return $this->handle(function () {
			$mode = $this->reports->settingsFor($this->userId)['mode'];
			$sent = $this->reports->send($this->userId, $mode === 'off' ? 'both' : $mode, time());
			if (!$sent) {
				throw new ValidationException('Es gibt noch nichts zu berichten – du hast keinen Kanal.');
			}
			return ['sent' => true];
		});
	}

	// ---- Feed -----------------------------------------------------------------------

	/** Vorschau des Feeds für die Einstellungen. */
	#[NoAdminRequired]
	public function feedPreview(int $channelId): JSONResponse {
		return $this->handle(function () use ($channelId) {
			$channel = $this->channels->get($channelId, $this->userId);
			return ['items' => $this->feeds->items($channel, 3), 'urls' => $this->feeds->urls($channel)];
		});
	}
}
