<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCP\Files\File;

/**
 * Bildbearbeitung mit GD: Wasserzeichen und Versbilder.
 */
class ImageService {
	public const FORMATS = [
		'square' => [1080, 1080, 'Quadrat (1080 × 1080)'],
		'portrait' => [1080, 1350, 'Hochformat (1080 × 1350)'],
		'story' => [1080, 1920, 'Story (1080 × 1920)'],
		'landscape' => [1600, 900, 'Querformat (1600 × 900)'],
	];
	public const POSITIONS = ['br' => 'unten rechts', 'bl' => 'unten links', 'tr' => 'oben rechts', 'tl' => 'oben links', 'c' => 'Mitte'];
	private const MAX_PIXELS = 30000000;

	public function __construct(
		private MediaService $media,
	) {
	}

	public static function available(): bool {
		return function_exists('imagecreatefromstring') && function_exists('imagettftext');
	}

	public static function font(string $name): string {
		$file = match ($name) {
			'serif-bold' => 'DejaVuSerif-Bold.ttf',
			'serif-italic' => 'DejaVuSerif-Italic.ttf',
			'sans' => 'DejaVuSans.ttf',
			'sans-bold' => 'DejaVuSans-Bold.ttf',
			default => 'DejaVuSerif.ttf',
		};
		return dirname(__DIR__, 2) . '/data/fonts/unifont/' . $file;
	}

	/**
	 * Wasserzeichen (Logo) auf ein Bild setzen.
	 *
	 * @param array{fileId?:int,path?:string,owner:string,position?:string,size?:int,opacity?:int} $wm
	 * @return string JPEG- oder PNG-Daten
	 * @throws ValidationException
	 */
	public function watermark(string $imageData, string $mime, array $wm): string {
		$img = $this->load($imageData);
		$this->applyLogo($img, $wm);
		return $this->encode($img, $mime === 'image/png' ? 'png' : 'jpeg');
	}

	/**
	 * Versbild erzeugen.
	 *
	 * @param array<array{text:string,reference:string}> $verses ein oder zwei Verse
	 * @param array{format?:string,font?:string,color?:string,shade?:int,translation?:bool} $style
	 * @return string JPEG-Daten
	 * @throws ValidationException
	 */
	public function verseImage(array $verses, array $style, ?File $background, ?array $watermark): string {
		if (!self::available()) {
			throw new ValidationException('Für Versbilder fehlt auf dem Server die PHP-Erweiterung GD mit FreeType.');
		}
		[$w, $h] = self::FORMATS[$style['format'] ?? 'square'] ?? self::FORMATS['square'];
		$canvas = imagecreatetruecolor($w, $h);
		imagealphablending($canvas, true);

		$bg = null;
		if ($background !== null) {
			try {
				$bg = $this->load((string)$background->getContent());
			} catch (\Throwable) {
				$bg = null;
			}
		}
		if ($bg !== null) {
			$this->cover($canvas, $bg, $w, $h);
			imagedestroy($bg);
		} else {
			// ruhiger Verlauf als Ersatz
			for ($y = 0; $y < $h; $y++) {
				$t = $y / $h;
				$c = imagecolorallocate($canvas, (int)(31 + 28 * $t), (int)(42 + 32 * $t), (int)(68 + 40 * $t));
				imageline($canvas, 0, $y, $w, $y, $c);
			}
		}
		$shade = max(0, min(85, (int)($style['shade'] ?? 45)));
		if ($shade > 0) {
			$overlay = imagecolorallocatealpha($canvas, 0, 0, 0, (int)round(127 - 127 * $shade / 100));
			imagefilledrectangle($canvas, 0, 0, $w, $h, $overlay);
		}

		[$r, $g, $b] = $this->rgb((string)($style['color'] ?? '#ffffff'));
		$color = imagecolorallocate($canvas, $r, $g, $b);
		$serif = ($style['font'] ?? 'serif') !== 'sans';
		$fontText = self::font($serif ? 'serif' : 'sans');
		$fontRef = self::font($serif ? 'serif-bold' : 'sans-bold');

		$boxW = (int)($w * 0.82);
		$boxH = (int)($h * 0.68);
		$scale = $w / 1080;
		$size = 46 * $scale;
		$layout = null;
		while ($size >= 16 * $scale) {
			$layout = $this->layout($verses, $fontText, $fontRef, $size, $boxW);
			if ($layout['height'] <= $boxH) {
				break;
			}
			$size -= 2 * $scale;
		}
		$y = (int)(($h - $layout['height']) / 2);
		foreach ($layout['lines'] as $line) {
			$y += $line['advance'];
			if ($line['text'] === '') {
				continue;
			}
			$bbox = imagettfbbox($line['size'], 0, $line['font'], $line['text']);
			$lineW = $bbox[2] - $bbox[0];
			imagettftext($canvas, $line['size'], 0, (int)(($w - $lineW) / 2), $y, $color, $line['font'], $line['text']);
		}

		if ($watermark !== null && !empty($watermark['owner'])) {
			try {
				$this->applyLogo($canvas, $watermark);
			} catch (ValidationException) {
				// Logo fehlt: Bild trotzdem erzeugen
			}
		}
		return $this->encode($canvas, 'jpeg');
	}

	/**
	 * Zeilen für ein oder zwei Verse.
	 *
	 * @return array{height:int,lines:array}
	 */
	private function layout(array $verses, string $fontText, string $fontRef, float $size, int $boxW): array {
		$lines = [];
		$height = 0;
		$refSize = max(12, $size * 0.62);
		foreach ($verses as $i => $v) {
			if ($i > 0) {
				$lines[] = ['text' => '', 'advance' => (int)($size * 1.1), 'size' => $size, 'font' => $fontText];
			}
			$text = TextTools::forPrint(trim((string)$v['text']));
			foreach ($this->wrap($text, $fontText, $size, $boxW) as $j => $t) {
				$adv = (int)($size * ($j === 0 && $i === 0 ? 1.0 : 1.5));
				$lines[] = ['text' => $t, 'advance' => $adv, 'size' => $size, 'font' => $fontText];
			}
			$ref = TextTools::forPrint((string)$v['reference']);
			if ($ref !== '') {
				foreach ($this->wrap('— ' . $ref, $fontRef, $refSize, $boxW) as $t) {
					$lines[] = ['text' => $t, 'advance' => (int)($refSize * 1.9), 'size' => $refSize, 'font' => $fontRef];
				}
			}
		}
		foreach ($lines as $l) {
			$height += $l['advance'];
		}
		return ['height' => $height + (int)($size * 0.4), 'lines' => $lines];
	}

	/**
	 * @return string[]
	 */
	private function wrap(string $text, string $font, float $size, int $maxW): array {
		$out = [];
		foreach (preg_split('/\n/', $text) ?: [] as $paragraph) {
			$words = preg_split('/\s+/u', trim($paragraph)) ?: [];
			$line = '';
			foreach ($words as $word) {
				$try = $line === '' ? $word : $line . ' ' . $word;
				$bbox = imagettfbbox($size, 0, $font, $try);
				if ($bbox[2] - $bbox[0] > $maxW && $line !== '') {
					$out[] = $line;
					$line = $word;
				} else {
					$line = $try;
				}
			}
			if ($line !== '') {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * @throws ValidationException
	 */
	private function applyLogo(\GdImage $img, array $wm): void {
		$logoFile = $this->media->resolve((string)$wm['owner'], isset($wm['fileId']) ? (int)$wm['fileId'] : null, $wm['path'] ?? null);
		$logo = $this->load((string)$logoFile->getContent());
		$w = imagesx($img);
		$h = imagesy($img);
		$size = max(5, min(60, (int)($wm['size'] ?? 18)));
		$lw = (int)round($w * $size / 100);
		$lh = (int)round(imagesy($logo) * $lw / max(1, imagesx($logo)));
		$scaled = imagecreatetruecolor($lw, $lh);
		imagealphablending($scaled, false);
		imagesavealpha($scaled, true);
		imagefilledrectangle($scaled, 0, 0, $lw, $lh, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
		imagecopyresampled($scaled, $logo, 0, 0, 0, 0, $lw, $lh, imagesx($logo), imagesy($logo));
		imagedestroy($logo);
		$opacity = max(10, min(100, (int)($wm['opacity'] ?? 85)));
		if ($opacity < 100) {
			imagefilter($scaled, IMG_FILTER_COLORIZE, 0, 0, 0, (int)round(127 * (100 - $opacity) / 100));
		}
		$margin = (int)round(min($w, $h) * 0.035);
		[$x, $y] = match ($wm['position'] ?? 'br') {
			'bl' => [$margin, $h - $lh - $margin],
			'tr' => [$w - $lw - $margin, $margin],
			'tl' => [$margin, $margin],
			'c' => [(int)(($w - $lw) / 2), (int)(($h - $lh) / 2)],
			default => [$w - $lw - $margin, $h - $lh - $margin],
		};
		imagealphablending($img, true);
		imagecopy($img, $scaled, $x, $y, 0, 0, $lw, $lh);
		imagedestroy($scaled);
	}

	private function cover(\GdImage $canvas, \GdImage $src, int $w, int $h): void {
		$sw = imagesx($src);
		$sh = imagesy($src);
		$scale = max($w / $sw, $h / $sh);
		$cw = (int)round($w / $scale);
		$ch = (int)round($h / $scale);
		imagecopyresampled($canvas, $src, 0, 0, (int)(($sw - $cw) / 2), (int)(($sh - $ch) / 2), $w, $h, $cw, $ch);
	}

	/**
	 * @throws ValidationException
	 */
	public function load(string $data): \GdImage {
		if (!self::available()) {
			throw new ValidationException('Auf dem Server fehlt die PHP-Erweiterung GD.');
		}
		$info = @getimagesizefromstring($data);
		if ($info === false) {
			throw new ValidationException('Die Datei ist kein lesbares Bild.');
		}
		if ($info[0] * $info[1] > self::MAX_PIXELS) {
			throw new ValidationException('Das Bild ist zu groß für die Bearbeitung (höchstens 30 Megapixel).');
		}
		// GD braucht je Bildpunkt etwa 5 Byte, beim Bearbeiten entsteht oft eine zweite Fassung.
		// Reicht der Arbeitsspeicher nicht, würde PHP hart abbrechen – lieber vorher ablehnen.
		$free = self::freeMemory();
		if ($free !== null && $info[0] * $info[1] * 10 + 16 * 1024 * 1024 > $free) {
			throw new ValidationException(sprintf(
				'Für die Bearbeitung dieses Bildes (%d × %d) reicht der Arbeitsspeicher nicht (memory_limit %s).',
				$info[0], $info[1], (string)ini_get('memory_limit')
			));
		}
		$img = @imagecreatefromstring($data);
		if ($img === false) {
			throw new ValidationException('Das Bild konnte nicht geöffnet werden.');
		}
		if (!imageistruecolor($img)) {
			imagepalettetotruecolor($img);
		}
		imagesavealpha($img, true);
		return $img;
	}

	/**
	 * Noch verfügbarer Arbeitsspeicher in Byte, null = unbegrenzt.
	 */
	public static function freeMemory(): ?int {
		$limit = trim((string)ini_get('memory_limit'));
		if ($limit === '' || $limit === '-1') {
			return null;
		}
		$unit = strtolower(substr($limit, -1));
		$bytes = (int)$limit;
		$bytes *= match ($unit) {
			'g' => 1024 ** 3,
			'm' => 1024 ** 2,
			'k' => 1024,
			default => 1,
		};
		if ($bytes <= 0) {
			return null;
		}
		return max(0, $bytes - memory_get_usage(true));
	}

	/** Verkleinerte JPEG-Fassung, z. B. für das PDF-Archiv. */
	public function thumbnail(string $data, int $maxSide): ?string {
		try {
			$img = $this->load($data);
		} catch (ValidationException) {
			return null;
		}
		$w = imagesx($img);
		$h = imagesy($img);
		$scale = min(1, $maxSide / max($w, $h));
		$nw = max(1, (int)round($w * $scale));
		$nh = max(1, (int)round($h * $scale));
		$out = imagecreatetruecolor($nw, $nh);
		imagefilledrectangle($out, 0, 0, $nw, $nh, imagecolorallocate($out, 255, 255, 255));
		imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
		imagedestroy($img);
		return $this->encode($out, 'jpeg', 82);
	}

	private function encode(\GdImage $img, string $format, int $quality = 90): string {
		ob_start();
		if ($format === 'png') {
			imagepng($img, null, 6);
		} else {
			imageinterlace($img, true);
			imagejpeg($img, null, $quality);
		}
		imagedestroy($img);
		return (string)ob_get_clean();
	}

	/**
	 * @return array{0:int,1:int,2:int}
	 */
	private function rgb(string $hex): array {
		if (!preg_match('/^#?([0-9a-f]{6})$/i', trim($hex), $m)) {
			return [255, 255, 255];
		}
		return [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2))];
	}
}
