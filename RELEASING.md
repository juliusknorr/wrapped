<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Releasing

Releases are packaged and published with [krankerl](https://github.com/ChristophWurst/krankerl) (`cargo install --locked --git https://github.com/ChristophWurst/krankerl krankerl`).

## Once

1. Get the app certificate: [app-certificate-requests#1619](https://github.com/nextcloud/app-certificate-requests/pull/1619). Keep `~/.nextcloud/certificates/wrapped.key` next to the signed `wrapped.crt` there, and never commit or share the key
2. Register the app on [apps.nextcloud.com](https://apps.nextcloud.com/developer/apps/new) with the certificate and this signature:
   `echo -n wrapped | openssl dgst -sha512 -sign ~/.nextcloud/certificates/wrapped.key | openssl base64`
3. `krankerl login --appstore <token>` with the token from your App Store account page

## Each release

1. Bump the version in `appinfo/info.xml`, `package.json` and `package-lock.json`, commit and push to `main`
2. `git tag v<version> && git push origin v<version>`
3. `krankerl package`: builds from the committed state into `build/artifacts/wrapped.tar.gz`
4. `gh release create v<version> build/artifacts/wrapped.tar.gz --generate-notes`
5. `krankerl publish https://github.com/juliusknorr/wrapped/releases/download/v<version>/wrapped.tar.gz`: signs the tarball with the key and registers the release in the App Store
