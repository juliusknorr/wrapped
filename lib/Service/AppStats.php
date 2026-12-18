<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Service;

use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * The smaller apps of a year: Notes, Mail, Collectives, Cookbook, Bookmarks and named faces.
 * Each returns null when it has nothing to tell; the caller checks the app is enabled.
 */
class AppStats {
	private const MAIL_TO = 1;

	public function __construct(
		private IDBConnection $db,
		private IRootFolder $rootFolder,
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
	) {
	}

	/** @return array{edited: int, total: int}|null Notes are the files in the Notes folder, without their attachments */
	public function notes(string $userId, int $start, int $end): ?array {
		// Notes keeps its settings as one JSON value; without a folder there it uses the admin's default
		$settings = json_decode($this->userConfig->getValueString($userId, 'notes', 'settings', '{}'), true);
		$folder = is_array($settings) && is_string($settings['notesPath'] ?? null) && $settings['notesPath'] !== ''
			? $settings['notesPath']
			: ($this->appConfig->getValueString('notes', 'defaultFolder', 'Notes') ?: 'Notes');
		[$edited, $total] = $this->filesIn($userId, $folder, $start, $end, skipAttachments: true);
		return $edited > 0 ? ['edited' => $edited, 'total' => $total] : null;
	}

	/** @return array{saved: int, total: int}|null Each recipe is a folder with a recipe.json */
	public function cookbook(string $userId, int $start, int $end): ?array {
		$folder = $this->userConfig->getValueString($userId, 'cookbook', 'folder', 'Recipes');
		[$saved, $total] = $this->filesIn($userId, $folder, $start, $end, 'recipe.json');
		return $saved > 0 ? ['saved' => $saved, 'total' => $total] : null;
	}

	/** @return array{int, int} files changed in the year, all files */
	private function filesIn(string $userId, string $folder, int $start, int $end, ?string $name = null, bool $skipAttachments = false): array {
		$folder = trim($folder, '/');
		if ($folder === '') {
			return [0, 0];
		}
		$storageId = $this->rootFolder->getUserFolder($userId)->getStorage()->getCache()->getNumericStorageId();
		$count = function (bool $inYear) use ($storageId, $folder, $name, $skipAttachments, $start, $end): int {
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->count('fileid'))
				->from('filecache')
				->where($qb->expr()->eq('storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->like('path', $qb->createNamedParameter('files/' . $this->db->escapeLikeParameter($folder) . '/%')))
				->andWhere($qb->expr()->neq('mimetype', $qb->createNamedParameter($this->directoryMimetype(), IQueryBuilder::PARAM_INT)));
			if ($name !== null) {
				$qb->andWhere($qb->expr()->eq('name', $qb->createNamedParameter($name)));
			}
			if ($skipAttachments) {
				// Images pasted into a note live in .attachments.<id> folders
				$qb->andWhere($qb->expr()->notLike('path', $qb->createNamedParameter('%/.attachments.%')));
			}
			if ($inYear) {
				$qb->andWhere($qb->expr()->gte('mtime', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
					->andWhere($qb->expr()->lt('mtime', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));
			}
			return (int)$qb->executeQuery()->fetchOne();
		};
		$changed = $count(true);
		return [$changed, $changed > 0 ? $count(false) : 0];
	}

	private function directoryMimetype(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('mimetypes')->where($qb->expr()->eq('mimetype', $qb->createNamedParameter('httpd/unix-directory')));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * Mails in the Sent mailboxes. Mail only knows what it has synced, so this is a lower bound.
	 *
	 * @return array{sent: int, topRecipients: list<array{name: string, mails: int}>}|null
	 */
	public function mail(string $userId, int $start, int $end): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('sent_mailbox_id')
			->from('mail_accounts')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNotNull('sent_mailbox_id'));
		$mailboxes = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		if ($mailboxes === []) {
			return null;
		}
		$inSent = function (IQueryBuilder $qb, string $alias) use ($mailboxes, $start, $end): void {
			$qb->where($qb->expr()->in("$alias.mailbox_id", $qb->createNamedParameter($mailboxes, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq("$alias.flag_deleted", $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
				->andWhere($qb->expr()->gte("$alias.sent_at", $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lt("$alias.sent_at", $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));
		};

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('m.id'))->from('mail_messages', 'm');
		$inSent($qb, 'm');
		$sent = (int)$qb->executeQuery()->fetchOne();
		if ($sent === 0) {
			return null;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('r.email')
			->selectAlias($qb->func()->max('r.label'), 'label')
			->selectAlias($qb->func()->count('r.id'), 'mails')
			->from('mail_messages', 'm')
			->innerJoin('m', 'mail_recipients', 'r', $qb->expr()->eq('r.message_id', 'm.id'));
		$inSent($qb, 'm');
		$qb->andWhere($qb->expr()->eq('r.type', $qb->createNamedParameter(self::MAIL_TO, IQueryBuilder::PARAM_INT)))
			->groupBy('r.email')
			->orderBy('mails', 'DESC')
			->addOrderBy('r.email')
			->setMaxResults(3);
		$top = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$label = trim((string)$row['label']);
			$top[] = ['name' => $label !== '' ? $label : (string)$row['email'], 'mails' => (int)$row['mails']];
		}
		return ['sent' => $sent, 'topRecipients' => $top];
	}

	/**
	 * Pages whose last change this year was yours.
	 * ponytail: collectives_pages has no index on last_user_id, so this scans the pages table once per stats computation;
	 * add an index or move to activity if instances grow into millions of pages
	 *
	 * @return array{pages: int, collectives: int, topCollective: string|null}|null
	 */
	public function collectives(string $userId, int $start, int $end): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.path')
			->from('collectives_pages', 'p')
			->innerJoin('p', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'p.file_id'))
			->where($qb->expr()->eq('p.last_user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->orX($qb->expr()->isNull('p.trash_timestamp'), $qb->expr()->eq('p.trash_timestamp', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))))
			->andWhere($qb->expr()->gte('f.mtime', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('f.mtime', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));
		$perCollective = [];
		$result = $qb->executeQuery();
		while ($path = $result->fetchOne()) {
			// appdata_<instance>/collectives/<collective id>/...
			$id = (int)(explode('/', (string)$path)[2] ?? 0);
			$perCollective[$id] = ($perCollective[$id] ?? 0) + 1;
		}
		$result->closeCursor();
		if ($perCollective === []) {
			return null;
		}
		arsort($perCollective);
		return [
			'pages' => array_sum($perCollective),
			'collectives' => count($perCollective),
			'topCollective' => $this->collectiveName(array_key_first($perCollective)),
		];
	}

	private function collectiveName(int $id): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.display_name', 't.name')
			->from('collectives', 'c')
			->innerJoin('c', 'circles_circle', 't', $qb->expr()->eq('t.unique_id', 'c.circle_unique_id'))
			->where($qb->expr()->eq('c.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$row = $qb->executeQuery()->fetch();
		if ($row === false) {
			return null;
		}
		return (string)($row['display_name'] ?: $row['name']) ?: null;
	}

	/** @return array{added: int, topDomain: string|null}|null */
	public function bookmarks(string $userId, int $start, int $end): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('url')
			->from('bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('added', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('added', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));
		$domains = [];
		$added = 0;
		$result = $qb->executeQuery();
		while (($url = $result->fetchOne()) !== false) {
			$added++;
			$host = (string)preg_replace('/^www\./', '', (string)parse_url((string)$url, PHP_URL_HOST));
			if ($host !== '') {
				$domains[$host] = ($domains[$host] ?? 0) + 1;
			}
		}
		$result->closeCursor();
		if ($added === 0) {
			return null;
		}
		arsort($domains);
		return ['added' => $added, 'topDomain' => array_key_first($domains)];
	}

	/**
	 * The people you named in Recognize, by photos of the year, with the biggest detection of each to crop.
	 * Unnamed clusters are left out: only people the user chose to name show up.
	 *
	 * @return list<array{name: string, photos: int, fileId: int, x: float, y: float, width: float, height: float}>
	 */
	public function faces(string $userId, int $start, int $end): array {
		$qb = $this->db->getQueryBuilder();
		$taken = $qb->createFunction('COALESCE(' . $qb->getColumnName('meta_value_int', 'mi') . ', ' . $qb->getColumnName('mtime', 'f') . ')');
		$qb->select('c.title', 'd.file_id', 'd.x', 'd.y', 'd.width', 'd.height')
			->from('recognize_face_detections', 'd')
			->innerJoin('d', 'recognize_face_clusters', 'c', $qb->expr()->eq('c.id', 'd.cluster_id'))
			->innerJoin('d', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'd.file_id'))
			// The day it was taken, like the photos slide, the file's change time without one
			->leftJoin('d', 'files_metadata_index', 'mi', $qb->expr()->andX(
				$qb->expr()->eq('mi.file_id', 'd.file_id'),
				$qb->expr()->eq('mi.meta_key', $qb->createNamedParameter(StatsService::PHOTO_DATE_KEY)),
			))
			->where($qb->expr()->eq('d.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('c.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->neq('c.title', $qb->createNamedParameter('')));
		if (version_compare($this->appConfig->getValueString('recognize', 'installed_version', '0'), '14', '>=')) {
			// Recognize 14 names clusters after linked contacts on its own; only names the user gave count
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('c.contact_link_source'),
				$qb->expr()->neq('c.contact_link_source', $qb->createNamedParameter('auto')),
			));
		}
		$qb
			->andWhere($qb->expr()->gte($taken, $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt($taken, $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));
		$people = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			// Two clusters the user gave the same name are one person
			$id = (string)$row['title'];
			$person = $people[$id] ?? ['name' => $id, 'files' => [], 'face' => null];
			$person['files'][(int)$row['file_id']] = true;
			if ($person['face'] === null || (float)$row['width'] > $person['face']['width']) {
				$person['face'] = [
					'fileId' => (int)$row['file_id'],
					'x' => (float)$row['x'],
					'y' => (float)$row['y'],
					'width' => (float)$row['width'],
					'height' => (float)$row['height'],
				];
			}
			$people[$id] = $person;
		}
		$result->closeCursor();

		$list = array_map(fn (array $person): array => ['name' => $person['name'], 'photos' => count($person['files'])] + $person['face'], array_values($people));
		usort($list, fn (array $a, array $b): int => [$b['photos'], $a['name']] <=> [$a['photos'], $b['name']]);
		return array_slice($list, 0, 3);
	}
}
