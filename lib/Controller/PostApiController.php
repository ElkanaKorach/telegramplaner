<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Service\PostService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class PostApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private PostService $posts,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		return $this->handle(fn () => $this->posts->list($this->userId));
	}

	#[NoAdminRequired]
	public function show(int $id): JSONResponse {
		return $this->handle(fn () => $this->posts->get($id, $this->userId));
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->handle(fn () => $this->posts->create($this->userId, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->handle(fn () => $this->posts->update($id, $this->userId, $this->body()));
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->posts->delete($id, $this->userId);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function setEnabled(int $id, bool $enabled): JSONResponse {
		return $this->handle(fn () => $this->posts->setEnabled($id, $this->userId, $enabled));
	}

	#[NoAdminRequired]
	public function sendNow(int $id): JSONResponse {
		return $this->handle(fn () => $this->posts->sendNow($id, $this->userId));
	}

	#[NoAdminRequired]
	public function approve(int $id): JSONResponse {
		return $this->handle(fn () => $this->posts->approve($id, $this->userId));
	}

	#[NoAdminRequired]
	public function reject(int $id, string $note = ''): JSONResponse {
		return $this->handle(fn () => $this->posts->reject($id, $this->userId, $note));
	}

	#[NoAdminRequired]
	public function duplicate(int $id): JSONResponse {
		return $this->handle(fn () => $this->posts->duplicate($id, $this->userId), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function upcoming(int $days = 30): JSONResponse {
		return $this->handle(fn () => $this->posts->upcoming($this->userId, $days));
	}

	#[NoAdminRequired]
	public function previewSchedule(array $schedule = [], int $count = 10, int $runCount = 0, ?int $channelId = null): JSONResponse {
		return $this->handle(fn () => $this->posts->previewSchedule($this->userId, $schedule, max(1, min(50, $count)), max(0, $runCount), $channelId));
	}

	#[NoAdminRequired]
	public function previewText(string $content = '', string $parseMode = 'HTML', ?array $schedule = null, int $runCount = 0, ?int $channelId = null, array $blocks = []): JSONResponse {
		return $this->handle(fn () => $this->posts->previewText($this->userId, $content, $parseMode, $schedule, max(0, $runCount), $channelId, $blocks));
	}
}
