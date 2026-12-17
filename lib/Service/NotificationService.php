<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\IURLGenerator;
use OCP\Notification\IManager as INotificationManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Hinweise an das Team: in Nextcloud und – für verbundene Konten – per Telegram über den Bot des Kanals.
 * Bitten um Freigabe kommen in Telegram mit Knöpfen zum Freigeben und Ablehnen.
 */
class NotificationService {
	public function __construct(
		private INotificationManager $manager,
		private TelegramLinkService $links,
		private TelegramClient $telegram,
		private ChannelService $channels,
		private IURLGenerator $url,
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Termin und Text des Posts für die Vorschau in Telegram.
	 * SenderService wird erst hier geholt, um Kreisabhängigkeiten zu vermeiden.
	 *
	 * @return array{0:string,1:string}
	 */
	private function preview(Post $post): array {
		/** @var SenderService $sender */
		$sender = $this->container->get(SenderService::class);
		$when = $post->getNextRun() ?? time();
		$sel = $sender->selectBlocks($post, $when, true);
		$text = $sender->renderText($post, $when, $post->getRunCount() + 1, $sel);
		$label = $post->getNextRun() !== null
			? (new \DateTimeImmutable('@' . $post->getNextRun()))->setTimezone(new \DateTimeZone($sender->timezoneOf($post)))->format('d.m.Y, H:i') . ' Uhr'
			: '';
		return [$label, $text];
	}

	/**
	 * @param string[] $userIds
	 */
	public function notify(array $userIds, string $subject, array $params, Post $post, ?string $exclude = null): void {
		$recipients = array_values(array_filter(array_unique($userIds), static fn ($uid) => $uid !== '' && $uid !== $exclude));
		foreach ($recipients as $uid) {
			try {
				$notification = $this->manager->createNotification();
				$notification->setApp(Application::APP_ID)
					->setUser($uid)
					->setDateTime(new \DateTime())
					->setObject('post', (string)$post->getId())
					->setSubject($subject, $params + ['title' => $post->getTitle()]);
				$this->manager->notify($notification);
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Benachrichtigung fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		$this->telegram($recipients, $subject, $params + ['title' => $post->getTitle()], $post);
	}

	/**
	 * Hinweis ohne Post (z. B. Kanal-Prüfung).
	 *
	 * @param string[] $userIds
	 */
	public function notifyChannel(array $userIds, string $subject, array $params, Channel $channel): void {
		foreach (array_unique($userIds) as $uid) {
			try {
				$notification = $this->manager->createNotification();
				$notification->setApp(Application::APP_ID)
					->setUser($uid)
					->setDateTime(new \DateTime())
					->setObject('channel', (string)$channel->getId())
					->setSubject($subject, $params + ['channel' => $channel->getName()]);
				$this->manager->notify($notification);
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Benachrichtigung fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		$this->sendTelegram($channel, array_unique($userIds), $this->telegramText($subject, $params + ['channel' => $channel->getName()], null, $channel), null);
	}

	/**
	 * Erledigte Hinweise (z. B. „wartet auf Freigabe“) bei allen entfernen.
	 */
	public function dismiss(string $subject, Post $post): void {
		try {
			$notification = $this->manager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setObject('post', (string)$post->getId())
				->setSubject($subject);
			$this->manager->markProcessed($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('Telegram-Planer: Benachrichtigung nicht entfernt: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
	}

	private function telegram(array $recipients, string $subject, array $params, Post $post): void {
		if ($recipients === [] || $post->getChannelId() === null) {
			return;
		}
		try {
			$channel = $this->channels->getById($post->getChannelId());
		} catch (\Throwable) {
			return;
		}
		$markup = null;
		if ($subject === 'approval_requested') {
			$stage = (int)($post->getApprovalStage() ?? 0);
			$tag = $post->getId() . ':' . $stage . ':' . (int)$post->getUpdatedAt();
			$markup = ['inline_keyboard' => [[
				['text' => '✅ Freigeben', 'callback_data' => 'ap:' . $tag],
				['text' => '❌ Ablehnen', 'callback_data' => 'rj:' . $tag],
			]]];
		}
		$this->sendTelegram($channel, $recipients, $this->telegramText($subject, $params, $post, $channel), $markup);
	}

	private function sendTelegram(Channel $channel, array $recipients, string $text, ?array $markup): void {
		if ($text === '') {
			return;
		}
		try {
			$token = $this->channels->getToken($channel);
		} catch (\Throwable) {
			return;
		}
		foreach ($this->links->chatsFor($recipients, TelegramLinkService::botId($token)) as $chatId) {
			try {
				$this->telegram->call($token, 'sendMessage', [
					'chat_id' => $chatId,
					'text' => $text,
					'parse_mode' => 'HTML',
					'link_preview_options' => ['is_disabled' => true],
					'reply_markup' => $markup,
				]);
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Hinweis per Telegram nicht zugestellt: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}

	public function telegramText(string $subject, array $p, ?Post $post, ?Channel $channel): string {
		$e = static fn ($v) => TelegramHtml::escape((string)$v);
		$title = '„' . $e($p['title'] ?? '') . '“';
		$head = match ($subject) {
			'approval_requested' => '🟡 <b>Bitte um Freigabe</b>' . (($p['stage'] ?? '') !== '' ? ' – Stufe „' . $e($p['stage']) . '“' : '') . "\n" . $e($p['by'] ?? '') . ' bittet um Freigabe für ' . $title,
			'approved' => '✅ ' . $e($p['by'] ?? '') . ' hat ' . $title . ' freigegeben.',
			'approved_stage' => '☑️ ' . $e($p['by'] ?? '') . ' hat ' . $title . ' in der Stufe „' . $e($p['stage'] ?? '') . '“ freigegeben. Weiter bei „' . $e($p['next'] ?? '') . '“.',
			'rejected' => '❌ ' . $e($p['by'] ?? '') . ' hat ' . $title . " abgelehnt:\n<i>" . $e($p['note'] ?? '') . '</i>',
			'send_failed' => '⚠️ ' . $title . " konnte nicht gesendet werden:\n" . $e($p['error'] ?? ''),
			'skipped_unapproved' => '⏭ ' . $title . ' wurde nicht gesendet, weil er nicht freigegeben war.',
			'comment' => '💬 ' . $e($p['by'] ?? '') . ' zu ' . $title . ":\n" . $e($p['text'] ?? ''),
			'agent_submitted' => '🤖 <b>Entwurf zur Prüfung</b>' . "\n" . $e($p['by'] ?? '') . ' hat ' . $title . ' eingereicht. Er wird erst gesendet, wenn ihn ein Mensch aktiviert.',
			'precheck' => '🔎 Vor dem Senden von ' . $title . " ist etwas aufgefallen:\n" . $e($p['problems'] ?? ''),
			'channel_problem' => '⚠️ Kanal „' . $e($p['channel'] ?? '') . "“: Es gibt ein Problem.\n" . $e($p['problems'] ?? ''),
			'channel_ok' => '✅ Kanal „' . $e($p['channel'] ?? '') . '“ funktioniert wieder.',
			default => '',
		};
		if ($head === '') {
			return '';
		}
		$lines = [$head];
		if ($channel !== null && $subject !== 'channel_problem' && $subject !== 'channel_ok') {
			$lines[] = '<i>Kanal: ' . $e($channel->getName()) . '</i>';
		}
		if (($subject === 'approval_requested' || $subject === 'agent_submitted') && $post !== null) {
			try {
				[$when, $preview] = $this->preview($post);
				if ($when !== '') {
					$lines[] = 'Termin: ' . $e($when);
				}
				$plain = TextTools::plain($preview);
				if (mb_strlen($plain) > 1200) {
					$plain = mb_substr($plain, 0, 1200) . ' …';
				}
				if ($plain !== '') {
					$lines[] = '<blockquote>' . $e($plain) . '</blockquote>';
				}
			} catch (\Throwable) {
			}
		}
		if ($post !== null) {
			$lines[] = '<a href="' . htmlspecialchars($this->url->linkToRouteAbsolute('telegramplaner.page.indexpost', ['id' => $post->getId()]), ENT_QUOTES, 'UTF-8') . '">In Nextcloud öffnen</a>';
		}
		return implode("\n", $lines);
	}
}
