<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Wrapped

Your year in Nextcloud, told as a story. Wrapped turns what you did in your cloud this year into full-screen slides: the days you were active, the files you kept coming back to, the people you worked with, your meetings and the photos you took.

![Photos slide: one photo for every month of the year](screenshots/photos.jpg)

## What's in your story

Each slide only shows up when there is something to tell, so a quiet year still gets a story without empty pages.

| Slide | What it shows | Needs |
| --- | --- | --- |
| Active days | A heatmap of every day you were active, your busiest day and longest streak | Activity |
| Files | Files created and edits saved, your 3 most edited files | Activity |
| Rhythm | Your hour of the day: early bird, daytime hero, evening regular or night owl | Activity |
| File types | Documents, spreadsheets, images and more that you added or changed, storage used | |
| Done | Tasks completed and Deck cards finished, your busiest board | Activity, plus Tasks or Deck |
| Sharing | Shares created and received, the 3 people you shared with most | |
| People | The people who made your year, from shares, calls and chats | |
| Talk | Messages sent, your favourite conversation, your chattiest hour | Talk |
| Calls | Minutes in calls and your longest call | Activity, Talk |
| Calendar | Events, your most frequent ones (every repeat counts), the longest and the biggest | Calendar |
| Photos | Photos and videos, one for every month | Photos, for the date taken |
| Faces | The 3 people you named most often in this year's photos, with a round crop of their face | Recognize or Memories, faces you named |
| Places | Countries as flags and your favourite spots | Photos with places |
| Around your apps | Notes written or edited, mails sent and to whom, Collectives pages, recipes saved, bookmarks added | Notes, Mail, Collectives, Cookbook, Bookmarks |
| GitHub | Your contributions with commits, pull requests, reviews and issues, a heatmap and your top public repositories | GitHub integration, connected |
| Zammad | Tickets assigned to you that were closed, and tickets you opened | Zammad integration, connected, with Elasticsearch on the Zammad server |
| Fun facts | How much of the year you showed up, your calls in movies, your most productive weekday | Activity, Talk |
| Summary | The year in numbers, with the change against last year | |

| | |
| --- | --- |
| ![Intro slide: Your 2026, wrapped](screenshots/intro.jpg) | ![Calendar slide: 64 events, top events by how often they happen, longest and biggest event](screenshots/calendar.jpg) |
| ![Files slide: files created, edits saved and the three most edited files](screenshots/files.jpg) | ![Sharing slide: shares created and received, the three people shared with most](screenshots/sharing.jpg) |
| ![Faces slide: the three cats named most often in this year's photos, as round face crops](screenshots/faces.jpg) | ![Around your apps slide: notes, mails sent, Collectives pages, recipes and bookmarks](screenshots/apps.jpg) |

![Summary slide: the year in numbers](screenshots/summary.jpg)

Share your year as an image with "Share card" on the last slide: your name, the year and your numbers, nothing else. It opens the system share sheet where the browser can share files, otherwise it downloads a PNG.

From 15 December everyone who used Nextcloud this year gets a notification that their story is ready, and the Dashboard gets a Wrapped widget with a few of your numbers.

Look back at earlier years with the year picker on the first and last slide. Step through with the arrow keys, the buttons, or by tapping: the left third of the screen goes back, the rest goes forward. The slowly moving background stays still when your system asks for reduced motion.

## Privacy

- Your story is only ever shown to you. There is no admin view, and nothing leaves your story unless you share the card
- Everything is computed on your own server, from data Nextcloud already has. The only exception: with a connected GitHub or Zammad account, Wrapped asks GitHub or your Zammad server for your year, through those integration apps and your own connection, whenever your stats are computed
- Private GitHub repositories count in your numbers, but their names are never shown
- The share card only contains what you see on it, and only leaves your device if you share it. Faces, names, mail recipients, GitHub and Zammad never go on it
- Faces only show people you named yourself in Recognize or Memories. Unnamed faces, and names Recognize took from your contacts on its own, are left out
- Stats are computed the first time you open Wrapped and cached in your user settings. The running year refreshes after a day, and "Recalculate" on the last slide refreshes it right away

## Install

Requires Nextcloud 32 to 36. Wrapped is not in the App Store yet. Until then, build it from source in your apps folder (usually `apps` or `apps-extra`):

```sh
git clone https://github.com/juliusknorr/wrapped.git
cd wrapped
npm ci && npm run build
php ../../occ app:enable wrapped
```

Then open Wrapped from the app menu.

Admins can turn off the yearly notification with `occ config:app:set wrapped notify --value=no`.

## Known limits

- Activity keeps 365 days of history by default (`activity_expire_days`), so earlier years may be incomplete. Wrapped says so on those years and leaves activity numbers out of the comparison with last year
- File types count files changed this year, not only the ones created this year
- Countries and flags need Photos 36 or newer. Older versions show place names only
- Mail only knows the mails it has synced, so sent mails are a lower bound
- Collectives counts the pages whose last change this year was yours, so pages someone else edited after you are left out
- Notes and recipes count files changed this year in the folders set in Notes and Cookbook
- The Zammad slide needs Elasticsearch on the Zammad server; without it the ticket search can't filter by date and the slide stays hidden
- GitHub counts what GitHub's contribution graph counts, including private contributions only if your connection may see them

## Translations

Wrapped speaks English, German (du and Sie), French, Spanish, Italian, Dutch, Portuguese (Brazil), Polish and Czech. The translations were made with AI, so some may sound stiff: fixes are welcome as pull requests to `translationfiles/<language>/wrapped.po`.

## Development

See [AGENTS.md](AGENTS.md) for the layout, rules and commands. Issues and pull requests are welcome at [github.com/juliusknorr/wrapped](https://github.com/juliusknorr/wrapped/issues).

## Credits

Licensed under [AGPL-3.0-or-later](LICENSES/AGPL-3.0-or-later.txt). Screenshots use demo data. The cat photos come from [placecats.com](https://placecats.com/) by Jim, starring [Millie and Neo](https://www.instagram.com/millieandneo/) and friends.
