<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Bible;

/**
 * Bibelstelle innerhalb eines Kapitels, z. B. „Johannes 3,16“ oder „Psalm 23,1-3“.
 */
final class Reference {
	/** Bücher mit nur einem Kapitel (Obadja, Philemon, 2./3. Johannes, Judas) */
	public const SINGLE_CHAPTER = [31, 57, 63, 64, 65];

	public function __construct(
		public readonly int $book,
		public readonly int $chapter,
		public readonly int $verseFrom,
		public readonly int $verseTo,
	) {
	}

	/**
	 * Versteht „Joh 3,16“, „Johannes 3:16“, „1. Mose 1,1-3“, „1Kor 13,4–7“, „Ps 23,1.2“.
	 */
	public static function parse(string $text): ?self {
		$text = trim(str_replace(["\u{2013}", "\u{2014}", "\u{00A0}"], ['-', '-', ' '], $text));
		if (!preg_match('/^((?:[1-5]|iii|ii|iv|v|i)\.?\s*)?([^\d\s,:.][^\d,:]*?)\s*(\d{1,3})\s*[,:]\s*(\d{1,3})\s*(?:[-.]\s*(\d{1,3}))?\s*[a-c]?$/iu', $text, $m)) {
			// Einkapitelige Bücher ohne Kapitelangabe: „Judas 24“, „3. Johannes 2“
			if (preg_match('/^((?:[1-5]|iii|ii|iv|v|i)\.?\s*)?([^\d\s,:.][^\d,:]*?)\s*(\d{1,3})\s*(?:[-.]\s*(\d{1,3}))?$/iu', $text, $s)) {
				$single = self::parse(trim(($s[1] ?? '') . $s[2]) . ' 1,' . $s[3] . (isset($s[4]) && $s[4] !== '' ? '-' . $s[4] : ''));
				if ($single !== null && in_array($single->book, self::SINGLE_CHAPTER, true)) {
					return $single;
				}
			}
			return null;
		}
		$prefix = trim($m[1] ?? '');
		$book = Books::find($prefix . ' ' . trim($m[2]));
		if ($book === null && $prefix !== '') {
			// „II Kor“ → „2 Kor“
			$digit = ['i' => '1', 'ii' => '2', 'iii' => '3', 'iv' => '4', 'v' => '5'][strtolower(rtrim($prefix, '.'))] ?? rtrim($prefix, '.');
			$book = Books::find($digit . trim($m[2]));
		}
		if ($book === null) {
			return null;
		}
		$chapter = (int)$m[3];
		$from = (int)$m[4];
		$to = isset($m[5]) && $m[5] !== '' ? (int)$m[5] : $from;
		if ($chapter < 1 || $from < 1 || $to < $from || $to - $from > 40) {
			return null;
		}
		return new self($book, $chapter, $from, $to);
	}

	public function label(): string {
		return Books::name($this->book) . ' ' . $this->position();
	}

	public function shortLabel(): string {
		return Books::short($this->book) . ' ' . $this->position();
	}

	private function position(): string {
		$verses = $this->verseFrom === $this->verseTo ? (string)$this->verseFrom : $this->verseFrom . '-' . $this->verseTo;
		return in_array($this->book, self::SINGLE_CHAPTER, true) ? $verses : $this->chapter . ',' . $verses;
	}

	/** Eindeutiger Schlüssel für Vergleiche: „43:3:16-16“ */
	public function key(): string {
		return $this->book . ':' . $this->chapter . ':' . $this->verseFrom . '-' . $this->verseTo;
	}
}
