<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Integration\Service;

use OC\DB\Connection;
use OCA\Wrapped\Service\AppStats;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * Seeds each app's own tables or folders for one user and a stranger, and checks only
 * the user's rows of the year count. Apps that are not installed are skipped.
 */
#[Group('DB')]
class AppStatsTest extends TestCase {
	private IUser $user;
	private string $uid;
	private int $year;
	private IDBConnection $db;
	private AppStats $apps;
	/** @var list<array{string, string, int|string}> table, column, value to clean up */
	private array $cleanup = [];
	/** @var list<string> */
	private array $createdTables = [];
	private ?string $restoreRecognizeVersion = null;
	private bool $addedLinkColumn = false;

	protected function setUp(): void {
		parent::setUp();
		$this->user = Server::get(IUserManager::class)->createUser('apps-' . uniqid(), 'wrapped-test-password-1');
		$this->uid = $this->user->getUID();
		$this->year = (int)date('Y');
		$this->db = Server::get(IDBConnection::class);
		$this->apps = Server::get(AppStats::class);
	}

	protected function tearDown(): void {
		foreach (array_reverse($this->cleanup) as [$table, $column, $value]) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($value)))->executeStatement();
		}
		if ($this->restoreRecognizeVersion !== null) {
			$appConfig = Server::get(IAppConfig::class);
			$this->restoreRecognizeVersion === ''
				? $appConfig->deleteKey('recognize', 'installed_version')
				: $appConfig->setValueString('recognize', 'installed_version', $this->restoreRecognizeVersion);
		}
		if ($this->addedLinkColumn) {
			$connection = Server::get(Connection::class);
			$schema = $connection->createSchema();
			$schema->getTable($connection->getPrefix() . 'recognize_face_clusters')->dropColumn('contact_link_source');
			$connection->migrateToSchema($schema);
		}
		if ($this->createdTables !== []) {
			$connection = Server::get(Connection::class);
			$schema = $connection->createSchema();
			foreach ($this->createdTables as $table) {
				$schema->dropTable($connection->getPrefix() . $table);
			}
			$connection->migrateToSchema($schema);
		}
		$this->user->delete();
		parent::tearDown();
	}

	private function at(string $date, int $year = 0): int {
		return (new \DateTimeImmutable(($year ?: $this->year) . "-$date", new \DateTimeZone('UTC')))->getTimestamp();
	}

	private function start(): int {
		return $this->at('01-01');
	}

	private function end(): int {
		return $this->at('01-01', $this->year + 1);
	}

	/** @param array<string, int|string|float|bool|null> $values */
	private function insert(string $table, array $values, ?string $cleanupColumn = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table)->values(array_map(fn ($value) => $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : (is_bool($value) ? IQueryBuilder::PARAM_BOOL : IQueryBuilder::PARAM_STR)), $values))->executeStatement();
		$id = $qb->getLastInsertId();
		if ($cleanupColumn !== null) {
			$this->cleanup[] = [$table, $cleanupColumn, $cleanupColumn === 'id' ? $id : $values[$cleanupColumn]];
		}
		return $id;
	}

	private function file(Folder $folder, string $path, int $mtime): int {
		$dir = dirname($path);
		$parent = $dir === '.' ? $folder : ($folder->nodeExists($dir) ? $folder->get($dir) : $folder->newFolder($dir));
		$this->assertInstanceOf(Folder::class, $parent);
		$file = $parent->newFile(basename($path), 'x');
		$file->touch($mtime);
		return $file->getId();
	}

	private function needsTable(string $table): void {
		if (!$this->db->tableExists($table)) {
			$this->markTestSkipped("$table needs its app installed");
		}
	}

	public function testNotesAndRecipesCountTheirFoldersOnly(): void {
		$folder = Server::get(IRootFolder::class)->getUserFolder($this->uid);
		$this->file($folder, 'Notes/Groceries.md', $this->at('03-01'));
		$this->file($folder, 'Notes/Work/Plan.md', $this->at('11-01'));
		$this->file($folder, 'Notes/Old.md', $this->at('06-01', $this->year - 1));
		$this->file($folder, 'Notes/.attachments.42/pasted.png', $this->at('03-01'));
		$this->file($folder, 'Documents/Elsewhere.md', $this->at('03-01'));
		$this->file($folder, 'Recipes/Soup/recipe.json', $this->at('02-01'));
		$this->file($folder, 'Recipes/Soup/full.jpg', $this->at('02-01'));
		$this->file($folder, 'Recipes/Stew/recipe.json', $this->at('02-01', $this->year - 1));

		$this->assertSame(['edited' => 2, 'total' => 3], $this->apps->notes($this->uid, $this->start(), $this->end()));
		$this->assertSame(['saved' => 1, 'total' => 2], $this->apps->cookbook($this->uid, $this->start(), $this->end()));

		// As Notes' SettingsService stores it
		$this->file($folder, 'Notizen/Einkauf.md', $this->at('03-01'));
		Server::get(IConfig::class)->setUserValue($this->uid, 'notes', 'settings', json_encode(['notesPath' => 'Notizen', 'fileSuffix' => '.md']));
		$this->assertSame(['edited' => 1, 'total' => 1], $this->apps->notes($this->uid, $this->start(), $this->end()), 'follows the folder set in Notes');
	}

	public function testMailCountsSentMailsAndTopRecipients(): void {
		$this->needsTable('mail_accounts');
		$account = $this->insert('mail_accounts', ['user_id' => $this->uid], 'user_id');
		$mailbox = fn (string $name): int => $this->insert('mail_mailboxes', ['name' => $name, 'account_id' => $account, 'messages' => 0, 'unseen' => 0, 'name_hash' => md5($name)], 'account_id');
		$sent = $mailbox('Sent');
		$inbox = $mailbox('INBOX');
		$qb = $this->db->getQueryBuilder();
		$qb->update('mail_accounts')->set('sent_mailbox_id', $qb->createNamedParameter($sent))->where($qb->expr()->eq('id', $qb->createNamedParameter($account)))->executeStatement();

		$uid = 0;
		$message = function (int $mailbox, int $sentAt, array $to) use (&$uid): void {
			$id = $this->insert('mail_messages', ['uid' => ++$uid, 'mailbox_id' => $mailbox, 'sent_at' => $sentAt, 'flag_deleted' => false], 'mailbox_id');
			foreach ($to as $email => $label) {
				$this->insert('mail_recipients', ['message_id' => $id, 'type' => 1, 'email' => $email, 'label' => $label], 'message_id');
			}
			$this->insert('mail_recipients', ['message_id' => $id, 'type' => 0, 'email' => 'me@example.com', 'label' => 'Me'], 'message_id');
		};
		$message($sent, $this->at('02-01'), ['alex@example.com' => 'Alex', 'sam@example.com' => '']);
		$message($sent, $this->at('05-01'), ['alex@example.com' => 'Alex']);
		$message($sent, $this->at('06-01'), ['kim@example.com' => 'Kim']);
		$message($sent, $this->at('06-01', $this->year - 1), ['old@example.com' => 'Old']);
		$message($inbox, $this->at('06-01'), ['me@example.com' => 'Me']);

		$this->assertSame([
			'sent' => 3,
			'topRecipients' => [['name' => 'Alex', 'mails' => 2], ['name' => 'Kim', 'mails' => 1], ['name' => 'sam@example.com', 'mails' => 1]],
		], $this->apps->mail($this->uid, $this->start(), $this->end()));
	}

	public function testCollectivesCountPagesYouLastChanged(): void {
		$this->needsTable('collectives_pages');
		$circle = 'wrapped' . uniqid();
		$this->insert('circles_circle', ['unique_id' => $circle, 'name' => 'Team handbook', 'display_name' => 'Team handbook'], 'unique_id');
		$collective = $this->insert('collectives', ['circle_unique_id' => $circle], 'id');
		$other = $this->insert('collectives', ['circle_unique_id' => $circle . 'x'], 'id');

		$root = Server::get(IRootFolder::class);
		$appdata = 'appdata_' . Server::get(IConfig::class)->getSystemValueString('instanceid');
		$collectivesFolder = $root->nodeExists("$appdata/collectives") ? $root->get("$appdata/collectives") : $root->newFolder("$appdata/collectives");
		$this->assertInstanceOf(Folder::class, $collectivesFolder);
		$page = function (int $collective, string $name, int $mtime, string $lastUser, ?int $trashed = null) use ($collectivesFolder): void {
			$fileId = $this->file($collectivesFolder, "$collective/$name", $mtime);
			$this->insert('collectives_pages', ['file_id' => $fileId, 'last_user_id' => $lastUser, 'trash_timestamp' => $trashed], 'file_id');
		};
		try {
			$page($collective, 'Readme.md', $this->at('03-01'), $this->uid);
			$page($collective, 'Onboarding.md', $this->at('04-01'), $this->uid);
			$page($collective, 'Trashed.md', $this->at('04-01'), $this->uid, $this->at('05-01'));
			$page($collective, 'Theirs.md', $this->at('04-01'), 'someone-else');
			$page($other, 'Readme.md', $this->at('07-01'), $this->uid);
			$page($other, 'Old.md', $this->at('07-01', $this->year - 1), $this->uid);

			$this->assertSame(
				['pages' => 3, 'collectives' => 2, 'topCollective' => 'Team handbook'],
				$this->apps->collectives($this->uid, $this->start(), $this->end()),
			);
		} finally {
			foreach ([$collective, $other] as $id) {
				if ($collectivesFolder->nodeExists((string)$id)) {
					$collectivesFolder->get((string)$id)->delete();
				}
			}
		}
	}

	public function testBookmarksCountAddedAndTopDomain(): void {
		$this->needsTable('bookmarks');
		$bookmark = fn (string $url, int $added, string $user = '') => $this->insert('bookmarks', ['url' => $url, 'title' => $url, 'user_id' => $user ?: $this->uid, 'added' => $added, 'lastmodified' => $added], 'user_id');
		$bookmark('https://www.github.com/a', $this->at('01-05'));
		$bookmark('https://github.com/b', $this->at('08-05'));
		$bookmark('https://nextcloud.com', $this->at('08-05'));
		$bookmark('https://old.example', $this->at('08-05', $this->year - 1));

		$this->assertSame(['added' => 3, 'topDomain' => 'github.com'], $this->apps->bookmarks($this->uid, $this->start(), $this->end()));
	}

	public function testFacesOnlyNamedPeopleOfTheYear(): void {
		$connection = Server::get(Connection::class);
		if (!$this->db->tableExists('recognize_face_clusters')) {
			// Recognize's schema (lib/Migration/Version002002000Date20220614094721.php), so its model download is not needed
			$schema = $connection->createSchema();
			$clusters = $schema->createTable($connection->getPrefix() . 'recognize_face_clusters');
			$clusters->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$clusters->addColumn('title', 'string', ['notnull' => false, 'default' => '', 'length' => 4000]);
			$clusters->addColumn('user_id', 'string', ['notnull' => false, 'length' => 64]);
			// Recognize 14 (lib/Migration/Version014000000Date20261020094821.php)
			$clusters->addColumn('contact_link_source', 'string', ['notnull' => false, 'length' => 16]);
			$clusters->setPrimaryKey(['id']);
			$detections = $schema->createTable($connection->getPrefix() . 'recognize_face_detections');
			$detections->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$detections->addColumn('user_id', 'string', ['notnull' => false, 'length' => 64]);
			$detections->addColumn('file_id', 'bigint', ['notnull' => true]);
			foreach (['x', 'y', 'height', 'width'] as $column) {
				$detections->addColumn($column, 'float', ['notnull' => true]);
			}
			$detections->addColumn('face_vector', 'text', ['notnull' => true]);
			$detections->addColumn('cluster_id', 'bigint', ['notnull' => false]);
			$detections->setPrimaryKey(['id']);
			$connection->migrateToSchema($schema);
			$this->createdTables = ['recognize_face_clusters', 'recognize_face_detections'];
		}
		$schema = $connection->createSchema();
		$clusters = $schema->getTable($connection->getPrefix() . 'recognize_face_clusters');
		if (!$clusters->hasColumn('contact_link_source')) {
			// An older Recognize: add what 14 adds, so names it gives on its own are covered too
			$clusters->addColumn('contact_link_source', 'string', ['notnull' => false, 'length' => 16]);
			$connection->migrateToSchema($schema);
			$this->addedLinkColumn = true;
		}

		$appConfig = Server::get(IAppConfig::class);
		$recognizeVersion = $appConfig->getValueString('recognize', 'installed_version');
		if (version_compare($recognizeVersion, '14', '<')) {
			$appConfig->setValueString('recognize', 'installed_version', '14.0.0');
			$this->restoreRecognizeVersion = $recognizeVersion;
		}

		$folder = Server::get(IRootFolder::class)->getUserFolder($this->uid);
		$photo = fn (string $name, int $mtime): int => $this->file($folder, "Photos/$name", $mtime);
		$cluster = fn (string $title, string $user = '', ?string $linked = null): int => $this->insert('recognize_face_clusters', ['title' => $title, 'user_id' => $user ?: $this->uid] + ($linked !== null ? ['contact_link_source' => $linked] : []), 'id');
		$face = fn (int $cluster, int $file, float $width) => $this->insert('recognize_face_detections', ['user_id' => $this->uid, 'file_id' => $file, 'x' => 0.1, 'y' => 0.2, 'width' => $width, 'height' => $width, 'face_vector' => '[]', 'cluster_id' => $cluster], 'id');

		$alex = $cluster('Alex');
		$kim = $cluster('Kim');
		$unnamed = $cluster('');
		$alexAgain = $cluster('Alex');
		$named = $cluster('Robin', '', 'auto');
		$a = $photo('a.jpg', $this->at('02-01'));
		$b = $photo('b.jpg', $this->at('03-01'));
		$old = $photo('old.jpg', $this->at('03-01', $this->year - 1));
		// Uploaded this year, taken last year: it belongs to last year, as on the photos slide
		$scanned = $photo('scanned.jpg', $this->at('04-01'));
		$this->insert('files_metadata_index', ['file_id' => $scanned, 'meta_key' => 'photos-original_date_time', 'meta_value_int' => $this->at('08-01', $this->year - 1)], 'file_id');
		$face($alex, $a, 0.1);
		$face($alex, $b, 0.3);
		$face($alex, $old, 0.5);
		$face($alex, $scanned, 0.6);
		$face($kim, $a, 0.2);
		$face($unnamed, $a, 0.2);
		$face($unnamed, $b, 0.2);
		$c = $photo('c.jpg', $this->at('05-01'));
		$face($alexAgain, $c, 0.1);
		$face($named, $c, 0.2);

		$this->assertSame([
			['name' => 'Alex', 'photos' => 3, 'fileId' => $b, 'x' => 0.1, 'y' => 0.2, 'width' => 0.3, 'height' => 0.3],
			['name' => 'Kim', 'photos' => 1, 'fileId' => $a, 'x' => 0.1, 'y' => 0.2, 'width' => 0.2, 'height' => 0.2],
		], $this->apps->faces($this->uid, $this->start(), $this->end()), 'Alex once across both clusters, not the contact Recognize named itself');

		// Before 14, Recognize has no contact_link_source column to read, and names it gives are not told apart
		$appConfig->setValueString('recognize', 'installed_version', '13.2.1');
		$this->restoreRecognizeVersion ??= $recognizeVersion;
		$this->assertSame(['Alex', 'Kim', 'Robin'], array_column($this->apps->faces($this->uid, $this->start(), $this->end()), 'name'));
	}
}
