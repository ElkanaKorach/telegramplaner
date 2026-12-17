<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCP\Files\File;

/**
 * Was für einen Termin aus den Sammlungen eines Posts gewählt wurde.
 */
final class BlockSelection {
	/** @var array{reference:string,text:string,translation:string,collection:string}|null */
	public ?array $verse = null;
	/** @var array{key:string,name:string,text:?string,file:?File,collection:string}|null */
	public ?array $pool = null;
	/** Neuer Stand der Reihenfolge, wird nach erfolgreichem Senden gespeichert. */
	public array $rotation = [];
	/** Hinweise für die Vorschau (z. B. leere Sammlung). */
	public array $notes = [];
	/** Wird beim Senden zufällig gewählt? (Vorschau zeigt dann nur ein Beispiel) */
	public bool $verseRandom = false;
	public bool $poolRandom = false;
	/** Merkvers: full, gaps oder start */
	public ?string $memoryStage = null;

	/** Kurzbeschreibung für den Verlauf. */
	public function detail(): ?string {
		$parts = [];
		if ($this->verse !== null) {
			$parts[] = 'Vers: ' . $this->verse['reference'];
		}
		if ($this->pool !== null) {
			$parts[] = 'Zufall: ' . ($this->pool['name'] !== '' ? $this->pool['name'] : mb_substr(trim(strip_tags((string)$this->pool['text'])), 0, 40));
		}
		return $parts === [] ? null : mb_substr(implode(' · ', $parts), 0, 500);
	}
}
