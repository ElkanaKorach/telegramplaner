<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Bible;

/**
 * Gemeinfreie Bibeltexte, die mit der App ausgeliefert werden (data/bible/*.tsv.gz).
 * Geschützte Übersetzungen wie die Schlachter 2000 tragen Benutzer selbst in ihre Verslisten ein.
 */
class BibleService {
	/**
	 * Mitgelieferte Übersetzungen. Sie folgen der deutschen Verszählung (wie Luther,
	 * Schlachter und Elberfelder), damit Stellenangaben zwischen den Übersetzungen passen.
	 */
	public const TRANSLATIONS = [
		'luther1912' => 'Luther 1912',
	];
	public const DEFAULT = 'luther1912';

	/** @var array<string, array<string,string>> */
	private array $texts = [];

	public static function label(string $translation): string {
		return self::TRANSLATIONS[$translation] ?? $translation;
	}

	public static function exists(string $translation): bool {
		return isset(self::TRANSLATIONS[$translation]);
	}

	/**
	 * Text einer Stelle oder null, wenn einer der Verse fehlt.
	 */
	public function text(Reference $ref, string $translation = self::DEFAULT): ?string {
		$verses = $this->load($translation);
		$parts = [];
		for ($v = $ref->verseFrom; $v <= $ref->verseTo; $v++) {
			$key = $ref->book . ':' . $ref->chapter . ':' . $v;
			if (!isset($verses[$key])) {
				return null;
			}
			$parts[] = $verses[$key];
		}
		return implode(' ', $parts);
	}

	/**
	 * @return array<string,string> "buch:kapitel:vers" => Text
	 */
	private function load(string $translation): array {
		if (!self::exists($translation)) {
			$translation = self::DEFAULT;
		}
		if (!isset($this->texts[$translation])) {
			$file = dirname(__DIR__, 2) . '/data/bible/' . $translation . '.tsv.gz';
			$verses = [];
			$handle = gzopen($file, 'rb');
			if ($handle === false) {
				throw new \RuntimeException('Bibeltext ' . $translation . ' fehlt im App-Ordner.');
			}
			while (($line = gzgets($handle)) !== false) {
				$parts = explode("\t", rtrim($line, "\r\n"), 4);
				if (count($parts) === 4) {
					$verses[$parts[0] . ':' . $parts[1] . ':' . $parts[2]] = $parts[3];
				}
			}
			gzclose($handle);
			$this->texts[$translation] = $verses;
		}
		return $this->texts[$translation];
	}
}
