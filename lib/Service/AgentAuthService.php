<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Store;
use OCP\IRequest;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;

/**
 * Prüft jede Anfrage eines Agenten, Schicht für Schicht:
 * Schnittstelle eingeschaltet → HTTPS → Bremse gegen Ausprobieren → Schlüssel → Zugang aktiv und gültig →
 * Person darf (noch) Agenten haben → IP-Adresse → Anfragen pro Minute.
 * Jede Anfrage eines erkannten Zugangs wird protokolliert.
 */
class AgentAuthService {
	public const THROTTLE_ACTION = 'telegramplaner_agent';

	public function __construct(
		private Store $store,
		private AgentKeyService $keys,
		private AccessService $access,
		private IThrottler $throttler,
	) {
	}

	/**
	 * @return array Zugang mit 'scopes' (wirksam), 'channelIds' (wirksam), 'owner', 'ip'
	 * @throws AgentApiException
	 */
	public function authenticate(IRequest $request): array {
		$settings = $this->keys->settings();
		if (!$settings['enabled']) {
			throw new AgentApiException(403, 'Die Agenten-Schnittstelle ist in dieser Nextcloud ausgeschaltet.', [], 'api_disabled');
		}
		$ip = $request->getRemoteAddress();
		if ($settings['requireHttps'] && $request->getServerProtocol() !== 'https' && !$this->isLoopback($ip)) {
			throw new AgentApiException(403, 'Die Agenten-Schnittstelle ist nur über HTTPS erreichbar.', [], 'https_required');
		}

		try {
			$this->throttler->sleepDelayOrThrowOnMax($ip, self::THROTTLE_ACTION);
		} catch (MaxDelayReached) {
			throw new AgentApiException(429, 'Zu viele ungültige Schlüssel von dieser Adresse. Bitte später erneut versuchen.', ['Retry-After' => '1800'], 'too_many_failures');
		}

		$token = $this->token($request);
		if ($token === null || preg_match(AgentKeyService::TOKEN_PATTERN, $token, $m) !== 1) {
			$this->fail($ip, 'format');
		}
		$row = $this->store->one(AgentKeyService::KEYS, ['key_id' => $m[1]]);
		$hash = hash('sha256', $m[2]);
		if ($row === null || !hash_equals((string)$row['secret_hash'], $hash)) {
			$this->fail($ip, 'unknown');
		}

		$key = $this->keys->serialize($row) + ['owner' => (string)$row['user_id'], 'ip' => $ip];
		if (!$key['enabled']) {
			$this->deny($key, 403, 'Dieser Agenten-Zugang ist ausgeschaltet.', 'key_disabled');
		}
		if ($key['expired']) {
			$this->deny($key, 401, 'Dieser Agenten-Zugang ist abgelaufen. Bitte in Nextcloud verlängern oder neu anlegen.', 'key_expired');
		}
		if (!$this->keys->mayUse($key['owner'])) {
			$this->deny($key, 403, 'Die Person hinter diesem Zugang darf keine Agenten (mehr) verwenden.', 'owner_not_allowed');
		}
		if ($key['ipAllow'] !== []) {
			$allowed = false;
			foreach ($key['ipAllow'] as $rule) {
				if (AgentKeyService::ipMatches($ip, (string)$rule)) {
					$allowed = true;
					break;
				}
			}
			if (!$allowed) {
				$this->deny($key, 403, 'Von dieser IP-Adresse (' . $ip . ') ist dieser Zugang nicht erlaubt.', 'ip_not_allowed');
			}
		}
		$recent = $this->store->count(AgentKeyService::LOG, ['agent_id' => $key['id'], 'at' => ['>', time() - 60]]);
		if ($recent >= $key['rateLimit']) {
			throw new AgentApiException(429, sprintf('Zu viele Anfragen: höchstens %d pro Minute.', $key['rateLimit']), ['Retry-After' => '60'], 'rate_limited');
		}

		// Wirksam ist, was der Zugang darf UND was die Person selbst (noch) darf
		$key['scopes'] = $key['effectiveScopes'];
		$roles = $this->access->rolesFor($key['owner']);
		$key['roles'] = array_intersect_key($roles, array_flip($key['channelIds']));
		$key['channelIds'] = array_keys($key['roles']);
		$key['remaining'] = max(0, $key['rateLimit'] - $recent - 1);

		$this->store->update(AgentKeyService::KEYS, ['id' => $key['id']], ['last_used_at' => time(), 'last_ip' => mb_substr($ip, 0, 64)]);
		return $key;
	}

	/**
	 * Anfrage eines erkannten Zugangs protokollieren.
	 */
	public function record(array $key, string $method, string $action, int $status, ?int $postId = null, string $detail = ''): void {
		$this->store->insert(AgentKeyService::LOG, [
			'agent_id' => (int)$key['id'],
			'at' => time(),
			'method' => mb_substr($method, 0, 8),
			'action' => mb_substr($action, 0, 40),
			'status' => $status,
			'ip' => mb_substr((string)($key['ip'] ?? ''), 0, 64),
			'post_id' => $postId,
			'detail' => $detail !== '' ? mb_substr($detail, 0, 500) : null,
		]);
	}

	/**
	 * Neue Posts dieses Zugangs in den letzten 24 Stunden.
	 */
	public function createdToday(array $key): int {
		return $this->store->count(AgentKeyService::LOG, [
			'agent_id' => (int)$key['id'],
			'action' => 'post.create',
			'status' => ['<', 300],
			'at' => ['>', time() - 86400],
		]);
	}

	private function token(IRequest $request): ?string {
		$auth = trim((string)$request->getHeader('Authorization'));
		if (stripos($auth, 'Bearer ') === 0) {
			return trim(substr($auth, 7));
		}
		$header = trim((string)$request->getHeader('X-Agent-Key'));
		return $header !== '' ? $header : null;
	}

	/**
	 * @throws AgentApiException
	 */
	private function fail(string $ip, string $reason): never {
		$this->throttler->registerAttempt(self::THROTTLE_ACTION, $ip, ['reason' => $reason]);
		throw new AgentApiException(401, 'Kein gültiger Agenten-Schlüssel. Erwartet wird der Kopf „Authorization: Bearer tgpa_…“.',
			['WWW-Authenticate' => 'Bearer realm="telegramplaner"'], 'invalid_key');
	}

	/**
	 * @throws AgentApiException
	 */
	private function deny(array $key, int $status, string $message, string $code): never {
		$this->record($key, '-', 'auth', $status, null, $message);
		throw new AgentApiException($status, $message, [], $code);
	}

	private function isLoopback(string $ip): bool {
		return $ip === '::1' || str_starts_with($ip, '127.');
	}
}
