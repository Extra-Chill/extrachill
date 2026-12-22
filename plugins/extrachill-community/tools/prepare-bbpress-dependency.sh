#!/bin/sh
# Homeboy downloads bbPress into a disposable homeboy-deps directory, and WP Codebox then runs
# `composer install` in it. bbPress only requires composer/installers ~1.0, which Composer blocks
# for a security advisory. The released plugin needs no Composer packages at runtime, so drop the
# manifest from the disposable copy.
set -eu

printf '%s\n' "${HOMEBOY_WORDPRESS_DEPENDENCY_PATHS:-}" | while IFS= read -r dependency; do
	case "$dependency" in
		*/homeboy-deps/*/bbpress) rm -f "$dependency/composer.json" ;;
	esac
done
