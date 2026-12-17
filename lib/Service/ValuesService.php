<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Werte für {wert:Name} aus einer Tabelle in Nextcloud (CSV, XLSX oder ODS).
 * Spalte A: Name, Spalte B: Wert. Die erste Tabelle der Datei zählt.
 */
class ValuesService {
	/** @var array<string,array<string,string>> */
	private array $cache = [];

	public function __construct(
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array<string,string> Name (klein geschrieben) => Wert
	 */
	public function forChannel(Channel $channel): array {
		$file = $channel->option('valuesFile');
		if (!is_array($file) || empty($file['owner'])) {
			return [];
		}
		$key = $channel->getId() . ':' . ($file['fileId'] ?? '') . ':' . ($file['path'] ?? '');
		if (!isset($this->cache[$key])) {
			try {
				$this->cache[$key] = $this->read($this->file($file));
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Wertetabelle nicht lesbar: ' . $e->getMessage(), ['app' => 'telegramplaner']);
				$this->cache[$key] = [];
			}
		}
		return $this->cache[$key];
	}

	/**
	 * Inhalt für die Vorschau in den Kanal-Einstellungen.
	 *
	 * @throws ValidationException
	 */
	public function preview(string $owner, ?int $fileId, ?string $path): array {
		try {
			$values = $this->read($this->file(['owner' => $owner, 'fileId' => $fileId, 'path' => $path]));
		} catch (ValidationException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new ValidationException('Die Tabelle konnte nicht gelesen werden: ' . $e->getMessage());
		}
		$out = [];
		foreach ($values as $name => $value) {
			$out[] = ['name' => $this->names[$name] ?? $name, 'value' => $value];
		}
		return $out;
	}

	private ?string $tmp = null;

	private function closeZip(\ZipArchive $zip): void {
		$zip->close();
		if ($this->tmp !== null) {
			@unlink($this->tmp);
			$this->tmp = null;
		}
	}

	/** Originalschreibweise der Namen für die Anzeige */
	private array $names = [];

	/**
	 * @throws ValidationException
	 */
	private function file(array $ref): File {
		$folder = $this->rootFolder->getUserFolder((string)$ref['owner']);
		$node = null;
		if (!empty($ref['fileId'])) {
			$node = $folder->getFirstNodeById((int)$ref['fileId']);
		}
		if ($node === null && !empty($ref['path'])) {
			try {
				$node = $folder->get(ltrim((string)$ref['path'], '/'));
			} catch (\Throwable) {
				$node = null;
			}
		}
		if (!$node instanceof File) {
			throw new ValidationException('Die Wertetabelle „' . ($ref['path'] ?? '') . '“ wurde nicht gefunden.');
		}
		if ($node->getSize() > 5 * 1048576) {
			throw new ValidationException('Die Wertetabelle ist zu groß (höchstens 5 MB).');
		}
		return $node;
	}

	/**
	 * @return array<string,string>
	 */
	private function read(File $file): array {
		$ext = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
		$rows = match ($ext) {
			'xlsx' => $this->xlsx($file->getContent()),
			'ods' => $this->ods($file->getContent()),
			default => $this->csv(CollectionService::toUtf8((string)$file->getContent())),
		};
		$values = [];
		foreach (array_values($rows) as $i => $row) {
			$name = trim((string)($row[0] ?? ''));
			if ($name === '') {
				continue;
			}
			// Kopfzeile wie „Name | Wert“ überspringen
			if ($i === 0 && in_array(mb_strtolower(trim((string)($row[1] ?? ''))), ['wert', 'werte', 'value', 'inhalt', 'aktueller wert'], true)) {
				continue;
			}
			$key = mb_strtolower($name);
			$this->names[$key] = $name;
			$values[$key] = trim((string)($row[1] ?? ''));
		}
		return $values;
	}

	private function csv(string $content): array {
		$content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
		$lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
		$first = $lines[0] ?? '';
		$sep = str_contains($first, ';') ? ';' : (str_contains($first, "\t") ? "\t" : ',');
		$rows = [];
		foreach ($lines as $line) {
			if (trim($line) !== '') {
				$rows[] = str_getcsv($line, $sep, '"', '');
			}
		}
		return $rows;
	}

	private function xlsx(string $data): array {
		$zip = $this->zip($data);
		$shared = [];
		$xml = $zip->getFromName('xl/sharedStrings.xml');
		if ($xml !== false) {
			$doc = simplexml_load_string($xml);
			foreach ($doc->si ?? [] as $si) {
				$text = '';
				if (isset($si->t)) {
					$text = (string)$si->t;
				}
				foreach ($si->r ?? [] as $r) {
					$text .= (string)$r->t;
				}
				$shared[] = $text;
			}
		}
		$sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
		$this->closeZip($zip);
		if ($sheet === false) {
			throw new ValidationException('In der Excel-Datei wurde keine Tabelle gefunden.');
		}
		$doc = simplexml_load_string($sheet);
		$rows = [];
		foreach ($doc->sheetData->row ?? [] as $row) {
			$cells = [];
			foreach ($row->c as $c) {
				$ref = (string)$c['r'];
				$col = 0;
				foreach (str_split(preg_replace('/\d+/', '', $ref) ?? 'A') as $ch) {
					$col = $col * 26 + (ord($ch) - 64);
				}
				$type = (string)$c['t'];
				$value = match ($type) {
					's' => $shared[(int)$c->v] ?? '',
					'inlineStr' => (string)($c->is->t ?? ''),
					default => (string)$c->v,
				};
				if ($type === '' && is_numeric($value)) {
					$value = $this->number((float)$value);
				}
				$cells[$col - 1] = $value;
			}
			if ($cells !== []) {
				ksort($cells);
				$rows[] = [$cells[0] ?? '', $cells[1] ?? ''];
			}
		}
		return $rows;
	}

	private function ods(string $data): array {
		$zip = $this->zip($data);
		$xml = $zip->getFromName('content.xml');
		$this->closeZip($zip);
		if ($xml === false) {
			throw new ValidationException('Die ODS-Datei ist beschädigt.');
		}
		$doc = new \DOMDocument();
		$doc->loadXML($xml, LIBXML_NONET);
		$xp = new \DOMXPath($doc);
		$xp->registerNamespace('table', 'urn:oasis:names:tc:opendocument:xmlns:table:1.0');
		$xp->registerNamespace('office', 'urn:oasis:names:tc:opendocument:xmlns:office:1.0');
		$table = $xp->query('//table:table')->item(0);
		$rows = [];
		if ($table === null) {
			return $rows;
		}
		foreach ($xp->query('.//table:table-row', $table) as $row) {
			$cells = [];
			foreach ($xp->query('table:table-cell', $row) as $cell) {
				/** @var \DOMElement $cell */
				$repeat = max(1, (int)$cell->getAttribute('table:number-columns-repeated'));
				$value = $cell->hasAttribute('office:value') ? $this->number((float)$cell->getAttribute('office:value')) : trim($cell->textContent);
				for ($i = 0; $i < min($repeat, 2); $i++) {
					$cells[] = $value;
				}
				if (count($cells) >= 2) {
					break;
				}
			}
			if (($cells[0] ?? '') !== '') {
				$rows[] = [$cells[0], $cells[1] ?? ''];
			}
		}
		return $rows;
	}

	private function zip(string $data): \ZipArchive {
		if (!class_exists(\ZipArchive::class)) {
			throw new ValidationException('Für Excel- und ODS-Dateien fehlt die PHP-Erweiterung „zip“. Bitte CSV verwenden.');
		}
		$tmp = tempnam(sys_get_temp_dir(), 'tgp');
		file_put_contents($tmp, $data);
		$zip = new \ZipArchive();
		$ok = $zip->open($tmp);
		$this->tmp = $tmp;
		if ($ok !== true) {
			@unlink($tmp);
			throw new ValidationException('Die Datei ist keine gültige Tabelle.');
		}
		return $zip;
	}

	/** Zahlen deutsch formatieren: 1234.5 → 1.234,5 */
	private function number(float $value): string {
		if (floor($value) === $value) {
			return number_format($value, 0, ',', '.');
		}
		$decimals = min(4, strlen(rtrim(substr(sprintf('%.6F', $value), strpos(sprintf('%.6F', $value), '.') + 1), '0')));
		return number_format($value, $decimals, ',', '.');
	}
}
