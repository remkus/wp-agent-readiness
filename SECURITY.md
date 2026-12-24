# Security and privacy

## Reporting a vulnerability

Use **Security → Report a vulnerability** on the GitHub repository when private reporting is enabled. Otherwise ask the maintainer for a private channel without disclosing details in a public issue. Include the affected version, install mode, WordPress and PHP versions, a minimal reproduction on a test domain, expected behavior and observed impact. Remove credentials, cookies, client identifiers and private post data. The latest published minor release receives fixes.

## What becomes public

- Public single sites begin with posts and pages selected. New multisite blogs require explicit opt-in. WordPress's search visibility flag, network status, HTTPS, site settings and policy hooks control output.
- The GET search, browser tool and A2A message endpoint share an anonymous title lookup. The Markdown directory applies the same publication checks to individual links. No endpoint performs a WordPress edit or issues an access token.
- A title, slug or page address can itself contain personal information. A public post status alone cannot describe every access rule. Apply your site's membership, takedown and editorial policies before enabling discovery. Test title and permalink exclusions separately.
- A site veto pauses these responses. Existing files, proxies, other plugins and caches can continue responding. Purge them when disabling a feature or removing information.

## Operational safeguards

The plugin accepts one line of up to 160 Unicode characters and limits JSON-RPC requests to 8,192 bytes at the application layer. The site owner controls request throttling, upstream body limits and bot policies. Review dynamic request volume and slow queries on large sites. Avoid shared caches for search, Markdown and A2A responses.

The plugin stores a per-site configuration option and has no built-in telemetry or query log. Third-party WordPress integrations, proxies, server logs, database caches and browser tools may retain terms. Treat public results as untrusted content. Do not send secrets or authorize a side effect solely from a search result.

Administrator changes use the WordPress Settings API and require `manage_options`. The copy helper writes only when a user clicks a button and never reads the clipboard. DNS and CDN suggestions are read-only. The external scanner link intentionally shares the configured hostname with that service when opened.

Keep WordPress, PHP and dependencies maintained. Verify release checksums from a trusted source. Update the MU package and its loader together. [Deployment and rollback](docs/deployment.md) covers cache invalidation, safe cutover and removing saved settings.
