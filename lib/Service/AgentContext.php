<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

/**
 * Hält für die Dauer einer Anfrage fest, ob gerade ein Agent (und welcher) im Namen einer Person handelt.
 * Andere Dienste fragen das ab, damit ein Agent nie selbst freigibt und seine Entwürfe niemanden stören.
 */
class AgentContext {
	private ?array $key = null;

	public function enter(array $key): void {
		$this->key = $key;
	}

	public function leave(): void {
		$this->key = null;
	}

	public function active(): bool {
		return $this->key !== null;
	}

	public function key(): ?array {
		return $this->key;
	}

	public function id(): ?int {
		return $this->key !== null ? (int)$this->key['id'] : null;
	}

	public function name(): string {
		return (string)($this->key['name'] ?? '');
	}

	/**
	 * Name für Hinweise: „Agent „Redaktion“ (für Jonathan)“.
	 */
	public function label(string $ownerName): string {
		return 'Agent „' . $this->name() . '“ (für ' . $ownerName . ')';
	}
}
