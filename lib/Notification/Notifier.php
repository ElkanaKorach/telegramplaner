<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Notification;

use OCA\TelegramPlaner\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;

class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Telegram-Planer');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw $this->unknown();
		}
		$p = $notification->getSubjectParameters();
		$title = (string)($p['title'] ?? '');
		$by = (string)($p['by'] ?? '');

		switch ($notification->getSubject()) {
			case 'send_failed':
				$notification->setParsedSubject('Telegram-Post „' . $title . '“ konnte nicht gesendet werden');
				$notification->setParsedMessage((string)($p['error'] ?? ''));
				break;
			case 'approval_requested':
				$stage = (string)($p['stage'] ?? '');
				$notification->setParsedSubject($by . ' bittet um Freigabe für „' . $title . '“' . ($stage !== '' ? ' (Stufe „' . $stage . '“)' : ''));
				$notification->setParsedMessage('Kanal: ' . (string)($p['channel'] ?? '') . '. Der Post wird erst gesendet, wenn er freigegeben ist.');
				break;
			case 'approved_stage':
				$notification->setParsedSubject($by . ' hat „' . $title . '“ in der Stufe „' . (string)($p['stage'] ?? '') . '“ freigegeben');
				$notification->setParsedMessage('Als Nächstes: „' . (string)($p['next'] ?? '') . '“.');
				break;
			case 'comment':
				$notification->setParsedSubject($by . ' hat „' . $title . '“ kommentiert');
				$notification->setParsedMessage((string)($p['text'] ?? ''));
				break;
			case 'precheck':
				$notification->setParsedSubject('Vor dem Senden von „' . $title . '“ ist etwas aufgefallen');
				$notification->setParsedMessage((string)($p['problems'] ?? ''));
				break;
			case 'channel_problem':
				$notification->setParsedSubject('Problem mit dem Kanal „' . (string)($p['channel'] ?? '') . '“');
				$notification->setParsedMessage((string)($p['problems'] ?? ''));
				break;
			case 'channel_ok':
				$notification->setParsedSubject('Der Kanal „' . (string)($p['channel'] ?? '') . '“ funktioniert wieder');
				break;
			case 'approved':
				$notification->setParsedSubject($by . ' hat „' . $title . '“ freigegeben');
				break;
			case 'rejected':
				$notification->setParsedSubject($by . ' hat „' . $title . '“ abgelehnt');
				$notification->setParsedMessage((string)($p['note'] ?? ''));
				break;
			case 'skipped_unapproved':
				$notification->setParsedSubject('„' . $title . '“ wurde nicht gesendet, weil er nicht freigegeben war');
				$notification->setParsedMessage('Der nächste Termin bleibt geplant. Nach der Freigabe wird ab dann gesendet.');
				break;
			case 'agent_submitted':
				$notification->setParsedSubject($by . ' hat „' . $title . '“ zur Prüfung eingereicht');
				$notification->setParsedMessage('Kanal: ' . (string)($p['channel'] ?? '') . '. Der Entwurf wird erst gesendet, wenn ein Mensch ihn prüft und aktiviert.');
				break;
			case 'update_available':
				$notification->setParsedSubject('Telegram-Planer ' . (string)($p['version'] ?? '') . ' ist verfügbar');
				$notification->setParsedMessage('Installiert ist ' . (string)($p['installed'] ?? '') . '. In der Verwaltung unter „Telegram-Planer“ lässt sich die App mit einem Klick aktualisieren.');
				break;
			case 'sighting_question':
				$notification->setParsedSubject('Neumond-Sichtung: Wurde die erste Sichel am ' . (string)($p['date'] ?? '') . ' gesehen?');
				$notification->setParsedMessage('Kanal: ' . (string)($p['channel'] ?? '') . '. Bitte im Telegram-Planer unter „Kalender“ oder per Knopf in Telegram bestätigen.');
				break;
			case 'sighting_seen':
				$notification->setParsedSubject((string)($p['by'] ?? '') . ' hat die Neumond-Sichtung vom ' . (string)($p['date'] ?? '') . ' bestätigt');
				$notification->setParsedMessage('Kanal: ' . (string)($p['channel'] ?? '') . '. Posts „nach bestätigter Sichtung“ sind eingeplant.');
				break;
			case 'sighting_expired':
				$notification->setParsedSubject('Neumond-Sichtung: bisher keine Bestätigung');
				$notification->setParsedMessage('Kanal: ' . (string)($p['channel'] ?? '') . '. Zuletzt gefragt für ' . (string)($p['date'] ?? '') . '. Eine spätere Sichtung lässt sich unter „Kalender“ eintragen.');
				break;
			case 'weekly_report':
				$notification->setParsedSubject('Wochenbericht ' . (string)($p['range'] ?? ''));
				$notification->setParsedMessage((string)($p['summary'] ?? ''));
				break;
			default:
				throw $this->unknown();
		}

		if ($notification->getObjectType() === 'sighting') {
			$notification->setLink($this->url->linkToRouteAbsolute('telegramplaner.page.indexview', ['view' => 'calendar']));
		} elseif ($notification->getObjectType() === 'report') {
			$notification->setLink($this->url->linkToRouteAbsolute('telegramplaner.page.indexview', ['view' => 'stats']));
		} elseif ($notification->getObjectType() === 'update') {
			$notification->setLink($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]));
		} elseif ($notification->getObjectType() === 'channel') {
			$notification->setLink($this->url->linkToRouteAbsolute('telegramplaner.page.indexview', ['view' => 'channels']));
		} else {
			$notification->setLink($this->url->linkToRouteAbsolute('telegramplaner.page.indexpost', ['id' => $notification->getObjectId()]));
		}
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $notification;
	}

	/**
	 * Ab Nextcloud 30 gibt es eine eigene Ausnahme, Nextcloud 29 erwartet InvalidArgumentException.
	 */
	private function unknown(): \InvalidArgumentException {
		$class = 'OCP\\Notification\\UnknownNotificationException';
		return class_exists($class) ? new $class() : new \InvalidArgumentException();
	}
}
