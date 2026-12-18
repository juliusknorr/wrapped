<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Service;

use OCP\Config\IUserConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * GitHub and Zammad, asked live through their integration apps with the user's own connection.
 * The only outside requests Wrapped makes. Any failure means no slide, never a broken story.
 */
class IntegrationStats {
	private const GITHUB_SERVICE = 'OCA\Github\Service\GithubAPIService';
	private const ZAMMAD_SERVICE = 'OCA\Zammad\Service\ZammadAPIService';
	private const GITHUB_TIMEOUT = 10;
	/** Zammad requests take no timeout of their own: stop asking once a slow server used this many seconds */
	protected const ZAMMAD_BUDGET = 10;

	private const GITHUB_QUERY = <<<'GRAPHQL'
		query($from: DateTime!, $to: DateTime!) {
			viewer {
				contributionsCollection(from: $from, to: $to) {
					totalCommitContributions
					totalPullRequestContributions
					totalPullRequestReviewContributions
					totalIssueContributions
					contributionCalendar {
						totalContributions
						weeks { contributionDays { date contributionCount } }
					}
					commitContributionsByRepository(maxRepositories: 25) {
						repository { nameWithOwner isPrivate }
						contributions { totalCount }
					}
				}
			}
		}
		GRAPHQL;

	public function __construct(
		private ContainerInterface $container,
		private IUserConfig $userConfig,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{contributions: int, commits: int, pullRequests: int, reviews: int, issues: int, topRepos: list<array{name: string, commits: int}>, days: array<string, int>}|null
	 */
	public function github(string $userId, int $year, \DateTimeZone $timezone): ?array {
		// In the user's time zone, so GitHub's calendar days are their days; GitHub refuses ranges over a year
		$from = new \DateTimeImmutable("$year-01-01 00:00:00", $timezone);
		$to = $from->modify('+1 year -1 second');
		return $this->guarded('GitHub', fn (): ?array => $this->askGithub($userId, $from, $to));
	}

	/** @return array{contributions: int, commits: int, pullRequests: int, reviews: int, issues: int, topRepos: list<array{name: string, commits: int}>, days: array<string, int>}|null */
	private function askGithub(string $userId, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array {
		$service = $this->service(self::GITHUB_SERVICE);
		if ($service === null || !$service->isUserConnected($userId)) {
			return null;
		}
		$response = $service->request($userId, 'graphql', [
			'query' => self::GITHUB_QUERY,
			'variables' => ['from' => $from->format(DATE_ATOM), 'to' => $to->format(DATE_ATOM)],
		], 'POST', false, self::GITHUB_TIMEOUT);
		$collection = $response['data']['viewer']['contributionsCollection'] ?? null;
		if (!is_array($collection)) {
			$this->logger->info('No GitHub contributions for Wrapped', ['error' => $response['error'] ?? $response['errors'] ?? null]);
			return null;
		}

		$days = [];
		foreach ($collection['contributionCalendar']['weeks'] ?? [] as $week) {
			foreach ($week['contributionDays'] ?? [] as $day) {
				if (($day['contributionCount'] ?? 0) > 0) {
					$days[(string)$day['date']] = (int)$day['contributionCount'];
				}
			}
		}
		$repos = [];
		foreach ($collection['commitContributionsByRepository'] ?? [] as $entry) {
			// Private repositories count in the totals, their names stay private
			if (($entry['repository']['isPrivate'] ?? true) === false) {
				$repos[] = ['name' => (string)$entry['repository']['nameWithOwner'], 'commits' => (int)($entry['contributions']['totalCount'] ?? 0)];
			}
		}
		usort($repos, fn (array $a, array $b): int => $b['commits'] <=> $a['commits']);

		$contributions = (int)($collection['contributionCalendar']['totalContributions'] ?? 0);
		if ($contributions === 0) {
			return null;
		}
		return [
			'contributions' => $contributions,
			'commits' => (int)($collection['totalCommitContributions'] ?? 0),
			'pullRequests' => (int)($collection['totalPullRequestContributions'] ?? 0),
			'reviews' => (int)($collection['totalPullRequestReviewContributions'] ?? 0),
			'issues' => (int)($collection['totalIssueContributions'] ?? 0),
			'topRepos' => array_slice($repos, 0, 3),
			'days' => $days,
		];
	}

	/**
	 * Needs Elasticsearch on the Zammad server: without it the field queries match nothing.
	 *
	 * @return array{closed: int, created: int}|null
	 */
	public function zammad(string $userId, int $year): ?array {
		return $this->guarded('Zammad', fn (): ?array => $this->askZammad($userId, $year));
	}

	/** @return array{closed: int, created: int}|null */
	private function askZammad(string $userId, int $year): ?array {
		$service = $this->service(self::ZAMMAD_SERVICE);
		// Only whether a token is there; the integration sends it
		if ($service === null || $this->userConfig->getValueString($userId, 'integration_zammad', 'token', '', true) === '') {
			return null;
		}
		$started = microtime(true);
		$me = $service->request($userId, 'users/me');
		if (!isset($me['id'])) {
			$this->logger->info('No Zammad user for Wrapped', ['error' => $me['error'] ?? null]);
			return null;
		}
		$range = "[$year-01-01 TO $year-12-31]";
		$count = function (string $query) use ($service, $userId, $started): int {
			if (microtime(true) - $started > static::ZAMMAD_BUDGET) {
				throw new \RuntimeException('Zammad took too long');
			}
			// only_total_count skips the tickets themselves; older servers ignore it and send total_count with full
			$result = $service->request($userId, 'tickets/search', ['query' => $query, 'limit' => 1, 'only_total_count' => 'true', 'full' => 'true']);
			return (int)($result['total_count'] ?? 0);
		};
		$stats = [
			'closed' => $count("owner_id:{$me['id']} AND close_at:$range"),
			'created' => $count("created_by_id:{$me['id']} AND created_at:$range"),
		];
		return $stats['closed'] + $stats['created'] > 0 ? $stats : null;
	}

	/**
	 * The integration apps catch most request errors, not all (a missing server URL throws), and a broken
	 * connection must never break the story
	 *
	 * @template T
	 * @param \Closure(): T $ask
	 * @return T|null
	 */
	private function guarded(string $name, \Closure $ask): mixed {
		try {
			return $ask();
		} catch (\Throwable $e) {
			$this->logger->info("$name stats for Wrapped failed", ['exception' => $e]);
			return null;
		}
	}

	/** The integration's own API service, or null when its app is not installed */
	private function service(string $class): ?object {
		if (!class_exists($class)) {
			return null;
		}
		try {
			return $this->container->get($class);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not load ' . $class, ['exception' => $e]);
			return null;
		}
	}
}
