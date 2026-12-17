<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\CrescentVisibility;
use OCA\TelegramPlaner\Schedule\Location;
use OCA\TelegramPlaner\Schedule\MoonPhases;
use OCA\TelegramPlaner\Schedule\SunTimes;

/**
 * {countdown:ZIEL} – Restzeit bis zu einem Zeitpunkt. Gesendete Posts mit Countdown werden regelmäßig aktualisiert.
 * Ziele: schabbat, sonnenuntergang, sonnenaufgang, neumond, vollmond, sichel, ereignis, „2026-12-24 18:00“ oder „2026-12-24“.
 */
class CountdownService {
	public const PATTERN = '/\{countdown:([^{}]{1,40})\}/u';

	public static function has(string $text): bool {
		return (bool)preg_match(self::PATTERN, $text);
	}

	/**
	 * Countdowns im Text zum Zeitpunkt $now ersetzen.
	 *
	 * @return array{text:string,until:?int} until = spätestes Ziel (danach sind keine Änderungen mehr nötig)
	 */
	public function apply(string $text, int $now, ?Location $location, string $timezone, ?int $eventStart = null): array {
		$tz = new DateTimeZone($timezone);
		$until = null;
		$out = preg_replace_callback(self::PATTERN, function (array $m) use ($now, $location, $tz, $eventStart, &$until) {
			$target = $this->target(trim($m[1]), $now, $location, $tz, $eventStart);
			if ($target === null) {
				return $m[0];
			}
			$until = max($until ?? 0, $target);
			return self::remaining($target - $now);
		}, $text) ?? $text;
		return ['text' => $out, 'until' => $until];
	}

	public static function remaining(int $seconds): string {
		if ($seconds <= 0) {
			return '0 Minuten';
		}
		$minutes = (int)ceil($seconds / 60);
		$days = intdiv($minutes, 1440);
		$hours = intdiv($minutes % 1440, 60);
		$mins = $minutes % 60;
		$part = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
		if ($days > 0) {
			return $part($days, 'Tag', 'Tage') . ($hours > 0 ? ' ' . $part($hours, 'Stunde', 'Stunden') : '');
		}
		if ($hours > 0) {
			return $part($hours, 'Stunde', 'Stunden') . ($mins > 0 ? ' ' . $part($mins, 'Minute', 'Minuten') : '');
		}
		return $part($mins, 'Minute', 'Minuten');
	}

	public function target(string $what, int $now, ?Location $location, DateTimeZone $tz, ?int $eventStart): ?int {
		$key = mb_strtolower($what);
		$today = CivilDate::daysOf($now, $tz);
		$sunset = function (int $days) use ($location, $tz): int {
			if ($location !== null) {
				$ts = SunTimes::event($days, $location->latitude, $location->longitude, SunTimes::SUNSET);
				if ($ts !== null) {
					return $ts;
				}
			}
			return CivilDate::localTimestamp($days, 18, 0, $tz);
		};
		switch ($key) {
			case 'schabbat':
			case 'sabbat':
				// Freitag Sonnenuntergang; während des Schabbats ist das Ziel erreicht
				$weekday = CivilDate::weekday($today);
				$friday = $today + (5 - $weekday);
				if ($weekday === 6) {
					$friday = $today - 1;
				} elseif ($weekday === 7) {
					$friday = $today + 5;
				}
				$start = $sunset($friday);
				if ($now >= $start && $now < $sunset($friday + 1)) {
					return $start;
				}
				return $now < $start ? $start : $sunset($friday + 7);
			case 'sonnenuntergang':
				return $sunset($today);
			case 'sonnenaufgang':
				if ($location === null) {
					return CivilDate::localTimestamp($today, 6, 0, $tz);
				}
				return SunTimes::event($today, $location->latitude, $location->longitude, SunTimes::SUNRISE);
			case 'neumond':
				return MoonPhases::next(MoonPhases::NEW, $now - 60);
			case 'vollmond':
				return MoonPhases::next(MoonPhases::FULL, $now - 60);
			case 'sichel':
				if ($location === null) {
					return null;
				}
				$conj = CrescentVisibility::lastNewMoon($now);
				$first = CrescentVisibility::firstEvening($conj, $location->latitude, $location->longitude, $tz);
				$ts = $first['evening']['sunset'] ?? null;
				if ($ts !== null && $ts > $now - 86400) {
					return $ts;
				}
				$next = MoonPhases::next(MoonPhases::NEW, $now);
				return CrescentVisibility::firstEvening($next, $location->latitude, $location->longitude, $tz)['evening']['sunset'] ?? null;
			case 'ereignis':
				return $eventStart;
		}
		if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{1,2}):(\d{2}))?$/', $key, $m)) {
			$days = CivilDate::parse($m[1]);
			if ($days === null) {
				return null;
			}
			return CivilDate::localTimestamp($days, (int)($m[2] ?? 0), (int)($m[3] ?? 0), $tz);
		}
		return null;
	}
}
