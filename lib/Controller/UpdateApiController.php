<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Service\SelfUpdateService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Update aus GitHub – nur für Administratoren (keine NoAdminRequired-Attribute).
 */
class UpdateApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private SelfUpdateService $updater,
	) {
		parent::__construct($request, $logger, $userId);
	}

	public function status(): JSONResponse {
		return $this->handle(fn () => $this->updater->status(false));
	}

	public function check(): JSONResponse {
		return $this->handle(fn () => $this->updater->status(true));
	}

	public function run(): JSONResponse {
		return $this->handle(function () {
			$result = $this->updater->update($this->userId);
			return $result + ['message' => 'Der Telegram-Planer wurde von ' . $result['from'] . ' auf ' . $result['to'] . ' aktualisiert.'];
		});
	}

	public function settings(bool $autoCheck = true): JSONResponse {
		return $this->handle(function () use ($autoCheck) {
			$this->updater->setAutoCheck($autoCheck);
			return $this->updater->status(false);
		});
	}
}
