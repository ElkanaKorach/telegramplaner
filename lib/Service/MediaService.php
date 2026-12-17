<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\Files\NotPermittedException;

class MediaService {
	public const TYPES = ['auto', 'photo', 'video', 'audio', 'document', 'animation'];

	private const MB = 1048576;
	private const PHOTO_LIMIT = 10 * self::MB;
	private const UPLOAD_LIMIT = 50 * self::MB;
	private const CUSTOM_LIMIT = 2000 * self::MB;

	private const METHODS = [
		'photo' => ['sendPhoto', 'photo'],
		'video' => ['sendVideo', 'video'],
		'audio' => ['sendAudio', 'audio'],
		'document' => ['sendDocument', 'document'],
		'animation' => ['sendAnimation', 'animation'],
	];

	public function __construct(
		private IRootFolder $rootFolder,
		private SettingsService $settings,
	) {
	}

	/**
	 * Sucht die Datei zuerst über die Datei-ID (überlebt Verschieben/Umbenennen), dann über den Pfad.
	 *
	 * @throws ValidationException
	 */
	public function resolve(string $userId, ?int $fileId, ?string $path): File {
		try {
			$folder = $this->rootFolder->getUserFolder($userId);
		} catch (\Throwable) {
			throw new ValidationException('Auf die Dateien des Benutzers kann nicht zugegriffen werden.');
		}
		$node = null;
		if ($fileId !== null && $fileId > 0) {
			$node = $folder->getFirstNodeById($fileId);
		}
		if ($node === null && $path !== null && $path !== '') {
			try {
				$node = $folder->get(ltrim($path, '/'));
			} catch (FilesNotFoundException|NotPermittedException) {
				$node = null;
			}
		}
		if (!$node instanceof File) {
			throw new ValidationException('Die angehängte Datei „' . ($path ?? '') . '“ wurde nicht gefunden oder ist kein lesbares Dokument.');
		}
		if (!$node->isReadable()) {
			throw new ValidationException('Die angehängte Datei ist nicht lesbar.');
		}
		return $node;
	}

	public function relativePath(string $userId, File $file): string {
		$folder = $this->rootFolder->getUserFolder($userId);
		return (string)$folder->getRelativePath($file->getPath());
	}

	/**
	 * Bestimmt API-Methode und Feldname für die Datei.
	 *
	 * @return array{method:string,field:string,type:string,note:?string}
	 * @throws ValidationException
	 */
	public function plan(File $file, string $requestedType): array {
		$mime = strtolower($file->getMimetype());
		$size = (int)$file->getSize();
		$limit = $this->settings->isCustomApiBase() ? self::CUSTOM_LIMIT : self::UPLOAD_LIMIT;
		if ($size > $limit) {
			throw new ValidationException(sprintf(
				'Die Datei ist %s MB groß. Die Telegram-Bot-API erlaubt höchstens %d MB pro Datei.',
				number_format($size / self::MB, 1, ',', '.'),
				intdiv($limit, self::MB)
			));
		}

		$type = $requestedType === 'auto' || !isset(self::METHODS[$requestedType])
			? $this->detectType($mime)
			: $requestedType;

		$note = null;
		if ($type === 'photo' && ($size > self::PHOTO_LIMIT || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true))) {
			$note = 'Das Bild wurde als Datei gesendet (Fotos dürfen höchstens 10 MB groß sein und müssen JPG, PNG oder WebP sein).';
			$type = 'document';
		}

		[$method, $field] = self::METHODS[$type];
		return ['method' => $method, 'field' => $field, 'type' => $type, 'note' => $note];
	}

	public function describe(File $file): array {
		return [
			'name' => $file->getName(),
			'mimetype' => $file->getMimetype(),
			'size' => (int)$file->getSize(),
			'detectedType' => $this->detectType(strtolower($file->getMimetype())),
		];
	}

	private function detectType(string $mime): string {
		return match (true) {
			in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) => 'photo',
			$mime === 'image/gif' => 'animation',
			in_array($mime, ['video/mp4', 'video/quicktime', 'video/x-m4v'], true) => 'video',
			in_array($mime, ['audio/mpeg', 'audio/mp3', 'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'audio/aac'], true) => 'audio',
			default => 'document',
		};
	}
}
