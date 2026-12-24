/**
 * Runs the real filter-bar-picker.js against a small DOM built like a filter bar
 * with two searchable dropdowns and a plain sort dropdown.
 *
 * Run: node tests/filter-bar-picker.js
 */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const script = fs.readFileSync( path.join( __dirname, '../assets/js/filter-bar-picker.js' ), 'utf8' );

const FILTERS = {
	festival: {
		all: 'All Festivals',
		names: { bonnaroo: 'Bonnaroo', 'lost-lands': 'Lost Lands', 'lost-weekend': 'Lost Weekend', lost: 'Lost' },
	},
	location: {
		all: 'All Locations',
		names: { charleston: 'Charleston', 'north-carolina': 'North Carolina', 'south-carolina': 'South Carolina', ohio: 'Ohio' },
	},
};

let focused = null;

/** The parts of a DOM element the script uses. */
class Element {
	constructor( tagName ) {
		this.tagName = tagName;
		this.id = '';
		this.className = '';
		this.textContent = '';
		this.value = '';
		this.hidden = false;
		this.disabled = false;
		this.children = [];
		this.attributes = {};
		this.listeners = {};
	}
	setAttribute( name, value ) {
		this.attributes[ name ] = String( value );
	}
	getAttribute( name ) {
		return name in this.attributes ? this.attributes[ name ] : null;
	}
	removeAttribute( name ) {
		delete this.attributes[ name ];
	}
	appendChild( child ) {
		child.parentNode = this;
		this.children.push( child );
	}
	replaceChildren() {
		this.children = [];
	}
	addEventListener( type, listener ) {
		( this.listeners[ type ] = this.listeners[ type ] || [] ).push( listener );
	}
	/** Dispatch an event and report whether the browser's default action still happens. */
	fire( type, properties = {} ) {
		let allowed = true;
		const event = { type, preventDefault: () => ( allowed = false ), ...properties };
		( this.listeners[ type ] || [] ).forEach( ( listener ) => listener( event ) );
		return allowed;
	}
	focus() {
		if ( focused !== this ) {
			if ( focused ) {
				focused.fire( 'blur' );
			}
			focused = this;
			this.fire( 'focus' );
		}
	}
	select() {}
	scrollIntoView() {}
}

/** A native select: its value is always one of its options. */
class Select extends Element {
	constructor( options, selected ) {
		super( 'select' );
		this.options = options;
		this.selectedIndex = Math.max( 0, options.findIndex( ( option ) => option.value === selected ) );
		Object.defineProperty( this, 'value', {
			get: () => this.options[ this.selectedIndex ].value,
			set: ( value ) => {
				this.selectedIndex = this.options.findIndex( ( option ) => option.value === value );
			},
		} );
	}
}

const descend = ( element ) => element.children.flatMap( ( child ) => [ child, ...descend( child ) ] );

/** Render the form with server-selected values and run the script. */
function load( selected = {}, extra = {}, searchable = Object.keys( FILTERS ) ) {
	focused = null;
	const form = new Element( 'form' );
	const sort = new Select( [ { value: 'recent', text: 'Recent' }, { value: 'oldest', text: 'Oldest' } ], 'recent' );
	const page = { form, sort, selects: {}, sent: [] };
	sort.onchange = 'native';
	form.requestSubmit = () => page.sent.push( submit( page ) );
	Object.entries( FILTERS ).forEach( ( [ name, { all, names } ] ) => {
		const options = [ { value: '', text: all } ].concat(
			Object.entries( names ).map( ( [ value, text ] ) => ( { value, text } ) ),
			extra[ name ] || []
		);
		const select = new Select( options, selected[ name ] );
		select.id = 'filter-bar-' + name;
		select.setAttribute( 'aria-label', name );
		select.form = form;
		new Element( 'div' ).appendChild( select );
		page.selects[ name ] = select;
	} );

	form.querySelectorAll = ( selector ) => ( selector === '.filter-bar-picker select'
		? searchable.map( ( name ) => page.selects[ name ] )
		: Object.values( page.selects ).concat( sort ) );

	let ready;
	vm.runInNewContext( script, {
		document: {
			addEventListener: ( type, listener ) => ( ready = listener ),
			querySelectorAll: () => [ form ],
			createElement: ( tagName ) => new Element( tagName ),
		},
	} );
	page.start = () => {
		ready();
		Object.entries( page.selects ).forEach( ( [ name, select ] ) => {
			const find = ( role ) => select.parentNode.children.find( ( el ) => el.getAttribute( 'role' ) === role );
			page[ name ] = {
				select,
				input: descend( select.parentNode ).find( ( el ) => el.getAttribute( 'role' ) === 'combobox' ),
				message: find( 'alert' ),
				status: find( 'status' ),
				list: find( 'listbox' ),
			};
		} );
		return page;
	};
	return page;
}

const open = ( selected, extra ) => load( selected, extra ).start();

function type( field, text ) {
	field.input.focus();
	field.input.value = text;
	field.input.fire( 'input' );
}

/** Submit the form; return its query, or null when the script holds it. */
function submit( page ) {
	if ( ! page.form.fire( 'submit' ) ) {
		return null;
	}
	return Object.entries( page.selects ).map( ( [ name, select ] ) => name + '=' + select.value ).join( '&' );
}

const submitters = {
	/** Enter submits only when the field leaves the key alone. */
	Enter: ( page, field ) => ( field.input.fire( 'keydown', { key: 'Enter' } ) ? submit( page ) : null ),
	Button: ( page, field ) => {
		field.input.fire( 'blur' );
		focused = null;
		return submit( page );
	},
};

const listed = ( field ) => ( field.list.hidden ? [] : field.list.children.map( ( option ) => option.textContent ) );

const cases = {
	festival: { exact: [ ' LOST ', 'lost' ], partial: [ 'lands', 'lost-lands' ] },
	location: { exact: [ 'ohio', 'ohio' ], partial: [ 'CHARL', 'charleston' ] },
};

Object.entries( cases ).forEach( ( [ name, { exact, partial } ] ) => {
	const other = name === 'festival' ? 'location' : 'festival';
	const query = ( value ) => ( name === 'festival' ? `festival=${ value }&location=` : `festival=&location=${ value }` );
	Object.entries( submitters ).forEach( ( [ how, send ] ) => {
		const label = `${ name } + ${ how }: `;

		[ exact, partial ].forEach( ( [ text, slug ] ) => {
			const page = open();
			type( page[ name ], text );
			assert.equal( send( page, page[ name ] ), query( slug ), label + text );
			assert.equal( page[ name ].input.value, FILTERS[ name ].names[ slug ], label + 'shows the full name' );
			assert.equal( page[ name ].message.textContent, '' );
		} );

		// Several matches: "o" is in several names of both filters.
		let page = open();
		let field = page[ name ];
		type( field, 'o' );
		assert.equal( send( page, field ), null, label + 'several matches hold the submit' );
		assert.match( field.message.textContent, /^“o” matches \d names\. Pick one from the list\.$/ );
		assert.equal( field.input.getAttribute( 'aria-invalid' ), 'true' );
		assert.equal( field.input.getAttribute( 'aria-describedby' ), field.message.id );
		assert.equal( focused, field.input, label + 'focus returns to the field' );
		assert.ok( listed( field ).length > 1, label + 'the choices are open' );
		assert.equal( page[ other ].message.textContent, '', label + 'only that field is flagged' );
		field.list.children[ 0 ].fire( 'click' );
		assert.equal( field.message.textContent, '', label + 'picking clears the message' );
		assert.equal( field.input.getAttribute( 'aria-invalid' ), null );
		assert.equal( page.sent.length, 1, label + 'picking applies the filter' );
		assert.notEqual( page.sent[ 0 ], null );

		// No match never falls back to the filter that was active on load.
		page = open( { [ name ]: exact[ 1 ] } );
		field = page[ name ];
		type( field, 'zzz' );
		assert.equal( send( page, field ), null, label + 'no match holds the submit' );
		assert.match( field.message.textContent, /^No match for “zzz”\./ );
		assert.equal( field.list.hidden, true );

		// An empty field means "All", with or without an earlier selection.
		page = open();
		assert.equal( send( page, page[ name ] ), query( '' ), label + 'untouched' );
		page = open( { [ name ]: exact[ 1 ] } );
		type( page[ name ], '  ' );
		assert.equal( send( page, page[ name ] ), query( '' ), label + 'cleared' );

		// The name selected by the server shows on load and submits unchanged.
		page = open( { [ name ]: partial[ 1 ] } );
		assert.equal( page[ name ].input.value, FILTERS[ name ].names[ partial[ 1 ] ], label + 'preselected' );
		assert.equal( page[ other ].input.value, '' );
		assert.equal( send( page, page[ name ] ), query( partial[ 1 ] ), label + 'preselected submits' );
	} );
} );
console.log( 'PASS: Enter and the submit button resolve typed text in both filters' );

// Both filters resolve together, and each problem gets its own message.
let page = open();
type( page.festival, 'bonn' );
type( page.location, 'south' );
assert.equal( submit( page ), 'festival=bonnaroo&location=south-carolina' );
type( page.festival, 'zzz' );
type( page.location, 'carolina' );
assert.equal( submit( page ), null );
assert.notEqual( page.festival.message.textContent, '' );
assert.notEqual( page.location.message.textContent, '' );
assert.equal( focused, page.festival.input, 'focus goes to the first problem' );
console.log( 'PASS: both filters together' );

// One visible, labeled field replaces the select, which stays the submitted control.
page = load();
assert.equal( page.selects.festival.hidden, false, 'the dropdown shows without the script' );
page.start();
let { input, list, select, status } = page.festival;
assert.equal( select.hidden, true );
assert.equal( input.getAttribute( 'aria-label' ), 'festival' );
assert.equal( input.name, undefined, 'the text field adds no query parameter' );
assert.equal( input.placeholder, 'All Festivals' );
assert.equal( input.getAttribute( 'aria-controls' ), list.id );

// Mouse: open, see every name, pick one.
input.fire( 'click' );
assert.deepEqual( listed( page.festival ), [ 'All Festivals', 'Bonnaroo', 'Lost Lands', 'Lost Weekend', 'Lost' ] );
assert.equal( list.fire( 'mousedown' ), false, 'pressing the list keeps focus in the field' );
list.children[ 1 ].fire( 'click' );
assert.deepEqual( page.sent, [ 'festival=bonnaroo&location=' ] );

// Keyboard: arrows move, Enter picks and applies, Escape closes.
const press = ( key ) => input.fire( 'keydown', { key } );
type( page.festival, 'LOST' );
assert.deepEqual( listed( page.festival ), [ 'Lost Lands', 'Lost Weekend', 'Lost' ] );
assert.equal( status.textContent, '3 names found.' );
assert.equal( input.getAttribute( 'aria-expanded' ), 'true' );
press( 'ArrowDown' );
press( 'ArrowDown' );
assert.equal( input.getAttribute( 'aria-activedescendant' ), list.children[ 1 ].id );
assert.equal( list.children[ 1 ].getAttribute( 'aria-selected' ), 'true' );
assert.equal( list.children[ 0 ].getAttribute( 'aria-selected' ), 'false' );
assert.equal( press( 'Enter' ), false, 'Enter on a highlighted name picks it' );
assert.deepEqual( page.sent.slice( 1 ), [ 'festival=lost-weekend&location=' ], 'and submits once' );
assert.equal( input.value, 'Lost Weekend' );
assert.equal( input.getAttribute( 'aria-expanded' ), 'false' );
assert.equal( input.getAttribute( 'aria-activedescendant' ), null );
assert.equal( submitters.Enter( page, page.festival ), 'festival=lost-weekend&location=' );
press( 'ArrowUp' );
assert.equal( list.hidden, false );
assert.equal( input.getAttribute( 'aria-activedescendant' ), list.children[ 4 ].id );
press( 'Escape' );
assert.equal( list.hidden, true );
assert.equal( input.value, 'Lost Weekend' );
console.log( 'PASS: mouse, keyboard and screen reader state' );

// Two places can share a name: typing it asks, picking one keeps that one.
page = open( {}, { location: [ { value: 'ohio-2', text: 'Ohio' } ] } );
type( page.location, 'ohio' );
assert.equal( submit( page ), null );
page.location.list.children[ 1 ].fire( 'click' );
assert.deepEqual( page.sent, [ 'festival=&location=ohio-2' ] );

// Other dropdowns in the bar go through the same check instead of skipping it.
page = open();
type( page.festival, 'zzz' );
page.sort.onchange();
assert.deepEqual( page.sent, [ null ], 'unresolved text holds a sort change' );
type( page.festival, 'bonn' );
page.sort.onchange();
assert.equal( page.sent[ 1 ], 'festival=bonnaroo&location=' );
console.log( 'PASS: shared names and other dropdowns' );

// Only opted-in dropdowns change; a bar without any keeps its own handlers.
page = load( {}, {}, [ 'festival' ] ).start();
assert.equal( page.selects.location.hidden, false );
assert.equal( page.location.input, undefined );
page = load( {}, {}, [] ).start();
assert.equal( page.selects.festival.hidden, false );
assert.equal( page.sort.onchange, 'native' );
assert.deepEqual( page.form.listeners, {} );
console.log( 'PASS: opt-in only' );
