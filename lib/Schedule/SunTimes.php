<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Schedule;

/**
 * Sonnenauf- und -untergang nach den NOAA-Formeln (Genauigkeit ca. ±1 Minute
 * für mittlere Breiten). Bezugshöhe −0,833° (Refraktion + Sonnenradius).
 */
final class SunTimes {
	public const SUNRISE = 'sunrise';
	public const SUNSET = 'sunset';

	/**
	 * Zeitpunkt (Unix, UT) von Sonnenauf-/untergang am lokalen Kalendertag.
	 * Gibt null zurück, wenn die Sonne an diesem Tag nicht auf- bzw. untergeht (Polargebiete).
	 */
	public static function event(int $localDays, float $lat, float $lon, string $event): ?int {
		[$y, $m, $d] = CivilDate::fromDays($localDays);
		// Julianisches Datum von 0 Uhr UT des Kalendertags
		$jd0 = CivilDate::toDays($y, $m, $d) + 2440587.5;

		$rise = $event === self::SUNRISE;
		$minutes = 720.0 - 4.0 * $lon + ($rise ? -360.0 : 360.0);
		for ($i = 0; $i < 3; $i++) {
			$jd = $jd0 + $minutes / 1440.0;
			[$decl, $eqTime] = self::solarParams($jd);
			$cosHa = cos(deg2rad(90.833)) / (cos(deg2rad($lat)) * cos(deg2rad($decl)))
				- tan(deg2rad($lat)) * tan(deg2rad($decl));
			if ($cosHa > 1.0 || $cosHa < -1.0) {
				return null;
			}
			$ha = rad2deg(acos($cosHa));
			$minutes = 720.0 - 4.0 * ($lon + ($rise ? $ha : -$ha)) - $eqTime;
		}

		return (int)round(($jd0 - 2440587.5) * 86400.0 + $minutes * 60.0);
	}

	/**
	 * @return array{0:float,1:float} [Deklination in Grad, Zeitgleichung in Minuten]
	 */
	private static function solarParams(float $jd): array {
		$t = ($jd - 2451545.0) / 36525.0;
		$l0 = fmod(280.46646 + $t * (36000.76983 + $t * 0.0003032), 360.0);
		if ($l0 < 0) {
			$l0 += 360.0;
		}
		$mAnom = 357.52911 + $t * (35999.05029 - 0.0001537 * $t);
		$ecc = 0.016708634 - $t * (0.000042037 + 0.0000001267 * $t);
		$mRad = deg2rad($mAnom);
		$center = sin($mRad) * (1.914602 - $t * (0.004817 + 0.000014 * $t))
			+ sin(2 * $mRad) * (0.019993 - 0.000101 * $t)
			+ sin(3 * $mRad) * 0.000289;
		$trueLong = $l0 + $center;
		$omega = 125.04 - 1934.136 * $t;
		$lambda = $trueLong - 0.00569 - 0.00478 * sin(deg2rad($omega));
		$eps0 = 23.0 + (26.0 + (21.448 - $t * (46.815 + $t * (0.00059 - $t * 0.001813))) / 60.0) / 60.0;
		$eps = $eps0 + 0.00256 * cos(deg2rad($omega));
		$decl = rad2deg(asin(sin(deg2rad($eps)) * sin(deg2rad($lambda))));

		$yv = tan(deg2rad($eps / 2.0)) ** 2;
		$l0r = deg2rad($l0);
		$eqTime = 4.0 * rad2deg(
			$yv * sin(2 * $l0r)
			- 2 * $ecc * sin($mRad)
			+ 4 * $ecc * $yv * sin($mRad) * cos(2 * $l0r)
			- 0.5 * $yv * $yv * sin(4 * $l0r)
			- 1.25 * $ecc * $ecc * sin(2 * $mRad)
		);

		return [$decl, $eqTime];
	}
}
