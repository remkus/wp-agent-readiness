# Public discovery and search

The site publishes a directory of its own anonymous search interfaces. A client can discover the search URL on the homepage, in the API catalog or in the OpenAPI document. Every search uses the [same publication rules](search.md). Omit authorization headers, cookies and private search terms.

## Find the endpoints

Start with the site's HTTPS home URL, including any subdirectory and omitting the trailing slash. The examples below use the same shell variable throughout.

```sh
site='https://example.org'
curl --silent --show-error --head "$site/"
curl --fail --silent --show-error "$site/.well-known/api-catalog"
curl --fail --silent --show-error --get --data-urlencode 'q=Annual report' \
  "$site/.well-known/search"
```

Look for the `api-catalog` link on the HTML homepage. The catalog points to the search description through `service-desc`. A successful search starts with `# Search results` and returns up to ten titles and links. The query must fit on one line of 1–160 Unicode characters. An invalid query returns HTTP 400.

Paths are exact and relative to the site's home URL. The following resources support GET and HEAD when enabled. The [settings reference](settings.md) lists the switches and their defaults.

| Path | Response | Availability |
| --- | --- | --- |
| `/.well-known/api-catalog` | [RFC 9727](https://www.rfc-editor.org/rfc/rfc9727) linkset in `application/linkset+json` | Public discovery |
| `/.well-known/ai-catalog.json` | [AI Catalog](https://github.com/Agent-Card/ai-catalog) version 0.9 in `application/ai-catalog+json` | Public discovery |
| `/.well-known/ard.json` | Same catalog in `application/json` for older clients | Public discovery |
| `/.well-known/agent-search-openapi.json` | OpenAPI 3.1 description of GET search | Public discovery |
| `/.well-known/search?q=…` | Search results in Markdown | Public discovery |
| `/index.md` | Markdown directory with search instructions and up to five recent links | Markdown homepage |
| `/.well-known/agent-card.json` | A2A capabilities and JSON-RPC endpoint URL | A2A |
| `/.well-known/agent-skills/index.json` | [Agent Skills discovery](https://github.com/cloudflare/agent-skills-discovery-rfc) index with the guide URL and digest | Agent Skills |
| `/.well-known/agent-skills/search-public-content/SKILL.md` | Search guide in Markdown with YAML front matter | Agent Skills |
| `/auth.md` | Instructions for anonymous access | Access guide, domain root only |
| `/.well-known/poppy.json` | [Personal Agent Protocol](https://personalagentprotocol.org/docs/1.0/spec#discovery) website manifest with no sign-in capability | Personal Agent Protocol, domain root only |

For a blog at `https://example.org/news/`, use `https://example.org/news/.well-known/api-catalog`. Clients that probe only the domain root can miss a subdirectory blog. Turning off an optional feature releases its routes to WordPress. An existing resource or another plugin may then answer on the same path.

## Send an A2A search

With A2A enabled, check `supportedInterfaces` in the agent card for the endpoint and protocol version. Send a single [A2A 1.0](https://a2a-protocol.org/latest/specification/) JSON-RPC request with the version header and a unique message ID.

```sh
curl --fail --silent --show-error "$site/.well-known/agent-card.json"
curl --fail --silent --show-error "$site/agents/search" \
  --header 'Content-Type: application/json' \
  --header 'A2A-Version: 1.0' \
  --data-binary @- <<'JSON'
{
  "jsonrpc": "2.0",
  "id": "request-1",
  "method": "SendMessage",
  "params": {
    "message": {
      "role": "ROLE_USER",
      "messageId": "example-message-1",
      "parts": [{"text": "Annual report"}]
    },
    "configuration": {"acceptedOutputModes": ["text/markdown"]}
  }
}
JSON
```

Check for an `error` object even when HTTP returns 200. On success, the response repeats the request ID and supplies the results in `result.message.parts[0].text`. A notification without an `id` gets HTTP 204 and an empty body.

* The full JSON body can contain up to 8,192 bytes. IDs supplied as strings are limited to 256 bytes. Text parts are joined with spaces before the search length check.
* Each message runs independently. A returned `contextId` helps a client correlate messages. The server keeps no conversation or task history. Streaming, push notifications, file parts and structured input are unsupported.
* Use POST with `application/json`. HTTP 405 indicates a method mismatch, 413 an oversized body and 415 a media type mismatch. JSON-RPC error `-32009` indicates a missing or unsupported version, `-32602` invalid parameters and `-32005` an unsupported content type.

## Check delivery through a proxy

```sh
curl --silent --show-error --head --header 'Accept: text/markdown' "$site/"
curl --silent --show-error --head --header 'Accept: text/html' "$site/"
curl --silent --show-error --head "$site/.well-known/search?q=report"
```

With Markdown enabled, verify that the first two requests return the requested media types and include `Vary: Accept`. A shared cache must preserve the separate representations or bypass caching for Markdown. The HTML homepage can also register a read-only search tool in compatible browsers when WebMCP is enabled.

The plugin marks searches, A2A replies and the Markdown homepage `private, no-store`. Anonymous discovery documents permit five minutes of caching and include `Access-Control-Allow-Origin: *`. The plugin does not grant that cross-origin permission to query or message responses. Query strings may still appear in access logs.

If a skill client reports an integrity error, compare the index's `sha256:` value with a SHA-256 digest of the downloaded Markdown bytes, including the final newline. Purge both files together after changing the home URL, language or guide. Check for upstream redirects, HTML challenges and response rewriting before troubleshooting the client.
