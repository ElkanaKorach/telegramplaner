<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Schedule;

/**
 * Kalenderrechnung mit fortlaufenden Tagesnummern (Tage seit 1970-01-01, proleptisch gregorianisch).
 * Algorithmen nach Howard Hinnant, ohne Abhängigkeit von der PHP-Erweiterung „calendar“.
 */
final class CivilDate {
	public static function toDays(int $y, int $m, int $d): int {
		$y -= $m <= 2 ? 1 : 0;
		$era = intdiv($y >= 0 ? $y : $y - 399, 400);
		$yoe = $y - $era * 400;
		$doy = intdiv(153 * ($m > 2 ? $m - 3 : $m + 9) + 2, 5) + $d - 1;
		$doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
		return $era * 146097 + $doe - 719468;
	}

	/**
	 * @return array{0:int,1:int,2:int} [Jahr, Monat, Tag]
	 */
	public static function fromDays(int $days): array {
		$z = $days + 719468;
		$era = intdiv($z >= 0 ? $z : $z - 146096, 146097);
		$doe = $z - $era * 146097;
		$yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
		$y = $yoe + $era * 400;
		$doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
		$mp = intdiv(5 * $doy + 2, 153);
		$d = $doy - intdiv(153 * $mp + 2, 5) + 1;
		$m = $mp < 10 ? $mp + 3 : $mp - 9;
		return [$y + ($m <= 2 ? 1 : 0), $m, $d];
	}

	/** ISO-Wochentag: 1 = Montag … 7 = Sonntag */
	public static function weekday(int $days): int {
		return (($days + 3) % 7 + 7) % 7 + 1;
	}

	public static function daysInMonth(int $y, int $m): int {
		return match ($m) {
			2 => (($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0) ? 29 : 28,
			4, 6, 9, 11 => 30,
			default => 31,
		};
	}

	public static function parse(string $ymd): ?int {
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
			return null;
		}
		$y = (int)$m[1];
		$mo = (int)$m[2];
		$d = (int)$m[3];
		if ($mo < 1 || $mo > 12 || $d < 1 || $d > self::daysInMonth($y, $mo)) {
			return null;
		}
		return self::toDays($y, $mo, $d);
	}

	public static function format(int $days): string {
		[$y, $m, $d] = self::fromDays($days);
		return sprintf('%04d-%02d-%02d', $y, $m, $d);
	}

	/** Lokale Tagesnummer eines Zeitstempels in einer Zeitzone. */
	public static function daysOf(int $timestamp, \DateTimeZone $tz): int {
		$dt = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($tz);
		return self::toDays((int)$dt->format('Y'), (int)$dt->format('n'), (int)$dt->format('j'));
	}

	/** Zeitstempel einer lokalen Uhrzeit an einem lokalen Tag. */
	public static function localTimestamp(int $days, int $hour, int $minute, \DateTimeZone $tz): int {
		[$y, $m, $d] = self::fromDays($days);
		$dt = new \DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00', $y, $m, $d, $hour, $minute), $tz);
		return $dt->getTimestamp();
	}
}
