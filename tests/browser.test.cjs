/**
 * Exercise the shipped homepage script with isolated, offline browser mocks.
 *
 * @package WPAgentReadiness
 */
'use strict';

const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const { join } = require( 'node:path' );
const { test } = require( 'node:test' );
const { runInNewContext } = require( 'node:vm' );

const source = readFileSync( join( __dirname, '../assets/search.js' ), 'utf8' );
const home = 'https://archive.example.test/';
const instructions = 'Zoek in de openbare titels.';
const markdown = '# Search results\n';

/**
 * Load the real deferred script with only the specified browser capabilities.
 *
 * @param {object} options Mock page, registration API and HTTP response settings.
 * @return {Promise<object>} Recorded registrations, tool and fetch calls.
 */
async function load( {
	page = home,
	endpoint = home + '.well-known/search?q={query}',
	description = instructions,
	apis = [ 'manager' ],
	onRegister = () => {},
	ok = true,
	redirected = false,
	mime = 'text/markdown; charset=UTF-8',
} = {} ) {
	const registrations = [];
	const requests = [];
	const metadata = {
		'meta[name="agent:endpoint"]': endpoint,
		'meta[name="agent:instructions"]': description,
	};
	const api = ( kind ) => apis.includes( kind ) ? {
		registerTool( tool ) {
			registrations.push( { kind, tool } );
			return onRegister();
		},
	} : undefined;

	await runInNewContext( source, {
		URL,
		location: new URL( page ),
		window: { toolManager: api( 'manager' ) },
		document: {
			modelContext: api( 'document' ),
			querySelector: ( key ) => metadata[ key ] ? { content: metadata[ key ] } : null,
		},
		navigator: { modelContext: api( 'navigator' ) },
		fetch: async ( url, options ) => {
			requests.push( { url: new URL( url ), options } );
			return {
				ok,
				redirected,
				headers: { get: ( name ) => name.toLowerCase() === 'content-type' ? mime : null },
				text: async () => markdown,
			};
		},
	}, { filename: 'assets/search.js' } );

	assert.equal( requests.length, 0, 'Registration must never initiate a request.' );
	return { registrations, requests, tool: registrations[ 0 ]?.tool };
}

test( 'registers once and adapts Markdown for the browser tool manager', async () => {
	const { registrations, tool } = await load( { apis: [ 'manager', 'document', 'navigator' ] } );
	assert.equal( registrations.length, 1 );
	assert.equal( registrations[ 0 ].kind, 'manager' );
	assert.equal( tool.name, 'search_public_titles' );
	const { description, inputSchema, outputSchema } = tool.naturalLanguageProperties;
	assert.equal( description, instructions );
	assert.equal( inputSchema.properties.q.minLength, 1 );
	assert.equal( inputSchema.properties.q.maxLength, 160 );
	assert.equal( inputSchema.required[ 0 ], 'q' );
	assert.equal( inputSchema.additionalProperties, false );
	assert.equal( outputSchema.properties.markdown.type, 'string' );
	assert.equal( ( await tool.execute( { q: 'City' } ) ).markdown, markdown );
} );

test( 'supports read-only document and navigator contexts without double registration', async () => {
	for ( const apis of [ [ 'document', 'navigator' ], [ 'navigator' ] ] ) {
		const { registrations, tool } = await load( { apis } );
		assert.equal( registrations.length, 1 );
		assert.equal( registrations[ 0 ].kind, apis[ 0 ] );
		assert.equal( tool.annotations.readOnlyHint, true );
		assert.equal( tool.description, instructions );
		const result = await tool.execute( { q: 'City' } );
		assert.equal( result.content.length, 1 );
		assert.equal( result.content[ 0 ].type, 'text' );
		assert.equal( result.content[ 0 ].text, markdown );
	}
} );

test( 'uses the current site directory, strips template parameters and omits credentials', async () => {
	const page = home + 'network/archive';
	const endpoint = page + '/.well-known/search?extra=1&q={query}#discard';
	const { tool, requests } = await load( { page, endpoint, mime: 'TEXT/MARKDOWN; charset=utf-8' } );
	const q = 'München & Zürich?x=#2';
	await tool.execute( { q } );
	assert.equal( requests.length, 1 );
	const { url, options } = requests[ 0 ];
	assert.equal( url.origin, new URL( page ).origin );
	assert.equal( url.pathname, '/network/archive/.well-known/search' );
	assert.deepEqual( Array.from( url.searchParams ), [ [ 'q', q ] ] );
	assert.equal( url.hash, '' );
	assert.equal( options.credentials, 'omit' );
	assert.equal( options.mode, 'same-origin' );
	assert.equal( options.redirect, 'error' );
	assert.equal( options.referrerPolicy, 'no-referrer' );
	assert.equal( options.cache, 'no-store' );
	assert.equal( options.headers.Accept, 'text/markdown' );
} );

test( 'skips registration for malformed, untrusted or sibling-site metadata', async () => {
	for ( const endpoint of [
		'', 'broken', 'https://other.invalid/.well-known/search',
		'https://archive.example.test:8443/.well-known/search',
		'https://user:pass@archive.example.test/.well-known/search',
		home + 'another/.well-known/search', home + '.well-known/search/',
		home + '.well-known/search.php', home + 'wp-admin/?next=/.well-known/search',
	] ) {
		assert.equal( ( await load( { endpoint } ) ).registrations.length, 0, endpoint );
	}
	const page = 'http://archive.example.test/';
	assert.equal( ( await load( { page, endpoint: page + '.well-known/search' } ) ).registrations.length, 0 );
	assert.equal( ( await load( { description: '' } ) ).registrations.length, 0 );
} );

test( 'checks Unicode length and controls before any lookup', async () => {
	const { requests, tool } = await load();
	for ( const q of [ null, 2, [], '', ' \u00a0', 'a\n', '\u0000b', 'a\u202eb', 'a\u2028', '\ud800', 'é'.repeat( 161 ), '𐐀'.repeat( 161 ) ] ) {
		await assert.rejects( tool.execute( { q } ), /Invalid search input/ );
	}
	await assert.rejects( tool.execute( null ), /Invalid search input/ );
	await assert.rejects( tool.execute( { q: 'City', extra: 1 } ), /Invalid search input/ );
	assert.equal( requests.length, 0 );
	const q = '𐐀'.repeat( 160 );
	await tool.execute( { q } );
	assert.equal( requests[ 0 ].url.searchParams.get( 'q' ), q );
} );

test( 'rejects HTTP errors, redirects and non-Markdown responses', async () => {
	for ( const response of [ { ok: false }, { redirected: true }, { mime: null }, { mime: 'text/html' }, { mime: 'text/markdown-fake' } ] ) {
		const { tool } = await load( response );
		await assert.rejects( tool.execute( { q: 'City' } ), /Public search unavailable/ );
	}
} );

test( 'unsupported or disabled APIs leave the page alone', async () => {
	assert.equal( ( await load( { apis: [] } ) ).registrations.length, 0 );
	await load( { onRegister: () => { throw new Error( 'Feature unavailable.' ); } } );
	await load( { onRegister: async () => { throw new Error( 'Permission denied.' ); } } );
} );
