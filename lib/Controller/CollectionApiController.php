<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Db\Collection;
use OCA\TelegramPlaner\Service\BlockService;
use OCA\TelegramPlaner\Service\CollectionService;
use OCA\TelegramPlaner\Service\NotFoundException;
use OCA\TelegramPlaner\Service\SettingsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class CollectionApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private CollectionService $collections,
		private BlockService $blocks,
		private SettingsService $settings,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		return $this->handle(fn () => $this->collections->list($this->userId));
	}

	#[NoAdminRequired]
	public function show(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$data = $this->collections->details($id, $this->userId);
			if ($data['kind'] === Collection::VERSES && $data['items'] !== []) {
				// Welcher Eintrag ist heute bzw. in dieser Woche dran?
				$keys = array_map(static fn ($i) => 'i' . $i->getId(), $data['items']);
				$tz = $this->settings->getUserTimezone($this->userId);
				$data['todayIndex'] = $this->blocks->pick('day', $keys, [], time(), $tz)[0];
				$data['weekIndex'] = $this->blocks->pick('week', $keys, [], time(), $tz)[0];
			}
			return $data;
		});
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->handle(fn () => $this->collections->create($this->userId, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->handle(fn () => $this->collections->update($id, $this->userId, $this->body()));
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->collections->delete($id, $this->userId);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function addItem(int $id): JSONResponse {
		return $this->handle(fn () => $this->collections->addItem($id, $this->userId, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function updateItem(int $id, int $itemId): JSONResponse {
		return $this->handle(function () use ($id, $itemId) {
			$body = $this->body();
			unset($body['itemId']);
			return $this->collections->updateItem($id, $itemId, $this->userId, $body);
		});
	}

	#[NoAdminRequired]
	public function deleteItem(int $id, int $itemId): JSONResponse {
		return $this->handle(function () use ($id, $itemId) {
			$this->collections->deleteItem($id, $itemId, $this->userId);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function shuffle(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->collections->shuffle($id, $this->userId);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function refill(int $id): JSONResponse {
		return $this->handle(fn () => ['updated' => $this->collections->refill($id, $this->userId)]);
	}

	#[NoAdminRequired]
	public function import(int $id, string $path = ''): JSONResponse {
		return $this->handle(fn () => $this->collections->import($id, $this->userId, $path));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function export(int $id): Response {
		if ($this->userId === null) {
			return new JSONResponse(['message' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$file = $this->collections->export($id);
		} catch (NotFoundException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataDownloadResponse($file['content'], $file['filename'], 'text/csv; charset=utf-8');
	}

	#[NoAdminRequired]
	public function starter(string $which = 'day'): JSONResponse {
		return $this->handle(fn () => $this->collections->createStarter($this->userId, $which), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function lookup(string $reference = ''): JSONResponse {
		return $this->handle(fn () => $this->collections->lookup($reference));
	}
}
