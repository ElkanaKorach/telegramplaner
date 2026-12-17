<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

/**
 * Fehler der Agenten-Schnittstelle mit HTTP-Status (401, 403, 409, 429 …).
 */
class AgentApiException extends \Exception {
	public function __construct(
		private int $status,
		string $message,
		private array $headers = [],
		private string $code_ = '',
	) {
		parent::__construct($message);
	}

	public function getStatus(): int {
		return $this->status;
	}

	public function getHeaders(): array {
		return $this->headers;
	}

	/** Maschinenlesbarer Fehlercode für Agenten, z. B. „scope_missing“ */
	public function getErrorCode(): string {
		return $this->code_;
	}
}
