<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCP\Files\File;
use OCP\Files\IRootFolder;

/**
 * Jahresarchiv als PDF: alle gesendeten Posts eines Kanals mit Bildern.
 */
class ArchiveService {
	public const FOLDER = 'Telegram-Planer/Archiv';

	public function __construct(
		private LogEntryMapper $log,
		private ChannelService $channels,
		private ImageService $images,
		private SettingsService $settings,
		private IRootFolder $rootFolder,
	) {
	}

	/**
	 * @return array{name:string,content:string,count:int}
	 * @throws ValidationException|NotFoundException
	 */
	public function build(string $userId, int $channelId, int $year): array {
		$channel = $this->channels->get($channelId, $userId);
		if ($year < 2000 || $year > 2100) {
			throw new ValidationException('Bitte ein gültiges Jahr angeben.');
		}
		$tz = new DateTimeZone($this->settings->getUserTimezone($userId));
		$from = (new DateTimeImmutable($year . '-01-01 00:00', $tz))->getTimestamp();
		$to = (new DateTimeImmutable(($year + 1) . '-01-01 00:00', $tz))->getTimestamp();
		$entries = $this->log->findSent($channelId, $from, $to);

		$pdf = new ArchivePdf($channel->getName() . ' – Jahresarchiv ' . $year);
		$pdf->SetTitle($channel->getName() . ' – Jahresarchiv ' . $year, true);
		$pdf->SetAuthor('Telegram-Planer', true);
		$pdf->SetAutoPageBreak(true, 18);
		$pdf->AddPage();

		// Titelseite
		$pdf->SetFont('DejaVu', 'B', 22);
		$pdf->Ln(40);
		$pdf->MultiCell(0, 11, TextTools::forPrint($channel->getName()), 0, 'L');
		$pdf->SetFont('DejaVu', '', 14);
		$pdf->Ln(4);
		$pdf->MultiCell(0, 8, 'Jahresarchiv ' . $year, 0, 'L');
		$pdf->SetFont('DejaVu', '', 10);
		$pdf->Ln(6);
		$pdf->SetTextColor(90, 90, 90);
		$pdf->MultiCell(0, 6, count($entries) . ' gesendete Beiträge' . "\n" . 'Erstellt am ' . (new DateTimeImmutable('now', $tz))->format('d.m.Y') . ' mit dem Telegram-Planer', 0, 'L');
		$pdf->SetTextColor(0, 0, 0);

		$month = null;
		$tmpFiles = [];
		try {
			foreach ($entries as $e) {
				$dt = (new DateTimeImmutable('@' . $e->getSentAt()))->setTimezone($tz);
				if ($month !== $dt->format('n')) {
					$month = $dt->format('n');
					$pdf->AddPage();
					$pdf->SetFont('DejaVu', 'B', 16);
					$pdf->Cell(0, 10, \OCA\TelegramPlaner\Schedule\ScheduleEngine::MONTHS[(int)$month] . ' ' . $year, 0, 1);
					$pdf->Ln(2);
				}
				if ($pdf->GetY() > 250) {
					$pdf->AddPage();
				}
				$pdf->SetFont('DejaVu', '', 9);
				$pdf->SetTextColor(100, 100, 100);
				$pdf->Cell(0, 5, $dt->format('d.m.Y, H:i') . ' Uhr' . ($e->getManual() ? ' (von Hand)' : ''), 0, 1);
				$pdf->SetTextColor(0, 0, 0);
				$pdf->SetFont('DejaVu', 'B', 11);
				$pdf->MultiCell(0, 6, TextTools::forPrint((string)$e->getPostTitle()), 0, 'L');

				$img = $this->image($e);
				if ($img !== null) {
					$tmp = tempnam(sys_get_temp_dir(), 'tgpa') . '.jpg';
					file_put_contents($tmp, $img);
					$tmpFiles[] = $tmp;
					[$w, $h] = getimagesize($tmp) ?: [800, 600];
					$width = min(90, 90 * $w / max($w, $h) * 1.2);
					$height = $width * $h / max(1, $w);
					if ($pdf->GetY() + $height > 275) {
						$pdf->AddPage();
					}
					$pdf->Ln(1);
					$pdf->Image($tmp, null, null, $width, $height);
					$pdf->Ln(2);
				} elseif ($e->getMediaName()) {
					$pdf->SetFont('DejaVu', '', 9);
					$pdf->Cell(0, 5, '[Datei: ' . TextTools::forPrint((string)$e->getMediaName()) . ']', 0, 1);
				}

				$text = trim(TextTools::forPrint(TextTools::plain((string)$e->getContent())));
				if ($text === '' && $e->getContent() === null) {
					$text = '(Text nicht gespeichert – gesendet vor Version 1.3)';
				}
				$pdf->SetFont('DejaVu', '', 10);
				$pdf->MultiCell(0, 5, $text, 0, 'L');
				$pdf->Ln(2);
				$pdf->SetDrawColor(210, 210, 210);
				$pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
				$pdf->Ln(4);
			}
			if ($entries === []) {
				$pdf->AddPage();
				$pdf->SetFont('DejaVu', '', 11);
				$pdf->MultiCell(0, 6, 'In diesem Jahr wurde nichts gesendet.', 0, 'L');
			}
			$content = $pdf->Output('S');
		} finally {
			foreach ($tmpFiles as $f) {
				@unlink($f);
				@unlink(substr($f, 0, -4));
			}
		}
		return [
			'name' => TextTools::fileName($channel->getName() . ' Jahresarchiv ' . $year) . '.pdf',
			'content' => $content,
			'count' => count($entries),
		];
	}

	/**
	 * PDF in den eigenen Dateien ablegen.
	 *
	 * @return array{path:string,count:int}
	 */
	public function save(string $userId, int $channelId, int $year): array {
		$pdf = $this->build($userId, $channelId, $year);
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$folder = $userFolder->nodeExists(self::FOLDER) ? $userFolder->get(self::FOLDER) : $userFolder->newFolder(self::FOLDER);
		if ($folder->nodeExists($pdf['name'])) {
			$folder->get($pdf['name'])->putContent($pdf['content']);
		} else {
			$folder->newFile($pdf['name'], $pdf['content']);
		}
		return ['path' => '/' . self::FOLDER . '/' . $pdf['name'], 'count' => $pdf['count']];
	}

	private function image(\OCA\TelegramPlaner\Db\LogEntry $e): ?string {
		if ($e->getMediaFileId() === null || $e->getMediaOwner() === null) {
			return null;
		}
		try {
			$node = $this->rootFolder->getUserFolder($e->getMediaOwner())->getFirstNodeById($e->getMediaFileId());
			if (!$node instanceof File || !in_array(strtolower($node->getMimetype()), ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
				return null;
			}
			return $this->images->thumbnail((string)$node->getContent(), 900);
		} catch (\Throwable) {
			return null;
		}
	}
}
