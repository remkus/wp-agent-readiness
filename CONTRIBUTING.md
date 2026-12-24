# Contributing to WP Agent Readiness

Use an isolated WordPress site. Keep credentials, client names, exported DNS data, security logs and production search examples out of commits, test fixtures and issues.

## Source layout

| Component | Responsibility |
| --- | --- |
| `wp-agent-readiness.php`, `packaging/mu-loader.php` | Compatibility checks and a shared bootstrap for both installation types |
| `Plugin`, `Site` | Hook registration, translation loading, robots policy, blog boundaries and publication vetoes |
| `Settings`, `Setup` | WordPress Settings API, allowlisted preferences and site-specific deployment instructions |
| `Homepage`, `Router` | Homepage negotiation, exact paths, request limits, status codes, media types and cache controls |
| `Search` | Bounded lookup and a single publication policy for titles and links |
| `Documents`, `ArchiveAgent` | Public catalogs, OpenAPI, skill digest, anonymous guides and synchronous A2A search |
| `assets/` | Browser registration and the admin-only clipboard helper and styles |
| `tests/`, `tools/` | Offline checks, WordPress integration tests, HTTP fixture and deterministic packaging |

Classes live under `WPAgentReadiness` in `src/`. Keep public hooks documented in [settings](docs/settings.md) or [search](docs/search.md). Treat the PHP classes as implementation details. Keep test and development dependencies outside the installable ZIPs.

## Local checks

Use PHP 8.3, Composer 2, Node.js 22 or newer and Python 3.10 or newer. Install WordPress CLI and GNU gettext for the remaining checks. The production plugin has no Composer or Node dependencies.

```sh
composer install
composer validate --strict
composer audit --locked
composer test
composer build
cd dist && sha256sum --check SHA256SUMS
```

On macOS, use `shasum -a 256 -c SHA256SUMS`. The test command runs PHPStan at level 6, WordPress coding standards, browser API mocks, clipboard tests, PHP syntax checks, DocBlock checks, local link checks and two identical builds. If PHPStan cannot start process workers, run `vendor/bin/phpstan analyse --debug --no-progress --memory-limit=768M` for serial analysis.

## WordPress integration

The integration script installs the **built archive** in a new temporary directory. It creates a local test site, runs WP-CLI assertions, starts a loopback-only PHP HTTP server with a simulated HTTPS host and optionally converts the installation to a subdirectory network. It removes the temporary tree on exit. Never use a production database.

For a local, offline run, obtain a trusted [WordPress distribution](https://wordpress.org/download/releases/) and the official [SQLite Database Integration](https://wordpress.org/plugins/sqlite-database-integration/) ZIP. Enable SQLite in CLI PHP. Point these variables at the two downloaded archives.

```sh
export WP_CORE_ARCHIVE="$HOME/Downloads/wordpress.zip"
export WP_TEST_SQLITE_ZIP="$HOME/Downloads/sqlite-database-integration.zip"
export WP_TEST_MULTISITE=1
python3 tools/build.py
bash tools/integration.sh standard
bash tools/integration.sh mu
```

Without a core archive, WP-CLI downloads the version in `WP_VERSION`, defaulting to latest. Without the SQLite ZIP, the harness expects an isolated MySQL service on `127.0.0.1:3306`, a database named `wp_agent_test` and `MYSQL_ROOT_PASSWORD` in the environment. The test creates a random table prefix. Dispose of the MySQL service after the job. The harness deliberately leaves MySQL data removal to its owner.

The CI matrix covers each installation mode against WordPress 6.5 on PHP 8.1 and the latest WordPress on PHP 8.3 and 8.4. Separate jobs run static checks and validate release assets. Run `actionlint` after workflow changes.

## Make a change

- Use strict PHP types inside classes. Document every class, constant and method. Keep parameter and return types accurate for PHPStan. Follow the repository's WordPress coding standard.
- Keep URLs blog-relative. Check public, disabled, subdirectory and network behavior. Recheck old-provider conflicts, user permissions, privacy filters, cache controls and negative cases.
- Update the admin examples, documents, route tests and deployment guide together when changing a path. Ensure the skill index matches the exact downloaded Markdown bytes.
- Do not advertise capabilities solely to obtain a scanner pass. Never expose a private administration service.
- Submit a small pull request describing behavior, privacy implications, verification and rollback. Use the private channel in [SECURITY.md](SECURITY.md) for sensitive reports.

## Translation workflow

Use the `wp-agent-readiness` text domain. Preserve placeholders, media types, protocol fields and Markdown syntax. Run these commands from the repository root, translating any new strings in the PO before compiling.

```sh
wp i18n make-pot . languages/wp-agent-readiness.pot \
  --exclude=tests,packaging,vendor,dist,tools,.phpstan \
  --slug=wp-agent-readiness --domain=wp-agent-readiness \
  --skip-js --skip-block-json --skip-theme-json --headers='{"Report-Msgid-Bugs-To":""}'
msgmerge --no-fuzzy-matching --no-wrap --update --backup=none \
  languages/wp-agent-readiness-nl_NL.po languages/wp-agent-readiness.pot
msgcmp languages/wp-agent-readiness-nl_NL.po languages/wp-agent-readiness.pot
msgfmt --check --statistics -o /dev/null languages/wp-agent-readiness-nl_NL.po
wp i18n make-mo languages
```

## Release procedure

1. Bump the PHP bootstrap header and version constant, MU loader header, stable tag in `readme.txt`, changelog and package names in the README. Update the translation catalogs. Version the OpenAPI contract separately when it changes.
2. Run the offline suite and both installation modes. Check generated archives and SHA-256 values. The builder includes only the explicit runtime manifest and fixes timestamps and permissions.
3. Review the diff on the release commit, including the files in `dist/` locally. Keep generated binaries other than the bundled MO outside Git.
4. Push an approved `vMAJOR.MINOR.PATCH` tag to the GitHub repository. The release workflow repeats CI, validates the tag, builds both packages and creates a **draft** with checksums.
5. Inspect and install the draft assets on a disposable site. Review the release notes, then publish manually. A release never deploys to WordPress sites.
