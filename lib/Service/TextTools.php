<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

/**
 * Kleine Textwerkzeuge für Bilder, PDF und Links.
 */
final class TextTools {
	/** Telegram-HTML in einfachen Text umwandeln. */
	public static function plain(string $html): string {
		$text = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
		$text = strip_tags($text);
		return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * Für Schriften ohne Emoji und ohne Bidi-Unterstützung (GD, PDF):
	 * Emoji und Steuerzeichen entfernen, hebräische Wortgruppen in Anzeige-Reihenfolge bringen.
	 */
	public static function forPrint(string $text): string {
		// Zeichen außerhalb der Basisebene (Emoji) und Variationsselektoren entfernen
		$text = preg_replace('/[\x{10000}-\x{10FFFF}\x{FE00}-\x{FE0F}\x{200D}\x{2600}-\x{27BF}]/u', '', $text) ?? $text;
		return self::visualHebrew($text);
	}

	/** Hebräische Abschnitte (mit Leerzeichen dazwischen) umdrehen, damit sie von links nach rechts gezeichnet richtig erscheinen. */
	public static function visualHebrew(string $text): string {
		return preg_replace_callback('/[\x{0590}-\x{05FF}\x{FB1D}-\x{FB4F}]+(?:[\s\-־,.]+[\x{0590}-\x{05FF}\x{FB1D}-\x{FB4F}]+)*/u', static function (array $m) {
			$chars = preg_split('//u', $m[0], -1, PREG_SPLIT_NO_EMPTY) ?: [];
			return implode('', array_reverse($chars));
		}, $text) ?? $text;
	}

	/**
	 * Link auf eine Nachricht im Kanal. Öffentliche Kanäle: t.me/name/123, private: t.me/c/intern/123 (nur für Mitglieder).
	 */
	public static function messageLink(?string $chatId, ?int $messageId): ?string {
		if ($chatId === null || $chatId === '' || $messageId === null) {
			return null;
		}
		if ($chatId[0] === '@') {
			return 'https://t.me/' . substr($chatId, 1) . '/' . $messageId;
		}
		if (str_starts_with($chatId, '-100')) {
			return 'https://t.me/c/' . substr($chatId, 4) . '/' . $messageId;
		}
		return null;
	}

	public static function escape(string $text): string {
		return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
	}

	/** Dateiname ohne Sonderzeichen. */
	public static function fileName(string $name): string {
		$name = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $name) ?? '';
		$name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
		return $name !== '' ? mb_substr($name, 0, 80) : 'Telegram-Planer';
	}
}
