/** Generate the Sass breakpoint partial from tokens.json. */
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';

const project = fileURLToPath( new URL( '../', import.meta.url ) );
const tokens = JSON.parse( readFileSync( resolve( project, 'tokens.json' ), 'utf8' ) );
const output = [
	'// Generated from tokens.json. Do not edit directly.',
	...Object.entries( tokens.categories.breakpoint ).flatMap( ( [ name, { value } ] ) => [
		`$${ name }: ${ value };`,
		`$${ name }-below: ${ parseInt( value, 10 ) - 1 }px;`,
	] ),
	'',
].join( '\n' );

const outFlag = process.argv.indexOf( '--out' );
if ( outFlag !== -1 ) {
	writeFileSync( resolve( project, process.argv[ outFlag + 1 ] ), output );
} else {
	process.stdout.write( output );
}
