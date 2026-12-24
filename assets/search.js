/**
 * Register one anonymous public search tool on the WordPress front page.
 *
 * WordPress defers this file until the homepage metadata has been parsed.
 * Registration makes no network requests and leaves the document unchanged.
 *
 * @package WPAgentReadiness
 */
( () => {
	'use strict';

	/**
	 * Resolve the server's search template within the current site's directory.
	 *
	 * A directory-based multisite can have several sites on the same origin.
	 * Discard all template parameters before adding the actual search phrase.
	 *
	 * @param {string} template Absolute URL from the agent:endpoint meta tag.
	 * @return {string|null} Verified search URL without a query or fragment.
	 */
	function searchEndpoint( template ) {
		const url = new URL( template );
		const path = location.pathname.replace( /\/?$/, '/' ) + '.well-known/search';
		if ( url.protocol !== 'https:' || url.origin !== location.origin ||
			url.username || url.password || url.pathname !== path ) {
			return null;
		}
		url.search = '';
		url.hash = '';
		return url.href;
	}

	/**
	 * Match the server's one-line Unicode limit before submitting any request.
	 *
	 * Check the UTF-16 length first to bound the cost of counting code points.
	 * Reject lone surrogates before URLSearchParams can silently replace them.
	 *
	 * @param {unknown} args Browser-supplied argument object.
	 * @return {string} Original phrase in the required q field.
	 * @throws {TypeError} When the input is outside the search schema.
	 */
	function phrase( args ) {
		const q = args?.q;
		if ( typeof q !== 'string' || Array.isArray( args ) ||
			Object.keys( args ).length !== 1 || ! Object.prototype.hasOwnProperty.call( args, 'q' ) ||
			q.length > 320 || ! q.trim() || Array.from( q ).length > 160 ||
			/[\p{Cc}\p{Cf}\p{Cs}\p{Zl}\p{Zp}]/u.test( q ) ) {
			throw new TypeError( 'Invalid search input.' );
		}
		return q;
	}

	/**
	 * Request only public Markdown without forwarding session credentials.
	 *
	 * @param {string} endpoint Verified endpoint for this site.
	 * @param {unknown} args    Browser-supplied argument object.
	 * @return {Promise<string>} Markdown search results.
	 * @throws {Error} When the endpoint fails or serves a different representation.
	 */
	async function lookup( endpoint, args ) {
		const url = new URL( endpoint );
		url.searchParams.set( 'q', phrase( args ) );
		const response = await fetch( url, {
			mode: 'same-origin',
			credentials: 'omit',
			redirect: 'error',
			cache: 'no-store',
			referrerPolicy: 'no-referrer',
			headers: { Accept: 'text/markdown' },
		} );
		const mime = response.headers.get( 'content-type' )?.split( ';', 1 )[ 0 ].trim().toLowerCase();
		if ( ! response.ok || response.redirected || mime !== 'text/markdown' ) {
			throw new Error( 'Public search unavailable.' );
		}
		return response.text();
	}

	/**
	 * Select a single browser API and adapt the result to its expected envelope.
	 *
	 * @return {Promise<void>} Resolves after registration or when unsupported.
	 */
	async function register() {
		const template = document.querySelector( 'meta[name="agent:endpoint"]' )?.content;
		const description = document.querySelector( 'meta[name="agent:instructions"]' )?.content?.trim();
		if ( ! template || ! description || typeof fetch !== 'function' ) {
			return;
		}
		const endpoint = searchEndpoint( template );
		if ( ! endpoint ) {
			return;
		}

		const name = 'search_public_titles';
		const inputSchema = {
			type: 'object',
			properties: { q: { type: 'string', minLength: 1, maxLength: 160 } },
			required: [ 'q' ],
			additionalProperties: false,
		};
		if ( typeof window.toolManager?.registerTool === 'function' ) {
			const outputSchema = {
				type: 'object',
				properties: { markdown: { type: 'string' } },
				required: [ 'markdown' ],
				additionalProperties: false,
			};
			await window.toolManager.registerTool( {
				name,
				naturalLanguageProperties: { description, inputSchema, outputSchema },
				execute: async ( args ) => ( { markdown: await lookup( endpoint, args ) } ),
			} );
			return;
		}

		const context = typeof document.modelContext?.registerTool === 'function'
			? document.modelContext : navigator.modelContext;
		if ( typeof context?.registerTool === 'function' ) {
			await context.registerTool( {
				name,
				description,
				inputSchema,
				annotations: { readOnlyHint: true },
				execute: async ( args ) => ( {
					content: [ { type: 'text', text: await lookup( endpoint, args ) } ],
				} ),
			} );
		}
	}

	// Browsers can disable these experimental APIs through a permissions policy.
	return register().catch( () => {} );
} )();
