<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Bible;

/**
 * Bibelstellen im (bereinigten) Telegram-HTML verlinken: „Joh 3,16“ → <a href="…">Joh 3,16</a>.
 * Text in <a>, <code> und <pre> bleibt unverändert.
 */
class RefLinker {
	/** Übersetzungen auf bibleserver.com */
	public const TRANSLATIONS = [
		'SLT' => 'Schlachter 2000',
		'LUT' => 'Luther 2017',
		'ELB' => 'Elberfelder',
		'NGU' => 'Neue Genfer Übersetzung',
		'MENG' => 'Menge',
		'HFA' => 'Hoffnung für alle',
		'NLB' => 'Neues Leben',
		'EU' => 'Einheitsübersetzung',
	];

	private const PATTERN = '/(?<![\p{L}\d])((?:[1-5]\.?\s?)?\p{Lu}[\p{L}]{1,20}\.?)\s?(\d{1,3})\s?[,:]\s?(\d{1,3})(?:\s?[-–]\s?(\d{1,3}))?(?:\s?ff?\.)?(?![\d\p{L}])/u';

	public function __construct(
		private BibleService $bible,
	) {
	}

	/**
	 * @param string $target „bibleserver:SLT“ oder eigenes Muster mit {buch}, {kapitel}, {vers}, {stelle}
	 */
	public function link(string $html, string $target = 'bibleserver:SLT'): string {
		$parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
		$skip = 0;
		$out = '';
		foreach ($parts as $part) {
			if ($part !== '' && $part[0] === '<') {
				if (preg_match('#^<(a|code|pre)\b#i', $part)) {
					$skip++;
				} elseif (preg_match('#^</(a|code|pre)>#i', $part)) {
					$skip = max(0, $skip - 1);
				}
				$out .= $part;
				continue;
			}
			$out .= $skip > 0 ? $part : $this->linkText($part, $target);
		}
		return $out;
	}

	private function linkText(string $text, string $target): string {
		return preg_replace_callback(self::PATTERN, function (array $m) use ($target) {
			$plain = $m[1] . ' ' . $m[2] . ',' . $m[3] . (isset($m[4]) && $m[4] !== '' ? '-' . $m[4] : '');
			$ref = Reference::parse(html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if ($ref === null || $this->bible->text($ref) === null) {
				return $m[0];
			}
			$url = self::url($ref, $target);
			return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $m[0] . '</a>';
		}, $text) ?? $text;
	}

	public static function url(Reference $ref, string $target = 'bibleserver:SLT'): string {
		$book = str_replace(' ', '', Books::name($ref->book));
		$verses = $ref->verseFrom . ($ref->verseTo !== $ref->verseFrom ? '-' . $ref->verseTo : '');
		if (str_starts_with($target, 'bibleserver:')) {
			$code = substr($target, 12) ?: 'SLT';
			return 'https://www.bibleserver.com/' . rawurlencode($code) . '/' . rawurlencode($book . $ref->chapter . ',' . $verses);
		}
		return strtr($target, [
			'{buch}' => rawurlencode(Books::name($ref->book)),
			'{kapitel}' => (string)$ref->chapter,
			'{vers}' => $verses,
			'{stelle}' => rawurlencode($ref->label()),
		]);
	}
}
