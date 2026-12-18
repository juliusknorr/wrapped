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

	private function activity(string $actor, string $type, int $timestamp, string $file = '', string $subject = 'changed_self', array $params = [], string $app = 'files', int $objectId = 1): void {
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
			'object_id' => $qb->createNamedParameter($objectId),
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
		$config->setValueString($uid, 'wrapped', 'stats_' . $this->year, json_encode(['generatedAt' => time() - 2 * 86400, 'cached' => true, 'format' => StatsService::FORMAT]), true);
		$this->assertTrue($service->cached($uid, $this->year, true)['cached'] ?? false, 'the widget takes older stats');
		$this->assertNull($service->cached($uid, $this->year), 'but the story does not');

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

		$event = fn (string $id, string $lines): string => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:$id\r\nDTSTAMP:20200101T000000Z\r\n$lines\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$previous = $this->year - 1;
		$calDav->createCalendarObject($calendarId, 'standup.ics', $event('standup', "DTSTART:{$this->year}0601T090000Z\r\nDTEND:{$this->year}0601T091500Z\r\nRRULE:FREQ=WEEKLY;COUNT=4\r\nSUMMARY:Standup"));
		// started last year, two of its three meetings fall into this year
		$calDav->createCalendarObject($calendarId, 'retro.ics', $event('retro', "DTSTART:{$previous}1225T090000Z\r\nDTEND:{$previous}1225T100000Z\r\nRRULE:FREQ=WEEKLY;COUNT=3\r\nSUMMARY:Retro"));
		$calDav->createCalendarObject($calendarId, 'holiday.ics', $event('holiday', "DTSTART;VALUE=DATE:{$this->year}0801\r\nDTEND;VALUE=DATE:{$this->year}0806\r\nSUMMARY:Holiday"));
		$calDav->createCalendarObject($calendarId, 'kickoff.ics', $event('kickoff', "DTSTART:{$this->year}0901T090000Z\r\nDTEND:{$this->year}0901T100000Z\r\nSUMMARY:Kickoff\r\nATTENDEE:mailto:a@example.com\r\nATTENDEE:mailto:b@example.com\r\nATTENDEE:mailto:c@example.com"));
		$calDav->createCalendarObject($calendarId, 'cancelled.ics', $event('cancelled', "DTSTART:{$this->year}0901T120000Z\r\nDTEND:{$this->year}1001T120000Z\r\nSTATUS:CANCELLED\r\nSUMMARY:Cancelled"));

		$trashed = $calDav->createCalendar('principals/users/' . $uid, 'trashed', []);
		$calDav->createCalendarObject($trashed, 't.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:t\r\nDTSTAMP:20200101T000000Z\r\nDTSTART:{$this->year}0301T100000Z\r\nDTEND:{$this->year}0301T100000Z\r\nSUMMARY:x\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$calDav->deleteCalendar($trashed);
		$friendsCalendar = $calDav->createCalendar('principals/users/' . $friend, 'wrapped', []);
		$calDav->createCalendarObject($friendsCalendar, 'f.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:f\r\nDTSTAMP:20200101T000000Z\r\nDTSTART:{$this->year}0301T100000Z\r\nDTEND:{$this->year}0301T100000Z\r\nSUMMARY:x\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		Server::get(IRootFolder::class)->getUserFolder($friend)->newFile('friends.jpg', 'x');

		$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
		$folder->newFile('notes.md', 'hello');
		$folder->newFile('photo.jpg', 'not really a jpeg')->touch($this->at('07-15 12:00'));
		$folder->newFile('january.jpg', 'x')->touch($this->at('01-15 12:00'));
		$folder->newFile('july.jpg', 'x')->touch($this->at('07-20 12:00'));
		$folder->newFile('aaa-december.jpg', 'x')->touch($this->at('12-20 12:00'));
		$old = $folder->newFile('old.pdf', 'x');
		$old->touch($this->lastYear());

		if ($apps->isEnabledForUser('activity')) {
			// The activity app logged the setup above too, start from a clean slate
			$this->deleteActivity();
			$this->activity($uid, 'file_created', $this->at('01-10 09:00'), '/a.md');
			$this->activity($uid, 'file_changed', $this->at('01-10 09:30'), '/a.md', objectId: 11);
			$this->activity($uid, 'file_changed', $this->at('03-02 22:00'), '/a.md', objectId: 13);
			$this->activity($uid, 'file_changed', $this->at('03-03 22:00'), '/b.md', objectId: 12);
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
			$this->assertSame([['name' => 'a.md', 'edits' => 2, 'fileId' => 13], ['name' => 'b.md', 'edits' => 1, 'fileId' => 12]], $stats['activity']['topEdited']);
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

		// 3 single events, 4 standups, 2 retros this year, holiday, kickoff; cancelled skipped
		$this->assertSame(11, $stats['calendar']['total']);
		$this->assertSame(5, $stats['calendar']['busiestMonth']);
		$this->assertSame(3, $stats['calendar']['months'][0], 'one single event and two retros');
		$this->assertSame([['title' => 'Standup', 'count' => 4], ['title' => 'x', 'count' => 3], ['title' => 'Retro', 'count' => 2]], $stats['calendar']['topEvents']);
		$this->assertSame(['title' => 'Holiday', 'minutes' => 5 * 24 * 60], $stats['calendar']['longest']);
		$this->assertSame(['title' => 'Kickoff', 'attendees' => 3], $stats['calendar']['mostAttendees']);

		$this->assertSame(5, $stats['files']['touched']);
		$this->assertSame(1, $stats['files']['categories']['documents']['files']);
		$this->assertSame(4, $stats['files']['categories']['images']['files']);

		$this->assertSame(4, $stats['photos']['total']);
		// one photo per month, in month order
		$this->assertSame([0, 6, 11], array_column($stats['photos']['samples'], 'month'));
		$this->assertSame($folder->get('january.jpg')->getId(), $stats['photos']['samples'][0]['fileId']);
		$this->assertContains($stats['photos']['samples'][1]['fileId'], [$photo->getId(), $folder->get('july.jpg')->getId()]);
		$this->assertSame(['PT' => 1], $stats['photos']['countries']);
		$this->assertSame(['Lisbon' => 1], $stats['photos']['topPlaces']);
		$this->assertSame(1, $stats['photos']['placeCount']);
	}

	public function testCalendarEdgeCases(): void {
		$uid = $this->user->getUID();
		$calDav = Server::get(CalDavBackend::class);
		$calendarId = $calDav->createCalendar('principals/users/' . $uid, 'edge', []);
		$event = fn (string $id, string $lines): string => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:$id\r\nDTSTAMP:20200101T000000Z\r\n$lines\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$old = $this->year - 12;
		$previous = $this->year - 1;
		// more than Sabre's default 3500 repeats before this year even starts
		$calDav->createCalendarObject($calendarId, 'daily.ics', $event('daily', "DTSTART:{$old}0101T080000Z\r\nDTEND:{$old}0101T081500Z\r\nRRULE:FREQ=DAILY\r\nSUMMARY:Daily"));
		$calDav->createCalendarObject($calendarId, 'crossing.ics', $event('crossing', "DTSTART;VALUE=DATE:{$previous}1230\r\nDTEND;VALUE=DATE:{$this->year}0103\r\nSUMMARY:Crossing"));
		$calDav->createCalendarObject($calendarId, 'numeric.ics', $event('numeric', "DTSTART:{$this->year}0301T090000Z\r\nDURATION:PT20H\r\nSUMMARY:2026\r\nATTENDEE:mailto:a@example.com"));

		$calendar = Server::get(StatsService::class)->compute($uid, $this->year)['calendar'];

		$days = (int)(new \DateTimeImmutable("{$this->year}-12-31"))->format('z') + 1;
		$this->assertSame($days + 1, $calendar['total'], 'every daily repeat this year plus the numeric event, not the crossing one');
		$this->assertSame(['title' => 'Daily', 'count' => $days], $calendar['topEvents'][0]);
		$this->assertSame(['title' => '2026', 'count' => 1], $calendar['topEvents'][1]);
		$this->assertCount(2, $calendar['topEvents']);
		$this->assertSame(['title' => '2026', 'minutes' => 20 * 60], $calendar['longest']);
		$this->assertNull($calendar['mostAttendees'], 'one attendee is no crowd');
		$this->assertStringStartsWith((string)$this->year, $calendar['busiestDay']['date']);
	}

	public function testComparesWithLastYearOnlyWhereItsDataIsComplete(): void {
		$uid = $this->user->getUID();
		$service = Server::get(StatsService::class);
		$this->deleteActivity();
		$this->share($uid, $this->friend->getUID(), 0, $this->lastYear());
		$this->activity($uid, 'file_changed', $this->lastYear(), '/a.md');

		$stats = $service->get($uid, $this->year);
		$this->assertSame(range($this->year - 4, $this->year), $stats['years'], 'a user who never logged in gets the last 5 years');
		$this->assertSame($this->year - 1, $stats['previous']['year']);
		$this->assertSame(1, $stats['previous']['tiles']['shares']);
		$this->assertNull($stats['previous']['tiles']['edited'], 'activity starts mid last year, so it may have expired');
		$this->assertTrue($stats['activityComplete']);
		$this->assertFalse($service->get($uid, $this->year - 1)['activityComplete']);

		// activity reaching back before last year means last year's history is complete
		$this->activity($uid, 'file_changed', (new \DateTimeImmutable(($this->year - 2) . '-12-31 12:00', new \DateTimeZone('UTC')))->getTimestamp(), '/old.md');
		$this->assertSame(1, $service->get($uid, $this->year)['previous']['tiles']['edited']);

		$this->assertSame(range($this->year - 6, $this->year), $service->get($uid, $this->year - 6)['years'], 'an older year asked for directly stays in the list');
	}

	public function testNewUsersGetNoComparisonAndOnlyTheirYears(): void {
		$uid = $this->user->getUID();
		Server::get(IUserConfig::class)->setValueInt($uid, 'login', 'firstLogin', $this->lastYear());

		$stats = Server::get(StatsService::class)->get($uid, $this->year);
		$this->assertSame([$this->year - 1, $this->year], $stats['years']);
		$this->assertNull($stats['previous'], 'last year is only partly theirs');
	}

	public function testAsksGithubInTheUsersTimeZoneAndNotForTheComparison(): void {
		$class = 'OCA\Github\Service\GithubAPIService';
		if (!class_exists($class) || !Server::get(IAppManager::class)->isEnabledForUser('integration_github', $this->user)) {
			$this->markTestSkipped('needs the GitHub integration enabled');
		}
		$uid = $this->user->getUID();
		Server::get(IUserConfig::class)->setValueString($uid, 'core', 'timezone', 'Europe/Berlin');
		$asked = [];
		$standIn = new class($asked) {
			public function __construct(
				private array &$asked,
			) {
			}

			public function isUserConnected(string $userId): bool {
				return true;
			}

			public function request(?string $userId, string $endPoint, array $params = []): array {
				$this->asked[] = $params['variables']['from'];
				$day = substr($params['variables']['from'], 0, 10);
				return ['data' => ['viewer' => ['contributionsCollection' => [
					'contributionCalendar' => ['totalContributions' => 1, 'weeks' => [['contributionDays' => [['date' => $day, 'contributionCount' => 1]]]]],
				]]]];
			}
		};
		\OC::$server->getAppContainerForService($class)->registerService($class, fn () => $standIn);

		$service = Server::get(StatsService::class);
		$stats = $service->get($uid, $this->year);
		$this->assertSame(['contributions' => 1, 'commits' => 0, 'pullRequests' => 0, 'reviews' => 0, 'issues' => 0, 'topRepos' => [], 'days' => ["{$this->year}-01-01" => 1]], $stats['github']);
		$this->assertSame(["{$this->year}-01-01T00:00:00+01:00"], $asked, 'only this year, in the user\'s time zone: last year is loaded for its numbers only');

		$this->assertSame(1, $service->get($uid, $this->year - 1)['github']['contributions'], 'opening last year asks GitHub then');
		$this->assertSame(["{$this->year}-01-01T00:00:00+01:00", ($this->year - 1) . '-01-01T00:00:00+01:00'], $asked);
	}
}
