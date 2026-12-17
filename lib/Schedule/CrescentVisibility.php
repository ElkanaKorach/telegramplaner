<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Schedule;

/**
 * Prognose, ob die junge Mondsichel am Abend sichtbar ist (Kriterium nach B. D. Yallop, 1997/98, NAO Technical Note 69).
 *
 * Berechnet für den Abend eines Kalendertags: Sonnenuntergang, Monduntergang, „beste Zeit“
 * (Sonnenuntergang + 4/9 der Zeitspanne bis Monduntergang), Bogen der Sichtbarkeit (ARCV),
 * Sichelbreite (W') und daraus den Wert q mit den Klassen A–F.
 */
final class CrescentVisibility {
	public const LABELS = [
		'A' => 'mit bloßem Auge leicht sichtbar',
		'B' => 'bei klarem Himmel mit bloßem Auge sichtbar',
		'C' => 'zuerst mit Fernglas zu finden, dann eventuell mit bloßem Auge',
		'D' => 'nur mit Fernglas oder Teleskop sichtbar',
		'E' => 'auch mit Teleskop nicht sichtbar',
		'F' => 'nicht sichtbar (zu nah an der Sonne)',
		'X' => 'nicht sichtbar – der Mond geht vor der Sonne unter',
		'N' => 'nicht sichtbar – Neumond ist erst nach Sonnenuntergang',
	];
	/** Reihenfolge von gut nach schlecht */
	public const ORDER = ['A', 'B', 'C', 'D', 'E', 'F', 'X', 'N'];

	private const DELTA_T = 70.0;

	/**
	 * Sichtbarkeit am Abend des lokalen Kalendertags $days.
	 *
	 * @return array{date:string,sunset:?int,moonset:?int,lagMinutes:?int,bestTime:?int,ageHours:?float,
	 *               moonAltitude:?float,elongation:?float,arcv:?float,width:?float,q:?float,code:string,label:string}
	 */
	public static function evening(int $days, float $lat, float $lon, ?int $conjunction = null): array {
		$result = [
			'date' => CivilDate::format($days), 'sunset' => null, 'moonset' => null, 'lagMinutes' => null,
			'bestTime' => null, 'ageHours' => null, 'moonAltitude' => null, 'elongation' => null,
			'arcv' => null, 'width' => null, 'q' => null, 'code' => 'X', 'label' => self::LABELS['X'],
		];
		$sunset = SunTimes::event($days, $lat, $lon, SunTimes::SUNSET);
		if ($sunset === null) {
			return $result;
		}
		$result['sunset'] = $sunset;
		if ($conjunction === null) {
			$conjunction = self::lastNewMoon($sunset);
			$next = self::lastNewMoon($sunset + 3 * 86400);
			if ($next > $sunset) {
				// Neumond steht kurz bevor
				$conjunction = $next;
			}
		}
		$age = ($sunset - $conjunction) / 3600;
		$result['ageHours'] = round($age, 1);
		if ($age < 0) {
			return ['code' => 'N', 'label' => self::LABELS['N']] + $result;
		}

		// Monduntergang: geozentrische Höhe unterschreitet h0 = 0,7275·π − 0,5667°
		$moonset = null;
		$prev = null;
		for ($t = $sunset - 600; $t <= $sunset + 6 * 3600; $t += 120) {
			$m = self::moonAt($t, $lat, $lon);
			$h0 = 0.7275 * $m['parallax'] - 0.5667;
			$diff = $m['altitude'] - $h0;
			if ($prev !== null && $prev > 0 && $diff <= 0) {
				$moonset = (int)round($t - 120 * $diff / ($diff - $prev));
				break;
			}
			$prev = $diff;
		}
		$result['moonset'] = $moonset;
		if ($moonset === null || $moonset <= $sunset) {
			$at = self::moonAt($sunset, $lat, $lon);
			$result['moonAltitude'] = round($at['topoAltitude'], 2);
			return ['code' => 'X', 'label' => self::LABELS['X']] + $result;
		}
		$lag = $moonset - $sunset;
		$best = (int)round($sunset + $lag * 4 / 9);
		$result['lagMinutes'] = (int)round($lag / 60);
		$result['bestTime'] = $best;

		$moon = self::moonAt($best, $lat, $lon);
		$sun = self::sunAt($best, $lat, $lon);
		$arcv = $moon['altitude'] - $sun['altitude'];
		$cosArcl = sin(deg2rad($sun['dec'])) * sin(deg2rad($moon['dec']))
			+ cos(deg2rad($sun['dec'])) * cos(deg2rad($moon['dec'])) * cos(deg2rad($sun['ra'] - $moon['ra']));
		$arcl = rad2deg(acos(max(-1.0, min(1.0, $cosArcl))));
		// Halbmesser in Bogenminuten, topozentrisch vergrößert
		$sd = 0.27245 * $moon['parallax'] * 60;
		$sdTopo = $sd * (1 + sin(deg2rad($moon['altitude'])) * sin(deg2rad($moon['parallax'])));
		$w = $sdTopo * (1 - cos(deg2rad($arcl)));
		$q = ($arcv - (11.8371 - 6.3226 * $w + 0.7319 * $w ** 2 - 0.1018 * $w ** 3)) / 10;

		$code = match (true) {
			$q > 0.216 => 'A',
			$q > -0.014 => 'B',
			$q > -0.160 => 'C',
			$q > -0.232 => 'D',
			$q > -0.293 => 'E',
			default => 'F',
		};
		return [
			'moonAltitude' => round($moon['topoAltitude'], 2),
			'elongation' => round($arcl, 2),
			'arcv' => round($arcv, 2),
			'width' => round($w, 3),
			'q' => round($q, 3),
			'code' => $code,
			'label' => self::LABELS[$code],
		] + $result;
	}

	/**
	 * Erster Abend nach dem Neumond, an dem die Sichel mindestens die Klasse $minimum erreicht.
	 * Wird sie in den ersten drei Abenden nicht erreicht, gilt der dritte Abend nach dem Neumond.
	 *
	 * @return array{days:int,evening:array}
	 */
	public static function firstEvening(int $conjunction, float $lat, float $lon, \DateTimeZone $tz, string $minimum = 'B'): array {
		$limit = array_search($minimum, self::ORDER, true);
		$limit = $limit === false ? 1 : $limit;
		$start = CivilDate::daysOf($conjunction, $tz);
		$last = null;
		for ($d = $start; $d <= $start + 3; $d++) {
			$e = self::evening($d, $lat, $lon, $conjunction);
			$last = ['days' => $d, 'evening' => $e];
			$rank = array_search($e['code'], self::ORDER, true);
			if ($rank !== false && $rank <= $limit) {
				return $last;
			}
		}
		return $last;
	}

	/**
	 * Prognose für die Abende rund um die nächsten Neumonde.
	 */
	public static function forecast(int $from, int $count, float $lat, float $lon, \DateTimeZone $tz): array {
		$out = [];
		$k = MoonPhases::lunationAt($from - 3 * 86400) - 1;
		for ($i = 0; count($out) < $count && $i < $count + 3; $i++) {
			$conj = MoonPhases::phaseTimestamp($k + $i, MoonPhases::NEW);
			if ($conj < $from - 3 * 86400) {
				continue;
			}
			$start = CivilDate::daysOf($conj, $tz);
			$evenings = [];
			for ($d = $start; $d <= $start + 2; $d++) {
				$evenings[] = self::evening($d, $lat, $lon, $conj);
			}
			$out[] = ['conjunction' => $conj, 'evenings' => $evenings];
		}
		return $out;
	}

	/** Letzter Neumond vor dem Zeitpunkt. */
	public static function lastNewMoon(int $ts): int {
		$k = MoonPhases::lunationAt($ts);
		$best = null;
		for ($i = $k - 2; $i <= $k + 2; $i++) {
			$c = MoonPhases::phaseTimestamp($i, MoonPhases::NEW);
			if ($c <= $ts && ($best === null || $c > $best)) {
				$best = $c;
			}
		}
		return $best ?? MoonPhases::phaseTimestamp($k - 1, MoonPhases::NEW);
	}

	// ---- Positionen ---------------------------------------------------------------

	/**
	 * @return array{ra:float,dec:float,altitude:float,topoAltitude:float,parallax:float}
	 */
	private static function moonAt(int $ts, float $lat, float $lon): array {
		$jd = $ts / 86400 + 2440587.5;
		$jde = $jd + self::DELTA_T / 86400;
		[$lambda, $beta, $dist] = MoonPosition::position($jde);
		[$ra, $dec] = self::eclipticToEquatorial($lambda, $beta, self::obliquity($jde));
		$alt = self::altitude($jd, $lat, $lon, $ra, $dec);
		$parallax = rad2deg(asin(6378.14 / $dist));
		$topo = $alt - $parallax * cos(deg2rad($alt));
		return ['ra' => $ra, 'dec' => $dec, 'altitude' => $alt, 'topoAltitude' => $topo, 'parallax' => $parallax];
	}

	/**
	 * @return array{ra:float,dec:float,altitude:float}
	 */
	private static function sunAt(int $ts, float $lat, float $lon): array {
		$jd = $ts / 86400 + 2440587.5;
		$jde = $jd + self::DELTA_T / 86400;
		$T = ($jde - 2451545.0) / 36525;
		$L0 = 280.46646 + 36000.76983 * $T + 0.0003032 * $T * $T;
		$M = deg2rad(357.52911 + 35999.05029 * $T - 0.0001537 * $T * $T);
		$C = (1.914602 - 0.004817 * $T - 0.000014 * $T * $T) * sin($M)
			+ (0.019993 - 0.000101 * $T) * sin(2 * $M) + 0.000289 * sin(3 * $M);
		$omega = deg2rad(125.04 - 1934.136 * $T);
		$lambda = $L0 + $C - 0.00569 - 0.00478 * sin($omega);
		[$ra, $dec] = self::eclipticToEquatorial($lambda, 0.0, self::obliquity($jde));
		return ['ra' => $ra, 'dec' => $dec, 'altitude' => self::altitude($jd, $lat, $lon, $ra, $dec)];
	}

	private static function obliquity(float $jde): float {
		$T = ($jde - 2451545.0) / 36525;
		return 23.439291 - 0.0130042 * $T - 1.64e-7 * $T * $T + 5.04e-7 * $T ** 3;
	}

	/**
	 * @return array{0:float,1:float} Rektaszension und Deklination in Grad
	 */
	private static function eclipticToEquatorial(float $lambda, float $beta, float $eps): array {
		$l = deg2rad($lambda);
		$b = deg2rad($beta);
		$e = deg2rad($eps);
		$ra = atan2(sin($l) * cos($e) - tan($b) * sin($e), cos($l));
		$dec = asin(sin($b) * cos($e) + cos($b) * sin($e) * sin($l));
		return [fmod(rad2deg($ra) + 360, 360), rad2deg($dec)];
	}

	private static function altitude(float $jd, float $lat, float $lon, float $ra, float $dec): float {
		$T = ($jd - 2451545.0) / 36525;
		$gmst = 280.46061837 + 360.98564736629 * ($jd - 2451545.0) + 0.000387933 * $T * $T - $T ** 3 / 38710000;
		$H = deg2rad(fmod($gmst + $lon - $ra, 360));
		$phi = deg2rad($lat);
		$d = deg2rad($dec);
		return rad2deg(asin(sin($phi) * sin($d) + cos($phi) * cos($d) * cos($H)));
	}
}
