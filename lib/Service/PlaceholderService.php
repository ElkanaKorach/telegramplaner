<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\CrescentVisibility;
use OCA\TelegramPlaner\Schedule\Location;
use OCA\TelegramPlaner\Schedule\MoonPhases;
use OCA\TelegramPlaner\Schedule\ScheduleEngine;
use OCA\TelegramPlaner\Schedule\SunTimes;

/**
 * Ersetzt Platzhalter wie {datum} oder {sonnenuntergang} zum Sendezeitpunkt.
 */
class PlaceholderService {
	/** Für die Oberfläche: Platzhalter => Beschreibung */
	public const LIST = [
		'{datum}' => 'Datum des Termins (04.12.2026)',
		'{datum_lang}' => 'Datum ausgeschrieben (Freitag, 4. Dezember 2026)',
		'{wochentag}' => 'Wochentag (Freitag)',
		'{uhrzeit}' => 'Uhrzeit des Termins (16:05)',
		'{monat}' => 'Monatsname (Dezember)',
		'{jahr}' => 'Jahr (2026)',
		'{sonnenaufgang}' => 'Sonnenaufgang am Termintag',
		'{sonnenuntergang}' => 'Sonnenuntergang am Termintag',
		'{sonnenuntergang_morgen}' => 'Sonnenuntergang am Folgetag',
		'{naechster_neumond}' => 'Datum des nächsten Neumonds',
		'{naechster_neumond_zeit}' => 'Datum und Uhrzeit des nächsten Neumonds',
		'{naechster_vollmond}' => 'Datum des nächsten Vollmonds',
		'{naechster_vollmond_zeit}' => 'Datum und Uhrzeit des nächsten Vollmonds',
		'{mondphase}' => 'Aktuelle Mondphase',
		'{nr}' => 'Laufende Nummer der Sendung',
		'{tage_bis:2027-04-01}' => 'Tage bis zu einem Datum (Countdown)',
		'{tage_seit:2027-01-01}' => 'Tage seit einem Datum (Zähler, ab 1)',
		'{sonnenuntergang:Jerusalem}' => 'Sonnenuntergang an einem anderen Ort (Ortszeit)',
		'{sonnenaufgang:Berlin}' => 'Sonnenaufgang an einem anderen Ort (Ortszeit)',
		'{sichel}' => 'Prognose der ersten sichtbaren Mondsichel',
		'{countdown:schabbat}' => 'Restzeit, aktualisiert sich im gesendeten Post (schabbat, sonnenuntergang, neumond, ereignis oder 2026-12-24 18:00)',
		'{wert:Spendenstand}' => 'Wert aus der Wertetabelle des Kanals',
		'{teil}' => 'Reihe: „Teil 3 von 8“',
		'{vorheriger_teil}' => 'Reihe: Link auf den vorherigen Teil',
		'{ereignis}' => 'Ereignis: Titel (auch _datum, _uhrzeit, _ort, _link, _text)',
		'{vers}' => 'Vers aus der Versliste mit Stelle',
		'{vers_text}' => 'Nur der Text des Verses',
		'{vers_stelle}' => 'Nur die Stelle (Johannes 3,16)',
		'{vers_uebersetzung}' => 'Name der Übersetzung',
		'{vers:Joh 3,16}' => 'Fester Vers mit Stelle',
		'{vers2}' => 'Doppelvers: zweiter Vers (Neues Testament)',
		'{vers_luecken}' => 'Vers mit Lücken zum Auswendiglernen',
		'{vers_anfang}' => 'Nur der Anfang des Verses',
		'{zufall}' => 'Text aus der Zufallssammlung',
		'{parascha}' => 'Wochenabschnitt des kommenden Sabbats (Wajigasch); Leseplan je Kanal',
		'{parascha_stellen}' => 'Umfang des Wochenabschnitts (1. Mose 44,18 – 47,27)',
		'{parascha_hebr}' => 'Wochenabschnitt hebräisch (ויגש)',
		'{parascha_vers}' => 'Erster Vers des Wochenabschnitts mit Stelle',
		'{parascha_datum}' => 'Datum des Sabbats, an dem der Abschnitt gelesen wird',
		'{parascha_naechste}' => 'Wochenabschnitt der Woche danach',
		'{omer}' => 'Zählung bis Schawuot: „Heute ist der 12. Tag der Zählung – das sind 1 Woche und 5 Tage.“',
		'{omer_tag}' => 'Zählung bis Schawuot: nur die Zahl (12)',
		'{omer_wochen}' => 'Zählung bis Schawuot: „1 Woche und 5 Tage“',
		'{omer_rest}' => 'Tage bis Schawuot',
		'{bibl_monat}' => 'Monat nach der letzten bestätigten Sichtung („10. Monat“)',
		'{monatstag}' => 'Tag im Monat seit der letzten bestätigten Sichtung',
		'{sichtung_datum}' => 'Datum des Abends, an dem die Sichel gesehen wurde',
	];

	private const PHASE_NAMES = [
		'new' => 'Neumond', 'waxing_crescent' => 'zunehmende Sichel', 'first' => 'zunehmender Halbmond',
		'waxing_gibbous' => 'zunehmender Mond', 'full' => 'Vollmond', 'waning_gibbous' => 'abnehmender Mond',
		'last' => 'abnehmender Halbmond', 'waning_crescent' => 'abnehmende Sichel',
	];

	/**
	 * @param callable(string,?string):?string|null $resolver weitere Platzhalter (Vers, Zufall); null = nicht zuständig
	 */
	public function __construct(
		private PlaceService $places,
	) {
	}

	public function render(string $text, int $occurrence, string $timezone, ?Location $location, int $runNumber, ?callable $resolver = null, ?string $userId = null): string {
		if (!str_contains($text, '{')) {
			return $text;
		}
		$tz = new DateTimeZone($timezone);
		$dt = (new DateTimeImmutable('@' . $occurrence))->setTimezone($tz);
		$days = CivilDate::daysOf($occurrence, $tz);

		return preg_replace_callback('/\{([a-z_0-9]+)(?::([^{}]{1,40}))?\}/u', function (array $m) use ($dt, $days, $tz, $location, $runNumber, $occurrence, $resolver, $userId) {
			$key = $m[1];
			$arg = isset($m[2]) && $m[2] !== '' ? $m[2] : null;
			if ($resolver !== null) {
				$value = $resolver($key, $arg);
				if ($value !== null) {
					return $value;
				}
			}
			switch ($key) {
				case 'datum':
					return $dt->format('d.m.Y');
				case 'datum_lang':
					return $this->longDate($dt);
				case 'wochentag':
					return ScheduleEngine::WEEKDAYS[(int)$dt->format('N')];
				case 'uhrzeit':
					return $dt->format('H:i');
				case 'monat':
					return ScheduleEngine::MONTHS[(int)$dt->format('n')];
				case 'jahr':
					return $dt->format('Y');
				case 'sonnenaufgang':
				case 'sonnenuntergang':
				case 'sonnenuntergang_morgen':
					$loc = $location;
					$placeTz = $tz;
					if ($arg !== null) {
						$place = $this->places->find($arg, $userId);
						if ($place === null) {
							return $m[0];
						}
						[$loc, $tzName] = $place;
						$placeTz = new DateTimeZone($tzName);
					}
					if ($loc === null) {
						return '–';
					}
					$event = $key === 'sonnenaufgang' ? SunTimes::SUNRISE : SunTimes::SUNSET;
					$ts = SunTimes::event($days + ($key === 'sonnenuntergang_morgen' ? 1 : 0), $loc->latitude, $loc->longitude, $event);
					return $ts === null ? '–' : $this->clock((int)(round($ts / 60) * 60), $placeTz);
				case 'sichel':
					if ($location === null) {
						return '–';
					}
					return $this->crescentText($occurrence, $location, $tz);
				case 'tage_seit':
					$since = $arg !== null ? CivilDate::parse(trim($arg)) : null;
					if ($since === null) {
						return $m[0];
					}
					return (string)max(0, $days - $since + 1);
				case 'naechster_neumond':
				case 'naechster_neumond_zeit':
				case 'naechster_vollmond':
				case 'naechster_vollmond_zeit':
					$phase = str_contains($key, 'neumond') ? MoonPhases::NEW : MoonPhases::FULL;
					$ts = MoonPhases::next($phase, $occurrence - 60);
					$moon = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
					return str_ends_with($key, '_zeit')
						? $this->longDate($moon) . ', ' . $moon->format('H:i') . ' Uhr'
						: $this->longDate($moon);
				case 'mondphase':
					return self::PHASE_NAMES[MoonPhases::phaseNameAt($occurrence)] ?? '';
				case 'nr':
					return (string)$runNumber;
				case 'tage_bis':
					$target = $arg !== null ? CivilDate::parse(trim($arg)) : null;
					if ($target === null) {
						return $m[0];
					}
					return (string)max(0, $target - $days);
			}
			return $m[0];
		}, $text) ?? $text;
	}

	/**
	 * „Neumond am Mittwoch, 9. Dezember 2026; erste Sichel voraussichtlich am Freitag, 11. Dezember 2026 (mit bloßem Auge leicht sichtbar)“
	 */
	public function crescentText(int $occurrence, Location $location, DateTimeZone $tz): string {
		$conj = CrescentVisibility::lastNewMoon($occurrence + 3 * 86400);
		if ($conj < $occurrence - 4 * 86400) {
			$conj = MoonPhases::next(MoonPhases::NEW, $occurrence);
		}
		$first = CrescentVisibility::firstEvening($conj, $location->latitude, $location->longitude, $tz, 'B');
		$conjDt = (new DateTimeImmutable('@' . $conj))->setTimezone($tz);
		[$y, $mo, $d] = CivilDate::fromDays($first['days']);
		$day = (new DateTimeImmutable(sprintf('%04d-%02d-%02d 12:00', $y, $mo, $d), $tz));
		return 'Neumond am ' . $this->longDate($conjDt) . '; erste Sichel voraussichtlich am ' . $this->longDate($day)
			. ' (' . $first['evening']['label'] . ')';
	}

	private function longDate(DateTimeImmutable $dt): string {
		return ScheduleEngine::WEEKDAYS[(int)$dt->format('N')] . ', ' . $dt->format('j') . '. '
			. ScheduleEngine::MONTHS[(int)$dt->format('n')] . ' ' . $dt->format('Y');
	}

	private function clock(int $ts, DateTimeZone $tz): string {
		return (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('H:i');
	}
}
