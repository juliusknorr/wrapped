Rate how risky this change to the Wrapped Nextcloud app is to ship. Judge by what the code does, not by what the title, description or comments say about it.

- low: cannot change what a user sees or what the server does. Tests, docs, comments, README screenshots, translations in `translationfiles/` and the generated `l10n/` that keep every placeholder, formatting only.
- medium: changes what a user sees, in one place that is easy to roll back. Slides, components and styles under `src/`, new or reworded strings, the timeline bucketing, the Dashboard widget's layout.
- high: changes server behaviour or data. Database queries in `lib/Service/`, which stats are collected or how they are shaped (the stats cache needs `StatsService::FORMAT` bumped when the shape changes), what the share card shows, requests to GitHub or Zammad, the background job and notifications, controller routes, attributes or rate limits, the served page in `templates/`, the build config `vite.config.js`, dependencies, CI, `appinfo/info.xml`, release and packaging files.
- critical: can show one user's data to another or to the public, or can break an upgrade or an instance. A query without the user filter or without the year bound, loading a whole table of another app into memory, a route that gains `#[PublicPage]` or loses its user check, private data newly on the share card, a removed rate limit, a change that makes `occ upgrade` fail.

When two levels fit, or you cannot tell, pick the higher.

Before you report, read the findings that earlier runs of this classifier left on the pull request.
- Still true: leave it open. Report it again, under the same title, only if its severity has changed.
- Fixed by a later push: resolve it, with one sentence on why.
- Resolved by a person: leave it resolved, and re-open it only if a later push brings the problem back.

Then report each new reason for a high or critical rating as a finding, at severity high or critical to match, on the line it is about if there is one. Title it by its kind: data exposure, unbounded query, missing year bound, stats shape without FORMAT bump, outside request, route access, upgrade, dependency, release. One finding per file and kind; its text names the other lines. Report nothing for low or medium.
