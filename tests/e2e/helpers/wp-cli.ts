import { execFileSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import path from 'node:path';

/**
 * Locate the LocalWP ssh-entry script that matches the WordPress public root,
 * so we can run wp-cli with the same PATH/env that LocalWP would use in its
 * shell. Mirrors the matching done by ~/.localwp-shell.zsh.
 */
function findSshEntry( wpPublicRoot: string ): string | null {
	const sshEntryDir = path.join(
		homedir(),
		'Library',
		'Application Support',
		'Local',
		'ssh-entry'
	);
	if ( ! existsSync( sshEntryDir ) ) return null;

	const siteRoot = path.resolve( wpPublicRoot, '..', '..' );
	const candidates = readdirSync( sshEntryDir ).filter( ( f ) =>
		f.endsWith( '.sh' )
	);
	for ( const file of candidates ) {
		const full = path.join( sshEntryDir, file );
		const content = readFileSync( full, 'utf8' );
		const match = content.match( /^cd\s+["']?(.+?)["']?\s*$/m );
		if ( ! match ) continue;
		const cdPath = match[ 1 ].replace( /\/+$/, '' );
		if (
			cdPath === wpPublicRoot ||
			cdPath.startsWith( siteRoot + '/' ) ||
			cdPath === siteRoot
		) {
			return full;
		}
	}
	return null;
}

/**
 * Pull the `export FOO=...` lines out of an ssh-entry script and turn them
 * into an env dictionary we can inject when we spawn wp-cli.
 */
function envFromSshEntry( sshEntryPath: string ): Record< string, string > {
	const content = readFileSync( sshEntryPath, 'utf8' );
	const env: Record< string, string > = {
		PATH: process.env.PATH || '',
		HOME: process.env.HOME || homedir(),
	};
	const lines = content.split( '\n' );
	for ( const raw of lines ) {
		const line = raw.trim();
		if ( ! line.startsWith( 'export ' ) ) continue;
		const stripped = line.slice( 'export '.length );
		const eq = stripped.indexOf( '=' );
		if ( eq < 0 ) continue;
		const key = stripped.slice( 0, eq ).trim();
		let value = stripped.slice( eq + 1 ).trim();
		if (
			( value.startsWith( '"' ) && value.endsWith( '"' ) ) ||
			( value.startsWith( "'" ) && value.endsWith( "'" ) )
		) {
			value = value.slice( 1, -1 );
		}
		// Expand variables against the env we're building up — each
		// `export PATH=".../bin:$PATH"` line cumulatively prepends.
		value = value.replace( /\$\{?([A-Z_][A-Z0-9_]*)\}?/gi, ( _, name ) =>
			env[ name ] !== undefined ? env[ name ] : process.env[ name ] || ''
		);
		env[ key ] = value;
	}
	return env;
}

const WP_PUBLIC_ROOT =
	process.env.HEZARFEN_E2E_WP_ROOT ||
	path.resolve( __dirname, '..', '..', '..', '..', '..', '..' );

let cachedEnv: Record< string, string > | null = null;
function wpEnv(): Record< string, string > {
	if ( cachedEnv ) return cachedEnv;
	const sshEntry = findSshEntry( WP_PUBLIC_ROOT );
	if ( sshEntry ) {
		cachedEnv = envFromSshEntry( sshEntry );
		return cachedEnv;
	}

	// Not a LocalWP site. Any checkout that sits inside a WordPress
	// install a system-wide wp-cli can reach — a plain nginx/PHP-FPM
	// vhost, for instance — works just as well, so fall back to the
	// ambient environment instead of refusing to run.
	cachedEnv = {
		PATH: process.env.PATH || '',
		HOME: process.env.HOME || homedir(),
	};
	return cachedEnv;
}

export interface WpCliOptions {
	allowFailure?: boolean;
	stdin?: string;
}

const USE_WP_ENV = process.env.HEZARFEN_E2E_USE_WP_ENV === '1';

/**
 * Run a wp-cli command. Two modes:
 *   - Default: against the LocalWP site this checkout sits in.
 *   - HEZARFEN_E2E_USE_WP_ENV=1: against the @wordpress/env Docker
 *     stack (used in CI). We invoke `npx wp-env run cli wp …`,
 *     redirect wp-env's own progress chatter to stderr, and capture
 *     the actual wp-cli stdout.
 */
export function wp( args: string[], opts: WpCliOptions = {} ): string {
	if ( USE_WP_ENV ) {
		return wpViaWpEnv( args, opts );
	}
	return wpViaLocalWp( args, opts );
}

function wpViaLocalWp( args: string[], opts: WpCliOptions ): string {
	const env = {
		...process.env,
		...wpEnv(),
	};
	try {
		const out = execFileSync( 'wp', args, {
			cwd: WP_PUBLIC_ROOT,
			env,
			encoding: 'utf8',
			input: opts.stdin,
			stdio: opts.stdin
				? [ 'pipe', 'pipe', 'pipe' ]
				: [ 'ignore', 'pipe', 'pipe' ],
		} );
		return out.trim();
	} catch ( e: any ) {
		if ( opts.allowFailure ) {
			return ( e.stdout?.toString?.() || '' ).trim();
		}
		const stderr = e.stderr?.toString?.() || '';
		throw new Error(
			`wp ${ args.join( ' ' ) } failed:\n${ stderr || e.message }`
		);
	}
}

/**
 * Name of wp-env's long-running `cli` container, or null when it cannot be
 * pinned down to exactly one (no docker on PATH, or several wp-env stacks
 * running side by side on a dev machine). Resolved once per worker.
 */
let cachedCliContainer: string | null | undefined;
function wpEnvCliContainer(): string | null {
	if ( cachedCliContainer !== undefined ) return cachedCliContainer;
	cachedCliContainer = null;
	try {
		const names = execFileSync(
			'docker',
			[
				'ps',
				'--filter',
				'label=com.docker.compose.service=cli',
				'--format',
				'{{.Names}}',
			],
			{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
		)
			.split( '\n' )
			.map( ( name ) => name.trim() )
			.filter( Boolean );
		if ( names.length === 1 ) {
			cachedCliContainer = names[ 0 ];
		}
	} catch {
		// Fall through to `wp-env run`.
	}
	return cachedCliContainer;
}

function wpViaWpEnv( args: string[], opts: WpCliOptions ): string {
	// `wp-env run cli` is a `docker compose exec` into the same container,
	// but it boots Node and re-reads the wp-env config on every call — a
	// couple of seconds each, and the suite makes hundreds of calls. Exec
	// into the container directly, as the same user and from the same
	// directory wp-env would use.
	const container = wpEnvCliContainer();
	if ( container ) {
		return runWpCli(
			'docker',
			[
				'exec',
				...( opts.stdin ? [ '-i' ] : [] ),
				'--user',
				`${ process.getuid?.() ?? 1000 }:${ process.getgid?.() ?? 1000 }`,
				'-w',
				'/var/www/html',
				container,
				'wp',
				...args,
			],
			args,
			opts
		);
	}

	// Resolve node_modules/.bin/wp-env directly so we don't go through
	// npm/npx wrappers that prepend "> pkg@x.y.z scriptname" banners
	// to stdout.
	const wpEnvBin = path.resolve(
		__dirname,
		'..',
		'..',
		'..',
		'node_modules',
		'.bin',
		'wp-env'
	);
	return runWpCli(
		wpEnvBin,
		[ 'run', 'cli', '--', 'wp', ...args ],
		args,
		opts
	);
}

function runWpCli(
	bin: string,
	argv: string[],
	args: string[],
	opts: WpCliOptions
): string {
	try {
		const out = execFileSync( bin, argv, {
			encoding: 'utf8',
			input: opts.stdin,
			stdio: opts.stdin
				? [ 'pipe', 'pipe', 'pipe' ]
				: [ 'ignore', 'pipe', 'pipe' ],
		} );
		return stripWpEnvNoise( out ).trim();
	} catch ( e: any ) {
		if ( opts.allowFailure ) {
			return stripWpEnvNoise( e.stdout?.toString?.() || '' ).trim();
		}
		const stderr = e.stderr?.toString?.() || '';
		throw new Error(
			`wp ${ args.join( ' ' ) } (wp-env) failed:\n${ stderr || e.message }`
		);
	}
}

/**
 * Some wp-env versions still leak progress chatter onto stdout
 * (ℹ Starting / ✔ Ran). Drop those lines defensively so callers
 * always see plain wp-cli output.
 */
function stripWpEnvNoise( raw: string ): string {
	return raw
		.split( '\n' )
		.filter( ( line ) => {
			const trimmed = line.trimStart();
			if ( trimmed.startsWith( 'ℹ' ) ) return false;
			if ( trimmed.startsWith( '✔' ) ) return false;
			if ( trimmed.startsWith( 'Starting' ) ) return false;
			if ( trimmed.startsWith( 'Ran ' ) ) return false;
			return true;
		} )
		.join( '\n' );
}

export function wpJson< T = unknown >(
	args: string[],
	opts: WpCliOptions = {}
): T {
	const out = wp( [ ...args, '--format=json' ], opts );
	if ( ! out ) return null as unknown as T;
	return JSON.parse( out ) as T;
}

/**
 * `wp eval` with a JSON payload exposed to the PHP as `$data`. The payload
 * travels base64-encoded, so no value needs escaping for argv or PHP string
 * literals. Lets a helper do in one wp-cli process what would otherwise take
 * one process per item.
 */
export function wpEvalWithData(
	php: string,
	data: unknown,
	opts: WpCliOptions = {}
): string {
	const encoded = Buffer.from( JSON.stringify( data ), 'utf8' ).toString(
		'base64'
	);
	return wp(
		[
			'eval',
			`$data = json_decode( base64_decode( '${ encoded }' ), true );\n${ php }`,
		],
		opts
	);
}
