<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Umfragen: Ergebnisse speichern (Telegram meldet Stimmen über getUpdates), auswerten und als CSV ablegen.
 */
class PollService {
	private const TABLE = 'tgp_polls';
	public const FOLDER = 'Telegram-Planer/Umfragen';

	public function __construct(
		private Store $store,
		private PostMapper $posts,
		private AccessService $access,
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	public function record(LogEntry $log, Post $post, Channel $channel, array $poll, ?int $messageId): int {
		$closeAt = $poll['closeHours'] > 0 ? time() + $poll['closeHours'] * 3600 : null;
		return $this->store->insert(self::TABLE, [
			'log_id' => $log->getId(),
			'post_id' => $post->getId(),
			'channel_id' => $channel->getId(),
			'chat_id' => $channel->getChatId(),
			'message_id' => $messageId,
			'poll_id' => $poll['id'] !== '' ? $poll['id'] : 'x' . $log->getId(),
			'question' => $poll['question'],
			'options' => json_encode($poll['options'], JSON_UNESCAPED_UNICODE),
			'counts' => json_encode($poll['counts'] ?: array_fill(0, count($poll['options']), 0)),
			'total' => array_sum($poll['counts'] ?: [0]),
			'closed' => false,
			'close_at' => $closeAt,
			'quiz' => (bool)$poll['quiz'],
			'correct' => $poll['correct'],
			'created_at' => time(),
			'updated_at' => time(),
		]);
	}

	/**
	 * Neuer Stand von Telegram (Update „poll“ oder Antwort auf stopPoll).
	 */
	public function updateFromTelegram(array $poll): void {
		$id = (string)($poll['id'] ?? '');
		if ($id === '') {
			return;
		}
		$row = $this->store->one(self::TABLE, ['poll_id' => $id]);
		if ($row === null) {
			return;
		}
		$counts = array_map(static fn ($o) => (int)($o['voter_count'] ?? 0), (array)($poll['options'] ?? []));
		$closed = !empty($poll['is_closed']);
		$wasClosed = (bool)$row['closed'];
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], [
			'counts' => json_encode($counts),
			'total' => (int)($poll['total_voter_count'] ?? array_sum($counts)),
			'closed' => $closed,
			'updated_at' => time(),
		]);
		if ($closed && !$wasClosed) {
			$this->autoSave((int)$row['post_id']);
		}
	}

	public function markClosed(int $rowId): void {
		$row = $this->store->one(self::TABLE, ['id' => $rowId]);
		if ($row === null || $row['closed']) {
			return;
		}
		$this->store->update(self::TABLE, ['id' => $rowId], ['closed' => true, 'updated_at' => time()]);
		$this->autoSave((int)$row['post_id']);
	}

	public function findByMessage(string $chatId, int $messageId): ?array {
		return $this->store->one(self::TABLE, ['chat_id' => $chatId, 'message_id' => $messageId]);
	}

	/**
	 * Umfragen in den Kanälen des Benutzers.
	 */
	public function list(string $userId, ?int $postId = null): array {
		$channelIds = $this->access->channelIds($userId);
		if ($channelIds === []) {
			return [];
		}
		$where = ['channel_id' => ['in', $channelIds]];
		if ($postId !== null) {
			$where['post_id'] = $postId;
		}
		return array_map([$this, 'format'], $this->store->select(self::TABLE, $where, ['created_at' => 'DESC'], 200));
	}

	/**
	 * Auswertung: Antworten in Prozent, bei wiederkehrenden Umfragen auch der Verlauf je Antwort.
	 */
	public function format(array $row): array {
		$options = json_decode((string)$row['options'], true) ?: [];
		$counts = json_decode((string)$row['counts'], true) ?: [];
		$total = (int)$row['total'];
		$sum = array_sum($counts);
		$answers = [];
		foreach ($options as $i => $label) {
			$n = (int)($counts[$i] ?? 0);
			$answers[] = [
				'text' => $label,
				'votes' => $n,
				'percent' => $sum > 0 ? round($n * 100 / $sum, 1) : 0,
				'correct' => $row['quiz'] && (int)$row['correct'] === $i,
			];
		}
		return [
			'id' => (int)$row['id'],
			'postId' => $row['post_id'] !== null ? (int)$row['post_id'] : null,
			'logId' => $row['log_id'] !== null ? (int)$row['log_id'] : null,
			'question' => $row['question'],
			'answers' => $answers,
			'total' => $total,
			'closed' => (bool)$row['closed'],
			'closeAt' => $row['close_at'] !== null ? (int)$row['close_at'] : null,
			'quiz' => (bool)$row['quiz'],
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}

	public function csv(array $polls): string {
		$out = fopen('php://temp', 'w+');
		fwrite($out, "\xEF\xBB\xBF");
		fputcsv($out, ['Datum', 'Frage', 'Antwort', 'Stimmen', 'Prozent', 'Teilnehmende', 'Status'], ';');
		foreach ($polls as $p) {
			foreach ($p['answers'] as $a) {
				fputcsv($out, [
					date('d.m.Y H:i', $p['createdAt']),
					$p['question'],
					$a['text'] . ($a['correct'] ? ' (richtig)' : ''),
					$a['votes'],
					str_replace('.', ',', (string)$a['percent']),
					$p['total'],
					$p['closed'] ? 'beendet' : 'läuft',
				], ';');
			}
		}
		rewind($out);
		$csv = (string)stream_get_contents($out);
		fclose($out);
		return $csv;
	}

	/**
	 * Ergebnisse als CSV in die eigenen Dateien legen.
	 *
	 * @return string Pfad der Datei
	 * @throws ValidationException
	 */
	public function saveToFiles(string $userId, ?int $postId): string {
		$polls = $this->list($userId, $postId);
		if ($polls === []) {
			throw new ValidationException('Es gibt noch keine Umfrage-Ergebnisse.');
		}
		$name = 'Umfragen';
		if ($postId !== null) {
			try {
				$name = $this->posts->findById($postId)->getTitle();
			} catch (\Throwable) {
			}
		}
		return $this->write($userId, TextTools::fileName($name) . '.csv', $this->csv(array_reverse($polls)));
	}

	private function autoSave(int $postId): void {
		try {
			$post = $this->posts->findById($postId);
			if (($post->option('poll') ?? [])['save'] ?? true) {
				$rows = $this->store->select(self::TABLE, ['post_id' => $postId], ['created_at' => 'ASC']);
				$this->write($post->getUserId(), TextTools::fileName($post->getTitle()) . '.csv', $this->csv(array_map([$this, 'format'], $rows)));
			}
		} catch (\Throwable $e) {
			$this->logger->info('Telegram-Planer: Umfrage nicht gespeichert: ' . $e->getMessage(), ['app' => 'telegramplaner']);
		}
	}

	private function write(string $userId, string $fileName, string $content): string {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$folder = $userFolder->nodeExists(self::FOLDER) ? $userFolder->get(self::FOLDER) : $userFolder->newFolder(self::FOLDER);
		if ($folder->nodeExists($fileName)) {
			$folder->get($fileName)->putContent($content);
		} else {
			$folder->newFile($fileName, $content);
		}
		return '/' . self::FOLDER . '/' . $fileName;
	}
}
