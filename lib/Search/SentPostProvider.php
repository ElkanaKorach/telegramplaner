<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Search;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Service\AccessService;
use OCA\TelegramPlaner\Service\TextTools;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * Nextcloud-Suche: gesendete Posts im Volltext.
 */
class SentPostProvider implements IProvider {
	public function __construct(
		private LogEntryMapper $log,
		private AccessService $access,
		private IURLGenerator $url,
	) {
	}

	public function getId(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'Telegram-Posts';
	}

	public function getOrder(string $route, array $routeParameters): int {
		return str_starts_with($route, Application::APP_ID . '.') ? -1 : 60;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult {
		$term = trim($query->getTerm());
		if (mb_strlen($term) < 2) {
			return SearchResult::complete($this->getName(), []);
		}
		$offset = (int)($query->getCursor() ?? 0);
		$limit = $query->getLimit();
		$channelIds = $this->access->channelIds($user->getUID());
		$entries = $this->log->findForChannels($channelIds, $limit, $offset, null, LogEntry::STATUS_OK, $term);
		$icon = $this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg'));
		$results = array_map(function (LogEntry $e) use ($term, $icon) {
			$text = trim(preg_replace('/\s+/u', ' ', TextTools::plain((string)$e->getContent())) ?? '');
			$pos = mb_stripos($text, $term);
			$snippet = $pos === false ? mb_substr($text, 0, 120) : ($pos > 40 ? '… ' : '') . mb_substr($text, max(0, $pos - 40), 120);
			$link = $this->url->linkToRouteAbsolute('telegramplaner.page.indexview', ['view' => 'log']) . '?' . http_build_query(['q' => $term, 'entry' => $e->getId()]);
			return new SearchResultEntry(
				$icon,
				(string)$e->getPostTitle(),
				date('d.m.Y H:i', $e->getSentAt()) . ' · ' . (string)$e->getChannelName() . ($snippet !== '' ? ' · ' . $snippet : ''),
				$link,
				'',
				false,
			);
		}, $entries);
		return count($entries) < $limit
			? SearchResult::complete($this->getName(), $results)
			: SearchResult::paginated($this->getName(), $results, $offset + $limit);
	}
}
