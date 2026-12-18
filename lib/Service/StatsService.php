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
	private const PHOTO_DATE_KEY = 'photos-original_date_time';
	private const PHOTO_SAMPLES = 9;
	/** The running year keeps changing, so its cached stats expire */
	private const CURRENT_YEAR_TTL = 86400;

	public function __construct(
		private IDBConnection $db,
		private IUserConfig $userConfig,
		private IAppManager $appManager,
		private IRootFolder $rootFolder,
		private IMimeTypeLoader $mimeTypeLoader,
		private IUserManager $userManager,
		private IDateTimeZone $dateTimeZone,
	) {
	}

	public function get(string $userId, int $year, bool $refresh = false): array {
		$key = 'stats_' . $year;
		if (!$refresh) {
			$cached = $this->userConfig->getValueString($userId, Application::APP_ID, $key, '', true);
			if ($cached !== '') {
				$stats = json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
				$yearEnded = $stats['generatedAt'] >= (new \DateTimeImmutable(($year + 1) . '-01-02 00:00:00', new \DateTimeZone('UTC')))->getTimestamp();
				$fresh = $yearEnded || $stats['generatedAt'] > time() - self::CURRENT_YEAR_TTL;
				if ($fresh) {
					return $stats;
				}
			}
		}

		$stats = $this->compute($userId, $year);
		// Lazy, so the blob is never loaded on the user's other requests.
		$this->userConfig->setValueString($userId, Application::APP_ID, $key, json_encode($stats, JSON_THROW_ON_ERROR), true);
		return $stats;
	}

	public function compute(string $userId, int $year): array {
		$timezone = $this->dateTimeZone->getTimeZone(false, $userId);
		$start = (new \DateTimeImmutable("$year-01-01 00:00:00", $timezone))->getTimestamp();
		$end = (new \DateTimeImmutable(($year + 1) . '-01-01 00:00:00', $timezone))->getTimestamp();
		$enabled = fn (string $app): bool => $this->appManager->isEnabledForUser($app, $this->userManager->get($userId));

		return [
			'year' => $year,
			'generatedAt' => time(),
			'timezone' => $timezone->getName(),
			'activity' => $enabled('activity') ? $this->activity($userId, $start, $end, $timezone) : null,
			'files' => $this->files($userId, $start, $end),
			'sharing' => $this->sharing($userId, $start, $end),
			'talk' => $enabled('spreed') ? $this->talk($userId, $start, $end, $timezone) : null,
			'calendar' => $this->calendar($userId, $start, $end, $timezone),
			'photos' => $this->photos($userId, $start, $end, $timezone),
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
			->from('activity')
			->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('timestamp', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('timestamp', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('file_changed')))
			->andWhere($qb->expr()->neq('file', $qb->createNamedParameter('')))
			->groupBy('file')
			->orderBy('edits', 'DESC')
			->setMaxResults(1);
		$top = $qb->executeQuery()->fetch();
		$mostEdited = $top === false ? null : ['name' => basename((string)$top['file']), 'edits' => (int)$top['edits']];

		return $timeline->toArray() + [
			'created' => $types['file_created'] ?? 0,
			'edited' => $types['file_changed'] ?? 0,
			'deleted' => $types['file_deleted'] ?? 0,
			'mostEdited' => $mostEdited,
		];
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
		];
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
	 * Events in the user's own calendars that start this year.
	 * ponytail: a recurring series counts once, in the year it started.
	 */
	private function calendar(string $userId, int $start, int $end, \DateTimeZone $timezone): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('o.firstoccurence')
			->from('calendarobjects', 'o')
			->innerJoin('o', 'calendars', 'c', $qb->expr()->eq('c.id', 'o.calendarid'))
			->where($qb->expr()->eq('c.principaluri', $qb->createNamedParameter('principals/users/' . $userId)))
			->andWhere($qb->expr()->eq('o.calendartype', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('o.componenttype', $qb->createNamedParameter('VEVENT')))
			->andWhere($qb->expr()->isNull('o.deleted_at'))
			->andWhere($qb->expr()->isNull('c.deleted_at'))
			->andWhere($qb->expr()->gte('o.firstoccurence', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('o.firstoccurence', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));

		$timeline = new Timeline($timezone);
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$timeline->add((int)$row['firstoccurence']);
		}
		$result->closeCursor();
		return $timeline->toArray();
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
		$samples = array_fill(0, 12, []);
		if ($parts === []) {
			return $timeline->toArray() + ['samples' => []];
		}

		$qb = $this->db->getQueryBuilder();
		$expr = $qb->expr();
		$qb->select('f.fileid', 'f.mtime', 'mi.meta_value_int')
			->from('filecache', 'f')
			->leftJoin('f', 'files_metadata_index', 'mi', $expr->andX(
				$expr->eq('mi.file_id', 'f.fileid'),
				$expr->eq('mi.meta_key', $qb->createNamedParameter(self::PHOTO_DATE_KEY)),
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

		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$month = $timeline->add((int)($row['meta_value_int'] ?? $row['mtime']));
			if (count($samples[$month]) < self::PHOTO_SAMPLES) {
				$samples[$month][] = (int)$row['fileid'];
			}
		}
		$result->closeCursor();

		$stats = $timeline->toArray();
		return $stats + ['samples' => $stats['busiestMonth'] === null ? [] : $samples[$stats['busiestMonth']]];
	}
}
