<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\Bible\BibleService;
use OCA\TelegramPlaner\Bible\Reference;
use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\Parasha;
use OCA\TelegramPlaner\Schedule\ScheduleEngine;
use OCA\TelegramPlaner\Telegram\TelegramHtml;

/**
 * Platzhalter für den biblischen Kalender: Wochenabschnitt, Zählung bis Schawuot und Monat nach bestätigter Sichtung.
 */
class CalendarService {
	public const OMER_DAYS = 50;

	public function __construct(
		private BibleService $bible,
		private Store $store,
	) {
	}

	/** Leseplan eines Kanals (ohne Einstellung: üblicher Zyklus außerhalb Israels). */
	public function plan(?Channel $channel): array {
		$raw = $channel?->option('parasha');
		try {
			return Parasha::normalizePlan(is_array($raw) ? $raw : []);
		} catch (\InvalidArgumentException) {
			return ['mode' => 'diaspora'];
		}
	}

	/**
	 * Lesungen ab einem Tag (für die Vorschau in der Oberfläche).
	 *
	 * @return array<array{date:string,name:string,hebrew:string,range:string}>
	 */
	public function parashaList(array $plan, int $fromDays, int $count): array {
		$out = [];
		$day = $fromDays;
		for ($i = 0; $i < $count; $i++) {
			$r = Parasha::forDay($day, $plan);
			if ($r === null) {
				break;
			}
			$out[] = [
				'date' => CivilDate::format($r['day']),
				'name' => Parasha::name($r['idx']),
				'hebrew' => Parasha::hebrew($r['idx']),
				'range' => Parasha::range($r['idx']),
			];
			$day = $r['day'] + 1;
		}
		return $out;
	}

	/**
	 * Auflöser für {parascha…}, {omer…}, {bibl_monat}, {monatstag}, {sichtung_datum}.
	 */
	public function resolver(?Channel $channel, ?Post $post, int $occurrence, string $timezone, bool $html): callable {
		$tz = new DateTimeZone($timezone);
		$days = CivilDate::daysOf($occurrence, $tz);
		$plan = null;
		$sighting = false;
		return function (string $key, ?string $arg) use ($channel, $post, $days, $html, &$plan, &$sighting): ?string {
			if (str_starts_with($key, 'parascha')) {
				$plan ??= $this->plan($channel);
				$use = $plan;
				if ($arg !== null && in_array(trim($arg), ['israel', 'diaspora'], true)) {
					$use = ['mode' => trim($arg)];
				}
				return $this->parasha($key, $use, $days, $html);
			}
			if (str_starts_with($key, 'omer')) {
				return $this->omer($key, $arg, $channel, $post, $days);
			}
			if ($key === 'bibl_monat' || $key === 'monatstag' || $key === 'sichtung_datum') {
				if ($sighting === false) {
					$sighting = $channel !== null ? $this->latestSighting((int)$channel->getId(), $days) : null;
				}
				return $this->month($key, $sighting, $days);
			}
			return null;
		};
	}

	private function parasha(string $key, array $plan, int $days, bool $html): ?string {
		$r = Parasha::forDay($days, $plan);
		if ($r === null) {
			return in_array($key, ['parascha', 'parascha_hebr', 'parascha_stellen', 'parascha_datum', 'parascha_vers', 'parascha_naechste'], true) ? '–' : null;
		}
		switch ($key) {
			case 'parascha':
				return Parasha::name($r['idx']);
			case 'parascha_hebr':
				return Parasha::hebrew($r['idx']);
			case 'parascha_stellen':
				return Parasha::range($r['idx']);
			case 'parascha_datum':
				return $this->longDate($r['day']);
			case 'parascha_naechste':
				$n = Parasha::forDay($r['day'] + 1, $plan);
				return $n === null ? '–' : Parasha::name($n['idx']);
			case 'parascha_vers':
				[$book, $chapter, $verse] = Parasha::firstVerse($r['idx']);
				$text = $this->bible->text(new Reference($book, $chapter, $verse, $verse));
				if ($text === null) {
					return '–';
				}
				$ref = Parasha::BOOKS[$book] . ' ' . $chapter . ',' . $verse;
				return $html
					? '„' . TelegramHtml::escape($text) . '“ (' . $ref . ')'
					: '„' . $text . '“ (' . $ref . ')';
		}
		return null;
	}

	/**
	 * Erster Tag der Zählung: Argument {omer:2027-03-28}, sonst die Einstellung am Post oder am Kanal.
	 */
	public function omerStart(?string $arg, ?Channel $channel, ?Post $post): ?int {
		foreach ([$arg, $post?->option('omerStart'), $channel?->option('omerStart')] as $candidate) {
			if (is_string($candidate) && ($d = CivilDate::parse(trim($candidate))) !== null) {
				return $d;
			}
		}
		return null;
	}

	private function omer(string $key, ?string $arg, ?Channel $channel, ?Post $post, int $days): ?string {
		if (!in_array($key, ['omer', 'omer_tag', 'omer_wochen', 'omer_rest'], true)) {
			return null;
		}
		$start = $this->omerStart($arg, $channel, $post);
		if ($start === null) {
			return '–';
		}
		$n = $days - $start + 1;
		if ($n < 1 || $n > self::OMER_DAYS) {
			return '–';
		}
		return match ($key) {
			'omer' => self::omerSentence($n),
			'omer_tag' => (string)$n,
			'omer_wochen' => self::weeksAndDays($n),
			'omer_rest' => (string)(self::OMER_DAYS - $n),
		};
	}

	/** „Heute ist der 12. Tag der Zählung – das sind 1 Woche und 5 Tage.“ */
	public static function omerSentence(int $n): string {
		if ($n >= self::OMER_DAYS) {
			return 'Heute ist der 50. Tag – Schawuot, das Fest der Wochen.';
		}
		$text = 'Heute ist der ' . $n . '. Tag der Zählung';
		if ($n >= 7) {
			$text .= ' – das ' . ($n === 7 ? 'ist' : 'sind') . ' ' . self::weeksAndDays($n);
		}
		return $text . '.';
	}

	public static function weeksAndDays(int $n): string {
		$w = intdiv($n, 7);
		$d = $n % 7;
		$parts = [];
		if ($w > 0) {
			$parts[] = $w . ($w === 1 ? ' Woche' : ' Wochen');
		}
		if ($d > 0) {
			$parts[] = $d . ($d === 1 ? ' Tag' : ' Tage');
		}
		return implode(' und ', $parts);
	}

	/** Letzte bestätigte Sichtung bis zu einem Tag. */
	public function latestSighting(int $channelId, int $days): ?array {
		return $this->store->one('tgp_sightings', [
			'channel_id' => $channelId,
			'status' => 'seen',
			'seen_day' => ['<=', $days],
		], ['seen_day' => 'DESC']);
	}

	private function month(string $key, ?array $sighting, int $days): string {
		if ($sighting === null || $sighting['seen_day'] === null) {
			return '–';
		}
		$seen = (int)$sighting['seen_day'];
		return match ($key) {
			'sichtung_datum' => $this->longDate($seen),
			'bibl_monat' => $sighting['month_no'] !== null ? (int)$sighting['month_no'] . '. Monat' : '–',
			// Der Monat beginnt am Abend der Sichtung; der folgende Tag ist der erste Tag des Monats
			'monatstag' => (string)max(1, $days - $seen),
			default => '–',
		};
	}

	private function longDate(int $days): string {
		[$y, $m, $d] = CivilDate::fromDays($days);
		$dt = new DateTimeImmutable(sprintf('%04d-%02d-%02d 12:00', $y, $m, $d));
		return ScheduleEngine::WEEKDAYS[(int)$dt->format('N')] . ', ' . $d . '. ' . ScheduleEngine::MONTHS[$m] . ' ' . $y;
	}
}
