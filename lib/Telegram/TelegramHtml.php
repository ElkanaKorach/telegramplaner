<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Telegram;

/**
 * Bereitet Text für den Telegram-Modus „HTML“ auf: erlaubte Tags bleiben erhalten,
 * alles andere wird maskiert, offene Tags werden geschlossen.
 */
final class TelegramHtml {
	private const ALLOWED = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'a', 'code', 'pre',
		'tg-spoiler', 'span', 'blockquote', 'tg-emoji', 'tg-time'];

	public static function sanitize(string $text): string {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$out = '';
		$stack = [];
		$offset = 0;
		$pattern = '/<(\/?)([a-zA-Z][a-zA-Z0-9-]*)((?:\s[^<>]*)?)\s*(\/?)>/';

		while (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
			$pos = $m[0][1];
			$out .= self::escapeText(substr($text, $offset, $pos - $offset));
			$offset = $pos + strlen($m[0][0]);

			$closing = $m[1][0] === '/';
			$tag = strtolower($m[2][0]);
			$attrs = $m[3][0];

			if ($tag === 'br') {
				$out .= "\n";
				continue;
			}
			if (!in_array($tag, self::ALLOWED, true)) {
				$out .= self::escapeText($m[0][0]);
				continue;
			}

			if ($closing) {
				$index = array_search($tag, array_reverse($stack, true), true);
				if ($index === false) {
					continue;
				}
				while ($stack !== []) {
					$open = array_pop($stack);
					$out .= '</' . $open . '>';
					if ($open === $tag) {
						break;
					}
				}
				continue;
			}

			$openTag = self::openTag($tag, $attrs, $stack);
			if ($openTag === null) {
				continue;
			}
			$out .= $openTag;
			$stack[] = $tag;
		}
		$out .= self::escapeText(substr($text, $offset));
		while ($stack !== []) {
			$out .= '</' . array_pop($stack) . '>';
		}
		return trim($out, "\n");
	}

	/** Für Telegram sichtbare Länge (nach Auswertung der Formatierung). */
	public static function visibleLength(string $html): int {
		$plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return self::utf16Length($plain);
	}

	public static function plainLength(string $text): int {
		return self::utf16Length($text);
	}

	public static function escape(string $text): string {
		return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
	}

	private static function utf16Length(string $text): int {
		$converted = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
		return intdiv(strlen($converted), 2);
	}

	private static function openTag(string $tag, string $attrs, array $stack): ?string {
		switch ($tag) {
			case 'a':
				if (!preg_match('/href\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attrs, $am)) {
					return null;
				}
				$href = html_entity_decode($am[2] !== '' ? $am[2] : ($am[3] ?? '') . ($am[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$href = trim($href);
				if (!preg_match('#^(https?://|tg://|mailto:)#i', $href)) {
					return null;
				}
				return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">';
			case 'span':
				return preg_match('/class\s*=\s*["\']?tg-spoiler/i', $attrs) ? '<span class="tg-spoiler">' : null;
			case 'code':
				if (end($stack) === 'pre' && preg_match('/class\s*=\s*["\']?(language-[A-Za-z0-9_+#-]+)/', $attrs, $cm)) {
					return '<code class="' . $cm[1] . '">';
				}
				return '<code>';
			case 'blockquote':
				return preg_match('/\bexpandable\b/i', $attrs) ? '<blockquote expandable>' : '<blockquote>';
			case 'tg-emoji':
				return preg_match('/emoji-id\s*=\s*["\']?(\d+)/', $attrs, $em) ? '<tg-emoji emoji-id="' . $em[1] . '">' : null;
			case 'tg-time':
				// Datum/Uhrzeit, die Telegram in der Zeitzone und Sprache der Lesenden zeigt (Format r|w?[dD]?[tT]?)
				if (!preg_match('/unix\s*=\s*["\']?(\d{1,12})/', $attrs, $tm)) {
					return null;
				}
				$format = preg_match('/format\s*=\s*["\']?(r|w?[dD]?[tT]?)["\'\s>]/', $attrs . ' ', $fm) && $fm[1] !== '' ? ' format="' . $fm[1] . '"' : '';
				return '<tg-time unix="' . $tm[1] . '"' . $format . '>';
			default:
				return '<' . $tag . '>';
		}
	}

	private static function escapeText(string $text): string {
		if ($text === '') {
			return '';
		}
		// Gültige Entities stehen lassen, sonst & maskieren
		$text = preg_replace('/&(?!(?:lt|gt|amp|quot|#\d{1,7}|#x[0-9a-fA-F]{1,6});)/', '&amp;', $text) ?? $text;
		return str_replace(['<', '>'], ['&lt;', '&gt;'], $text);
	}
}
