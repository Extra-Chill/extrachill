/** @jest-environment jsdom */
/* global beforeAll, expect, jest, test */

beforeAll( () => {
	global.ecUsersEmailTypo = {
		domains: { 'gmail.con': 'gmail.com' },
		label: 'Did you mean %s?',
	};
	require( '../../assets/js/email-typo' );
} );

function mount( email ) {
	document.body.innerHTML = `<form>
		<input type="email" name="email" required data-ec-email-typo>
		<span aria-live="polite" data-ec-email-typo-hint></span>
	</form>`;
	const input = document.querySelector( 'input' );
	input.value = email;
	input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	return input;
}

test( 'accepting the suggestion updates the input but does not submit', () => {
	const input = mount( 'Guest+tag@GMAIL.CON' );
	const submit = jest.fn();
	input.form.addEventListener( 'submit', submit );
	const hint = document.querySelector( 'button' );
	expect( hint.textContent ).toBe( 'Did you mean Guest+tag@gmail.com?' );
	hint.click();
	expect( input.value ).toBe( 'Guest+tag@gmail.com' );
	expect( document.querySelector( 'button' ) ).toBeNull();
	expect( submit ).not.toHaveBeenCalled();
} );

test( 'submitting without accepting preserves the typed address', () => {
	const input = mount( 'guest@gmail.con' );
	const submit = jest.fn( ( event ) => {
		event.preventDefault();
		expect( new FormData( event.target ).get( 'email' ) ).toBe(
			'guest@gmail.con'
		);
	} );
	input.form.addEventListener( 'submit', submit );
	input.form.dispatchEvent(
		new Event( 'submit', { bubbles: true, cancelable: true } )
	);
	expect( submit ).toHaveBeenCalledTimes( 1 );
} );

test( 'a valid company domain does not get a hint', () => {
	mount( 'guest@company.co' );
	expect( document.querySelector( 'button' ) ).toBeNull();
} );
