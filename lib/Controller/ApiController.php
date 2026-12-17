<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Service\ConflictException;
use OCA\TelegramPlaner\Service\NotFoundException;
use OCA\TelegramPlaner\Service\ValidationException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Gemeinsame Fehlerbehandlung für die JSON-Endpunkte.
 */
abstract class ApiController extends Controller {
	public function __construct(
		IRequest $request,
		protected LoggerInterface $logger,
		protected ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function handle(callable $callback, int $status = Http::STATUS_OK): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse(['message' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new JSONResponse($callback(), $status);
		} catch (ConflictException $e) {
			return new JSONResponse(['message' => $e->getMessage(), 'conflict' => true], Http::STATUS_CONFLICT);
		} catch (ValidationException|\InvalidArgumentException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('Telegram-Planer: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return new JSONResponse(['message' => 'Interner Fehler: ' . $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Request-Body als Array (JSON oder Formular).
	 */
	protected function body(): array {
		$params = $this->request->getParams();
		unset($params['_route'], $params['id']);
		return $params;
	}
}
