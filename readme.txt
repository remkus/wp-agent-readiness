=== WP Agent Readiness ===
Tags: discovery, markdown, search, webmcp, a2a
Requires at least: 6.5
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Publish a Markdown homepage, discovery catalogs and read-only search for public WordPress titles.

== Description ==

Give visitors and compatible agents a way to find public posts and pages. The same title search powers a GET endpoint, a browser tool and optional A2A requests. Each site has its own settings. The plugin sends no telemetry and requires no API key or external AI service.

Only use on sites where anonymous title and link discovery is appropriate. Review memberships, removal lists, other discovery providers and CDN caching first. DNS, physical robots.txt, site maps and proxy configuration remain with the site owner.

== Installation ==

1. Back up the existing configuration. Choose one package.
2. Upload the standard ZIP under Plugins > Add New Plugin and activate it. To use the MU build, extract the MU ZIP into wp-content/mu-plugins/ with wp-agent-readiness-loader.php directly inside that directory.
3. Review Settings > Agent Readiness on each site. A public HTTPS single site starts with posts and pages enabled. Multisite blogs require opt-in. The server must route the requested paths to WordPress.
4. Check the linked public documents, test a known title and verify that excluded content stays hidden. Test HTML and Markdown after warming the cache.

== Frequently Asked Questions ==

= How do I disable output? =

Turn off Public discovery and purge the relevant caches. Deactivate the standard plugin or remove the MU loader first when uninstalling. Settings remain in the wp_agent_readiness option for rollback.

= What does the plugin store? =

Administrators can save one option per site. The plugin creates no search log. A host, CDN or search integration may log submitted terms. Never submit secrets.

== Changelog ==

= 1.0.0 =
* First release with standard and MU packages, English and Dutch strings, public title search, Markdown and discovery documents.
