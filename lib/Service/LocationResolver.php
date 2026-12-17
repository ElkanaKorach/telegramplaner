<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Schedule\Location;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Welcher Ort gilt für Sonnenzeiten?
 * 1. Standort des Kanals (gilt für das ganze Team)
 * 2. persönlicher Standort der Person, die den Post angelegt hat
 * 3. Standard-Standort der Administration
 */
class LocationResolver {
	/** @var array<int, ?Location> */
	private array $channelCache = [];

	public function __construct(
		private ChannelMapper $channels,
		private SettingsService $settings,
	) {
	}

	public function forChannel(?int $channelId, string $fallbackUser): ?Location {
		if ($channelId !== null) {
			if (!array_key_exists($channelId, $this->channelCache)) {
				try {
					$channel = $this->channels->findById($channelId);
					$this->channelCache[$channelId] = Location::fromValues(
						$channel->getLatitude(),
						$channel->getLongitude(),
						(string)$channel->getLocationName(),
					);
				} catch (DoesNotExistException) {
					$this->channelCache[$channelId] = null;
				}
			}
			if ($this->channelCache[$channelId] !== null) {
				return $this->channelCache[$channelId];
			}
		}
		return $this->settings->getUserLocation($fallbackUser);
	}

	public function forPost(Post $post): ?Location {
		return $this->forChannel($post->getChannelId(), $post->getUserId());
	}

	public function forget(int $channelId): void {
		unset($this->channelCache[$channelId]);
	}
}
