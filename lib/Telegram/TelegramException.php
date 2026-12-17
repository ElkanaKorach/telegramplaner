<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Telegram;

/**
 * Fehler bei einem Aufruf der Telegram-Bot-API. Die Meldung ist für Benutzer formuliert.
 */
class TelegramException extends \RuntimeException {
	public function __construct(
		string $message,
		private bool $retryable = false,
		private ?int $retryAfter = null,
		int $code = 0,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, $code, $previous);
	}

	public function isRetryable(): bool {
		return $this->retryable;
	}

	public function getRetryAfter(): ?int {
		return $this->retryAfter;
	}
}
