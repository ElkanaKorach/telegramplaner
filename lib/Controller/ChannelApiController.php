<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Service\ChannelService;
use OCA\TelegramPlaner\Service\ValidationException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ChannelApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private ChannelService $channels,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		return $this->handle(fn () => $this->channels->list($this->userId));
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->handle(fn () => $this->channels->create($this->userId, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->handle(fn () => $this->channels->update($id, $this->userId, $this->body()));
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->channels->delete($id, $this->userId);
			return ['ok' => true];
		});
	}

	/**
	 * Verbindung prüfen. Ist kein Token angegeben, wird der gespeicherte des Kanals verwendet.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 300)]
	public function check(string $botToken = '', string $chatId = '', ?int $channelId = null, ?int $threadId = null): JSONResponse {
		return $this->handle(function () use ($botToken, $chatId, $channelId, $threadId) {
			$token = trim($botToken);
			if ($token === '' && $channelId !== null) {
				$token = $this->channels->getToken($this->channels->getOwned($channelId, $this->userId));
			}
			if ($token === '') {
				throw new ValidationException('Bitte den Bot-Token eintragen.');
			}
			if (trim($chatId) === '') {
				throw new ValidationException('Bitte die Chat-ID oder den Kanalnamen eintragen.');
			}
			return $this->channels->check($token, $chatId, $threadId);
		});
	}

	/**
	 * Team ersetzen: [{type: user|group, with: id, role: editor|moderator}]
	 */
	#[NoAdminRequired]
	public function setShares(int $id, array $shares = []): JSONResponse {
		return $this->handle(fn () => $this->channels->setShares($id, $this->userId, $shares));
	}

	#[NoAdminRequired]
	public function transfer(int $id, string $userId = ''): JSONResponse {
		return $this->handle(fn () => $this->channels->transfer($id, $this->userId, $userId));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function sharees(string $search = ''): JSONResponse {
		return $this->handle(fn () => $this->channels->searchSharees($search));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 300)]
	public function sendTest(int $id): JSONResponse {
		return $this->handle(fn () => $this->channels->sendTest($id, $this->userId));
	}
}
