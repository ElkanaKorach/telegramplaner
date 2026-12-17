<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use Psr\Log\LoggerInterface;

/**
 * Was nach einem erfolgreichen Versand passiert: Verlauf mit Inhalt, Versverlauf, Umfrage, geplante Aktionen,
 * Inhaltsverzeichnis, Wiederholung und Folgeposts.
 */
class AfterSendService {
	public function __construct(
		private LogEntryMapper $logMapper,
		private PostMapper $posts,
		private Store $store,
		private PollService $polls,
		private ActionService $actions,
		private TopicIndexService $index,
		private ApprovalService $approvals,
		private NotificationService $notifications,
		private LocationResolver $locations,
		private SenderService $sender,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Verlaufseintrag für einen erfolgreichen Versand anlegen und Folgeaufgaben erledigen.
	 */
	public function success(Post $post, int $occurrence, array $result, bool $manual, ?string $actor): LogEntry {
		$entry = new LogEntry();
		$entry->setUserId($post->getUserId());
		$entry->setPostId($post->getId());
		$entry->setChannelId($post->getChannelId());
		$entry->setPostTitle($post->getTitle());
		$entry->setChannelName($result['channel']->getName());
		$entry->setOccurrence($occurrence);
		$entry->setSentAt(time());
		$entry->setStatus(LogEntry::STATUS_OK);
		$entry->setMessageId($result['messageId']);
		$entry->setError($result['note'] !== null && $result['note'] !== '' ? mb_substr($result['note'], 0, 2000) : null);
		$entry->setDetail($result['detail']);
		$entry->setManual($manual);
		$entry->setActor($actor);
		$entry->setContent($result['text'] !== '' ? $result['text'] : null);
		$entry->setChatId($result['chatId']);
		$entry->setMessageIds($result['messageIds'] !== [] ? json_encode($result['messageIds']) : null);
		$entry->setKind($result['kind'] === 'poll' ? 'poll' : null);
		if (is_array($result['media'])) {
			$entry->setMediaName(mb_substr((string)$result['media']['name'], 0, 255));
			$entry->setMediaFileId($result['media']['fileId']);
			$entry->setMediaOwner($result['media']['owner']);
		}
		$topics = $post->option('topics');
		if (is_array($topics) && $topics !== []) {
			$entry->setTopics(mb_substr(json_encode(array_values($topics), JSON_UNESCAPED_UNICODE), 0, 1000));
		}
		$entry = $this->logMapper->insert($entry);

		$this->safely(fn () => $this->extras($post, $result['channel'], $entry, $result, $manual));
		return $entry;
	}

	private function extras(Post $post, Channel $channel, LogEntry $entry, array $result, bool $manual): void {
		$now = time();

		// Versverlauf
		$verse = $result['verse'] ?? null;
		if (is_array($verse) && isset($verse['itemId'], $verse['collectionId'])) {
			$this->safely(fn () => $this->store->insert('tgp_verse_history', [
				'collection_id' => (int)$verse['collectionId'],
				'item_id' => (int)$verse['itemId'],
				'post_id' => $post->getId(),
				'post_title' => mb_substr($post->getTitle(), 0, 255),
				'sent_at' => $now,
				'manual' => $manual,
			]));
		}

		// Umfrage
		if (is_array($result['poll'])) {
			$this->safely(function () use ($entry, $post, $channel, $result, $now) {
				$rowId = $this->polls->record($entry, $post, $channel, $result['poll'], $result['messageId']);
				if ($result['poll']['closeHours'] > 0 && $result['messageId'] !== null) {
					$this->actions->schedule(ActionService::STOP_POLL, $channel->getId(), $post->getId(), $channel->getChatId(),
						$result['messageId'], $now + $result['poll']['closeHours'] * 3600, ['pollRow' => $rowId]);
				}
			});
		}

		// Kurzlebige Posts löschen
		$deleteAfter = (int)$post->option('deleteAfter', 0);
		if ($deleteAfter > 0 && $result['messageIds'] !== []) {
			$this->actions->schedule(ActionService::DELETE, $channel->getId(), $post->getId(), $channel->getChatId(),
				$result['messageIds'][0], $now + min($deleteAfter, ActionService::MAX_DELETE_MINUTES) * 60, ['messageIds' => $result['messageIds']]);
		}

		// Countdown regelmäßig aktualisieren
		if (is_array($result['live'])) {
			$live = $result['live'];
			$location = $this->locations->forPost($post);
			$event = $this->sender->eventOf($post);
			$this->actions->schedule(ActionService::LIVE, $channel->getId(), $post->getId(), $channel->getChatId(), $live['messageId'],
				min($live['until'], $now + $live['interval'] * 60), [
					'template' => $live['template'],
					'caption' => $live['caption'],
					'parseMode' => $live['parseMode'],
					'replyMarkup' => $live['replyMarkup'],
					'disablePreview' => $live['disablePreview'],
					'interval' => $live['interval'],
					'finalText' => $live['finalText'],
					'timezone' => $this->sender->timezoneOf($post),
					'lat' => $location?->latitude,
					'lon' => $location?->longitude,
					'eventStart' => $event !== null ? (int)$event['starts_at'] : null,
				], $live['until']);
		}

		// Inhaltsverzeichnis
		if ($entry->getTopics() !== null && $this->index->enabled($channel)) {
			$this->safely(fn () => $this->index->refresh($channel));
		}

		// Bewährte Posts wiederholen
		$repostDays = (int)$post->option('repostDays', 0);
		if ($repostDays > 0 && $post->option('repostOf') === null && !$manual && $result['kind'] === 'message') {
			$this->safely(fn () => $this->repost($post, $channel, $entry, $repostDays));
		}

		// Folgeposts
		if (!$manual) {
			foreach ($this->posts->findFollowers((int)$post->getId()) as $follower) {
				if (!$follower->getEnabled()) {
					continue;
				}
				$delay = (int)($follower->getScheduleArray()['delayMinutes'] ?? 0);
				$this->posts->setNextRun((int)$follower->getId(), $now + $delay * 60);
			}
		}
	}

	/**
	 * Neuer, einmaliger Post mit dem gesendeten Text und Hinweis auf das Original.
	 */
	private function repost(Post $post, Channel $channel, LogEntry $entry, int $days): void {
		$tz = new DateTimeZone($this->sender->timezoneOf($post));
		$at = (new DateTimeImmutable('@' . $entry->getSentAt()))->setTimezone($tz)->modify('+' . $days . ' days');
		$html = $post->getParseMode() === 'HTML';
		$date = (new DateTimeImmutable('@' . $entry->getSentAt()))->setTimezone($tz)->format('d.m.Y');
		$link = TextTools::messageLink($entry->getChatId(), $entry->getMessageId());
		if ($html) {
			$intro = '<i>♻️ Aus dem Archiv – zuerst gesendet am ' . $date . ($link !== null ? ' · <a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '">zum Original</a>' : '') . '</i>';
		} else {
			$intro = '♻️ Aus dem Archiv – zuerst gesendet am ' . $date . ($link !== null ? ' (' . $link . ')' : '');
		}
		$copy = new Post();
		$copy->setUserId($post->getUserId());
		$copy->setChannelId($post->getChannelId());
		$copy->setTitle(mb_substr('♻️ ' . $post->getTitle(), 0, 255));
		$copy->setContent($intro . "\n\n" . (string)$entry->getContent());
		$copy->setParseMode($post->getParseMode());
		if ($entry->getMediaFileId() !== null) {
			$copy->setMediaFileId($entry->getMediaFileId());
			$copy->setMediaPath((string)$entry->getMediaName());
			$copy->setMediaOwner($entry->getMediaOwner());
			$copy->setMediaType('auto');
		}
		$copy->setSilent((bool)$post->getSilent());
		$copy->setProtect((bool)$post->getProtect());
		$copy->setDisablePreview((bool)$post->getDisablePreview());
		$copy->setPin(false);
		$copy->setOptionsArray([
			'repostOf' => $entry->getId(),
			'footer' => false,
			'linkRefs' => false,
			'topics' => $post->option('topics'),
			'buttons' => $post->option('buttons'),
		]);
		$copy->setSchedule(json_encode([
			'type' => 'once', 'timezone' => $tz->getName(), 'timeMode' => 'fixed',
			'time' => $at->format('H:i'), 'offset' => 0, 'date' => $at->format('Y-m-d'),
		]));
		$copy->setNextRun($at->getTimestamp());
		$copy->setEnabled(true);
		$copy->setRunCount(0);
		$copy->setRetryCount(0);
		$copy->setUpdatedBy($post->getUserId());
		$copy->setCreatedAt(time());
		$copy->setUpdatedAt(time());
		$this->approvals->afterChange($copy, $channel, '');
		$copy = $this->posts->insert($copy);
		if ($copy->getApproval() === Post::PENDING) {
			$this->notifications->notify($this->approvals->stageMembers($channel, 0), 'approval_requested', [
				'by' => 'Telegram-Planer', 'channel' => $channel->getName(),
			], $copy);
		}
	}

	private function safely(callable $fn): void {
		try {
			$fn();
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Nacharbeit nach dem Versand fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}
}
