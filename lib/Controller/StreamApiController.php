<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Service\ChannelService;
use OCA\TelegramPlaner\Service\LivestreamService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Livestreams: Übersicht, von Hand anlegen, Aktionen und Vorschau der Texte.
 */
class StreamApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private LivestreamService $streams,
		private ChannelService $channels,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		return $this->handle(fn () => $this->streams->list($this->userId));
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->handle(fn () => $this->streams->save($this->userId, null, $this->body()));
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->handle(fn () => $this->streams->save($this->userId, $id, $this->body()));
	}

	#[NoAdminRequired]
	public function action(int $id, string $verb): JSONResponse {
		return $this->handle(fn () => $this->streams->action($this->userId, $id, $verb));
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->streams->delete($this->userId, $id);
			return ['deleted' => true];
		});
	}

	/** Texte mit Beispielzeiten für noch nicht gespeicherte Einstellungen. */
	#[NoAdminRequired]
	public function preview(int $channelId): JSONResponse {
		return $this->handle(function () use ($channelId) {
			$channel = $this->channels->get($channelId, $this->userId);
			$kind = $this->request->getParam('kind') === 'event' ? 'event' : 'livestream';
			$raw = LivestreamService::normalize($this->request->getParam('settings', []), $kind);
			$cfg = $raw !== null ? LivestreamService::withDefaults($raw, $kind) : $this->streams->settings($channel);
			$sample = $this->request->getParam('sample', []);
			return ['items' => $this->streams->preview($channel, $cfg, $kind, is_array($sample) ? $sample : []), 'defaults' => LivestreamService::defaultTexts($kind)];
		});
	}
}
