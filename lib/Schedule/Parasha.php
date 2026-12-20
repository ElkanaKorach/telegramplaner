<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Schedule;

/**
 * Wochenabschnitte der Tora (Parascha).
 *
 * Zwei Arten von Leseplänen:
 *  - „üblicher Zyklus“: die verbreitete Einteilung, wie sie in Synagogen gelesen wird – für Israel
 *    oder außerhalb Israels. Dafür werden Jahresanfang und Festtage nach der festen Kalenderrechnung
 *    bestimmt; nur so lässt sich der übliche Lesezyklus nachbilden.
 *  - „eigener Leseplan“: ab einem frei gewählten Sabbat Woche für Woche ein Abschnitt, mit selbst
 *    gewählten Doppelabschnitten und Pausen, ohne jeden Bezug auf einen festen Kalender.
 *
 * Tage sind fortlaufende Tagesnummern wie in CivilDate (Tage seit 1970-01-01).
 */
final class Parasha {
	public const NAMES = [
		'Bereschit', 'Noach', 'Lech Lecha', 'Wajera', 'Chaje Sara', 'Toldot', 'Wajeze', 'Wajischlach', 'Wajeschew', 'Mikez',
		'Wajigasch', 'Wajechi', 'Schemot', 'Waera', 'Bo', 'Beschalach', 'Jitro', 'Mischpatim', 'Teruma', 'Tezawe',
		'Ki Tissa', 'Wajakhel', 'Pekudej', 'Wajikra', 'Zaw', 'Schemini', 'Tasria', 'Mezora', 'Acharej Mot', 'Kedoschim',
		'Emor', 'Behar', 'Bechukotaj', 'Bemidbar', 'Nasso', 'Behaalotcha', 'Schelach Lecha', 'Korach', 'Chukkat', 'Balak',
		'Pinchas', 'Mattot', 'Masej', 'Dewarim', 'Waetchanan', 'Ekew', 'Re’eh', 'Schoftim', 'Ki Teze', 'Ki Tawo',
		'Nizawim', 'Wajelech', 'Haasinu', 'Wesot haBeracha',
	];

	public const HEBREW = [
		'בראשית', 'נח', 'לך לך', 'וירא', 'חיי שרה', 'תולדות', 'ויצא', 'וישלח', 'וישב', 'מקץ',
		'ויגש', 'ויחי', 'שמות', 'וארא', 'בא', 'בשלח', 'יתרו', 'משפטים', 'תרומה', 'תצוה',
		'כי תשא', 'ויקהל', 'פקודי', 'ויקרא', 'צו', 'שמיני', 'תזריע', 'מצורע', 'אחרי מות', 'קדשים',
		'אמור', 'בהר', 'בחקתי', 'במדבר', 'נשא', 'בהעלתך', 'שלח לך', 'קרח', 'חקת', 'בלק',
		'פינחס', 'מטות', 'מסעי', 'דברים', 'ואתחנן', 'עקב', 'ראה', 'שופטים', 'כי תצא', 'כי תבוא',
		'נצבים', 'וילך', 'האזינו', 'וזאת הברכה',
	];

	/**
	 * Umfang je Abschnitt: [Buch, Kapitel, Vers, Kapitel, Vers] in deutscher Verszählung
	 * (wie Luther 1912, Elberfelder und Schlachter).
	 */
	public const RANGES = [
		[1, 1, 1, 6, 8], [1, 6, 9, 11, 32], [1, 12, 1, 17, 27], [1, 18, 1, 22, 24], [1, 23, 1, 25, 18],
		[1, 25, 19, 28, 9], [1, 28, 10, 32, 3], [1, 32, 4, 36, 43], [1, 37, 1, 40, 23], [1, 41, 1, 44, 17],
		[1, 44, 18, 47, 27], [1, 47, 28, 50, 26],
		[2, 1, 1, 6, 1], [2, 6, 2, 9, 35], [2, 10, 1, 13, 16], [2, 13, 17, 17, 16], [2, 18, 1, 20, 26],
		[2, 21, 1, 24, 18], [2, 25, 1, 27, 19], [2, 27, 20, 30, 10], [2, 30, 11, 34, 35], [2, 35, 1, 38, 20],
		[2, 38, 21, 40, 38],
		[3, 1, 1, 5, 26], [3, 6, 1, 8, 36], [3, 9, 1, 11, 47], [3, 12, 1, 13, 59], [3, 14, 1, 15, 33],
		[3, 16, 1, 18, 30], [3, 19, 1, 20, 27], [3, 21, 1, 24, 23], [3, 25, 1, 26, 2], [3, 26, 3, 27, 34],
		[4, 1, 1, 4, 20], [4, 4, 21, 7, 89], [4, 8, 1, 12, 16], [4, 13, 1, 15, 41], [4, 16, 1, 18, 32],
		[4, 19, 1, 22, 1], [4, 22, 2, 25, 9], [4, 25, 10, 30, 1], [4, 30, 2, 32, 42], [4, 33, 1, 36, 13],
		[5, 1, 1, 3, 22], [5, 3, 23, 7, 11], [5, 7, 12, 11, 25], [5, 11, 26, 16, 17], [5, 16, 18, 21, 9],
		[5, 21, 10, 25, 19], [5, 26, 1, 29, 8], [5, 29, 9, 30, 20], [5, 31, 1, 31, 30], [5, 32, 1, 32, 52],
		[5, 33, 1, 34, 12],
	];

	public const BOOKS = [1 => '1. Mose', 2 => '2. Mose', 3 => '3. Mose', 4 => '4. Mose', 5 => '5. Mose'];

	/** Abschnitte, die zusammen gelesen werden können (jeweils der erste der beiden) */
	public const PAIRS = [21, 26, 28, 31, 38, 41, 50];

	public const MODES = ['diaspora', 'israel', 'custom'];

	/** @var array<string,array<int,int[]>> */
	private static array $yearCache = [];

	// ---- Ausgabe ------------------------------------------------------------------

	/** @param int[] $idx */
	public static function name(array $idx): string {
		return implode('–', array_map(static fn (int $i) => self::NAMES[$i], $idx));
	}

	/** @param int[] $idx */
	public static function hebrew(array $idx): string {
		return implode('–', array_map(static fn (int $i) => self::HEBREW[$i], $idx));
	}

	/**
	 * „1. Mose 44,18 – 47,27“; bei Doppelabschnitten vom Anfang des ersten bis zum Ende des zweiten.
	 *
	 * @param int[] $idx
	 */
	public static function range(array $idx): string {
		$a = self::RANGES[$idx[0]];
		$b = self::RANGES[$idx[count($idx) - 1]];
		$book = self::BOOKS[$a[0]];
		if ($a[0] !== $b[0]) {
			return $book . ' ' . $a[1] . ',' . $a[2] . ' – ' . self::BOOKS[$b[0]] . ' ' . $b[3] . ',' . $b[4];
		}
		if ($a[1] === $b[3]) {
			return $book . ' ' . $a[1] . ',' . $a[2] . '–' . $b[4];
		}
		return $book . ' ' . $a[1] . ',' . $a[2] . ' – ' . $b[3] . ',' . $b[4];
	}

	/**
	 * Erster Vers des Abschnitts: [Buch, Kapitel, Vers].
	 *
	 * @param int[] $idx
	 * @return array{0:int,1:int,2:int}
	 */
	public static function firstVerse(array $idx): array {
		$a = self::RANGES[$idx[0]];
		return [$a[0], $a[1], $a[2]];
	}

	// ---- Leseplan ------------------------------------------------------------------

	/**
	 * Plan aus den Kanal-Optionen prüfen und vervollständigen.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function normalizePlan(mixed $in): array {
		$in = is_array($in) ? $in : [];
		$mode = (string)($in['mode'] ?? 'diaspora');
		if (!in_array($mode, self::MODES, true)) {
			throw new \InvalidArgumentException('Unbekannter Leseplan.');
		}
		$plan = ['mode' => $mode];
		if ($mode !== 'custom') {
			return $plan;
		}
		$start = CivilDate::parse((string)($in['start'] ?? ''));
		if ($start === null) {
			throw new \InvalidArgumentException('Bitte für den eigenen Leseplan den Sabbat angeben, an dem „Bereschit“ gelesen wird.');
		}
		if (CivilDate::weekday($start) !== 6) {
			throw new \InvalidArgumentException('Der Beginn des eigenen Leseplans muss ein Samstag sein.');
		}
		$combine = [];
		foreach ((array)($in['combine'] ?? []) as $c) {
			if (in_array((int)$c, self::PAIRS, true)) {
				$combine[] = (int)$c;
			}
		}
		$pauses = [];
		foreach ((array)($in['pauses'] ?? []) as $p) {
			$d = CivilDate::parse(trim((string)$p));
			if ($d === null) {
				throw new \InvalidArgumentException('Ungültiges Datum bei den Pausen: ' . mb_substr((string)$p, 0, 20));
			}
			if (CivilDate::weekday($d) !== 6) {
				throw new \InvalidArgumentException('Pausen müssen auf einen Samstag fallen (' . CivilDate::format($d) . ').');
			}
			$pauses[$d] = CivilDate::format($d);
		}
		ksort($pauses);
		$plan['start'] = CivilDate::format($start);
		$plan['combine'] = array_values(array_unique($combine));
		$plan['pauses'] = array_values(array_slice($pauses, 0, 200));
		$plan['last'] = !array_key_exists('last', $in) || (bool)$in['last'];
		return $plan;
	}

	/**
	 * Lesung des Sabbats am oder nach $days; Sabbate ohne Lesung (Festtage, Pausen) werden übersprungen.
	 *
	 * @return array{day:int,idx:int[]}|null
	 */
	public static function forDay(int $days, array $plan): ?array {
		$sat = $days + ((6 - CivilDate::weekday($days)) % 7 + 7) % 7;
		// Eigener Plan, der erst später beginnt: der erste Abschnitt am Beginn
		if (($plan['mode'] ?? '') === 'custom') {
			$start = CivilDate::parse((string)($plan['start'] ?? ''));
			if ($start !== null && $sat < $start) {
				$sat = $start;
			}
		}
		for ($i = 0; $i < 12; $i++, $sat += 7) {
			$idx = self::reading($sat, $plan);
			if ($idx === false) {
				return null;
			}
			if ($idx !== null) {
				return ['day' => $sat, 'idx' => $idx];
			}
		}
		return null;
	}

	/**
	 * Lesung eines Sabbats: Abschnitte, null = keine Lesung an diesem Sabbat, false = Plan beginnt erst später.
	 *
	 * @return int[]|null|false
	 */
	public static function reading(int $saturday, array $plan): array|null|false {
		$mode = $plan['mode'] ?? 'diaspora';
		if ($mode === 'custom') {
			return self::customReading($saturday, $plan);
		}
		$hy = self::hebrewYearOf($saturday);
		$year = self::standardYear($hy, $mode === 'israel');
		return $year[$saturday] ?? null;
	}

	/** @return int[]|null|false */
	private static function customReading(int $saturday, array $plan): array|null|false {
		$start = CivilDate::parse((string)($plan['start'] ?? ''));
		if ($start === null || $saturday < $start) {
			return false;
		}
		$pauses = [];
		foreach ((array)($plan['pauses'] ?? []) as $p) {
			$d = CivilDate::parse((string)$p);
			if ($d !== null) {
				$pauses[$d] = true;
			}
		}
		if (isset($pauses[$saturday])) {
			return null;
		}
		$weeks = intdiv($saturday - $start, 7);
		foreach ($pauses as $d => $_) {
			if ($d >= $start && $d < $saturday) {
				$weeks--;
			}
		}
		$units = self::customUnits((array)($plan['combine'] ?? []), (bool)($plan['last'] ?? true));
		return $units[$weeks % count($units)];
	}

	/** @return int[][] */
	private static function customUnits(array $combine, bool $last): array {
		$units = [];
		$max = $last ? 53 : 52;
		for ($i = 0; $i <= $max; $i++) {
			if (in_array($i, $combine, true) && in_array($i, self::PAIRS, true) && $i + 1 <= $max) {
				$units[] = [$i, $i + 1];
				$i++;
				continue;
			}
			$units[] = [$i];
		}
		return $units;
	}

	// ---- üblicher Zyklus -----------------------------------------------------------

	/** Schaltjahr im 19-jährigen Zyklus */
	public static function isLeap(int $hy): bool {
		return (7 * $hy + 1) % 19 < 7;
	}

	/** Tagesnummer des Jahresanfangs (1. Tischri) nach der festen Kalenderrechnung. */
	public static function newYear(int $hy): int {
		// Rechnung in „Fixed Days“ (R.D. 1 = 1.1.0001); R.D. 719163 = 1970-01-01, Epoche = R.D. −1373427
		return -1373427 + self::elapsed($hy) + self::delay($hy) - 719163;
	}

	private static function elapsed(int $hy): int {
		$months = intdiv(235 * $hy - 234, 19);
		$parts = 12084 + 13753 * $months;
		$day = 29 * $months + intdiv($parts, 25920);
		if ((3 * ($day + 1)) % 7 < 3) {
			$day++;
		}
		return $day;
	}

	private static function delay(int $hy): int {
		$ny0 = self::elapsed($hy - 1);
		$ny1 = self::elapsed($hy);
		$ny2 = self::elapsed($hy + 1);
		if ($ny2 - $ny1 === 356) {
			return 2;
		}
		if ($ny1 - $ny0 === 382) {
			return 1;
		}
		return 0;
	}

	public static function hebrewYearOf(int $days): int {
		[$y] = CivilDate::fromDays($days);
		$hy = $y + 3760;
		while (self::newYear($hy + 1) <= $days) {
			$hy++;
		}
		while (self::newYear($hy) > $days) {
			$hy--;
		}
		return $hy;
	}

	/**
	 * Lesungen eines Jahres von Jahresanfang bis zum nächsten Jahresanfang.
	 *
	 * @return array<int,int[]> Samstag => Abschnitte
	 */
	public static function standardYear(int $hy, bool $israel): array {
		$key = $hy . ($israel ? 'i' : 'd');
		if (isset(self::$yearCache[$key])) {
			return self::$yearCache[$key];
		}
		$rh = self::newYear($hy);
		$next = self::newYear($hy + 1);
		$length = $next - $rh;
		$leap = self::isLeap($hy);
		$cheshvan = $length % 10 === 5 ? 30 : 29;
		$kislev = $length % 10 === 3 ? 29 : 30;
		$pesach = $rh + 30 + $cheshvan + $kislev + 29 + 30 + ($leap ? 30 : 0) + 29 + 14;
		$shavuot = $pesach + 50;
		$tishaBav = $pesach + 112;

		$holiday = static function (int $d) use ($rh, $pesach, $shavuot, $israel): bool {
			return $d === $rh || $d === $rh + 1 || $d === $rh + 9
				|| ($d >= $rh + 14 && $d <= $rh + ($israel ? 21 : 22))
				|| ($d >= $pesach && $d <= $pesach + ($israel ? 6 : 7))
				|| $d === $shavuot || (!$israel && $d === $shavuot + 1);
		};

		$sat = $rh + ((6 - CivilDate::weekday($rh)) % 7 + 7) % 7;
		$pre = [];
		$segments = [[], [], [], []];
		for (; $sat < $next; $sat += 7) {
			if ($holiday($sat)) {
				continue;
			}
			if ($sat < $rh + 14) {
				$pre[] = $sat;
			} elseif ($sat < $pesach) {
				$segments[0][] = $sat;
			} elseif ($sat < $shavuot) {
				$segments[1][] = $sat;
			} elseif ($sat <= $tishaBav) {
				$segments[2][] = $sat;
			} else {
				$segments[3][] = $sat;
			}
		}

		$out = [];
		if (count($pre) >= 2) {
			$out[$pre[0]] = [51];
			$out[$pre[1]] = [52];
		} elseif (count($pre) === 1) {
			$out[$pre[0]] = [52];
		}

		// Abschnitte je Teil (bis vor Pesach, bis vor dem Wochenfest, bis zum 9. Aw, bis Jahresende)
		// und die Paare in der Reihenfolge, in der sie zusammengelegt werden
		$lastA = $leap ? 27 : 24;
		$parts = [
			['from' => 0, 'to' => $lastA, 'pairs' => $leap ? [21, 26] : [21]],
			['from' => $lastA + 1, 'to' => 33, 'pairs' => $leap ? [28, 31] : [26, 28, 31]],
			['from' => 34, 'to' => 43, 'pairs' => [41, 38]],
			['from' => 44, 'to' => 50, 'pairs' => []],
		];
		$nextWeekday = CivilDate::weekday($next);
		$joinLast = $nextWeekday === 4 || $nextWeekday === 6;

		$i = 0;
		while ($i < 4) {
			$slots = $segments[$i];
			$part = $parts[$i];
			// Reicht die Zahl der Sabbate nicht genau, wird mit dem nächsten Teil zusammengerechnet
			while (true) {
				$need = $part['to'] - $part['from'] + 1 - count($slots);
				if (($need >= 0 && $need <= count($part['pairs'])) || $i >= 3) {
					break;
				}
				$i++;
				$slots = array_merge($slots, $segments[$i]);
				$part = ['from' => $part['from'], 'to' => $parts[$i]['to'], 'pairs' => array_merge($part['pairs'], $parts[$i]['pairs'])];
			}
			$need = max(0, min(count($part['pairs']), $part['to'] - $part['from'] + 1 - count($slots)));
			$joined = array_slice($part['pairs'], 0, $need);
			$units = [];
			for ($p = $part['from']; $p <= $part['to']; $p++) {
				if (in_array($p, $joined, true)) {
					$units[] = [$p, $p + 1];
					$p++;
				} else {
					$units[] = [$p];
				}
			}
			foreach ($slots as $n => $day) {
				if (!isset($units[$n])) {
					break;
				}
				$out[$day] = $units[$n];
			}
			$i++;
		}
		// Nizawim und Wajelech zusammen, wenn nach dem Jahresanfang nur ein Sabbat vor dem Laubhüttenfest bleibt
		if ($joinLast && $segments[3] !== []) {
			$out[$segments[3][count($segments[3]) - 1]] = [50, 51];
		}
		ksort($out);
		return self::$yearCache[$key] = $out;
	}
}
