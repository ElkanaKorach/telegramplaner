<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\Location;
use OCA\TelegramPlaner\Schedule\MoonPhases;
use OCA\TelegramPlaner\Schedule\SunTimes;
use OCA\TelegramPlaner\Service\DispatchHealth;
use OCA\TelegramPlaner\Service\DispatchService;
use OCA\TelegramPlaner\Service\SettingsService;
use OCA\TelegramPlaner\Service\ValidationException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class SettingsApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private SettingsService $settings,
		private DispatchService $dispatcher,
		private DispatchHealth $health,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function get(): JSONResponse {
		return $this->handle(fn () => $this->withAstro($this->settings->getUserSettings($this->userId)));
	}

	#[NoAdminRequired]
	public function update(): JSONResponse {
		return $this->handle(function () {
			$this->settings->updateUserSettings($this->userId, $this->body());
			return $this->withAstro($this->settings->getUserSettings($this->userId));
		});
	}

	/**
	 * Sonnenzeiten für Koordinaten vor dem Speichern anzeigen.
	 */
	#[NoAdminRequired]
	public function sunPreview(mixed $latitude = null, mixed $longitude = null): JSONResponse {
		return $this->handle(function () use ($latitude, $longitude) {
			$loc = Location::fromValues($latitude, $longitude);
			if ($loc === null) {
				throw new ValidationException('Ungültige Koordinaten.');
			}
			return $this->sunInfo($loc, $this->settings->getUserTimezone($this->userId));
		});
	}

	/** Nur für Administratoren (ohne NoAdminRequired). */
	public function updateAdmin(): JSONResponse {
		return $this->handle(function () {
			$this->settings->updateAdminSettings($this->body());
			return $this->settings->getAdminSettings();
		});
	}

	/** Nur für Administratoren: fällige Posts sofort senden. */
	public function dispatchNow(): JSONResponse {
		return $this->handle(function () {
			$stats = $this->dispatcher->runDue();
			$stats['health'] = $this->health->status();
			return $stats;
		});
	}

	/** Nur für Administratoren: Zustand des Versands. */
	public function dispatchHealth(): JSONResponse {
		return $this->handle(fn () => $this->health->status());
	}

	/** Nur für Administratoren: hängenden Versand freigeben. */
	public function dispatchRepair(): JSONResponse {
		return $this->handle(function () {
			$done = $this->health->repair();
			$this->health->clearCrash();
			return ['done' => $done, 'health' => $this->health->status()];
		});
	}

	private function withAstro(array $settings): array {
		$loc = $this->settings->getUserLocation($this->userId);
		$tz = $settings['timezone'];
		$settings['sun'] = $loc !== null ? $this->sunInfo($loc, $tz) : null;
		$now = time();
		$settings['moon'] = [
			'new' => MoonPhases::next(MoonPhases::NEW, $now),
			'first' => MoonPhases::next(MoonPhases::FIRST_QUARTER, $now),
			'full' => MoonPhases::next(MoonPhases::FULL, $now),
			'last' => MoonPhases::next(MoonPhases::LAST_QUARTER, $now),
			'current' => MoonPhases::phaseNameAt($now),
		];
		return $settings;
	}

	private function sunInfo(Location $loc, string $timezone): array {
		$tz = new \DateTimeZone($timezone);
		$today = CivilDate::daysOf(time(), $tz);
		return [
			'date' => CivilDate::format($today),
			'sunrise' => SunTimes::event($today, $loc->latitude, $loc->longitude, SunTimes::SUNRISE),
			'sunset' => SunTimes::event($today, $loc->latitude, $loc->longitude, SunTimes::SUNSET),
		];
	}
}
