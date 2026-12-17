<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Service\AgentKeyService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Agenten-Zugänge in der Oberfläche verwalten. Anlegen, Ändern und neue Schlüssel verlangen
 * die erneute Eingabe des Nextcloud-Passworts; Sperren und Löschen gehen immer sofort.
 */
class AgentKeyController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private AgentKeyService $keys,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		return $this->handle(fn () => $this->keys->overview($this->userId));
	}

	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	public function create(): JSONResponse {
		return $this->handle(fn () => $this->keys->create($this->userId, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	public function update(int $id): JSONResponse {
		return $this->handle(fn () => $this->keys->update($this->userId, $id, $this->body()));
	}

	/**
	 * Sperren geht ohne Passwort – es macht nichts unsicherer.
	 */
	#[NoAdminRequired]
	public function disable(int $id): JSONResponse {
		return $this->handle(fn () => $this->keys->update($this->userId, $id, ['enabled' => false]));
	}

	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	public function regenerate(int $id): JSONResponse {
		return $this->handle(fn () => $this->keys->regenerate($this->userId, $id));
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->keys->delete($this->userId, $id);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function log(int $id, int $limit = 100): JSONResponse {
		return $this->handle(fn () => $this->keys->log($this->userId, $id, $limit));
	}

	// ---------- Verwaltung (nur Administratoren) ----------

	public function adminIndex(): JSONResponse {
		return $this->handle(fn () => [
			'settings' => $this->keys->settings(),
			'scopes' => array_map(static fn ($id, $s) => ['id' => $id] + $s, array_keys(AgentKeyService::SCOPES), AgentKeyService::SCOPES),
			'groups' => $this->keys->adminGroups(),
			'keys' => $this->keys->adminList(),
		]);
	}

	#[PasswordConfirmationRequired]
	public function adminSave(): JSONResponse {
		return $this->handle(fn () => $this->keys->saveSettings($this->body()));
	}

	/**
	 * Notbremse: alles sofort aus – ohne Passwort.
	 */
	public function adminStop(): JSONResponse {
		return $this->handle(fn () => $this->keys->saveSettings(['enabled' => false]));
	}

	public function adminDelete(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->keys->adminDelete($id);
			return ['ok' => true];
		});
	}
}
