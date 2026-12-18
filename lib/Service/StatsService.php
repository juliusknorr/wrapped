<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Service;

use OCA\Wrapped\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\IRootFolder;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IUserManager;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property\ICalendar\DateTime;
use Sabre\VObject\Property\ICalendar\Duration;
use Sabre\VObject\Reader;
use Sabre\VObject\Settings;

/**
 * Computes one user's year from tables other apps own, then caches the result.
 *
 * Every query is filtered by the user first, on an indexed column, and bounded
 * to the year. Rows are streamed and bucketed in PHP (see Timeline), so memory
 * stays flat however active the user was.
 */
class StatsService {
	private const SHARE_TYPE_USER = 0;
	private const SHARE_TYPE_USERGROUP = 2;
	public const PHOTO_DATE_KEY = 'photos-original_date_time';
	private const PHOTO_PLACE_KEY = 'photos-place';
	private const PHOTO_COUNTRY_KEY = 'photos-place-country';
	/** The running year keeps changing, so its cached stats expire */
	private const CURRENT_YEAR_TTL = 86400;
	/** Bump when the stats shape changes, so older cached stats are recomputed */
	public const FORMAT = 6;

	public function __construct(
		private IDBConnection $db,
		private IUserConfig $userConfig,
		private IAppManager $appManager,
		private IRootFolder $rootFolder,
		private IMimeTypeLoader $mimeTypeLoader,
		private IUserManager $userManager,
		private IDateTimeZone $dateTimeZone,
		private AppStats $apps,
		private IntegrationStats $integrations,
	) {
	}

	/**
	 * A year's stats plus the years to pick from and last year's numbers to compare with.
	 * Neither is cached with the year: they depend on other years.
	 */
	public function get(string $userId, int $year, bool $refresh = false): array {
		$stats = $this->load($userId, $year, $refresh);
		$timezone = $this->dateTimeZone->getTimeZone(false, $userId);
		$firstLogin = $this->userManager->get($userId)?->getFirstLogin() ?? -1;
		$currentYear = (int)(new \DateTimeImmutable('now', $timezone))->format('Y');
		$firstYear = $firstLogin > 0 ? (int)(new \DateTimeImmutable('@' . $firstLogin))->setTimezone($timezone)->format('Y') : $currentYear - 4;
		$stats['years'] = range(min($year, max($firstYear, $currentYear - 4)), $currentYear);

		$oldestActivity = $this->oldestActivity($userId);
		$stats['activityComplete'] = $oldestActivity <= (new \DateTimeImmutable("$year-01-01 00:00:00", $timezone))->getTimestamp();
		$previousStart = (new \DateTimeImmutable(($year - 1) . '-01-01 00:00:00', $timezone))->getTimestamp();
		// Unknown first logins (0, -1) predate Nextcloud 31 and so any recent year
		$stats['previous'] = $firstLogin <= $previousStart
			? $this->comparison($this->load($userId, $year - 1, false, live: false), $oldestActivity <= $previousStart)
			: null;
		return $stats;
	}

	/**
	 * The summary numbers of a year. Activity based ones are null when that year's activity already expired.
	 *
	 * @return array{year: int, tiles: array<string, ?int>}
	 */
	private function comparison(array $stats, bool $activityComplete): array {
		/** @var ?array{activeDays: int, edited: int, tasksCompleted: int, deck: ?array{cardsDone: int}} $activity */
		$activity = $activityComplete ? $stats['activity'] : null;
		return [
			'year' => $stats['year'],
			'tiles' => [
				'activeDays' => $activity['activeDays'] ?? null,
				'edited' => $activity['edited'] ?? null,
				'callMinutes' => $activityComplete ? ($stats['calls']['minutes'] ?? null) : null,
				'done' => $activity === null ? null : $activity['tasksCompleted'] + ($activity['deck']['cardsDone'] ?? 0),
				'shares' => $stats['sharing']['created'],
				'messages' => $stats['talk']['total'] ?? null,
				'countries' => count($stats['photos']['countries']),
				'events' => $stats['calendar']['total'],
				'photos' => $stats['photos']['total'],
			],
		];
	}

	/** PHP_INT_MAX without any activity. Served by activity_user_time */
	private function oldestActivity(string $userId): int {
		if (!$this->db->tableExists('activity')) {
			return PHP_INT_MAX;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->min('timestamp'))
			->from('activity')
			->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($userId)));
		$oldest = $qb->executeQuery()->fetchOne();
		return $oldest === null || $oldest === false ? PHP_INT_MAX : (int)$oldest;
	}

	/** Cached stats of a year, null when they would have to be computed. $anyAge skips the freshness check */
	public function cached(string $userId, int $year, bool $anyAge = false): ?array {
		$cached = $this->userConfig->getValueString($userId, Application::APP_ID, 'stats_' . $year, '', true);
		if ($cached === '') {
			return null;
		}
		$stats = json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
		$yearEnded = $stats['generatedAt'] >= (new \DateTimeImmutable(($year + 1) . '-01-02 00:00:00', new \DateTimeZone('UTC')))->getTimestamp();
		$fresh = $anyAge || $yearEnded || $stats['generatedAt'] > time() - self::CURRENT_YEAR_TTL;
		return $fresh && ($stats['format'] ?? null) === self::FORMAT ? $stats : null;
	}

	/**
	 * @param bool $live false skips GitHub and Zammad, for last year's comparison that never shows them.
	 *                   Stats cached that way are computed again when the year itself is opened.
	 */
	private function load(string $userId, int $year, bool $refresh, bool $live = true): array {
		$key = 'stats_' . $year;
		$stats = $refresh ? null : $this->cached($userId, $year);
		if ($stats !== null && (!$live || ($stats['live'] ?? true) !== false)) {
			return $stats;
		}

		$stats = $this->compute($userId, $year, $live);
		// Lazy, so the blob is never loaded on the user's other requests.
		$this->userConfig->setValueString($userId, Application::APP_ID, $key, json_encode($stats, JSON_THROW_ON_ERROR), true);
		return $stats;
	}

	public function compute(string $userId, int $year, bool $live = true): array {
		$timezone = $this->dateTimeZone->getTimeZone(false, $userId);
		$start = (new \DateTimeImmutable("$year-01-01 00:00:00", $timezone))->getTimestamp();
		$end = (new \DateTimeImmutable(($year + 1) . '-01-01 00:00:00', $timezone))->getTimestamp();
		$enabled = fn (string $app): bool => $this->appManager->isEnabledForUser($app, $this->userManager->get($userId));

		$hasActivity = $enabled('activity');
		$stats = [
			'year' => $year,
			'generatedAt' => time(),
			'format' => self::FORMAT,
			'timezone' => $timezone->getName(),
			'live' => $live,
			'activity' => $hasActivity ? $this->activity($userId, $start, $end, $timezone) : null,
			'calls' => $hasActivity ? $this->calls($userId, $start, $end) : null,
			'files' => $this->files($userId, $start, $end),
			'sharing' => $this->sharing($userId, $start, $end),
			'talk' => $enabled('spreed') ? $this->talk($userId, $start, $end, $timezone) : null,
			'calendar' => $this->calendar($userId, $start, $end, $timezone),
			'photos' => $this->photos($userId, $start, $end, $timezone),
			'apps' => [
				'notes' => $enabled('notes') ? $this->apps->notes($userId, $start, $end) : null,
				'mail' => $enabled('mail') ? $this->apps->mail($userId, $start, $end) : null,
				'collectives' => $enabled('collectives') ? $this->apps->collectives($userId, $start, $end) : null,
				'cookbook' => $enabled('cookbook') ? $this->apps->cookbook($userId, $start, $end) : null,
				'bookmarks' => $enabled('bookmarks') ? $this->apps->bookmarks($userId, $start, $end) : null,
			],
			// Live requests through the integration apps, with the user's own connection
			'github' => $live && $enabled('integration_github') ? $this->integrations->github($userId, $year, $timezone) : null,
			'zammad' => $live && $enabled('integration_zammad') ? $this->integrations->zammad($userId, $year) : null,
			// Memories reads the same tables, so they count while either app is around
			'faces' => ($enabled('recognize') || $enabled('memories')) && $this->db->tableExists('recognize_face_clusters')
				? $this->apps->faces($userId, $start, $end) : [],
		];
		$stats['people'] = $this->people($stats['sharing'], $stats['calls'], $stats['talk']);
		return $stats;
	}

	/**
	 * Everyone you worked with, ranked across shares, calls and one-to-one chats.
	 * ponytail: messages count a tenth so a chatty colleague doesn't drown out everything else
	 *
	 * @param array{topRecipients: list<array{uid: string, shares: int}>, topSharers: list<array{uid: string, shares: int}>} $sharing
	 * @param array{people: array<string, int>}|null $calls
	 * @param array{chats: array<string, int>}|null $talk
	 * @return list<array{uid: string, displayName: string, shares: int, calls: int, messages: int}>
	 */
	private function people(array $sharing, ?array $calls, ?array $talk): array {
		$shares = [];
		foreach (array_merge($sharing['topRecipients'], $sharing['topSharers']) as $person) {
			$shares[$person['uid']] = ($shares[$person['uid']] ?? 0) + $person['shares'];
		}
		$callCounts = $calls['people'] ?? [];
		$messages = $talk['chats'] ?? [];

		$people = [];
		foreach (array_unique(array_map('strval', array_merge(array_keys($shares), array_keys($callCounts), array_keys($messages)))) as $uid) {
			$people[] = [
				'uid' => $uid,
				'displayName' => $this->userManager->getDisplayName($uid) ?? $uid,
				'shares' => $shares[$uid] ?? 0,
				'calls' => $callCounts[$uid] ?? 0,
				'messages' => $messages[$uid] ?? 0,
			];
		}
		$score = fn (array $p): float => $p['shares'] + $p['calls'] + $p['messages'] / 10;
		usort($people, fn (array $a, array $b): int => $score($b) <=> $score($a));
		return array_slice($people, 0, 5);
	}

	/**
	 * Talk logs every ended call to each participant's activity stream, with its
	 * duration and the users in it. Served by the activity_filter index.
	 */
	private function calls(string $userId, int $start, int $end): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('subjectparams')
			->from('activity')
			->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('spreed')))
			->andWhere($qb->expr()->eq('app', $qb->createNamedParameter('spreed')))
			->andWhere($qb->expr()->gte('timestamp', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('timestamp', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('subject', $qb->createNamedParameter('call')));

		$count = 0;
		$seconds = 0;
		$longest = 0;
		$people = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$params = json_decode((string)$row['subjectparams'], true);
			// A one-to-one call nobody answered is logged with only the caller in it
			if (!is_array($params) || count($params['users'] ?? []) < 2) {
				continue;
			}
			$duration = (int)($params['duration'] ?? 0);
			$count++;
			$seconds += $duration;
			$longest = max($longest, $duration);
			foreach ($params['users'] ?? [] as $uid) {
				if ($uid !== $userId) {
					$people[$uid] = ($people[$uid] ?? 0) + 1;
				}
			}
		}
		$result->closeCursor();
		arsort($people);

		return [
			'count' => $count,
			'minutes' => intdiv($seconds, 60),
			'longestMinutes' => intdiv($longest, 60),
			'people' => array_slice($people, 0, 10, true),
		];
	}

	/**
	 * Own actions only (user = affecteduser), served by the activity_filter_by index.
	 */
	private function activity(string $userId, int $start, int $end, \DateTimeZone $timezone): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('timestamp', 'type')
			->from('activity')
			->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('timestamp', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('timestamp', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));

		$timeline = new Timeline($timezone);
		$types = [];
		// ponytail: MySQL buffers results, so a very active user's year of timestamps sits in memory once; bucket in SQL if that bites
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$timeline->add((int)$row['timestamp']);
			$type = (string)$row['type'];
			$types[$type] = ($types[$type] ?? 0) + 1;
		}
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select('file')
			->selectAlias($qb->func()->count('activity_id'), 'edits')
			->selectAlias($qb->func()->max('object_id'), 'file_id')
			->from('activity')
			->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('timestamp', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('timestamp', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('file_changed')))
			->andWhere($qb->expr()->neq('file', $qb->createNamedParameter('')))
			->groupBy('file')
			->orderBy('edits', 'DESC')
			->setMaxResults(3);
		$topEdited = array_map(
			fn (array $row): array => ['name' => basename((string)$row['file']), 'edits' => (int)$row['edits'], 'fileId' => (int)$row['file_id']],
			$qb->executeQuery()->fetchAll(),
		);

		return $timeline->toArray() + [
			'created' => $types['file_created'] ?? 0,
			'edited' => $types['file_changed'] ?? 0,
			'deleted' => $types['file_deleted'] ?? 0,
			'topEdited' => $topEdited,
			'tasksCompleted' => ($types['calendar_todo'] ?? 0) > 0 ? $this->tasksCompleted($userId, $start, $end) : 0,
			'deck' => ($types['deck'] ?? 0) > 0 ? $this->deck($userId, $start, $end) : null,
		];
	}

	/**
	 * Distinct tasks marked done. dav logs "completed" again on every later save
	 * of a done task, so count task ids, not rows.
	 */
	private function tasksCompleted(string $userId, int $start, int $end): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('subjectparams')
			->from('activity')
			->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('calendar_todo')))
			->andWhere($qb->expr()->eq('app', $qb->createNamedParameter('dav')))
			->andWhere($qb->expr()->gte('timestamp', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('timestamp', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->like('subject', $qb->createNamedParameter($this->db->escapeLikeParameter('object_update_todo_completed') . '%')));
		$tasks = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$id = json_decode((string)$row['subjectparams'], true)['object']['id'] ?? null;
			if (is_string($id) || is_int($id)) {
				$tasks[$id] = true;
			}
		}
		$result->closeCursor();
		return count($tasks);
	}

	/**
	 * Own Deck actions from the activity stream: cards created and finished, and
	 * the board they happened on. Deck's own card table has no index on owner.
	 */
	private function deck(string $userId, int $start, int $end): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('subject', 'subjectparams')
			->from('activity')
			->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('timestamp', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('timestamp', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('deck')))
			->andWhere($qb->expr()->eq('app', $qb->createNamedParameter('deck')))
			->andWhere($qb->expr()->in('subject', $qb->createNamedParameter(['card_create', 'card_update_done'], IQueryBuilder::PARAM_STR_ARRAY)));

		$created = 0;
		$done = [];
		$boards = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$params = json_decode((string)$row['subjectparams'], true);
			if (!is_array($params)) {
				continue;
			}
			if ($row['subject'] === 'card_create') {
				$created++;
			} elseif (array_key_exists('after', $params) && $params['after'] === null) {
				// Deck logs un-marking a card as a "done" change too
				continue;
			} else {
				$done[$params['card']['id'] ?? count($done)] = true;
			}
			$title = $params['board']['title'] ?? null;
			if (is_string($title)) {
				$boards[$title] = ($boards[$title] ?? 0) + 1;
			}
		}
		$result->closeCursor();
		arsort($boards);

		return ['cardsCreated' => $created, 'cardsDone' => count($done), 'topBoard' => array_key_first($boards)];
	}

	/**
	 * Files in the home storage modified this year, grouped by type.
	 * ponytail: mtime is what clients report, so it means "touched", not "created".
	 */
	private function files(string $userId, int $start, int $end): array {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$storageId = $userFolder->getStorage()->getCache()->getNumericStorageId();

		$qb = $this->db->getQueryBuilder();
		$qb->select('m.mimetype')
			->selectAlias($qb->func()->count('f.fileid'), 'files')
			->selectAlias($qb->func()->sum('f.size'), 'bytes')
			->from('filecache', 'f')
			->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
			->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('f.mtime', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('f.mtime', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
			->andWhere($qb->expr()->neq('m.mimetype', $qb->createNamedParameter('httpd/unix-directory')))
			->groupBy('m.mimetype');

		$categories = [];
		foreach (FileCategory::cases() as $category) {
			$categories[$category->value] = ['files' => 0, 'bytes' => 0];
		}
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$category = FileCategory::fromMimetype((string)$row['mimetype'])->value;
			$categories[$category]['files'] += (int)$row['files'];
			$categories[$category]['bytes'] += (int)$row['bytes'];
		}
		$result->closeCursor();

		return [
			'touched' => array_sum(array_column($categories, 'files')),
			'bytes' => array_sum(array_column($categories, 'bytes')),
			'storageUsed' => (int)$userFolder->getSize(false),
			'categories' => $categories,
		];
	}

	private function sharing(string $userId, int $start, int $end): array {
		$inYear = function (IQueryBuilder $qb) use ($start, $end): void {
			$qb->andWhere($qb->expr()->gte('stime', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lt('stime', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->neq('share_type', $qb->createNamedParameter(self::SHARE_TYPE_USERGROUP, IQueryBuilder::PARAM_INT)));
		};

		$qb = $this->db->getQueryBuilder();
		$qb->select('share_type')
			->selectAlias($qb->func()->count('id'), 'n')
			->from('share')
			->where($qb->expr()->eq('uid_initiator', $qb->createNamedParameter($userId)))
			->groupBy('share_type');
		$inYear($qb);
		$byType = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$byType[(int)$row['share_type']] = (int)$row['n'];
		}
		$result->closeCursor();

		$top = function (string $filterColumn, string $groupColumn, int $limit) use ($userId, $inYear): array {
			$qb = $this->db->getQueryBuilder();
			$qb->select($groupColumn)
				->selectAlias($qb->func()->count('id'), 'n')
				->from('share')
				->where($qb->expr()->eq($filterColumn, $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter(self::SHARE_TYPE_USER, IQueryBuilder::PARAM_INT)))
				->groupBy($groupColumn)
				->orderBy('n', 'DESC')
				->setMaxResults($limit);
			$inYear($qb);
			$people = [];
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$uid = (string)$row[$groupColumn];
				$people[] = ['uid' => $uid, 'displayName' => $this->userManager->getDisplayName($uid) ?? $uid, 'shares' => (int)$row['n']];
			}
			$result->closeCursor();
			return $people;
		};

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'n'))
			->from('share')
			->where($qb->expr()->eq('share_with', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter(self::SHARE_TYPE_USER, IQueryBuilder::PARAM_INT)));
		$inYear($qb);
		$received = (int)$qb->executeQuery()->fetchOne();

		return [
			'created' => array_sum($byType),
			'links' => ($byType[3] ?? 0) + ($byType[4] ?? 0),
			'byType' => $byType,
			'received' => $received,
			'topRecipients' => $top('uid_initiator', 'share_with', 5),
			'topSharers' => $top('share_with', 'uid_initiator', 3),
		];
	}

	/**
	 * Talk stores chat messages as comments. Served by comments_actor_index.
	 */
	private function talk(string $userId, int $start, int $end, \DateTimeZone $timezone): array {
		$utc = new \DateTimeZone('UTC');
		$qb = $this->db->getQueryBuilder();
		$qb->select('creation_timestamp', 'object_id')
			->from('comments')
			->where($qb->expr()->eq('actor_type', $qb->createNamedParameter('users')))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter('chat')))
			->andWhere($qb->expr()->in('verb', $qb->createNamedParameter(['comment', 'object_shared'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gte('creation_timestamp', $qb->createNamedParameter((new \DateTimeImmutable('@' . $start)), IQueryBuilder::PARAM_DATETIME_IMMUTABLE)))
			->andWhere($qb->expr()->lt('creation_timestamp', $qb->createNamedParameter((new \DateTimeImmutable('@' . $end)), IQueryBuilder::PARAM_DATETIME_IMMUTABLE)));

		$timeline = new Timeline($timezone);
		$rooms = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$timeline->add((new \DateTimeImmutable((string)$row['creation_timestamp'], $utc))->getTimestamp());
			$rooms[$row['object_id']] = ($rooms[$row['object_id']] ?? 0) + 1;
		}
		$result->closeCursor();

		$topConversation = null;
		if ($rooms !== []) {
			arsort($rooms);
			$roomId = (string)array_key_first($rooms);
			$topConversation = ['name' => $this->roomName($roomId, $userId), 'messages' => $rooms[$roomId]];
		}

		return $timeline->toArray() + [
			'conversations' => count($rooms),
			'topConversation' => $topConversation,
			'chats' => $this->chatPartners($rooms, $userId),
		];
	}

	/**
	 * Messages per one-to-one partner, looked up for the 50 busiest rooms only.
	 *
	 * @param array<array-key, int> $rooms room id => messages, sorted busiest first
	 * @return array<string, int>
	 */
	private function chatPartners(array $rooms, string $userId): array {
		$busiest = array_slice($rooms, 0, 50, true);
		if ($busiest === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name')
			->from('talk_rooms')
			->where($qb->expr()->in('id', $qb->createNamedParameter(array_map('intval', array_keys($busiest)), IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		$partners = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$participants = json_decode((string)$row['name'], true);
			$other = is_array($participants) ? (array_values(array_diff($participants, [$userId]))[0] ?? null) : null;
			if (is_string($other)) {
				$partners[$other] = ($partners[$other] ?? 0) + $busiest[$row['id']];
			}
		}
		$result->closeCursor();
		return $partners;
	}

	private function roomName(string $roomId, string $userId): string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('name', 'type')
			->from('talk_rooms')
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$roomId, IQueryBuilder::PARAM_INT)));
		$room = $qb->executeQuery()->fetch();
		if ($room === false) {
			return '';
		}
		// One-to-one rooms store both participants as a JSON list instead of a name.
		$participants = json_decode((string)$room['name'], true);
		if ((int)$room['type'] === 1 && is_array($participants)) {
			$other = array_values(array_diff($participants, [$userId]))[0] ?? $userId;
			return $this->userManager->getDisplayName((string)$other) ?? (string)$other;
		}
		return (string)$room['name'];
	}

	/**
	 * Event occurrences in the user's own calendars this year: a repeating
	 * series counts every time it happens inside the year.
	 * ponytail: parses every event of the year in PHP, fine for thousands; for
	 * huge calendars read titles from calendarobjects_props and expand only series
	 */
	private function calendar(string $userId, int $start, int $end, \DateTimeZone $timezone): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('o.calendardata')
			->from('calendarobjects', 'o')
			->innerJoin('o', 'calendars', 'c', $qb->expr()->eq('c.id', 'o.calendarid'))
			->where($qb->expr()->eq('c.principaluri', $qb->createNamedParameter('principals/users/' . $userId)))
			->andWhere($qb->expr()->eq('o.calendartype', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('o.componenttype', $qb->createNamedParameter('VEVENT')))
			->andWhere($qb->expr()->isNull('o.deleted_at'))
			->andWhere($qb->expr()->isNull('c.deleted_at'))
			->andWhere($qb->expr()->lt('o.firstoccurence', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->gte('o.lastoccurence', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)),
				$qb->expr()->isNull('o.lastoccurence'),
			));

		$timeline = new Timeline($timezone);
		$titles = [];
		$longest = null;
		$mostAttendees = null;
		$yearStart = new \DateTimeImmutable('@' . $start);
		$yearEnd = new \DateTimeImmutable('@' . $end);
		// Sabre counts repeats from the series start, so a daily standup since 2015 would pass its default 3500
		// ponytail: an hourly series running for decades still hits this cap and is skipped
		$maxRecurrences = Settings::$maxRecurrences;
		Settings::$maxRecurrences = 100_000;
		$result = $qb->executeQuery();
		try {
			while ($row = $result->fetch()) {
				$data = is_resource($row['calendardata']) ? (string)stream_get_contents($row['calendardata']) : (string)$row['calendardata'];
				try {
					$calendar = Reader::read($data);
					if (!$calendar instanceof VCalendar) {
						continue;
					}
					$calendar = $calendar->expand($yearStart, $yearEnd, $timezone);
				} catch (\Throwable) {
					continue;
				}
				foreach ($calendar->select('VEVENT') as $event) {
					$dtStart = $event->__get('DTSTART');
					if (!$dtStart instanceof DateTime || strtoupper((string)$event->__get('STATUS')) === 'CANCELLED') {
						continue;
					}
					$eventStart = $dtStart->getDateTime($timezone);
					// expand() also returns occurrences that started last year and run into this one
					if ($eventStart < $yearStart) {
						continue;
					}
					$timeline->add($eventStart->getTimestamp());
					$title = trim((string)$event->__get('SUMMARY'));
					if ($title === '') {
						continue;
					}
					$titles[$title] = ($titles[$title] ?? 0) + 1;
					$minutes = (int)round(($this->eventEnd($event, $eventStart, $timezone)->getTimestamp() - $eventStart->getTimestamp()) / 60);
					if ($minutes > ($longest['minutes'] ?? 0)) {
						$longest = ['title' => $title, 'minutes' => $minutes];
					}
					$attendees = count($event->select('ATTENDEE'));
					if ($attendees >= 2 && $attendees > ($mostAttendees['attendees'] ?? 0)) {
						$mostAttendees = ['title' => $title, 'attendees' => $attendees];
					}
				}
			}
		} finally {
			$result->closeCursor();
			Settings::$maxRecurrences = $maxRecurrences;
		}
		arsort($titles);
		$topEvents = [];
		// Titles like "2026" become int keys
		foreach (array_slice($titles, 0, 3, true) as $title => $count) {
			$topEvents[] = ['title' => strval($title), 'count' => $count];
		}

		return $timeline->toArray() + [
			'topEvents' => $topEvents,
			'longest' => $longest,
			'mostAttendees' => $mostAttendees,
		];
	}

	private function eventEnd(Component $event, \DateTimeImmutable $start, \DateTimeZone $timezone): \DateTimeImmutable {
		$end = $event->select('DTEND')[0] ?? null;
		if ($end instanceof DateTime) {
			return $end->getDateTime($timezone);
		}
		$duration = $event->select('DURATION')[0] ?? null;
		if ($duration instanceof Duration) {
			return $start->add($duration->getDateInterval());
		}
		return $start;
	}

	/**
	 * Images and videos by the date they were taken (Photos app metadata),
	 * falling back to mtime for files Photos has not indexed.
	 */
	private function photos(string $userId, int $start, int $end, \DateTimeZone $timezone): array {
		$storageId = $this->rootFolder->getUserFolder($userId)->getStorage()->getCache()->getNumericStorageId();
		$parts = array_values(array_filter(
			['image', 'video'],
			fn (string $part): bool => $this->mimeTypeLoader->exists($part),
		));
		$timeline = new Timeline($timezone);
		$samples = [];
		if ($parts === []) {
			return $timeline->toArray() + ['samples' => [], 'countries' => [], 'placeCount' => 0, 'topPlaces' => []];
		}

		$qb = $this->db->getQueryBuilder();
		$expr = $qb->expr();
		$qb->select('f.fileid', 'f.mtime', 'mi.meta_value_int')
			->selectAlias('place.meta_value_string', 'place')
			->selectAlias('country.meta_value_string', 'country')
			->from('filecache', 'f')
			->leftJoin('f', 'files_metadata_index', 'mi', $expr->andX(
				$expr->eq('mi.file_id', 'f.fileid'),
				$expr->eq('mi.meta_key', $qb->createNamedParameter(self::PHOTO_DATE_KEY)),
			))
			->leftJoin('f', 'files_metadata_index', 'place', $expr->andX(
				$expr->eq('place.file_id', 'f.fileid'),
				$expr->eq('place.meta_key', $qb->createNamedParameter(self::PHOTO_PLACE_KEY)),
			))
			->leftJoin('f', 'files_metadata_index', 'country', $expr->andX(
				$expr->eq('country.file_id', 'f.fileid'),
				$expr->eq('country.meta_key', $qb->createNamedParameter(self::PHOTO_COUNTRY_KEY)),
			))
			->where($expr->eq('f.storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($expr->in('f.mimepart', $qb->createNamedParameter(
				array_map(fn (string $part): int => $this->mimeTypeLoader->getId($part), $parts),
				IQueryBuilder::PARAM_INT_ARRAY,
			)))
			->andWhere($expr->like('f.path', $qb->createNamedParameter('files/%')))
			->andWhere($expr->orX(
				$expr->andX(
					$expr->gte('mi.meta_value_int', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)),
					$expr->lt('mi.meta_value_int', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)),
				),
				$expr->andX(
					$expr->isNull('mi.meta_value_int'),
					$expr->gte('f.mtime', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)),
					$expr->lt('f.mtime', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)),
				),
			));

		$places = [];
		$countries = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$month = $timeline->add((int)($row['meta_value_int'] ?? $row['mtime']));
			$samples[$month] ??= (int)$row['fileid'];
			if ($row['place'] !== null && $row['place'] !== '') {
				$places[$row['place']] = ($places[$row['place']] ?? 0) + 1;
			}
			if ($row['country'] !== null && $row['country'] !== '') {
				$countries[$row['country']] = ($countries[$row['country']] ?? 0) + 1;
			}
		}
		$result->closeCursor();
		arsort($places);
		arsort($countries);

		$stats = $timeline->toArray();
		return $stats + [
			'samples' => $this->monthSamples($samples),
			// Only Photos 36+ stores the country, older versions just the place name
			'countries' => $countries,
			'placeCount' => count($places),
			'topPlaces' => array_slice($places, 0, 5, true),
		];
	}

	/**
	 * @param array<int, int> $samples month => file id
	 * @return list<array{month: int, fileId: int}>
	 */
	private function monthSamples(array $samples): array {
		ksort($samples);
		$list = [];
		foreach ($samples as $month => $fileId) {
			$list[] = ['month' => $month, 'fileId' => $fileId];
		}
		return $list;
	}
}
