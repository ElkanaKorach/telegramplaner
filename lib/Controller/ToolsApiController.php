<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use DateTimeZone;
use OCA\TelegramPlaner\Schedule\CrescentVisibility;
use OCA\TelegramPlaner\Service\ArchiveService;
use OCA\TelegramPlaner\Service\BackupService;
use OCA\TelegramPlaner\Service\ChannelService;
use OCA\TelegramPlaner\Service\DayViewService;
use OCA\TelegramPlaner\Service\EventService;
use OCA\TelegramPlaner\Service\HealthService;
use OCA\TelegramPlaner\Service\ImportService;
use OCA\TelegramPlaner\Service\LocationResolver;
use OCA\TelegramPlaner\Service\PlaceService;
use OCA\TelegramPlaner\Service\SeriesService;
use OCA\TelegramPlaner\Service\SettingsService;
use OCA\TelegramPlaner\Service\TemplateService;
use OCA\TelegramPlaner\Service\TopicIndexService;
use OCA\TelegramPlaner\Service\ValidationException;
use OCA\TelegramPlaner\Service\ValuesService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Werkzeuge: Tagesvorschau, Sichel-Prognose, Reihen, Vorlagen, Ereignisse, Orte, Tabellen-Import,
 * Kanal-Prüfung, Inhaltsverzeichnis, Archiv sowie Export/Import/Sicherung (nur Verwaltung).
 */
class ToolsApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private DayViewService $dayView,
		private SeriesService $series,
		private TemplateService $templates,
		private EventService $events,
		private PlaceService $places,
		private ImportService $import,
		private ChannelService $channels,
		private HealthService $health,
		private TopicIndexService $index,
		private ValuesService $values,
		private ArchiveService $archive,
		private BackupService $backup,
		private SettingsService $settings,
		private LocationResolver $locations,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function day(string $date = '', ?int $channelId = null): JSONResponse {
		return $this->handle(fn () => $this->dayView->day($this->userId, $date !== '' ? $date : date('Y-m-d'), $channelId));
	}

	#[NoAdminRequired]
	public function crescent(?int $channelId = null, int $count = 3): JSONResponse {
		return $this->handle(function () use ($channelId, $count) {
			$location = $channelId !== null ? $this->locations->forChannel($channelId, $this->userId) : $this->settings->getUserLocation($this->userId);
			if ($location === null) {
				throw new ValidationException('Für die Sichel-Prognose bitte in den Einstellungen einen Standort angeben.');
			}
			$tz = new DateTimeZone($this->settings->getUserTimezone($this->userId));
			return [
				'location' => ['name' => $location->name, 'latitude' => $location->latitude, 'longitude' => $location->longitude],
				'timezone' => $tz->getName(),
				'months' => CrescentVisibility::forecast(time(), max(1, min(12, $count)), $location->latitude, $location->longitude, $tz),
				'labels' => CrescentVisibility::LABELS,
			];
		});
	}

	// ---- Reihen ---------------------------------------------------------------------------

	#[NoAdminRequired]
	public function series(): JSONResponse {
		return $this->handle(fn () => $this->series->list($this->userId));
	}

	#[NoAdminRequired]
	public function saveSeries(?int $id = null): JSONResponse {
		return $this->handle(fn () => $this->series->save($this->userId, ['id' => $id] + $this->body()));
	}

	#[NoAdminRequired]
	public function deleteSeries(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->series->delete($id, $this->userId);
			return ['ok' => true];
		});
	}

	// ---- Vorlagen ---------------------------------------------------------------------------

	#[NoAdminRequired]
	public function templates(): JSONResponse {
		return $this->handle(fn () => $this->templates->list($this->userId));
	}

	#[NoAdminRequired]
	public function saveTemplate(?int $id = null): JSONResponse {
		return $this->handle(fn () => $this->templates->save($this->userId, ['id' => $id] + $this->body()));
	}

	#[NoAdminRequired]
	public function deleteTemplate(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->templates->delete($id, $this->userId);
			return ['ok' => true];
		});
	}

	// ---- Ereignisse ------------------------------------------------------------------------

	#[NoAdminRequired]
	public function events(): JSONResponse {
		return $this->handle(fn () => $this->events->list($this->userId));
	}

	#[NoAdminRequired]
	public function event(int $id): JSONResponse {
		return $this->handle(fn () => $this->events->get($id, $this->userId));
	}

	#[NoAdminRequired]
	public function eventDefaults(bool $location = false, bool $link = false): JSONResponse {
		return $this->handle(fn () => EventService::defaultStages($location, $link));
	}

	#[NoAdminRequired]
	public function createEvent(): JSONResponse {
		return $this->handle(fn () => $this->events->create($this->userId, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function updateEvent(int $id): JSONResponse {
		return $this->handle(fn () => $this->events->update($id, $this->userId, $this->body()));
	}

	#[NoAdminRequired]
	public function deleteEvent(int $id, bool $withPosts = true): JSONResponse {
		return $this->handle(function () use ($id, $withPosts) {
			$this->events->delete($id, $this->userId, $withPosts);
			return ['ok' => true];
		});
	}

	// ---- Orte ---------------------------------------------------------------------------------

	#[NoAdminRequired]
	public function places(): JSONResponse {
		return $this->handle(fn () => $this->places->list($this->userId));
	}

	#[NoAdminRequired]
	public function savePlace(): JSONResponse {
		return $this->handle(fn () => $this->places->save($this->userId, $this->body()));
	}

	#[NoAdminRequired]
	public function deletePlace(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->places->delete($id, $this->userId);
			return ['ok' => true];
		});
	}

	// ---- Jahresplanung per Tabelle -----------------------------------------------------------

	#[NoAdminRequired]
	public function importPosts(bool $commit = false): JSONResponse {
		return $this->handle(fn () => $this->import->run($this->userId, $this->body(), $commit));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function importTemplate(): Response {
		return new DataDownloadResponse(ImportService::template(), 'Jahresplanung-Vorlage.csv', 'text/csv; charset=utf-8');
	}

	// ---- Kanal --------------------------------------------------------------------------------

	#[NoAdminRequired]
	public function channelHealth(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$channel = $this->channels->get($id, $this->userId);
			return $this->health->check($channel, false);
		});
	}

	#[NoAdminRequired]
	public function channelIndex(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$channel = $this->channels->getOwned($id, $this->userId);
			return ['messageId' => $this->index->refresh($channel)];
		});
	}

	#[NoAdminRequired]
	public function valuesPreview(?int $fileId = null, string $path = '', ?int $channelId = null): JSONResponse {
		return $this->handle(function () use ($fileId, $path, $channelId) {
			if ($channelId !== null && $fileId === null && $path === '') {
				$channel = $this->channels->get($channelId, $this->userId);
				$ref = $channel->option('valuesFile');
				if (!is_array($ref)) {
					return [];
				}
				return $this->values->preview((string)$ref['owner'], $ref['fileId'] ?? null, $ref['path'] ?? null);
			}
			return $this->values->preview($this->userId, $fileId, $path);
		});
	}

	// ---- Archiv ---------------------------------------------------------------------------------

	#[NoAdminRequired]
	public function archive(int $channelId, int $year, bool $save = true): Response {
		if ($save) {
			return $this->handle(fn () => $this->archive->save($this->userId, $channelId, $year));
		}
		try {
			$pdf = $this->archive->build((string)$this->userId, $channelId, $year);
		} catch (\Throwable $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataDownloadResponse($pdf['content'], $pdf['name'], 'application/pdf');
	}

	// ---- Verwaltung: Export, Import, Sicherung ------------------------------------------------

	public function export(string $tokens = 'password', string $password = '', bool $history = true, bool $save = false): Response {
		if ($save) {
			return $this->handle(fn () => ['path' => $this->backup->saveExport((string)$this->userId, $tokens, $password, $history)]);
		}
		try {
			$json = $this->backup->exportJson($tokens, $password, $history);
		} catch (ValidationException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataDownloadResponse($json, 'telegramplaner-export-' . date('Y-m-d') . '.json', 'application/json');
	}

	public function importAll(string $path = '', string $password = '', bool $pausePosts = true): JSONResponse {
		return $this->handle(fn () => $this->backup->import($this->backup->readFile((string)$this->userId, $path), (string)$this->userId, $password, $pausePosts));
	}

	public function backupNow(): JSONResponse {
		return $this->handle(function () {
			$path = $this->backup->backup(true);
			$settings = $this->settings->getBackupSettings();
			if ($path === null) {
				throw new ValidationException('Die Sicherung ist fehlgeschlagen: ' . ($settings['lastError'] ?: 'unbekannter Fehler'));
			}
			return ['path' => $path, 'backup' => $settings];
		});
	}
}
