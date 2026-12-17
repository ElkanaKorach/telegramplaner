<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

/**
 * Jemand anderes hat den Datensatz inzwischen geändert.
 */
class ConflictException extends ValidationException {
}
