<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCP\App\IAppManager;
use OCP\IURLGenerator;

/**
 * Beschreibung der Agenten-Schnittstelle als OpenAPI 3.1 – damit Agenten (und ihre Entwickler)
 * die Endpunkte, Felder und nötigen Berechtigungen selbst nachlesen können.
 */
class AgentOpenApi {
	public function __construct(
		private IURLGenerator $url,
		private IAppManager $appManager,
	) {
	}

	public function base(): string {
		return rtrim($this->url->getAbsoluteURL($this->url->linkToRoute('telegramplaner.agent_api.me')), '/');
	}

	public function spec(): array {
		$server = preg_replace('#/me$#', '', $this->base());
		$ref = static fn (string $name) => ['$ref' => '#/components/schemas/' . $name];
		$json = static fn (array $schema) => ['content' => ['application/json' => ['schema' => $schema]]];
		$ok = static fn (string $description, array $schema) => ['description' => $description] + $json($schema);
		$errors = [
			'401' => ['$ref' => '#/components/responses/Unauthorized'],
			'403' => ['$ref' => '#/components/responses/Forbidden'],
			'429' => ['$ref' => '#/components/responses/TooMany'],
		];
		$idParam = [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]];
		$op = static fn (string $summary, array $scopes, array $extra) => ['summary' => $summary,
			'description' => $extra['description'] ?? '', 'x-scopes' => $scopes] + array_diff_key($extra, ['description' => 1]);

		return [
			'openapi' => '3.1.0',
			'info' => [
				'title' => 'Telegram-Planer – Schnittstelle für Agenten',
				'version' => $this->appManager->getAppVersion('telegramplaner', false),
				'description' => "Mit dieser Schnittstelle arbeiten Programme (Agenten) im Telegram-Planer, im Namen der Person, der der Zugang gehört.\n\n"
					. "Anmeldung: Kopf `Authorization: Bearer tgpa_…` (oder `X-Agent-Key: tgpa_…`). Den Schlüssel legt man in Nextcloud unter Telegram-Planer → Agenten an.\n\n"
					. "Was ein Zugang darf, legen seine Berechtigungen fest (siehe `x-scopes` je Endpunkt): read, draft, submit, media, delete, schedule, send. "
					. "Ein Agent arbeitet nur in den Kanälen seines Zugangs, ändert nur Posts, die er selbst angelegt hat, und gibt nie selbst frei. "
					. "Entwürfe (status `draft`) werden nie gesendet, bis ein Mensch sie aktiviert. In Kanälen mit Freigabe bleibt jeder Post eines Agenten bis zur Freigabe durch einen Menschen zurückgehalten.\n\n"
					. "Fehler kommen als JSON `{\"error\": \"code\", \"message\": \"…\"}`. Wichtige Codes: invalid_key, key_expired, key_disabled, ip_not_allowed, scope_missing, channel_not_allowed, not_own_post, approval_required, rate_limited, daily_limit.",
			],
			'servers' => [['url' => $server]],
			'security' => [['bearer' => []]],
			'paths' => [
				'/me' => ['get' => $op('Eigener Zugang: Name, Berechtigungen, Kanäle, Grenzen', [], ['responses' => ['200' => $ok('Zugang', ['type' => 'object'])] + $errors])],
				'/channels' => ['get' => $op('Kanäle, in denen der Agent arbeiten darf', [], ['responses' => ['200' => $ok('Kanäle', ['type' => 'array', 'items' => $ref('Channel')])] + $errors])],
				'/collections' => ['get' => $op('Verslisten und Zufallssammlungen (für {vers} und {zufall})', ['read', 'draft', 'submit', 'schedule'], ['responses' => ['200' => $ok('Sammlungen', ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['verses', 'pool']]]]])] + $errors])],
				'/posts' => [
					'get' => $op('Posts auflisten', ['read'], [
						'description' => 'Ohne „read“ nur eigene Posts.',
						'parameters' => [
							['name' => 'channelId', 'in' => 'query', 'schema' => ['type' => 'integer']],
							['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['all', 'draft', 'submitted', 'pending', 'rejected', 'scheduled', 'done', 'paused']]],
							['name' => 'mine', 'in' => 'query', 'schema' => ['type' => 'boolean'], 'description' => 'Nur Posts dieses Agenten'],
							['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 200]],
							['name' => 'offset', 'in' => 'query', 'schema' => ['type' => 'integer']],
						],
						'responses' => ['200' => $ok('Posts', ['type' => 'object', 'properties' => ['total' => ['type' => 'integer'], 'posts' => ['type' => 'array', 'items' => $ref('Post')]]])] + $errors,
					]),
					'post' => $op('Post anlegen', ['draft', 'submit', 'schedule'], [
						'description' => 'status „draft“ (Standard) braucht draft, „submitted“ braucht submit, „active“ braucht schedule. Ohne Zeitplan wird ein Entwurf für morgen 9 Uhr vorgemerkt.',
						'requestBody' => ['required' => true] + $json($ref('PostInput')),
						'responses' => ['201' => $ok('Angelegt', $ref('Post')), '422' => ['$ref' => '#/components/responses/Invalid']] + $errors,
					]),
				],
				'/posts/{id}' => [
					'parameters' => $idParam,
					'get' => $op('Einen Post lesen', ['read'], ['responses' => ['200' => $ok('Post', $ref('Post')), '404' => ['description' => 'Nicht gefunden']] + $errors]),
					'put' => $op('Eigenen Post ändern', ['draft', 'submit', 'schedule'], [
						'description' => 'Nur Posts dieses Agenten. Aktive Posts nur mit schedule (in Kanälen mit Freigabe geht die Änderung wieder in die Freigabe). Eine Änderung nimmt ein Einreichen zurück.',
						'requestBody' => ['required' => true] + $json($ref('PostInput')),
						'responses' => ['200' => $ok('Geändert', $ref('Post')), '422' => ['$ref' => '#/components/responses/Invalid']] + $errors,
					]),
					'patch' => $op('Eigenen Post ändern (wie PUT)', ['draft', 'submit', 'schedule'], [
						'requestBody' => ['required' => true] + $json($ref('PostInput')),
						'responses' => ['200' => $ok('Geändert', $ref('Post'))] + $errors,
					]),
					'delete' => $op('Eigenen Post in den Papierkorb legen', ['delete'], ['responses' => ['200' => $ok('Gelöscht', ['type' => 'object'])] + $errors]),
				],
				'/posts/{id}/submit' => ['parameters' => $idParam, 'post' => $op('Zur Prüfung einreichen', ['submit'], [
					'description' => 'Kanal mit Freigabe: der Post wird aktiv und wartet auf Freigabe. Sonst bleibt er Entwurf und die Verantwortlichen werden benachrichtigt.',
					'responses' => ['200' => $ok('Eingereicht', $ref('Post'))] + $errors,
				])],
				'/posts/{id}/send' => ['parameters' => $idParam, 'post' => $op('Eigenen Post sofort senden', ['send'], [
					'description' => 'Wartet der Post auf Freigabe, kommt 409 approval_required.',
					'responses' => ['200' => $ok('Gesendet', ['type' => 'object']), '409' => ['description' => 'Wartet auf Freigabe']] + $errors,
				])],
				'/preview' => ['post' => $op('Text und Termine vorab prüfen (wie beim Senden aufbereitet)', ['read', 'draft', 'submit', 'schedule'], [
					'requestBody' => ['required' => true] + $json(['type' => 'object', 'properties' => [
						'channelId' => ['type' => 'integer'], 'content' => ['type' => 'string'], 'parseMode' => ['type' => 'string', 'enum' => ['HTML', 'plain']],
						'schedule' => $ref('Schedule'), 'verseCollectionId' => ['type' => 'integer'], 'poolCollectionId' => ['type' => 'integer'],
					]]),
					'responses' => ['200' => $ok('Vorschau', ['type' => 'object', 'properties' => ['html' => ['type' => 'string'], 'length' => ['type' => 'integer'], 'summary' => ['type' => 'string'], 'next' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']]]])] + $errors,
				])],
				'/upcoming' => ['get' => $op('Kommende Termine', ['read'], [
					'parameters' => [['name' => 'days', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 30, 'maximum' => 366]]],
					'responses' => ['200' => $ok('Termine', ['type' => 'array', 'items' => ['type' => 'object']])] + $errors,
				])],
				'/log' => ['get' => $op('Verlauf gesendeter Posts', ['read'], [
					'parameters' => [
						['name' => 'channelId', 'in' => 'query', 'schema' => ['type' => 'integer']],
						['name' => 'postId', 'in' => 'query', 'schema' => ['type' => 'integer']],
						['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['ok', 'error', 'retry', 'skipped']]],
						['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 200]],
					],
					'responses' => ['200' => $ok('Einträge', ['type' => 'array', 'items' => ['type' => 'object']])] + $errors,
				])],
				'/media' => ['post' => $op('Datei in den Ordner des Agenten hochladen', ['media'], [
					'description' => 'Höchstens 20 MB; jpg, jpeg, png, gif, webp, mp4, mov, mp3, m4a, ogg, pdf. Danach den zurückgegebenen „path“ als mediaPath im Post angeben.',
					'requestBody' => ['required' => true, 'content' => [
						'multipart/form-data' => ['schema' => ['type' => 'object', 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]],
						'application/json' => ['schema' => ['type' => 'object', 'required' => ['name', 'contentBase64'], 'properties' => ['name' => ['type' => 'string'], 'contentBase64' => ['type' => 'string']]]],
					]],
					'responses' => ['201' => $ok('Gespeichert', ['type' => 'object', 'properties' => ['path' => ['type' => 'string'], 'name' => ['type' => 'string'], 'size' => ['type' => 'integer'], 'mimeType' => ['type' => 'string']]])] + $errors,
				])],
			],
			'components' => [
				'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Schlüssel eines Agenten-Zugangs (tgpa_…)']],
				'responses' => [
					'Unauthorized' => ['description' => 'Schlüssel fehlt, ist falsch oder abgelaufen'] + $json($ref('Error')),
					'Forbidden' => ['description' => 'Berechtigung, Kanal, IP-Adresse oder Schnittstelle nicht erlaubt'] + $json($ref('Error')),
					'TooMany' => ['description' => 'Zu viele Anfragen (siehe Retry-After)'] + $json($ref('Error')),
					'Invalid' => ['description' => 'Eingabe ungültig'] + $json($ref('Error')),
				],
				'schemas' => [
					'Error' => ['type' => 'object', 'properties' => ['error' => ['type' => 'string'], 'message' => ['type' => 'string']]],
					'Channel' => ['type' => 'object', 'properties' => [
						'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'requireApproval' => ['type' => 'boolean'],
						'approvalStages' => ['type' => 'integer'], 'canWrite' => ['type' => 'boolean'],
					]],
					'Schedule' => ['type' => 'object', 'required' => ['type'], 'description' => 'Zeitplan. Zeiten in der Zeitzone der Person, falls „timezone“ fehlt.', 'properties' => [
						'type' => ['type' => 'string', 'enum' => ['once', 'daily', 'weekly', 'monthly', 'yearly', 'moon', 'follow', 'sighting']],
						'date' => ['type' => 'string', 'format' => 'date', 'description' => 'once: Tag (JJJJ-MM-TT)'],
						'time' => ['type' => 'string', 'pattern' => '^\d{2}:\d{2}$', 'description' => 'Uhrzeit HH:MM'],
						'timezone' => ['type' => 'string', 'description' => 'IANA-Zeitzone, z. B. Europe/Berlin'],
						'timeMode' => ['type' => 'string', 'enum' => ['fixed', 'sunrise', 'sunset', 'moment']],
						'offset' => ['type' => 'integer', 'description' => 'Minuten relativ zu Sonnenauf-/untergang'],
						'start' => ['type' => 'string', 'format' => 'date'], 'end' => ['type' => ['string', 'null'], 'format' => 'date'],
						'interval' => ['type' => 'integer', 'minimum' => 1], 'weekdays' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7], 'description' => 'weekly: 1 = Montag … 7 = Sonntag'],
						'dayMode' => ['type' => 'string', 'enum' => ['day', 'last', 'weekday']], 'monthDay' => ['type' => 'integer'],
						'nth' => ['type' => 'integer'], 'nthWeekday' => ['type' => 'integer'], 'month' => ['type' => 'integer'],
						'moonPhase' => ['type' => 'string', 'enum' => ['new', 'crescent', 'first', 'full', 'last']], 'moonOffset' => ['type' => 'integer'],
						'maxRuns' => ['type' => ['integer', 'null']], 'months' => ['type' => 'array', 'items' => ['type' => 'integer']],
						'afterPostId' => ['type' => 'integer', 'description' => 'follow: nach diesem Post'], 'delayMinutes' => ['type' => 'integer'],
					]],
					'PostInput' => ['type' => 'object', 'properties' => [
						'channelId' => ['type' => 'integer'],
						'status' => ['type' => 'string', 'enum' => ['draft', 'submitted', 'active'], 'default' => 'draft'],
						'title' => ['type' => 'string', 'description' => 'Leer: erste Zeile des Texts'],
						'content' => ['type' => 'string', 'description' => 'Text; HTML wie bei Telegram (b, i, u, s, a, code, pre, blockquote) und Platzhalter wie {datum}, {vers}, {zufall}'],
						'parseMode' => ['type' => 'string', 'enum' => ['HTML', 'plain'], 'default' => 'HTML'],
						'schedule' => $ref('Schedule'),
						'silent' => ['type' => 'boolean'], 'protect' => ['type' => 'boolean'], 'disablePreview' => ['type' => 'boolean'], 'pin' => ['type' => 'boolean'],
						'mediaPath' => ['type' => ['string', 'null'], 'description' => 'Nur aus dem Ordner des Agenten (siehe /me, Berechtigung media)'],
						'mediaType' => ['type' => 'string', 'enum' => ['auto', 'photo', 'video', 'audio', 'document', 'animation']],
						'verseCollectionId' => ['type' => ['integer', 'null']], 'verseMode' => ['type' => 'string', 'enum' => array_keys(BlockService::VERSE_MODES)],
						'poolCollectionId' => ['type' => ['integer', 'null']], 'poolMode' => ['type' => 'string', 'enum' => array_keys(BlockService::POOL_MODES)],
						'options' => ['type' => 'object', 'description' => 'Weitere Optionen wie in der Oberfläche: buttons [{text,url,newRow}], topics [..], kind „poll“ mit poll {options, multiple, quiz, correct}, deleteAfter (Minuten)'],
					]],
					'Post' => ['type' => 'object', 'properties' => [
						'id' => ['type' => 'integer'], 'channelId' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'content' => ['type' => 'string'],
						'parseMode' => ['type' => 'string'],
						'status' => ['type' => 'string', 'enum' => ['draft', 'submitted', 'pending', 'rejected', 'scheduled', 'done', 'paused']],
						'enabled' => ['type' => 'boolean'], 'approval' => ['type' => ['string', 'null'], 'enum' => ['approved', 'pending', 'rejected', null]],
						'reviewNote' => ['type' => ['string', 'null']],
						'schedule' => $ref('Schedule'), 'scheduleSummary' => ['type' => 'string'],
						'nextRun' => ['type' => ['integer', 'null']], 'nextRunIso' => ['type' => ['string', 'null'], 'format' => 'date-time'],
						'lastRun' => ['type' => ['integer', 'null']], 'lastStatus' => ['type' => ['string', 'null']], 'lastError' => ['type' => ['string', 'null']],
						'mediaPath' => ['type' => ['string', 'null']], 'options' => ['type' => 'object'],
						'createdByAgent' => ['type' => ['object', 'null']], 'own' => ['type' => 'boolean'], 'author' => ['type' => 'string'],
						'createdAt' => ['type' => 'integer'], 'updatedAt' => ['type' => 'integer'], 'url' => ['type' => 'string', 'description' => 'Link zum Post in Nextcloud'],
					]],
				],
			],
		];
	}
}
