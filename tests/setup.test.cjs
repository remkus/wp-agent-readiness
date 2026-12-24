/** Offline clipboard tests for the WordPress admin checklist. */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const test = require( 'node:test' );
const vm = require( 'node:vm' );

const script = fs.readFileSync( __dirname + '/../assets/setup.js', 'utf8' );

function fixture( clipboard, owned = true ) {
	const status = {};
	const field = {
		readOnly: true, value: 'line 1\nline "2"',
		focus() { this.focused = true; },
		select() { this.selected = true; },
	};
	const button = {
		getAttribute: () => 'item',
		hidden: true,
		parentElement: { querySelector: () => status },
		addEventListener( name, callback ) { this[ name ] = callback; },
	};
	const root = {
		dataset: { copied: 'Copied', manual: 'Use keyboard' },
		contains: () => owned,
		querySelectorAll: () => [ button ],
	};
	const document = { getElementById: ( id ) => id === 'item' ? field : root };
	vm.runInNewContext( script, { document, navigator: { clipboard } } );
	return { status, field, button };
}

test( 'copies the original multi-line value only after an explicit click', async () => {
	const values = [];
	const { status, field, button } = fixture( { writeText: ( text ) => values.push( text ) } );
	assert.equal( button.hidden, false );
	assert.deepEqual( values, [] );
	await button.click();
	assert.deepEqual( values, [ field.value ] );
	assert.equal( status.textContent, 'Copied' );
} );

test( 'selects the value if clipboard access is denied or unavailable', async () => {
	for ( const clipboard of [ undefined, { writeText: async () => { throw Error(); } } ] ) {
		const { status, field, button } = fixture( clipboard );
		await button.click();
		assert.ok( field.focused && field.selected );
		assert.equal( status.textContent, 'Use keyboard' );
	}
} );

test( 'ignores fields outside the admin checklist', () => {
	const { button } = fixture( {}, false );
	assert.equal( button.hidden, true );
	assert.equal( button.click, undefined );
} );
