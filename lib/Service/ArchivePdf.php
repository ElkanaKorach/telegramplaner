<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Vendor\Tfpdf\tFPDF;

/**
 * tFPDF mit den mitgelieferten DejaVu-Schriften, Kopf- und Fußzeile.
 */
class ArchivePdf extends tFPDF {
	public function __construct(private string $heading) {
		parent::__construct('P', 'mm', 'A4');
		$this->fontpath = dirname(__DIR__, 2) . '/data/fonts/';
		$this->AddFont('DejaVu', '', 'DejaVuSans.ttf', true);
		$this->AddFont('DejaVu', 'B', 'DejaVuSans-Bold.ttf', true);
		$this->SetMargins(15, 15, 15);
	}

	public function Header(): void {
		if ($this->PageNo() === 1) {
			return;
		}
		$this->SetFont('DejaVu', '', 8);
		$this->SetTextColor(120, 120, 120);
		$this->Cell(0, 5, TextTools::forPrint($this->heading), 0, 1, 'R');
		$this->SetTextColor(0, 0, 0);
		$this->Ln(2);
	}

	public function Footer(): void {
		$this->SetY(-12);
		$this->SetFont('DejaVu', '', 8);
		$this->SetTextColor(120, 120, 120);
		$this->Cell(0, 5, 'Seite ' . $this->PageNo(), 0, 0, 'C');
	}
}
