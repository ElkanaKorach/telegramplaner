<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Bible;

/**
 * Die 66 Bücher der Bibel mit deutschen Namen und gebräuchlichen Abkürzungen.
 */
final class Books {
	/** Nummer => [Anzeigename, Kurzform, weitere Schreibweisen] */
	public const BOOKS = [
		1 => ['1. Mose', '1Mo', ['Genesis', 'Gen', '1Mose', '1Mos', 'Gn']],
		2 => ['2. Mose', '2Mo', ['Exodus', 'Ex', '2Mose', '2Mos']],
		3 => ['3. Mose', '3Mo', ['Levitikus', 'Lev', '3Mose', '3Mos']],
		4 => ['4. Mose', '4Mo', ['Numeri', 'Num', '4Mose', '4Mos']],
		5 => ['5. Mose', '5Mo', ['Deuteronomium', 'Dtn', 'Dt', '5Mose', '5Mos']],
		6 => ['Josua', 'Jos', []],
		7 => ['Richter', 'Ri', ['Richt']],
		8 => ['Ruth', 'Rt', ['Rut', 'Ru']],
		9 => ['1. Samuel', '1Sam', ['1Sa', '1Samuel']],
		10 => ['2. Samuel', '2Sam', ['2Sa', '2Samuel']],
		11 => ['1. Könige', '1Kön', ['1Kö', '1Koenige', '1Koen', '1Kon', '1Könige', '1Kg']],
		12 => ['2. Könige', '2Kön', ['2Kö', '2Koenige', '2Koen', '2Kon', '2Könige', '2Kg']],
		13 => ['1. Chronik', '1Chr', ['1Chronik', '1Ch']],
		14 => ['2. Chronik', '2Chr', ['2Chronik', '2Ch']],
		15 => ['Esra', 'Esr', ['Esa']],
		16 => ['Nehemia', 'Neh', []],
		17 => ['Esther', 'Est', ['Ester', 'Esth']],
		18 => ['Hiob', 'Hi', ['Ijob', 'Job', 'Hiob']],
		19 => ['Psalm', 'Ps', ['Psalmen', 'Psa', 'Pss']],
		20 => ['Sprüche', 'Spr', ['Sprueche', 'Sprichwörter', 'Prov']],
		21 => ['Prediger', 'Pred', ['Prd', 'Kohelet', 'Koh', 'Ekklesiastes']],
		22 => ['Hoheslied', 'Hld', ['Hohelied', 'Hohes Lied', 'Hl']],
		23 => ['Jesaja', 'Jes', ['Js']],
		24 => ['Jeremia', 'Jer', []],
		25 => ['Klagelieder', 'Kla', ['Klgl', 'Klg', 'Klagel']],
		26 => ['Hesekiel', 'Hes', ['Ezechiel', 'Ez', 'Ezech']],
		27 => ['Daniel', 'Dan', ['Da', 'Dn']],
		28 => ['Hosea', 'Hos', []],
		29 => ['Joel', 'Joel', ['Joe']],
		30 => ['Amos', 'Am', []],
		31 => ['Obadja', 'Obd', ['Ob', 'Obad']],
		32 => ['Jona', 'Jon', ['Jonas']],
		33 => ['Micha', 'Mi', ['Mic']],
		34 => ['Nahum', 'Nah', ['Na']],
		35 => ['Habakuk', 'Hab', []],
		36 => ['Zephanja', 'Zeph', ['Zefanja', 'Zef']],
		37 => ['Haggai', 'Hag', ['Hagg']],
		38 => ['Sacharja', 'Sach', ['Sacharia', 'Sa']],
		39 => ['Maleachi', 'Mal', []],
		40 => ['Matthäus', 'Mt', ['Matth', 'Mat', 'Matthaeus', 'Matthäusevangelium']],
		41 => ['Markus', 'Mk', ['Mark', 'Mr']],
		42 => ['Lukas', 'Lk', ['Luk', 'Lc']],
		43 => ['Johannes', 'Joh', ['Jh']],
		44 => ['Apostelgeschichte', 'Apg', ['Act', 'Apostelgesch']],
		45 => ['Römer', 'Röm', ['Roem', 'Rom', 'Roemer', 'Rm']],
		46 => ['1. Korinther', '1Kor', ['1Ko', '1Korinther']],
		47 => ['2. Korinther', '2Kor', ['2Ko', '2Korinther']],
		48 => ['Galater', 'Gal', []],
		49 => ['Epheser', 'Eph', []],
		50 => ['Philipper', 'Phil', ['Php', 'Phl']],
		51 => ['Kolosser', 'Kol', []],
		52 => ['1. Thessalonicher', '1Thess', ['1Th', '1Thes', '1Thessalonicher']],
		53 => ['2. Thessalonicher', '2Thess', ['2Th', '2Thes', '2Thessalonicher']],
		54 => ['1. Timotheus', '1Tim', ['1Ti', '1Timotheus']],
		55 => ['2. Timotheus', '2Tim', ['2Ti', '2Timotheus']],
		56 => ['Titus', 'Tit', []],
		57 => ['Philemon', 'Phlm', ['Phm', 'Philem']],
		58 => ['Hebräer', 'Hebr', ['Heb', 'Hebraeer']],
		59 => ['Jakobus', 'Jak', ['Jk', 'Jakob']],
		60 => ['1. Petrus', '1Petr', ['1Pet', '1Pt', '1Petrus']],
		61 => ['2. Petrus', '2Petr', ['2Pet', '2Pt', '2Petrus']],
		62 => ['1. Johannes', '1Joh', ['1Jo', '1Johannes', '1Jh']],
		63 => ['2. Johannes', '2Joh', ['2Jo', '2Johannes', '2Jh']],
		64 => ['3. Johannes', '3Joh', ['3Jo', '3Johannes', '3Jh']],
		65 => ['Judas', 'Jud', ['Jd']],
		66 => ['Offenbarung', 'Offb', ['Off', 'Apk', 'Apokalypse', 'Offenb']],
	];

	/** @var array<string,int>|null */
	private static ?array $index = null;

	public static function name(int $book): string {
		return self::BOOKS[$book][0] ?? '?';
	}

	public static function short(int $book): string {
		return self::BOOKS[$book][1] ?? '?';
	}

	/** Buchnummer zu einer Schreibweise wie „1. Mose“, „1Mo“, „Röm“ oder „Roemer“. */
	public static function find(string $text): ?int {
		if (self::$index === null) {
			self::$index = [];
			foreach (self::BOOKS as $no => [$name, $short, $aliases]) {
				foreach (array_merge([$name, $short], $aliases) as $alias) {
					self::$index[self::normalize($alias)] = $no;
				}
			}
		}
		return self::$index[self::normalize($text)] ?? null;
	}

	public static function normalize(string $text): string {
		$text = mb_strtolower(trim($text));
		$text = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $text);
		return preg_replace('/[^a-z0-9]/', '', $text) ?? '';
	}
}
