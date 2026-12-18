<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Wrapped

Personal year in review for Nextcloud 32+: PHP backend computes one user's stats, Vue 3 frontend shows them as story slides.

## Layout
- `lib/Service/StatsService.php`: one method per source (activity, files, sharing, Talk, calendar, photos), result cached per user and year in lazy user config (`wrapped` / `stats_<year>`)
- `lib/Service/AppStats.php`: Notes, Mail, Collectives, Cookbook, Bookmarks and named Recognize faces, each null or empty without data; StatsService only calls them when the app is enabled
- `lib/Service/IntegrationStats.php`: GitHub (one GraphQL call) and Zammad (ticket search counts) through the integration apps' own API services, resolved by class name; every call is guarded, failures mean no slide. `tests/stubs/integration_apps.php` stands in for those services in unit tests
- `lib/Service/Timeline.php`: buckets timestamps by day/month/weekday/hour in the user's timezone
- `lib/Controller/StatsController.php`: `GET /api/stats/{year}`, `POST /api/stats/{year}/refresh` (rate limited)
- `src/slides.ts`: which slides to show, persona, byte formatting. `src/components/WrappedStory.vue`: the slides
- `src/card.ts`: the shareable summary card, drawn on a canvas in the browser
- `lib/BackgroundJob/NotifyReady.php` + `lib/Notification/Notifier.php`: the yearly "your year is wrapped" notification (from 15 Dec, once per year, app config `notified_year`, off with `notify=no`)
- `lib/Dashboard/WrappedWidget.php`: Dashboard widget, reads cached stats only (`StatsService::cached`), never computes

## Rules
- Every query filters by the user on an indexed column and is bounded to the year. Stream rows, never load a user's table into memory
- Tables of other apps (`activity`, `comments`, `talk_rooms`, `calendarobjects`, `files_metadata_index`, `mail_*`, `collectives*`, `circles_circle`, `bookmarks`, `recognize_face_*`) are read directly: check their schema when bumping the supported range
- Slides use `@nextcloud/vue` components and plain SVG/CSS, no chart library. Respect `prefers-reduced-motion`

## Commands
- `composer install`, `npm ci`
- `npm run build`, `npm test` (Vitest), `npm run typecheck`
- `composer test:unit` (no server needed), `composer psalm`, `composer cs:check` (PHP 8.6 needs `PHP_CS_FIXER_IGNORE_ENV=1`)
- Playwright runs one worker: specs share the admin account, and SQLite instances lock on parallel logins
- `composer test:integration` and `npx playwright test` need a running Nextcloud with the app installed (`tests/bootstrap.php` expects the app 3 levels below the server root, e.g. `apps-extra/wrapped`). Playwright: `PLAYWRIGHT_BASE_URL=http://localhost:8089`
- CI runs only cs, psalm, unit, typecheck, Vitest and build: run the integration and Playwright suites by hand before merging
- Don't claim a suite passes you could not run
- New or changed strings: `make l10n-extract` (updates the `.pot` and merges it into each `translationfiles/<lang>/wrapped.po`), translate the empty `msgstr`s, then `make l10n-convert`. Keep placeholders (`{name}`, `%n`, `%d`) as they are: `TranslationsTest` checks them
- Releases: see [RELEASING.md](RELEASING.md)

## Generated, don't edit
- `js/`, `css/` (Vite output), `l10n/` (`make l10n-convert` from `translationfiles/`)

## Known limits
- File types use `mtime`, so "touched this year", not "created"
- Calendar counts every occurrence of a repeating series inside the year (Sabre expand), skipping cancelled ones and occurrences that started the year before
- `collectives_pages` has no index on `last_user_id`: the Collectives query scans that table once per computation
- Integration tests wipe admin's files in a shared test instance; `AppStatsTest` creates Recognize's tables itself when the app is missing
- Activity history expires after `activity_expire_days` (default 365), so past years are partial
