# WP Agent Readiness

Give visitors, browsers and agents a way to find **published WordPress titles and links**. The plugin serves a Markdown homepage, discovery documents and one anonymous search function. It uses WordPress queries, runs on your server and needs no AI account, API key or production dependencies.

**Requires WordPress 6.5+, PHP 8.1+ and a public HTTPS home URL.** English and Dutch are included. The same code runs as a regular plugin or a [must-use plugin](https://developer.wordpress.org/advanced-administration/plugins/mu-plugins/).

## Choose an installation

Before activating, confirm that public title discovery is appropriate for this site. A membership plugin can restrict a published post. Carry over any visibility rules and identify other providers serving the same paths. See [migration and rollback](docs/deployment.md#switching-from-an-existing-provider).

| Package | Installation | Updates |
| --- | --- | --- |
| `wp-agent-readiness-1.0.0.zip` | Upload through **Plugins → Add New Plugin → Upload Plugin**, then activate. | Upload the next standard release and replace the existing version. |
| `wp-agent-readiness-1.0.0-mu.zip` | Extract **inside** `wp-content/mu-plugins/`. WordPress loads it automatically. | Replace the package directory and loader together. |

Use one package per installation. The MU layout must be exactly as shown below.

```text
wp-content/mu-plugins/
├── wp-agent-readiness-loader.php
└── wp-agent-readiness/
    ├── wp-agent-readiness.php
    ├── assets/
    ├── languages/
    └── src/
```

Choose the built ZIP from the release assets. GitHub's automatic source archives include development files. To build from a checkout, run `python3 tools/build.py` with Python 3.10+ and use the files in `dist/`. Updates are manual. The plugin makes no background requests to GitHub.

## Configure and verify

1. Open **Settings → Agent Readiness**. A public single site starts with posts and pages selected. On multisite, opt in on each blog. Review custom post types and any membership, SEO or removal policies before adding content.
2. Choose the [features](docs/settings.md) you need and save. Test a known public title and a restricted one. Check the discovery links while signed out.
3. Follow **Finish setup outside WordPress** on the same screen. Copy only the examples your public responses require. The checklist covers robots.txt, sitemap discovery, Cloudflare routing and cache rules, response headers, DNS-AID and verification commands.
4. Check HTML, Markdown and search on both fresh and warm caches. Purge old responses after a change. Then run an optional external scan.

```sh
site='https://example.org'
curl -fsS -H 'Accept: text/markdown' "$site/"
curl -fsS "$site/.well-known/api-catalog"
curl -fsSG --data-urlencode 'q=Annual report' "$site/.well-known/search"
```

## What is published

| Interface | What the client receives |
| --- | --- |
| Homepage | HTTP Link headers, HTML metadata and an optional Markdown directory with up to five recent links |
| Search for Agents | Up to ten eligible titles and local permalinks in Markdown |
| API catalog, AI catalog, ARD and OpenAPI | Machine-readable descriptions of this site's enabled public search services |
| WebMCP | One read-only tool in compatible browsers, with same-origin requests and no session credentials |
| A2A | A public agent card and synchronous JSON-RPC text search |
| Agent Skills | Search instructions and an index containing a digest of the guide |
| Optional domain features | Website-only Personal Agent Protocol manifest, anonymous access guide and a virtual robots.txt content policy |

The plugin keeps internal WordPress services out of its catalogs. It does not create an OAuth issuer, agent accounts, an MCP server, a payment service or digital signatures. Scanners can report those as missing or informational. A score also depends on DNS, caches, routing and the site's actual services.

## Documentation

- [Settings and per-site configuration](docs/settings.md)
- [Deployment, robots.txt, Cloudflare, DNS and recovery](docs/deployment.md)
- [Search eligibility, hook signatures and restrictions](docs/search.md)
- [Endpoints, response formats and a working A2A example](docs/protocols.md)
- [Testing, contributing and preparing a release](CONTRIBUTING.md)
- [Security and privacy](SECURITY.md) · [Changelog](CHANGELOG.md) · [GPL-2.0-or-later](LICENSE)
