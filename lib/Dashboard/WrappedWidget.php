<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Dashboard;

use OCA\Wrapped\AppInfo\Application;
use OCA\Wrapped\Service\StatsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * A few numbers of the running year, rendered by the Dashboard itself. Only reads cached
 * stats: opening the Dashboard must never trigger the expensive computation.
 */
class WrappedWidget implements IAPIWidgetV2, IIconWidget, IButtonWidget {
	public function __construct(
		private IL10N $l,
		private IURLGenerator $urlGenerator,
		private StatsService $stats,
		private ITimeFactory $time,
	) {
	}

	public function getId(): string {
		return Application::APP_ID;
	}

	public function getTitle(): string {
		return $this->l->t('Your year, wrapped');
	}

	public function getOrder(): int {
		return 50;
	}

	public function getIconClass(): string {
		return '';
	}

	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app.svg'));
	}

	public function getUrl(): ?string {
		return $this->urlGenerator->linkToRouteAbsolute('wrapped.page.index');
	}

	public function load(): void {
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$year = (int)$this->time->getDateTime()->format('Y');
		$stats = $this->stats->cached($userId, $year, true);
		$link = (string)$this->getUrl();
		if ($stats === null) {
			return new WidgetItems([], $this->l->t('Open Wrapped to see your %d', [$year]));
		}
		$rows = [
			[$stats['activity']['activeDays'] ?? 0, $this->l->n('%n active day', '%n active days', $stats['activity']['activeDays'] ?? 0)],
			[$stats['activity']['edited'] ?? 0, $this->l->n('%n edit saved', '%n edits saved', $stats['activity']['edited'] ?? 0)],
			[$stats['sharing']['created'], $this->l->n('%n share', '%n shares', $stats['sharing']['created'])],
			[$stats['calendar']['total'], $this->l->n('%n event', '%n events', $stats['calendar']['total'])],
			[$stats['photos']['total'], $this->l->n('%n photo', '%n photos', $stats['photos']['total'])],
		];
		$items = [];
		foreach ($rows as [$value, $title]) {
			if ($value > 0) {
				$items[] = new WidgetItem($title, (string)$year, $link, $this->getIconUrl(), (string)$year);
			}
		}
		return new WidgetItems(array_slice($items, 0, $limit), $this->l->t('Open Wrapped to see your %d', [$year]));
	}

	public function getWidgetButtons(string $userId): array {
		return [new WidgetButton(WidgetButton::TYPE_MORE, (string)$this->getUrl(), $this->l->t('Open your story'))];
	}
}
