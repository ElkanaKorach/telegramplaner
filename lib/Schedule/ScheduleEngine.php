<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Schedule;

use DateTimeZone;

/**
 * Berechnet Termine für Zeitpläne. Reine Logik ohne Nextcloud-Abhängigkeiten.
 *
 * Kanonisches Format (assoziatives Array, als JSON gespeichert):
 *  type        once|daily|weekly|monthly|yearly|moon
 *  timezone    IANA-Zeitzone
 *  timeMode    fixed|sunrise|sunset|moment (moment nur bei moon)
 *  time        "HH:MM" (fixed; auch Rückfallzeit, falls die Sonne nicht auf-/untergeht)
 *  offset      Minuten relativ zu Sonnenereignis / Mondphasen-Zeitpunkt (−720 … 720)
 *  date        "Y-m-d" (once)
 *  start       "Y-m-d" Beginn / Bezugspunkt für Intervalle
 *  end         "Y-m-d"|null letzter möglicher Tag
 *  maxRuns     int|null maximale Anzahl automatischer Sendungen
 *  months      int[] nur in diesen Monaten (leer = alle)
 *  interval    int ≥ 1 (daily, weekly, monthly, yearly)
 *  weekdays    int[] ISO-Wochentage 1–7 (weekly)
 *  dayMode     day|last|weekday (monthly, yearly)
 *  monthDay    1–31 (dayMode = day; kürzere Monate → letzter Tag)
 *  nth         1–5 oder −1 = letzter (dayMode = weekday)
 *  nthWeekday  1–7 (dayMode = weekday)
 *  month       1–12 (yearly)
 *  moonPhase   new|first|full|last
 *  moonOffset  Tage relativ zum Kalendertag der Mondphase (−15 … 15)
 */
final class ScheduleEngine {
	public const TYPES = ['once', 'daily', 'weekly', 'monthly', 'yearly', 'moon', 'follow', 'sighting'];
	/** Zeitpläne, die nicht nach der Uhr laufen, sondern von etwas ausgelöst werden */
	public const TRIGGERED = ['follow', 'sighting'];
	/** Mondphasen im Zeitplan; „crescent“ = erster Abend mit sichtbarer Sichel */
	public const MOON_PHASES = ['new', 'crescent', 'first', 'full', 'last'];
	public const TIME_MODES = ['fixed', 'sunrise', 'sunset', 'moment'];

	private const HORIZON_DAYS = 366 * 15;

	public const WEEKDAYS = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];
	public const WEEKDAYS_SHORT = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];
	public const MONTHS = [1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni',
		7 => 'Juli', 8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'];
	public const MONTHS_SHORT = [1 => 'Jan', 2 => 'Feb', 3 => 'Mär', 4 => 'Apr', 5 => 'Mai', 6 => 'Jun',
		7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Dez'];
	public const MOON_NAMES = ['new' => 'Neumond', 'crescent' => 'erste sichtbare Sichel', 'first' => 'zunehmender Halbmond', 'full' => 'Vollmond', 'last' => 'abnehmender Halbmond'];

	/**
	 * Prüft und vervollständigt einen Zeitplan aus Benutzereingaben.
	 *
	 * @throws InvalidScheduleException
	 */
	public function normalize(array $in, string $defaultTimezone, int $now, ?Location $location): array {
		$type = (string)($in['type'] ?? '');
		if (!in_array($type, self::TYPES, true)) {
			throw new InvalidScheduleException('Bitte eine Art der Wiederholung auswählen.');
		}

		$timezone = (string)($in['timezone'] ?? '') ?: $defaultTimezone;
		try {
			$tz = new DateTimeZone($timezone);
		} catch (\Exception) {
			throw new InvalidScheduleException('Unbekannte Zeitzone: ' . $timezone);
		}

		if ($type === 'follow') {
			$after = (int)($in['afterPostId'] ?? 0);
			if ($after < 1) {
				throw new InvalidScheduleException('Bitte den Post wählen, nach dem gesendet wird.');
			}
			$delay = (int)($in['delayMinutes'] ?? 0);
			if ($delay < 0 || $delay > 10080) {
				throw new InvalidScheduleException('Der Abstand muss zwischen 0 Minuten und 7 Tagen liegen.');
			}
			return ['type' => 'follow', 'timezone' => $timezone, 'afterPostId' => $after, 'delayMinutes' => $delay];
		}

		if ($type === 'sighting') {
			$dayOffset = (int)($in['dayOffset'] ?? 0);
			if ($dayOffset < 0 || $dayOffset > 29) {
				throw new InvalidScheduleException('Der Abstand zur Sichtung muss zwischen 0 und 29 Tagen liegen.');
			}
			$mode = (string)($in['timeMode'] ?? 'immediate');
			if (!in_array($mode, ['immediate', 'fixed', 'sunrise', 'sunset'], true)) {
				throw new InvalidScheduleException('Ungültige Art der Uhrzeit.');
			}
			if ($mode === 'immediate' && $dayOffset !== 0) {
				$mode = 'fixed';
			}
			if (($mode === 'sunrise' || $mode === 'sunset') && $location === null) {
				throw new InvalidScheduleException('Für Zeiten nach Sonnenauf- oder -untergang muss ein Standort hinterlegt sein.');
			}
			$time = (string)($in['time'] ?? '09:00');
			if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time)) {
				throw new InvalidScheduleException('Bitte eine gültige Uhrzeit (HH:MM) angeben.');
			}
			$offset = (int)($in['offset'] ?? 0);
			if ($offset < -720 || $offset > 720) {
				throw new InvalidScheduleException('Der Zeitversatz muss zwischen −720 und 720 Minuten liegen.');
			}
			return [
				'type' => 'sighting', 'timezone' => $timezone, 'dayOffset' => $dayOffset, 'timeMode' => $mode,
				'time' => $time, 'offset' => in_array($mode, ['sunrise', 'sunset'], true) ? $offset : 0,
			];
		}

		$timeMode = (string)($in['timeMode'] ?? 'fixed');
		if (!in_array($timeMode, self::TIME_MODES, true)) {
			throw new InvalidScheduleException('Ungültige Art der Uhrzeit.');
		}
		if ($timeMode === 'moment' && $type !== 'moon') {
			throw new InvalidScheduleException('„Exakter Zeitpunkt“ ist nur bei Mondphasen möglich.');
		}
		if (($timeMode === 'sunrise' || $timeMode === 'sunset') && $location === null) {
			throw new InvalidScheduleException('Für Zeiten nach Sonnenauf- oder -untergang muss in den Einstellungen ein Standort hinterlegt sein.');
		}

		$time = (string)($in['time'] ?? '09:00');
		if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time)) {
			throw new InvalidScheduleException('Bitte eine gültige Uhrzeit (HH:MM) angeben.');
		}

		$offset = (int)($in['offset'] ?? 0);
		if ($offset < -720 || $offset > 720) {
			throw new InvalidScheduleException('Der Zeitversatz muss zwischen −720 und 720 Minuten liegen.');
		}

		$today = CivilDate::format(CivilDate::daysOf($now, $tz));
		$start = (string)($in['start'] ?? '') ?: $today;
		if (CivilDate::parse($start) === null) {
			throw new InvalidScheduleException('Ungültiges Startdatum.');
		}
		$end = $in['end'] ?? null;
		if ($end === '' || $end === false) {
			$end = null;
		}
		if ($end !== null) {
			$end = (string)$end;
			if (CivilDate::parse($end) === null) {
				throw new InvalidScheduleException('Ungültiges Enddatum.');
			}
			if (CivilDate::parse($end) < CivilDate::parse($start)) {
				throw new InvalidScheduleException('Das Enddatum liegt vor dem Startdatum.');
			}
		}

		$maxRuns = $in['maxRuns'] ?? null;
		if ($maxRuns === '' || $maxRuns === 0 || $maxRuns === '0') {
			$maxRuns = null;
		}
		if ($maxRuns !== null) {
			$maxRuns = (int)$maxRuns;
			if ($maxRuns < 1 || $maxRuns > 100000) {
				throw new InvalidScheduleException('Die maximale Anzahl muss mindestens 1 sein.');
			}
		}

		$months = $this->intList($in['months'] ?? [], 1, 12);

		$out = [
			'type' => $type,
			'timezone' => $timezone,
			'timeMode' => $timeMode,
			'time' => $time,
			'offset' => $timeMode === 'fixed' ? 0 : $offset,
		];

		switch ($type) {
			case 'once':
				$date = (string)($in['date'] ?? '');
				if (CivilDate::parse($date) === null) {
					throw new InvalidScheduleException('Bitte ein gültiges Datum angeben.');
				}
				$out['date'] = $date;
				return $out;

			case 'daily':
				$out['interval'] = $this->interval($in, 366);
				break;

			case 'weekly':
				$out['interval'] = $this->interval($in, 52);
				$weekdays = $this->intList($in['weekdays'] ?? [], 1, 7);
				if ($weekdays === []) {
					throw new InvalidScheduleException('Bitte mindestens einen Wochentag auswählen.');
				}
				$out['weekdays'] = $weekdays;
				break;

			case 'monthly':
				$out['interval'] = $this->interval($in, 24);
				$out += $this->dayRule($in);
				break;

			case 'yearly':
				$out['interval'] = $this->interval($in, 10);
				$month = (int)($in['month'] ?? 0);
				if ($month < 1 || $month > 12) {
					throw new InvalidScheduleException('Bitte einen Monat auswählen.');
				}
				$out['month'] = $month;
				$out += $this->dayRule($in);
				break;

			case 'moon':
				$phase = (string)($in['moonPhase'] ?? '');
				if (!in_array($phase, self::MOON_PHASES, true)) {
					throw new InvalidScheduleException('Bitte eine Mondphase auswählen.');
				}
				if ($phase === 'crescent') {
					if ($location === null) {
						throw new InvalidScheduleException('Für die Sichel-Prognose muss ein Standort hinterlegt sein (Einstellungen oder Kanal).');
					}
					if ($timeMode === 'moment') {
						throw new InvalidScheduleException('Bei der ersten Sichel bitte eine Uhrzeit oder „Sonnenuntergang“ wählen.');
					}
					$level = (string)($in['crescentLevel'] ?? 'B');
					$out['crescentLevel'] = in_array($level, ['A', 'B', 'C', 'D'], true) ? $level : 'B';
				}
				$moonOffset = (int)($in['moonOffset'] ?? 0);
				if ($moonOffset < -15 || $moonOffset > 15) {
					throw new InvalidScheduleException('Der Tagesversatz muss zwischen −15 und 15 Tagen liegen.');
				}
				$out['moonPhase'] = $phase;
				$out['moonOffset'] = $moonOffset;
				break;
		}

		$out['start'] = $start;
		$out['end'] = $end;
		$out['maxRuns'] = $maxRuns;
		if ($type !== 'yearly') {
			$out['months'] = $months;
		}
		return $out;
	}

	/**
	 * Nächster Termin strikt nach $after oder null, wenn keiner mehr folgt.
	 *
	 * @throws InvalidScheduleException wenn ein benötigter Standort fehlt
	 */
	public function next(array $s, int $after, ?Location $location): ?int {
		$tz = new DateTimeZone($s['timezone'] ?? 'UTC');
		if (in_array($s['type'] ?? '', self::TRIGGERED, true)) {
			// wird vom vorherigen Post bzw. von der bestätigten Sichtung ausgelöst
			return null;
		}

		if (($s['type'] ?? '') === 'once') {
			$days = CivilDate::parse((string)$s['date']);
			if ($days === null) {
				return null;
			}
			$ts = $this->timeOn($s, $days, $tz, $location);
			return $ts > $after ? $ts : null;
		}

		$startDays = CivilDate::parse((string)($s['start'] ?? '')) ?? CivilDate::daysOf($after, $tz);
		$endDays = isset($s['end']) && $s['end'] !== null ? CivilDate::parse((string)$s['end']) : null;

		if ($s['type'] === 'moon') {
			return $this->nextMoon($s, $after, $tz, $location, $startDays, $endDays);
		}

		$cursor = max(CivilDate::daysOf($after, $tz) - 1, $startDays);
		$limit = $cursor + self::HORIZON_DAYS;
		for ($d = $cursor; $d <= $limit; $d++) {
			if ($endDays !== null && $d > $endDays) {
				return null;
			}
			if (!$this->matches($s, $d, $startDays)) {
				continue;
			}
			$ts = $this->timeOn($s, $d, $tz, $location);
			if ($ts > $after) {
				return $ts;
			}
		}
		return null;
	}

	/**
	 * Die nächsten Termine ab $after.
	 *
	 * @return int[]
	 */
	public function upcoming(array $s, int $after, int $count, ?Location $location, ?int $remaining = null): array {
		if ($remaining !== null) {
			$count = min($count, max(0, $remaining));
		}
		$result = [];
		$cursor = $after;
		while (count($result) < $count) {
			$next = $this->next($s, $cursor, $location);
			if ($next === null) {
				break;
			}
			$result[] = $next;
			$cursor = $next;
		}
		return $result;
	}

	/** Lesbare Beschreibung des Zeitplans. */
	public function summary(array $s): string {
		$type = $s['type'] ?? '';
		$time = (($s['timeMode'] ?? 'fixed') === 'fixed' ? ' ' : ', ') . $this->timeLabel($s);
		$interval = (int)($s['interval'] ?? 1);

		switch ($type) {
			case 'once':
				$days = CivilDate::parse((string)($s['date'] ?? ''));
				$text = 'Einmalig am ' . ($days !== null ? $this->dateLabel($days) : '?') . $time;
				return $text;

			case 'daily':
				$text = ($interval === 1 ? 'Täglich' : "Alle $interval Tage") . $time;
				break;

			case 'weekly':
				$weekdays = $s['weekdays'] ?? [];
				if (count($weekdays) === 1) {
					$dayText = self::WEEKDAYS[$weekdays[0]];
				} else {
					$short = array_map(static fn (int $d) => self::WEEKDAYS_SHORT[$d], $weekdays);
					$last = array_pop($short);
					$dayText = implode(', ', $short) . ' und ' . $last;
				}
				if ($interval === 1) {
					if (count($weekdays) === 7) {
						$text = 'Jeden Tag, ' . $time;
					} elseif (count($weekdays) === 1) {
						$text = 'Jeden ' . $dayText . $time;
					} else {
						$text = 'Wöchentlich am ' . $dayText . $time;
					}
				} else {
					$text = "Alle $interval Wochen am " . $dayText . $time;
				}
				break;

			case 'monthly':
				$rule = $this->dayRuleLabel($s);
				$text = ($interval === 1 ? 'Monatlich ' : "Alle $interval Monate ") . $rule . $time;
				break;

			case 'yearly':
				$month = self::MONTHS[(int)($s['month'] ?? 1)] ?? '?';
				if (($s['dayMode'] ?? 'day') === 'day') {
					$rule = 'am ' . (int)$s['monthDay'] . '. ' . $month;
				} else {
					$rule = $this->dayRuleLabel($s, ' im ' . $month);
				}
				$text = ($interval === 1 ? 'Jährlich ' : "Alle $interval Jahre ") . $rule . $time;
				break;

			case 'follow':
				$delay = (int)($s['delayMinutes'] ?? 0);
				return ($delay === 0 ? 'Direkt' : self::duration($delay)) . ' nach einem anderen Post';

			case 'sighting':
				$off = (int)($s['dayOffset'] ?? 0);
				if (($s['timeMode'] ?? 'immediate') === 'immediate') {
					return 'Sofort nach bestätigter Neumond-Sichtung';
				}
				$when = $off === 0 ? 'Am Abend der bestätigten Sichtung' : ($off === 1 ? '1 Tag' : $off . ' Tage') . ' nach der bestätigten Sichtung';
				return $when . (($s['timeMode'] ?? 'fixed') === 'fixed' ? ' ' : ', ') . $this->timeLabel($s);

			case 'moon':
				if (($s['moonPhase'] ?? '') === 'crescent') {
					$off = (int)($s['moonOffset'] ?? 0);
					$text = 'Am Abend der ersten sichtbaren Mondsichel';
					if ($off !== 0) {
						$abs = abs($off);
						$text .= ' (' . ($abs === 1 ? '1 Tag' : "$abs Tage") . ($off > 0 ? ' danach' : ' davor') . ')';
					}
					$text .= $time;
					break;
				}
				$dative = ['new' => 'Neumond', 'first' => 'zunehmenden Halbmond', 'full' => 'Vollmond', 'last' => 'abnehmenden Halbmond'];
				$off = (int)($s['moonOffset'] ?? 0);
				$text = 'Bei jedem ' . ($dative[$s['moonPhase'] ?? 'new'] ?? 'Mondwechsel');
				if ($off !== 0) {
					$abs = abs($off);
					$text .= ' (' . ($abs === 1 ? '1 Tag' : "$abs Tage") . ($off > 0 ? ' danach' : ' davor') . ')';
				}
				$text .= $time;
				break;

			default:
				return 'Ungültiger Zeitplan';
		}

		$extras = [];
		if (!empty($s['months'])) {
			$extras[] = 'nur ' . implode(', ', array_map(static fn (int $m) => self::MONTHS_SHORT[$m], $s['months']));
		}
		if (!empty($s['end'])) {
			$endDays = CivilDate::parse((string)$s['end']);
			if ($endDays !== null) {
				$extras[] = 'bis ' . $this->dateLabel($endDays);
			}
		}
		if (!empty($s['maxRuns'])) {
			$extras[] = 'höchstens ' . (int)$s['maxRuns'] . '×';
		}
		return $extras === [] ? $text : $text . ' (' . implode('; ', $extras) . ')';
	}

	public static function isTriggered(array $s): bool {
		return in_array($s['type'] ?? '', self::TRIGGERED, true);
	}

	/**
	 * Sendezeit eines Posts „nach bestätigter Sichtung“: Tag der Sichtung (Abend) plus Tagesabstand.
	 * „Sofort“ liefert $now.
	 */
	public function sightingTime(array $s, int $seenDay, ?Location $location, int $now): int {
		if (($s['timeMode'] ?? 'immediate') === 'immediate') {
			return $now;
		}
		$tz = new DateTimeZone($s['timezone'] ?? 'UTC');
		return $this->timeOn($s, $seenDay + (int)($s['dayOffset'] ?? 0), $tz, $location);
	}

	public static function duration(int $minutes): string {
		if ($minutes % 1440 === 0) {
			$d = intdiv($minutes, 1440);
			return $d === 1 ? '1 Tag' : "$d Tage";
		}
		if ($minutes % 60 === 0) {
			$h = intdiv($minutes, 60);
			return $h === 1 ? '1 Stunde' : "$h Stunden";
		}
		return $minutes >= 60 ? intdiv($minutes, 60) . ' Std. ' . ($minutes % 60) . ' Min.' : $minutes . ' Minuten';
	}

	public function timeLabel(array $s): string {
		$mode = $s['timeMode'] ?? 'fixed';
		$offset = (int)($s['offset'] ?? 0);
		if ($mode === 'fixed') {
			return 'um ' . ($s['time'] ?? '?') . ' Uhr';
		}
		$event = match ($mode) {
			'sunrise' => 'Sonnenaufgang',
			'sunset' => 'Sonnenuntergang',
			default => 'exakten Zeitpunkt',
		};
		if ($offset === 0) {
			return $mode === 'moment' ? 'zum exakten Zeitpunkt' : 'bei ' . $event;
		}
		$abs = abs($offset);
		$amount = $abs % 60 === 0 ? ($abs / 60) . ' Std.' : ($abs >= 60 ? intdiv($abs, 60) . ' Std. ' . ($abs % 60) . ' Min.' : $abs . ' Min.');
		$article = $mode === 'moment' ? 'dem exakten Zeitpunkt' : 'Sonnen' . ($mode === 'sunrise' ? 'aufgang' : 'untergang');
		return $amount . ($offset < 0 ? ' vor ' : ' nach ') . $article;
	}

	private function dateLabel(int $days): string {
		[$y, $m, $d] = CivilDate::fromDays($days);
		return sprintf('%d. %s %d', $d, self::MONTHS[$m], $y);
	}

	private function dayRuleLabel(array $s, string $suffix = ''): string {
		$mode = $s['dayMode'] ?? 'day';
		if ($mode === 'last') {
			return 'am letzten Tag' . ($suffix !== '' ? $suffix : ' des Monats');
		}
		if ($mode === 'weekday') {
			$nth = (int)($s['nth'] ?? 1);
			$nthText = $nth === -1 ? 'letzten' : $nth . '.';
			return 'am ' . $nthText . ' ' . self::WEEKDAYS[(int)($s['nthWeekday'] ?? 1)] . ($suffix !== '' ? $suffix : ' im Monat');
		}
		$day = (int)($s['monthDay'] ?? 1);
		return 'am ' . $day . '.' . $suffix . ($day > 28 && $suffix === '' ? ' (sonst am Monatsletzten)' : '');
	}

	private function nextMoon(array $s, int $after, DateTimeZone $tz, ?Location $location, int $startDays, ?int $endDays): ?int {
		$phase = (string)$s['moonPhase'];
		$offsetDays = (int)($s['moonOffset'] ?? 0);
		$months = $s['months'] ?? [];
		$k = MoonPhases::lunationAt($after - (abs($offsetDays) + 3) * 86400) - 1;

		for ($i = 0; $i < 1400; $i++) {
			if ($phase === 'crescent') {
				if ($location === null) {
					throw new InvalidScheduleException('Für die Sichel-Prognose muss ein Standort hinterlegt sein.');
				}
				$conj = MoonPhases::phaseTimestamp($k + $i, MoonPhases::NEW);
				$first = CrescentVisibility::firstEvening($conj, $location->latitude, $location->longitude, $tz, (string)($s['crescentLevel'] ?? 'B'));
				$eventDays = $first['days'];
				$event = $first['evening']['sunset'] ?? $conj;
			} else {
				$event = MoonPhases::phaseTimestamp($k + $i, $phase);
				$eventDays = CivilDate::daysOf($event, $tz);
			}
			$targetDays = $eventDays + $offsetDays;
			if ($targetDays < $startDays) {
				continue;
			}
			if ($endDays !== null && $targetDays > $endDays) {
				return null;
			}
			if ($months !== []) {
				[, $m] = CivilDate::fromDays($eventDays);
				if (!in_array($m, $months, true)) {
					continue;
				}
			}
			if (($s['timeMode'] ?? 'fixed') === 'moment') {
				$ts = (int)(round(($event + $offsetDays * 86400 + (int)($s['offset'] ?? 0) * 60) / 60) * 60);
			} else {
				$ts = $this->timeOn($s, $targetDays, $tz, $location);
			}
			if ($ts > $after) {
				return $ts;
			}
		}
		return null;
	}

	private function matches(array $s, int $days, int $startDays): bool {
		[$y, $m, $d] = CivilDate::fromDays($days);
		$months = $s['months'] ?? [];
		if ($months !== [] && !in_array($m, $months, true)) {
			return false;
		}
		$interval = max(1, (int)($s['interval'] ?? 1));

		switch ($s['type']) {
			case 'daily':
				return ($days - $startDays) % $interval === 0;

			case 'weekly':
				$wd = CivilDate::weekday($days);
				if (!in_array($wd, $s['weekdays'] ?? [], true)) {
					return false;
				}
				if ($interval === 1) {
					return true;
				}
				$weekStart = $days - ($wd - 1);
				$anchor = $startDays - (CivilDate::weekday($startDays) - 1);
				return intdiv($weekStart - $anchor, 7) % $interval === 0;

			case 'monthly':
				[$sy, $sm] = CivilDate::fromDays($startDays);
				if ((($y * 12 + $m) - ($sy * 12 + $sm)) % $interval !== 0) {
					return false;
				}
				return $this->matchesDayRule($s, $days, $y, $m, $d);

			case 'yearly':
				if ($m !== (int)$s['month']) {
					return false;
				}
				[$sy] = CivilDate::fromDays($startDays);
				if (($y - $sy) % $interval !== 0) {
					return false;
				}
				return $this->matchesDayRule($s, $days, $y, $m, $d);
		}
		return false;
	}

	private function matchesDayRule(array $s, int $days, int $y, int $m, int $d): bool {
		$dim = CivilDate::daysInMonth($y, $m);
		switch ($s['dayMode'] ?? 'day') {
			case 'last':
				return $d === $dim;
			case 'weekday':
				if (CivilDate::weekday($days) !== (int)$s['nthWeekday']) {
					return false;
				}
				$nth = (int)$s['nth'];
				return $nth === -1 ? $d + 7 > $dim : intdiv($d - 1, 7) + 1 === $nth;
			default:
				return $d === min((int)$s['monthDay'], $dim);
		}
	}

	private function timeOn(array $s, int $days, DateTimeZone $tz, ?Location $location): int {
		$mode = $s['timeMode'] ?? 'fixed';
		[$h, $i] = array_map('intval', explode(':', (string)($s['time'] ?? '09:00')));
		if ($mode === 'sunrise' || $mode === 'sunset') {
			if ($location === null) {
				throw new InvalidScheduleException('Für diesen Zeitplan ist ein Standort erforderlich, aber keiner hinterlegt.');
			}
			$event = SunTimes::event($days, $location->latitude, $location->longitude, $mode);
			if ($event !== null) {
				return (int)(round(($event + (int)($s['offset'] ?? 0) * 60) / 60) * 60);
			}
			// Polartag/-nacht: feste Uhrzeit als Rückfall
		}
		return CivilDate::localTimestamp($days, $h, $i, $tz);
	}

	private function interval(array $in, int $max): int {
		$interval = (int)($in['interval'] ?? 1);
		if ($interval < 1 || $interval > $max) {
			throw new InvalidScheduleException("Das Intervall muss zwischen 1 und $max liegen.");
		}
		return $interval;
	}

	private function dayRule(array $in): array {
		$mode = (string)($in['dayMode'] ?? 'day');
		switch ($mode) {
			case 'day':
				$day = (int)($in['monthDay'] ?? 1);
				if ($day < 1 || $day > 31) {
					throw new InvalidScheduleException('Der Tag im Monat muss zwischen 1 und 31 liegen.');
				}
				return ['dayMode' => 'day', 'monthDay' => $day];
			case 'last':
				return ['dayMode' => 'last'];
			case 'weekday':
				$nth = (int)($in['nth'] ?? 1);
				if (!in_array($nth, [1, 2, 3, 4, 5, -1], true)) {
					throw new InvalidScheduleException('Ungültige Angabe für „der wievielte Wochentag“.');
				}
				$wd = (int)($in['nthWeekday'] ?? 1);
				if ($wd < 1 || $wd > 7) {
					throw new InvalidScheduleException('Bitte einen Wochentag auswählen.');
				}
				return ['dayMode' => 'weekday', 'nth' => $nth, 'nthWeekday' => $wd];
		}
		throw new InvalidScheduleException('Ungültige Tagesregel.');
	}

	/**
	 * @return int[]
	 */
	private function intList(mixed $value, int $min, int $max): array {
		if (!is_array($value)) {
			return [];
		}
		$out = [];
		foreach ($value as $v) {
			if (is_numeric($v)) {
				$v = (int)$v;
				if ($v >= $min && $v <= $max) {
					$out[$v] = $v;
				}
			}
		}
		ksort($out);
		return array_values($out);
	}
}
