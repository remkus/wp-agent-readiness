# Configure a site

Open **Settings → Agent Readiness** in the site's WordPress dashboard. The page requires `manage_options`. In a multisite network, review each site separately. A network activation or a must-use installation loads the same code across sites, while each site retains its own settings.

## Before enabling discovery

1. Check for another plugin serving the same paths. Review **Plugins → Must-Use** as well as ordinary plugins. Keep a backup of the existing provider and its site-specific visibility and removal rules before switching. The dashboard warns about recognized legacy providers.
2. Check the public HTTPS address under **Settings → General**. If **Discourage search engines from indexing this site** is selected under **Settings → Reading**, public output stays off. Leave that setting in place for staging or private sites.
3. Review access controls. A members-only page can have a published status in WordPress. For sites with memberships, takedown lists or other custom restrictions, apply those rules to the search results before enabling discovery. Test as a signed-out visitor.
4. Save the settings and clear the affected page and CDN caches. Verify the public documents linked from the dashboard. The links show the effective configuration. They do not test server routing or external caches.

## Settings and defaults

| Control | Option key | Default | Effect |
| --- | --- | --- | --- |
| Public discovery | `enabled` | On for single sites, off for new multisite blogs | Turns on the public search and discovery documents when the site is eligible. Turn it off to pause output while retaining preferences. |
| Searchable content | `post_types` | Posts and pages | Select additional public content types individually. An empty selection produces no search results. Attachments, non-viewable types and types excluded from search are unavailable. |
| Introduction | `intro` | Empty | Use the site description or enter up to 320 characters of public, single-line plain text. |
| Markdown | `markdown` | On | Serve a Markdown homepage at `/index.md` and handle requests preferring Markdown. Confirm both HTML and Markdown work through the page cache. |
| Browser search | `webmcp` | On | Offer a read-only search tool to compatible browsers. No administrative MCP server is needed. |
| Agent-to-agent search | `a2a` | On | Publish the agent card and accept public search messages at `POST /agents/search`. Turning this off removes the card and the agent's catalog entries. |
| Agent Skills | `skills` | On | Publish a search guide, a discovery index and a digest of the guide. |
| Access guide | `access` | Off | Explain anonymous access at `/auth.md`. This does not register agents or issue credentials. Requires a site at the domain root. |
| Personal Agent Protocol | `poppy` | Off | Publish `/.well-known/poppy.json` for website access. Requires a domain-root site. Check existing sign-in and discovery metadata before enabling. |
| Hosting compatibility | `prefix` | Off | Accept `/wp-agent-readiness/.well-known/…` for upstream internal rewrites when a host intercepts `/.well-known/…`. Configure the rewrite separately and preserve query strings. Public URLs retain their original paths. |
| Content Signals | `signals` | Off | Request `search=yes, ai-input=yes, ai-train=no` on WordPress's virtual robots.txt at the domain root. Confirm the policy with the site owner. The plugin preserves existing Content-Signal and Content-Usage directives. A physical file or edge-managed response requires separate changes. |

The examples use a site at the domain root. Other paths are relative to the site's home URL. Check domain-wide discovery separately on subdirectory sites. Editing these settings does not change DNS, firewall or CDN rules.

## Configure through code

The blog option is `wp_agent_readiness`. The plugin validates the stored option, applies the `wp_agent_readiness_settings` filter, then validates the result again. The form edits stored values, so saving an unrelated change does not copy an override into the database. A notice appears when site code changes the effective preferences.

Use a site-specific plugin for overrides. For example, on a single site that has already reviewed a public `book` post type, the following limits search to posts and books and disables public A2A requests.

```php
add_filter(
	'wp_agent_readiness_settings',
	static function ( array $settings ): array {
		$settings['post_types'] = array( 'post', 'book' );
		$settings['a2a']        = false;
		return $settings;
	}
);
```

Return the complete array. Use real booleans. Keep the callback independent of the current visitor, especially if a page cache is active. Avoid calling `Settings::get()` or `Site::enabled()` inside this filter because both read the same preferences.

For per-post restrictions, use the `wp_agent_readiness_allow_post` filter. Keep any earlier veto. This example excludes pages marked with a site-specific private flag.

```php
add_filter(
	'wp_agent_readiness_allow_post',
	static function ( bool $allowed, WP_Post $post ): bool {
		return $allowed && '1' !== get_post_meta( $post->ID, '_members_only', true );
	},
	10,
	2
);
```

Replace the example condition with your site's actual membership or visibility check. Test a known restricted title and a known public title through each enabled search interface. A custom access policy must continue to apply after edits, removals and cache refreshes.

## Pause or migrate

Turn off **Public discovery**, save, then refresh cached HTML, Markdown and discovery paths. Check the public URLs before removing a loader or switching providers. A must-use plugin remains installed until the loader is removed. Turning off output leaves the site's saved settings available for rollback.

## Stop publication through code

The `wp_agent_readiness_is_public` filter runs after the basic site checks. Use it to suppress all public responses when a required access-control service is unavailable. The filter can veto publication. It cannot override a blocked site or a legacy provider.

```php
add_filter(
	'wp_agent_readiness_is_public',
	static function ( bool $allowed ): bool {
		return $allowed && function_exists( 'example_visibility_ready' ) && example_visibility_ready();
	}
);
```

Replace the example function with your own dependency check. Keep callbacks independent of user identity. Do not call `Site::is_public()` from this filter.

## Finish setup outside WordPress

After saving the form, use the link at the top to jump to the setup panel. It generates site-specific robots.txt and sitemap lines, conditional Cloudflare Transform and Cache Rules, DNS-AID records and verification commands. Copy one field at a time. Saving preferences does not apply the examples to another service.

The panel withholds domain-wide examples for subdirectory sites, inactive providers, IP addresses and nonstandard ports. The [deployment guide](deployment.md) explains when each rule is appropriate, how to check warm caches and why OAuth discovery requires an identity provider.
