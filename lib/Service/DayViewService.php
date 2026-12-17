<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeZone;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Telegram\TelegramHtml;

/**
 * Tagesvorschau: alle Posts eines Tages so, wie sie im Kanal erscheinen.
 */
class DayViewService {
	public function __construct(
		private PostService $postService,
		private PostMapper $posts,
		private SenderService $sender,
		private ChannelService $channels,
		private MediaService $media,
		private BlockService $blocks,
		private SettingsService $settings,
		private AccessService $access,
	) {
	}

	/**
	 * @throws ValidationException
	 */
	public function day(string $userId, string $date, ?int $channelId): array {
		$days = CivilDate::parse($date);
		if ($days === null) {
			throw new ValidationException('Bitte ein gültiges Datum angeben.');
		}
		$tz = new DateTimeZone($this->settings->getUserTimezone($userId));
		$from = CivilDate::localTimestamp($days, 0, 0, $tz);
		$to = CivilDate::localTimestamp($days + 1, 0, 0, $tz) - 1;

		$channels = [];
		foreach ($this->channels->list($userId) as $c) {
			if ($channelId === null || $c->getId() === $channelId) {
				$channels[$c->getId()] = $c;
			}
		}
		$items = [];
		foreach ($this->posts->findByChannels(array_keys($channels)) as $post) {
			foreach ($this->postService->occurrences($post, $from, $to) as $ts) {
				$sel = $this->sender->selectBlocks($post, $ts, true);
				$render = $post;
				if ($post->option('kind') === 'poll') {
					// Umfragefrage ohne Fußzeile, wie beim Senden
					$render = clone $post;
					$render->setOptionsArray(array_merge($post->getOptionsArray(), ['footer' => false]));
				}
				$text = $this->sender->renderText($render, $ts, $post->getRunCount() + 1, $sel, $ts);
				$channel = $channels[$post->getChannelId()];
				$media = null;
				if ($this->sender->verseImageEnabled($post) && $sel->verse !== null) {
					$media = ['kind' => 'verseImage', 'name' => 'Versbild ' . $sel->verse['reference']];
				} elseif (($sel->pool['file'] ?? null) !== null) {
					$f = $sel->pool['file'];
					$media = ['kind' => 'file', 'name' => $f->getName(), 'fileId' => $f->getId(), 'mime' => $f->getMimetype(), 'random' => true];
				} elseif ($post->getMediaPath()) {
					$media = ['kind' => 'file', 'name' => basename((string)$post->getMediaPath()), 'fileId' => $post->getMediaFileId(), 'mime' => ''];
					try {
						$file = $this->media->resolve($post->getMediaOwner() ?? $post->getUserId(), $post->getMediaFileId(), $post->getMediaPath());
						$media['mime'] = $file->getMimetype();
					} catch (\Throwable) {
					}
				}
				$poll = $post->option('kind') === 'poll' ? $post->option('poll') : null;
				$items[] = [
					'postId' => $post->getId(),
					'title' => $post->getTitle(),
					'timestamp' => $ts,
					'channelId' => $post->getChannelId(),
					'channelName' => $channel->getName(),
					'html' => $post->getParseMode() === 'HTML' ? $text : TelegramHtml::escape($text),
					'media' => $media,
					'buttons' => $this->sender->replyMarkup($post, $channel)['inline_keyboard'] ?? [],
					'poll' => $poll === null ? null : ['question' => TextTools::plain($text), 'options' => $poll['options'], 'quiz' => $poll['quiz']],
					'silent' => (bool)$post->getSilent(),
					'pin' => (bool)$post->getPin(),
					'protect' => (bool)$post->getProtect(),
					'approval' => $channel->getRequireApproval() ? $post->getApproval() : 'approved',
					'random' => $sel->poolRandom || $sel->verseRandom,
					'notes' => $sel->notes,
					'deleteAfter' => (int)$post->option('deleteAfter', 0),
				];
			}
		}
		usort($items, static fn ($a, $b) => [$a['timestamp'], $a['postId']] <=> [$b['timestamp'], $b['postId']]);
		return ['date' => CivilDate::format($days), 'timezone' => $tz->getName(), 'items' => $items];
	}
}
