const fs = require( 'node:fs' );

const target = process.argv[ process.argv.length - 1 ];
fs.appendFileSync( process.env.KNOWLEDGE_BASE_TEST_LOG, target + '\n' );
if ( target === process.env.KNOWLEDGE_BASE_FAIL_TARGET ) {
	process.exitCode = 1;
}
