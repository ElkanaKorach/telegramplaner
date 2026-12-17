<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Schedule;

/**
 * Exakte Zeitpunkte der Hauptmondphasen nach Jean Meeus, „Astronomical Algorithms“, Kap. 49.
 * Genauigkeit im Bereich weniger Sekunden bis etwa einer Minute.
 */
final class MoonPhases {
	public const NEW = 'new';
	public const FIRST_QUARTER = 'first';
	public const FULL = 'full';
	public const LAST_QUARTER = 'last';

	public const PHASES = [self::NEW, self::FIRST_QUARTER, self::FULL, self::LAST_QUARTER];

	private const FRACTION = [
		self::NEW => 0.0,
		self::FIRST_QUARTER => 0.25,
		self::FULL => 0.5,
		self::LAST_QUARTER => 0.75,
	];

	/** Mittlere Lunationsnummer (k = 0 ist der Neumond vom 6. Januar 2000). */
	public static function lunationAt(int $timestamp): int {
		$jd = $timestamp / 86400.0 + 2440587.5;
		return (int)floor(($jd - 2451550.09766) / 29.530588861);
	}

	/** Unix-Zeitstempel (UT) der Phase in Lunation k. */
	public static function phaseTimestamp(int $lunation, string $phase): int {
		$jde = self::phaseJde($lunation + self::FRACTION[$phase], $phase);
		$unixTt = ($jde - 2440587.5) * 86400.0;
		$year = 1970 + $unixTt / 31556952.0;
		return (int)round($unixTt - self::deltaT($year));
	}

	/**
	 * Alle Phasen eines Typs im Zeitraum [from, to].
	 *
	 * @return int[]
	 */
	public static function between(string $phase, int $from, int $to): array {
		$result = [];
		$k = self::lunationAt($from) - 1;
		while (true) {
			$ts = self::phaseTimestamp($k, $phase);
			if ($ts > $to) {
				break;
			}
			if ($ts >= $from) {
				$result[] = $ts;
			}
			$k++;
		}
		return $result;
	}

	/** Nächster Zeitpunkt der Phase strikt nach $after. */
	public static function next(string $phase, int $after): int {
		$k = self::lunationAt($after) - 1;
		while (true) {
			$ts = self::phaseTimestamp($k, $phase);
			if ($ts > $after) {
				return $ts;
			}
			$k++;
		}
	}

	/** Mondalter in Tagen (0 = Neumond) als grobe Angabe für die Anzeige. */
	public static function phaseNameAt(int $timestamp): string {
		$k = self::lunationAt($timestamp) - 1;
		$events = [];
		for ($i = 0; $i < 3; $i++) {
			foreach (self::PHASES as $p) {
				$events[] = [self::phaseTimestamp($k + $i, $p), $p];
			}
		}
		usort($events, static fn ($a, $b) => $a[0] <=> $b[0]);
		$current = self::NEW;
		$prevTs = 0;
		foreach ($events as [$ts, $p]) {
			if ($ts <= $timestamp) {
				$current = $p;
				$prevTs = $ts;
			}
		}
		// Innerhalb von 12 Stunden um das Ereignis gilt die Hauptphase selbst
		if ($timestamp - $prevTs < 43200) {
			return $current;
		}
		return match ($current) {
			self::NEW => 'waxing_crescent',
			self::FIRST_QUARTER => 'waxing_gibbous',
			self::FULL => 'waning_gibbous',
			default => 'waning_crescent',
		};
	}

	private static function phaseJde(float $k, string $phase): float {
		$t = $k / 1236.85;
		$t2 = $t * $t;
		$t3 = $t2 * $t;
		$t4 = $t3 * $t;

		$jde = 2451550.09766 + 29.530588861 * $k + 0.00015437 * $t2 - 0.000000150 * $t3 + 0.00000000073 * $t4;

		$e = 1 - 0.002516 * $t - 0.0000074 * $t2;
		$m = deg2rad(fmod(2.5534 + 29.10535670 * $k - 0.0000014 * $t2 - 0.00000011 * $t3, 360));
		$mp = deg2rad(fmod(201.5643 + 385.81693528 * $k + 0.0107582 * $t2 + 0.00001238 * $t3 - 0.000000058 * $t4, 360));
		$f = deg2rad(fmod(160.7108 + 390.67050284 * $k - 0.0016118 * $t2 - 0.00000227 * $t3 + 0.000000011 * $t4, 360));
		$om = deg2rad(fmod(124.7746 - 1.56375588 * $k + 0.0020672 * $t2 + 0.00000215 * $t3, 360));

		if ($phase === self::NEW || $phase === self::FULL) {
			$c = $phase === self::NEW
				? [-0.40720, 0.17241, 0.01608, 0.01039, 0.00739, -0.00514, 0.00208]
				: [-0.40614, 0.17302, 0.01614, 0.01043, 0.00734, -0.00515, 0.00209];
			$corr = $c[0] * sin($mp)
				+ $c[1] * $e * sin($m)
				+ $c[2] * sin(2 * $mp)
				+ $c[3] * sin(2 * $f)
				+ $c[4] * $e * sin($mp - $m)
				+ $c[5] * $e * sin($mp + $m)
				+ $c[6] * $e * $e * sin(2 * $m)
				- 0.00111 * sin($mp - 2 * $f)
				- 0.00057 * sin($mp + 2 * $f)
				+ 0.00056 * $e * sin(2 * $mp + $m)
				- 0.00042 * sin(3 * $mp)
				+ 0.00042 * $e * sin($m + 2 * $f)
				+ 0.00038 * $e * sin($m - 2 * $f)
				- 0.00024 * $e * sin(2 * $mp - $m)
				- 0.00017 * sin($om)
				- 0.00007 * sin($mp + 2 * $m)
				+ 0.00004 * sin(2 * $mp - 2 * $f)
				+ 0.00004 * sin(3 * $m)
				+ 0.00003 * sin($mp + $m - 2 * $f)
				+ 0.00003 * sin(2 * $mp + 2 * $f)
				- 0.00003 * sin($mp + $m + 2 * $f)
				+ 0.00003 * sin($mp - $m + 2 * $f)
				- 0.00002 * sin($mp - $m - 2 * $f)
				- 0.00002 * sin(3 * $mp + $m)
				+ 0.00002 * sin(4 * $mp);
		} else {
			$corr = -0.62801 * sin($mp)
				+ 0.17172 * $e * sin($m)
				- 0.01183 * $e * sin($mp + $m)
				+ 0.00862 * sin(2 * $mp)
				+ 0.00804 * sin(2 * $f)
				+ 0.00454 * $e * sin($mp - $m)
				+ 0.00204 * $e * $e * sin(2 * $m)
				- 0.00180 * sin($mp - 2 * $f)
				- 0.00070 * sin($mp + 2 * $f)
				- 0.00040 * sin(3 * $mp)
				- 0.00034 * $e * sin(2 * $mp - $m)
				+ 0.00032 * $e * sin($m + 2 * $f)
				+ 0.00032 * $e * sin($m - 2 * $f)
				- 0.00028 * $e * $e * sin($mp + 2 * $m)
				+ 0.00027 * $e * sin(2 * $mp + $m)
				- 0.00017 * sin($om)
				- 0.00005 * sin($mp - $m - 2 * $f)
				+ 0.00004 * sin(2 * $mp + 2 * $f)
				- 0.00004 * sin($mp + $m + 2 * $f)
				+ 0.00004 * sin($mp - 2 * $m)
				+ 0.00003 * sin($mp + $m - 2 * $f)
				+ 0.00003 * sin(3 * $m)
				+ 0.00002 * sin(2 * $mp - 2 * $f)
				+ 0.00002 * sin($mp - $m + 2 * $f)
				- 0.00002 * sin(3 * $mp + $m);
			$w = 0.00306 - 0.00038 * $e * cos($m) + 0.00026 * cos($mp)
				- 0.00002 * cos($mp - $m) + 0.00002 * cos($mp + $m) + 0.00002 * cos(2 * $f);
			$corr += $phase === self::FIRST_QUARTER ? $w : -$w;
		}

		$a = [
			299.77 + 0.107408 * $k - 0.009173 * $t2,
			251.88 + 0.016321 * $k,
			251.83 + 26.651886 * $k,
			349.42 + 36.412478 * $k,
			84.66 + 18.206239 * $k,
			141.74 + 53.303771 * $k,
			207.14 + 2.453732 * $k,
			154.84 + 7.306860 * $k,
			34.52 + 27.261239 * $k,
			207.19 + 0.121824 * $k,
			291.34 + 1.844379 * $k,
			161.72 + 24.198154 * $k,
			239.56 + 25.513099 * $k,
			331.55 + 3.592518 * $k,
		];
		$coef = [0.000325, 0.000165, 0.000164, 0.000126, 0.000110, 0.000062, 0.000060,
			0.000056, 0.000047, 0.000042, 0.000040, 0.000037, 0.000035, 0.000023];
		$planetary = 0.0;
		foreach ($a as $i => $deg) {
			$planetary += $coef[$i] * sin(deg2rad(fmod($deg, 360)));
		}

		return $jde + $corr + $planetary;
	}

	/** ΔT = TT − UT in Sekunden (Polynome nach Espenak/Meeus). */
	private static function deltaT(float $year): float {
		if ($year >= 2005 && $year < 2050) {
			$t = $year - 2000;
			// an gemessene Werte angepasst (2026 ≈ 69 s)
			return 62.92 + 0.32217 * $t + 0.005589 * $t * $t - 7.0 * min(1.0, max(0.0, ($year - 2015) / 10));
		}
		if ($year >= 2050 && $year < 2150) {
			return -20 + 32 * (($year - 1820) / 100) ** 2 - 0.5628 * (2150 - $year);
		}
		if ($year >= 1986 && $year < 2005) {
			$t = $year - 2000;
			return 63.86 + 0.3345 * $t - 0.060374 * $t ** 2 + 0.0017275 * $t ** 3 + 0.000651814 * $t ** 4 + 0.00002373599 * $t ** 5;
		}
		if ($year >= 1961 && $year < 1986) {
			$t = $year - 1975;
			return 45.45 + 1.067 * $t - $t * $t / 260 - $t ** 3 / 718;
		}
		$u = ($year - 1820) / 100;
		return -20 + 32 * $u * $u;
	}
}
