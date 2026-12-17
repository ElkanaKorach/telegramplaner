<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Service\AgentApiException;
use OCA\TelegramPlaner\Service\AgentAuthService;
use OCA\TelegramPlaner\Service\AgentKeyService;
use OCA\TelegramPlaner\Service\AgentOpenApi;
use OCA\TelegramPlaner\Service\AgentService;
use OCA\TelegramPlaner\Service\ConflictException;
use OCA\TelegramPlaner\Service\NotFoundException;
use OCA\TelegramPlaner\Service\ValidationException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Schnittstelle für Agenten. Angemeldet wird nicht mit einer Nextcloud-Sitzung, sondern mit dem
 * Schlüssel eines Agenten-Zugangs im Kopf „Authorization: Bearer tgpa_…“. Jede Anfrage wird geprüft
 * (siehe AgentAuthService) und protokolliert.
 */
class AgentApiController extends Controller {
	public function __construct(
		IRequest $request,
		private AgentAuthService $auth,
		private AgentService $agents,
		private AgentKeyService $keys,
		private AgentOpenApi $openApi,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function me(): JSONResponse {
		return $this->run('me', fn (array $k) => $this->agents->me($k));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function channels(): JSONResponse {
		return $this->run('channels', fn (array $k) => $this->agents->channels($k));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function collections(): JSONResponse {
		return $this->run('collections', fn (array $k) => $this->agents->collections($k));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function posts(): JSONResponse {
		return $this->run('post.list', fn (array $k) => $this->agents->listPosts($k, $this->request->getParams()));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function post(int $id): JSONResponse {
		return $this->run('post.get', fn (array $k) => $this->agents->getPost($k, $id), $id);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function create(): JSONResponse {
		return $this->run('post.create', fn (array $k) => $this->agents->createPost($k, $this->body()), null, Http::STATUS_CREATED);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function update(int $id): JSONResponse {
		return $this->run('post.update', fn (array $k) => $this->agents->updatePost($k, $id, $this->body()), $id);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function submit(int $id): JSONResponse {
		return $this->run('post.submit', fn (array $k) => $this->agents->submit($k, $id), $id);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function send(int $id): JSONResponse {
		return $this->run('post.send', fn (array $k) => $this->agents->send($k, $id), $id);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function destroy(int $id): JSONResponse {
		return $this->run('post.delete', fn (array $k) => $this->agents->deletePost($k, $id), $id);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function preview(): JSONResponse {
		return $this->run('preview', fn (array $k) => $this->agents->preview($k, $this->body()));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function upcoming(int $days = 30): JSONResponse {
		return $this->run('upcoming', fn (array $k) => $this->agents->upcoming($k, $days));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function log(): JSONResponse {
		return $this->run('log', fn (array $k) => $this->agents->log($k, $this->request->getParams()));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function media(): JSONResponse {
		return $this->run('media.upload', function (array $k) {
			$file = $this->request->getUploadedFile('file');
			if (is_array($file) && isset($file['tmp_name'])) {
				if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
					throw new ValidationException('Die Datei konnte nicht empfangen werden (zu groß oder unvollständig).');
				}
				if ((int)$file['size'] > AgentService::MAX_UPLOAD) {
					throw new ValidationException('Die Datei ist größer als 20 MB.');
				}
				return $this->agents->upload($k, (string)$file['name'], (string)file_get_contents($file['tmp_name']));
			}
			$b = $this->body();
			$raw = (string)($b['contentBase64'] ?? '');
			if (strlen($raw) > AgentService::MAX_UPLOAD * 4 / 3 + 16) {
				throw new ValidationException('Die Datei ist größer als 20 MB.');
			}
			$content = base64_decode($raw, true);
			if ($content === false) {
				throw new ValidationException('Bitte die Datei als „file“ (multipart/form-data) senden oder „name“ und „contentBase64“ angeben.');
			}
			return $this->agents->upload($k, (string)($b['name'] ?? ''), $content);
		}, null, Http::STATUS_CREATED);
	}

	/**
	 * Beschreibung der Schnittstelle (OpenAPI 3.1), ohne Schlüssel lesbar, solange die Schnittstelle an ist.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function openapi(): JSONResponse {
		if (!$this->keys->settings()['enabled']) {
			return $this->error(403, 'Die Agenten-Schnittstelle ist in dieser Nextcloud ausgeschaltet.', 'api_disabled');
		}
		return $this->noStore(new JSONResponse($this->openApi->spec()));
	}

	private function run(string $action, callable $fn, ?int $postId = null, int $okStatus = Http::STATUS_OK): JSONResponse {
		$key = null;
		$method = $this->request->getMethod();
		try {
			$key = $this->auth->authenticate($this->request);
			$result = $fn($key);
			$id = $postId ?? (is_array($result) && isset($result['id']) && str_starts_with($action, 'post.') ? (int)$result['id'] : null);
			$this->auth->record($key, $method, $action, $okStatus, $id);
			$response = new JSONResponse($result, $okStatus);
		} catch (AgentApiException $e) {
			$response = $this->error($e->getStatus(), $e->getMessage(), $e->getErrorCode() ?: 'error', $e->getHeaders());
		} catch (ConflictException $e) {
			$response = $this->error(Http::STATUS_CONFLICT, $e->getMessage(), 'conflict');
		} catch (ValidationException|\InvalidArgumentException $e) {
			$response = $this->error(Http::STATUS_UNPROCESSABLE_ENTITY, $e->getMessage(), 'invalid');
		} catch (NotFoundException $e) {
			$response = $this->error(Http::STATUS_NOT_FOUND, $e->getMessage(), 'not_found');
		} catch (\Throwable $e) {
			$this->logger->error('Telegram-Planer Agenten-Schnittstelle: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			$response = $this->error(Http::STATUS_INTERNAL_SERVER_ERROR, 'Interner Fehler. Details stehen im Nextcloud-Protokoll.', 'internal');
		}
		if ($key !== null && $response->getStatus() >= 300) {
			$this->auth->record($key, $method, $action, $response->getStatus(), $postId, (string)($response->getData()['message'] ?? ''));
		}
		if ($key !== null) {
			$response->addHeader('X-RateLimit-Limit', (string)$key['rateLimit']);
			$response->addHeader('X-RateLimit-Remaining', (string)$key['remaining']);
		}
		return $this->noStore($response);
	}

	private function error(int $status, string $message, string $code, array $headers = []): JSONResponse {
		$response = new JSONResponse(['error' => $code, 'message' => $message], $status);
		foreach ($headers as $name => $value) {
			$response->addHeader($name, $value);
		}
		return $response;
	}

	private function noStore(JSONResponse $response): JSONResponse {
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	private function body(): array {
		$params = $this->request->getParams();
		unset($params['_route'], $params['id']);
		return $params;
	}
}
