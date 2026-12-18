# SPDX-FileCopyrightText: 2026 Julius Knorr
# SPDX-License-Identifier: AGPL-3.0-or-later

app_name := $(shell sed -n 's:.*<id>\(.*\)</id>.*:\1:p' appinfo/info.xml | head -n 1)
version := $(shell sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
build_dir := build
artifact := $(build_dir)/artifacts/$(app_name)-$(version).tar.gz
translationtool := $(build_dir)/tools/translationtool.phar

.PHONY: all build check-manifest appstore clean l10n-extract l10n-convert

all: build

# Production frontend build. Skipping this ships the plain-JavaScript page instead.
build:
	npm ci
	npm run build

# Validate appinfo/info.xml against the app store schema (needs xmllint: libxml2-utils on
# Debian/Ubuntu, preinstalled on macOS). Also catches TODO placeholders left by rename.sh.
check-manifest:
	mkdir -p $(build_dir)
	curl -sSfo $(build_dir)/info.xsd https://apps.nextcloud.com/schema/apps/info.xsd
	xmllint --noout --schema $(build_dir)/info.xsd appinfo/info.xml

# Release tarball: the app directory minus everything in .nextcloudignore, with the
# top-level directory named after the app id (what the app store and occ expect).
appstore: check-manifest build
	rm -rf $(build_dir)/$(app_name)
	mkdir -p $(build_dir)/artifacts $(build_dir)/$(app_name)
	rsync -a --exclude-from=.nextcloudignore ./ $(build_dir)/$(app_name)/
	COPYFILE_DISABLE=1 tar --exclude "._*" -czf $(artifact) -C $(build_dir) $(app_name)
	@echo "$(artifact)"
	@tar -tzf $(artifact) | grep -cE '\.(php|mjs|css|xml)$$' | xargs printf '%s runtime files packaged\n'

clean:
	rm -rf $(build_dir) node_modules vendor

# Nextcloud's translation tool, the one its Transifex sync runs (needs gettext: xgettext, msgfmt)
$(translationtool):
	mkdir -p $(dir $@)
	curl -sSfLo $@ https://raw.githubusercontent.com/nextcloud/docker-ci/1fffc186f720519e2c70d957020070180286dfdc/translations/translationtool/translationtool.phar

# Source strings from PHP, Vue, TS and info.xml into translationfiles/templates/wrapped.pot,
# then into every translationfiles/<lang>/wrapped.po (new strings stay empty until translated)
l10n-extract: $(translationtool)
	rm -rf $(build_dir)/$(app_name)
	mkdir -p l10n
	php $(translationtool) create-pot-files
	perl -pi -e 's#\Q$(CURDIR)/\E##g' translationfiles/templates/$(app_name).pot
	for po in translationfiles/*/$(app_name).po; do \
		[ -e "$$po" ] || continue; \
		msgmerge --quiet --update --backup=none --no-fuzzy-matching "$$po" translationfiles/templates/$(app_name).pot; \
	done

# translationfiles/<lang>/wrapped.po into the l10n/<lang>.js and .json Nextcloud loads
l10n-convert: $(translationtool)
	rm -rf $(build_dir)/$(app_name)
	for po in translationfiles/*/$(app_name).po; do msgfmt --check-format --output-file=/dev/null "$$po" || exit 1; done
	php $(translationtool) convert-po-files
