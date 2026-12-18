<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Integration\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Wrapped\Service\StatsService;
use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\Config\IUserConfig;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * Seeds one user's year in the real tables and checks every section counts
 * only that user's rows inside the year.
 */
#[Group('DB')]
class StatsServiceTest extends TestCase {
	private IUser $user;
	private IUser $friend;
	private int $year;

	protected function setUp(): void {
		parent::setUp();
		$users = Server::get(IUserManager::class);
		$suffix = uniqid();
		$this->user = $users->createUser("wrapped-$suffix", 'wrapped-test-password-1');
		$this->friend = $users->createUser("friend-$suffix", 'wrapped-test-password-1');
		$this->year = (int)date('Y');
	}

	private function deleteActivity(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('activity')->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter($this->user->getUID())))->executeStatement();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (['activity' => 'affecteduser', 'share' => 'uid_initiator'] as $table => $column) {
			if ($db->tableExists($table)) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([$this->user->getUID(), $this->friend->getUID()], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
			}
		}
		Server::get(ICommentsManager::class)->deleteCommentsAtObject('chat', '424242');
		$this->user->delete();
		$this->friend->delete();
		parent::tearDown();
	}

	private function at(string $date): int {
		return (new \DateTimeImmutable("{$this->year}-$date", new \DateTimeZone('UTC')))->getTimestamp();
	}

	private function lastYear(): int {
		return (new \DateTimeImmutable(($this->year - 1) . '-06-01', new \DateTimeZone('UTC')))->getTimestamp();
	}

	private function activity(string $actor, string $type, int $timestamp, string $file = '', string $subject = 'changed_self', array $params = [], string $app = 'files'): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('activity')->values([
			'timestamp' => $qb->createNamedParameter($timestamp),
			'priority' => $qb->createNamedParameter(30),
			'type' => $qb->createNamedParameter($type),
			'user' => $qb->createNamedParameter($actor),
			'affecteduser' => $qb->createNamedParameter($this->user->getUID()),
			'app' => $qb->createNamedParameter($app),
			'subject' => $qb->createNamedParameter($subject),
			'subjectparams' => $qb->createNamedParameter(json_encode($params)),
			'message' => $qb->createNamedParameter(''),
			'messageparams' => $qb->createNamedParameter('[]'),
			'file' => $qb->createNamedParameter($file),
			'link' => $qb->createNamedParameter(''),
			'object_type' => $qb->createNamedParameter('files'),
			'object_id' => $qb->createNamedParameter(1),
		])->executeStatement();
	}

	private function share(string $from, string $to, int $type, int $time): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('share')->values([
			'share_type' => $qb->createNamedParameter($type),
			'share_with' => $qb->createNamedParameter($to),
			'uid_owner' => $qb->createNamedParameter($from),
			'uid_initiator' => $qb->createNamedParameter($from),
			'item_type' => $qb->createNamedParameter('file'),
			'item_source' => $qb->createNamedParameter('1'),
			'file_source' => $qb->createNamedParameter(1),
			'file_target' => $qb->createNamedParameter('/a.txt'),
			'permissions' => $qb->createNamedParameter(1),
			'stime' => $qb->createNamedParameter($time),
		])->executeStatement();
	}

	public function testCachesUntilRefreshAndExpiresTheRunningYear(): void {
		$uid = $this->user->getUID();
		$service = Server::get(StatsService::class);
		$config = Server::get(IUserConfig::class);

		$first = $service->get($uid, $this->year);
		$config->setValueString($uid, 'wrapped', 'stats_' . $this->year, json_encode(['generatedAt' => time() - 60, 'cached' => true, 'format' => StatsService::FORMAT]), true);
		$this->assertTrue($service->get($uid, $this->year)['cached'] ?? false, 'served from cache');

		$this->assertArrayNotHasKey('cached', $service->get($uid, $this->year, true), 'refresh recomputes');

		$config->setValueString($uid, 'wrapped', 'stats_' . $this->year, json_encode(['generatedAt' => time() - 60, 'cached' => true]), true);
		$this->assertArrayNotHasKey('cached', $service->get($uid, $this->year), 'stats cached in an older format recompute');

		$config->setValueString($uid, 'wrapped', 'stats_' . $this->year, json_encode(['generatedAt' => time() - 2 * 86400, 'cached' => true, 'format' => StatsService::FORMAT]), true);
		$this->assertArrayNotHasKey('cached', $service->get($uid, $this->year), 'a day-old running year recomputes');

		$config->setValueString($uid, 'wrapped', 'stats_' . ($this->year - 1), json_encode(['generatedAt' => $this->at('01-05 00:00'), 'cached' => true, 'format' => StatsService::FORMAT]), true);
		$this->assertTrue($service->get($uid, $this->year - 1)['cached'] ?? false, 'past years computed after they ended stay cached');

		$config->setValueString($uid, 'wrapped', 'stats_' . ($this->year - 1), json_encode(['generatedAt' => $this->lastYear(), 'cached' => true, 'format' => StatsService::FORMAT]), true);
		$this->assertArrayNotHasKey('cached', $service->get($uid, $this->year - 1), 'a past year cached while it was running recomputes');
		$this->assertSame($this->year, $first['year']);
	}

	public function testCountsOnlyThisUsersYear(): void {
		$uid = $this->user->getUID();
		$friend = $this->friend->getUID();
		$apps = Server::get(IAppManager::class);

		$this->share($uid, $friend, 0, $this->at('02-01 10:00'));
		$this->share($uid, $friend, 0, $this->at('02-02 10:00'));
		$this->share($uid, '', 3, $this->at('02-03 10:00'));
		$this->share($friend, $uid, 0, $this->at('02-04 10:00'));
		$this->share($uid, $friend, 0, $this->lastYear());

		$comments = Server::get(ICommentsManager::class);
		foreach ([$this->at('04-01 15:00'), $this->at('04-02 15:00'), $this->lastYear()] as $time) {
			$comment = $comments->create('users', $uid, 'chat', '424242');
			$comment->setMessage('hi');
			$comment->setVerb('comment');
			$comment->setCreationDateTime((new \DateTime('@' . $time)));
			$comments->save($comment);
		}

		$calDav = Server::get(CalDavBackend::class);
		$calendarId = $calDav->createCalendar('principals/users/' . $uid, 'wrapped', []);
		foreach (['0101T100000Z' => 'a', '0615T100000Z' => 'b', '0616T100000Z' => 'c'] as $start => $id) {
			$calDav->createCalendarObject($calendarId, "$id.ics", "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:$id\r\nDTSTAMP:20200101T000000Z\r\nDTSTART:{$this->year}$start\r\nDTEND:{$this->year}$start\r\nSUMMARY:x\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		}

		$trashed = $calDav->createCalendar('principals/users/' . $uid, 'trashed', []);
		$calDav->createCalendarObject($trashed, 't.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:t\r\nDTSTAMP:20200101T000000Z\r\nDTSTART:{$this->year}0301T100000Z\r\nDTEND:{$this->year}0301T100000Z\r\nSUMMARY:x\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$calDav->deleteCalendar($trashed);
		$friendsCalendar = $calDav->createCalendar('principals/users/' . $friend, 'wrapped', []);
		$calDav->createCalendarObject($friendsCalendar, 'f.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:f\r\nDTSTAMP:20200101T000000Z\r\nDTSTART:{$this->year}0301T100000Z\r\nDTEND:{$this->year}0301T100000Z\r\nSUMMARY:x\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		Server::get(IRootFolder::class)->getUserFolder($friend)->newFile('friends.jpg', 'x');

		$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
		$folder->newFile('notes.md', 'hello');
		$folder->newFile('photo.jpg', 'not really a jpeg');
		$old = $folder->newFile('old.pdf', 'x');
		$old->touch($this->lastYear());

		if ($apps->isEnabledForUser('activity')) {
			// The activity app logged the setup above too, start from a clean slate
			$this->deleteActivity();
			$this->activity($uid, 'file_created', $this->at('01-10 09:00'), '/a.md');
			$this->activity($uid, 'file_changed', $this->at('01-10 09:30'), '/a.md');
			$this->activity($uid, 'file_changed', $this->at('03-02 22:00'), '/a.md');
			$this->activity($uid, 'file_changed', $this->at('03-03 22:00'), '/b.md');
			$this->activity($friend, 'file_changed', $this->at('03-03 22:00'), '/a.md');
			$this->activity($uid, 'file_changed', $this->lastYear(), '/a.md');
			$this->activity($uid, 'calendar_todo', $this->at('01-10 10:00'), '', 'object_update_todo_completed_self', ['object' => ['id' => 'task-1']], 'dav');
			$this->activity($uid, 'calendar_todo', $this->at('01-10 10:01'), '', 'object_update_todo_completed_self', ['object' => ['id' => 'task-1']], 'dav');
			$this->activity($uid, 'calendar_todo', $this->at('01-10 10:05'), '', 'object_add_todo_self', [], 'dav');
			$this->activity($uid, 'deck', $this->at('01-10 11:00'), '', 'card_create', ['board' => ['id' => 1, 'title' => 'Launch']], 'deck');
			$this->activity($uid, 'deck', $this->at('03-02 11:00'), '', 'card_create', ['board' => ['id' => 1, 'title' => 'Launch']], 'deck');
			$this->activity($uid, 'deck', $this->at('03-02 12:00'), '', 'card_update_done', ['board' => ['id' => 1, 'title' => 'Launch'], 'card' => ['id' => 5], 'after' => '2026-03-02'], 'deck');
			$this->activity($uid, 'deck', $this->at('03-02 12:30'), '', 'card_update_done', ['board' => ['id' => 1, 'title' => 'Launch'], 'card' => ['id' => 6], 'after' => null], 'deck');
			$this->activity($uid, 'deck', $this->at('03-03 12:00'), '', 'card_create', ['board' => ['id' => 2, 'title' => 'Home']], 'deck');
			foreach ([$this->at('05-05 10:00'), $this->at('05-06 10:00'), $this->lastYear()] as $i => $time) {
				$this->activity('', 'spreed', $time, '', 'call', ['room' => 7, 'users' => [$uid, $friend], 'duration' => 600 - $i * 120], 'spreed');
			}
			// missed one-to-one call: only the caller was in it
			$this->activity('', 'spreed', $this->at('05-07 10:00'), '', 'call', ['room' => 7, 'users' => [$uid], 'duration' => 30], 'spreed');
		}

		$photo = $folder->get('photo.jpg');
		foreach (['photos-place' => 'Lisbon', 'photos-place-country' => 'PT'] as $key => $value) {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->insert('files_metadata_index')->values([
				'file_id' => $qb->createNamedParameter($photo->getId()),
				'meta_key' => $qb->createNamedParameter($key),
				'meta_value_string' => $qb->createNamedParameter($value),
			])->executeStatement();
		}

		$stats = Server::get(StatsService::class)->compute($uid, $this->year);

		if ($apps->isEnabledForUser('activity')) {
			$this->assertSame(12, $stats['activity']['total']);
			$this->assertSame(3, $stats['activity']['activeDays']);
			$this->assertSame(1, $stats['activity']['tasksCompleted']);
			$this->assertSame(['cardsCreated' => 3, 'cardsDone' => 1, 'topBoard' => 'Launch'], $stats['activity']['deck']);
			$this->assertSame(['count' => 2, 'minutes' => 18, 'longestMinutes' => 10, 'people' => [$friend => 2]], $stats['calls']);
			$this->assertSame(['uid' => $friend, 'displayName' => $friend, 'shares' => 3, 'calls' => 2, 'messages' => 0], $stats['people'][0]);
			$this->assertSame(1, $stats['activity']['created']);
			$this->assertSame(3, $stats['activity']['edited']);
			$this->assertSame(['name' => 'a.md', 'edits' => 2], $stats['activity']['mostEdited']);
		}

		$this->assertSame(3, $stats['sharing']['created']);
		$this->assertSame(1, $stats['sharing']['links']);
		$this->assertSame(1, $stats['sharing']['received']);
		$this->assertSame([['uid' => $friend, 'displayName' => $friend, 'shares' => 2]], $stats['sharing']['topRecipients']);

		if ($apps->isEnabledForUser('spreed')) {
			$this->assertSame(2, $stats['talk']['total']);
			$this->assertSame(1, $stats['talk']['conversations']);
		} else {
			$this->assertNull($stats['talk']);
		}

		$this->assertSame(3, $stats['calendar']['total']);
		$this->assertSame(5, $stats['calendar']['busiestMonth']);

		$this->assertSame(2, $stats['files']['touched']);
		$this->assertSame(1, $stats['files']['categories']['documents']['files']);
		$this->assertSame(1, $stats['files']['categories']['images']['files']);

		$this->assertSame(1, $stats['photos']['total']);
		$this->assertSame([$photo->getId()], $stats['photos']['samples']);
		$this->assertSame(['PT' => 1], $stats['photos']['countries']);
		$this->assertSame(['Lisbon' => 1], $stats['photos']['topPlaces']);
		$this->assertSame(1, $stats['photos']['placeCount']);
	}
}
