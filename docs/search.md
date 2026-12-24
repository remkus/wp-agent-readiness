# Public search and publication policy

The public search endpoint, browser tool and A2A search share one lookup. A request returns up to ten titles and links. The Markdown homepage uses the same post eligibility check for individual links. Neither surface needs a WordPress account.

## Try a search

Replace the hostname and use a phrase from a published title on that installation.

```sh
curl --get --data-urlencode 'q=Annual report' \
  --header 'Accept: text/markdown' \
  'https://example.org/.well-known/search'
```

A successful response has a stable first heading for Search for Agents.

```markdown
# Search results

## [Annual report 2025](<https://example.org/annual-report-2025/>)
```

On an installation served from a subdirectory, use the URL advertised in the homepage’s `agent:endpoint` metadata. The server accepts one line of 1–160 UTF-8 characters. Empty strings, arrays, invalid UTF-8 and control characters are invalid. A valid search with no matches returns the same heading and a short empty-state message. Search results omit excerpts, post metadata and the query itself.

WordPress searches the title as a phrase. The plugin considers at most twenty candidates under normal WordPress pagination. It drops candidates whose title differs from the stored title, then checks the phrase against the title returned by `get_the_title()` for an anonymous visitor. This excludes body-only matches and respects title redactions. Word order and punctuation can affect matching. The site’s search filters and database collation can narrow the results further. Input without a letter or number yields an empty result.

## Before enabling a site

1. Review the selected types in **Settings → Agent Readiness**. Start with types whose titles and URLs anyone may read. An empty selection produces no links. The plugin always excludes attachments and internal objects such as revisions, user data requests, navigation entries, WooCommerce orders and coupons.
2. Check both the title and permalink of a representative restricted post, a password-protected post, and a public post. Use a unique phrase for each. Repeat as a signed-in administrator and in a signed-out window.
3. Review private areas implemented through membership plugins, custom statuses, reverse proxies, redirect rules, search replacements, `robots.txt` or custom SEO logic. Apply the veto hooks below for any additional exclusions before publishing the interfaces.
4. Check the Markdown homepage and each public search interface again. Clear any proxy cache that may still serve previous documents after policy changes or removals. Keep search responses out of shared caches. Query strings may appear in server and proxy logs.

WordPress evaluates results as a signed-out visitor, even when the caller has administrator privileges. Each post must be published, have no password, belong to a selected public searchable type, and pass WordPress viewability checks. The plugin rejects external destinations, administrative URLs, path traversal and arbitrary permalink parameters. Plain WordPress links with just `?p=ID` or `?page_id=ID` are supported when the ID matches the post. More complex query-based permalinks can be omitted.

### Explicit indexing exclusions

| Source | Stored exclusion checked by the plugin |
| --- | --- |
| Yoast SEO | `_yoast_wpseo_meta-robots-noindex` set to `1` |
| Rank Math | `rank_math_robots` contains `noindex` or `none` |
| SEOPress | `_seopress_robots_index` set to `yes` |
| Legacy All in One SEO | `_aioseop_noindex` set to `1` |
| WooCommerce | Product has the `exclude-from-search` visibility term |

These checks cover specific stored flags. A membership plugin can restrict the template while leaving the underlying post published. A custom SEO rule can add a robots meta tag or an `X-Robots-Tag` header only when rendering that post. The plugin does not fetch each page or parse crawler-specific `robots.txt` rules. Site owners must translate these restrictions into matching publication policy. Anonymous search can still make an otherwise unlinked public page easier to discover.

## Add a site policy

Place site-specific filters in a separate site plugin or must-use plugin. Both hooks start with `true`. Only a final boolean `true` allows publication. Preserve earlier denials by checking the first argument. The built-in eligibility checks run independently of the hooks.

### Veto a post

`wp_agent_readiness_allow_post( bool $allowed, WP_Post $post, string $url ): bool` receives a copy of the post and its local permalink. Use this hook to enforce membership rules, hide checkout pages or respect a removal list. It applies to individual links in search and on the Markdown homepage.

```php
add_filter(
	'wp_agent_readiness_allow_post',
	static function ( bool $allowed, WP_Post $post, string $url ): bool {
		if ( ! $allowed || '1' === get_post_meta( $post->ID, '_members_only', true ) ) {
			return false;
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return ! str_starts_with( $path, '/members/' )
			&& ! in_array( $post->post_name, array( 'checkout', 'account' ), true );
	},
	10,
	3
);
```

Use the actual membership API or data fields for the site. Where an external visibility service is required, return `false` if that service is unavailable. Use ID-based restrictions when slugs can change.

### Veto a search phrase

`wp_agent_readiness_allow_query( bool $allowed, string $term ): bool` runs after text sanitization and before the database query. A veto returns ordinary empty results.

```php
add_filter(
	'wp_agent_readiness_allow_query',
	static function ( bool $allowed, string $term ): bool {
		return $allowed && ! in_array( strtolower( $term ), array( 'staff directory' ), true );
	},
	10,
	2
);
```

A query veto alone leaves a post discoverable through other phrases. Apply post-level restrictions whenever the title or destination must stay hidden.

## Regression tests

On a disposable public HTTPS `.test` site with the default post types selected and the plugin loaded, run `wp eval-file tests/search.php` from the plugin directory. The test creates temporary posts and pages and deletes only its own fixtures. It covers anonymous access, status and password checks, empty selections, indexing flags, stale search data, local permalinks, query and post vetoes, and restoration of the original visitor after exceptions.
