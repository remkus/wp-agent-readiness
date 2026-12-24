# Deploy and verify a site

Start with the public URL and one site at a time. Record the responses, current provider, DNS records and cache rules before making changes. Save copies of the old plugin files and any custom policies outside the web root.

The **Finish setup outside WordPress** panel on **Settings → Agent Readiness** generates copyable values from the configured HTTPS hostname and saved features. It makes no provider API calls. Anyone who can read the field can select it manually if the Clipboard API is unavailable.

## Switching from an existing provider

1. Inventory regular plugins, MU loaders, theme hooks, physical files, redirects, DNS and edge rewrites. Identify the owner of the homepage, each discovery URL, public search and any separate authenticated service. An old MU loader may also provide a service that must stay available.
2. Identify existing takedowns, aliases, post-type restrictions, shop visibility and membership rules. Reproduce the restrictions with the [search hooks](search.md). Run fixtures for both a public title and every class of restricted title. The generic search makes phrase matches against titles and does not infer a site's custom aliases.
3. Install on an isolated copy. For a live single site that needs a staged cutover, pause output **before** activating. For a fresh install with no saved settings, use `wp option add wp_agent_readiness '{"enabled":false}' --format=json`. This preserves existing options if one already exists. On a network, choose the intended blog with `--url`.
4. In a coordinated change, switch off the old provider's overlapping routes, select the reviewed content types and features, then enable public discovery. The dashboard identifies several known older providers by loaded class. This cannot detect a physical file, an edge rule, a custom theme or every other plugin.
5. Update each proxy rule with the new paths. Check the new skill slug, origin prefix, agent card and search URL. Remove obsolete links only after identifying the service behind them. Keep independent authenticated services private.
6. Purge discovery URLs, homepage variants and both skill files. Test again from outside the site. Keep a dated record of the changes and results.

## Verify the public robots.txt

Fetch `/robots.txt` as a signed-out visitor. Identify whether WordPress, an SEO plugin, a static file or [Cloudflare managed robots.txt](https://developers.cloudflare.com/bots/additional-configurations/managed-robots-txt/) controls the final bytes. Inspect specific crawler groups as well as the wildcard group. Check real crawler access separately from the policy declaration.

Use one source of truth. If the owner permits search and AI input and declines model training, add just the following line under the existing `User-agent: *` group, or enable **Content Signals** for WordPress's virtual file.

```text
Content-Signal: search=yes, ai-input=yes, ai-train=no
```

Keep existing Disallow lines. Resolve existing Content-Signal and Content-Usage policies first. The plugin leaves existing declarations untouched and never creates a new wildcard group. A policy line cannot override a firewall, consent requirement or access control.

If the sitemap is missing, verify your actual public XML index and add its URL once. An SEO plugin may serve `/sitemap_index.xml`. WordPress core commonly serves `/wp-sitemap.xml`. The plugin does not generate a sitemap.

```text
Sitemap: https://example.org/wp-sitemap.xml
```

## Cloudflare and origin routing

WordPress must receive each [enabled path](protocols.md). Use pretty permalinks and verify origin routing first. If an origin serves these URLs directly, keep its existing routing. On Cloudflare, compare a public GET with the expected status, body and media type. A 200 response carrying a challenge page is a failure.

| Observation | Action |
| --- | --- |
| The host reserves `/.well-known/` | Enable **Hosting compatibility**, save and request `/wp-agent-readiness/.well-known/api-catalog`. Once this returns JSON, use the generated [URL Rewrite Rule](https://developers.cloudflare.com/rules/transform/url-rewrite/) matching only the listed GET and HEAD paths. Choose dynamic path and preserve the query string so search retains `q`. |
| HTML arrives for a Markdown request after warming the homepage | Test `/index.md` first. Use the separate, scoped homepage rewrite for explicitly preferred Markdown if necessary. Preserve query parameters. Check that regular HTML requests stay HTML. |
| A page cache ignores `private, no-store` | Exclude the listed dynamic requests in the origin cache and apply the generated [cache bypass](https://developers.cloudflare.com/cache/how-to/cache-rules/) where necessary. Check both public and rewritten paths. Preserve normal HTML caching. |
| Homepage links or Vary disappear | Inspect each layer. If needed, use an [additive response header rule](https://developers.cloudflare.com/rules/transform/response-header-modification/) for only the missing Link or Vary value on successful homepage responses. Preserve other headers. |
| Search or A2A requests are challenged | Inspect the actual security event and affected method, host and path. Keep the WAF, bot protection and rate controls in place. Avoid site-wide exceptions. |

A wildcard rewrite for `/.well-known/*` can intercept certificate validation and third-party services. Never map every path to this plugin. Revisit rules when toggling features or changing the canonical hostname.

## DNS-AID

Publish only after the catalog returns valid JSON over public HTTPS. The panel gives separate provider field values and an alternative zone-file format. Use one method. Confirm HTTP/2 support on port 443 before announcing it. Check existing records first. The example uses an SVCB service record and a companion TXT pointer to the catalog.

```dns
_index._agents.example.org. 300 IN SVCB 1 example.org. mandatory="alpn,port" alpn="h2" port="443"
_index._agents.example.org. 300 IN TXT "txtvers=1" "path=/.well-known/ai-catalog.json"
```

For a site on `www.example.org`, the full owner is `_index._agents.www.example.org.` and the target is `www.example.org.`. Editors that append the zone need a relative owner. Check the final name on the authoritative nameservers. Keep the two quoted TXT strings together in one record. Verify how the provider serializes the data. A subdirectory site shares the domain's DNS and robots policy with other sites.

Verify SVCB and TXT propagation. A DNS-AID lookup and DNSSEC validation are distinct checks. For signed zones, verify the chain from the registrar to the active provider using its [DNSSEC instructions](https://developers.cloudflare.com/dns/dnssec/enable-dnssec/). An incorrect DS record can interrupt resolution for the whole domain. The plugin never creates or modifies DNS records.

## Verify both cache orderings

Run the following twice. Repeat after a purge with the first two formats reversed. Inspect GET responses and bodies in addition to HEAD. Compare `Content-Type`, `Vary`, `Link`, `Cache-Control`, `Age` and any CDN cache status headers. The requested homepage formats should alternate. Search responses should contain public titles and never enter a shared cache.

```sh
site=https://example.org
for format in text/html text/markdown text/html; do
  curl -fsS -D - -o /dev/null -H "Accept: $format" "$site/"
done
curl -fsS "$site/robots.txt"
curl -fsS "$site/.well-known/ai-catalog.json"
curl -fsSG --data-urlencode 'q=Annual report' "$site/.well-known/search"
dig +short _index._agents.example.org SVCB
dig +short _index._agents.example.org TXT
```

Use a known restricted test fixture as well as a public title. Queries can appear in infrastructure logs. Check the [A2A example and skill digest](protocols.md). In a compatible browser, verify the registered tool and run a test search. Use an external scanner only after functional checks succeed.

## Checks outside the plugin

- [OAuth authorization server metadata](https://www.rfc-editor.org/rfc/rfc8414) or OpenID Connect discovery describes a real identity provider. [OAuth Protected Resource Metadata](https://www.rfc-editor.org/rfc/rfc9728) describes an actual protected resource and its authorization servers. An anonymous search requires neither. Do not publish a fictional issuer, token URL or registration flow.
- The optional `/auth.md` explains anonymous access. It cannot provide agent registration. WebMCP adds a browser tool. A separate public MCP server card would require an intentionally public service. Keep private administration integrations out of discovery.
- Web Bot Auth, commerce and payment capabilities depend on the site's actual services. Scanner criteria vary over time. Judge success by usable responses and visibility controls, then record the dated scan result.

## Rollback and uninstall

Disable **Public discovery** and remove the associated edge rules and DNS entries that you introduced. Restore the previous routing, policy and provider together. Deactivate the regular plugin or remove the MU loader before removing its directory. Purge cached documents and recheck both homepage formats. Verify that unrelated certificate, authentication and private services still work.

Settings survive deactivation and file removal. When no rollback is needed, remove only this plugin's saved option on the intended blog with `wp option delete wp_agent_readiness --url=https://example.org`. There are no tables, scheduled jobs or rewrite rules to remove.
