import { wpEvalWithData } from './wp-cli';

/**
 * Snapshot a set of wp_options, run a callback, then restore them.
 * Useful at describe-scope to flip Hezarfen feature flags (TC field,
 * contracts, etc.) for one test group without leaking state across
 * the rest of the suite. wp-cli is synchronous so we don't need to
 * await anything here.
 *
 * Each helper handles all its keys in a single wp-cli process: these run
 * in most specs' beforeAll/afterAll, and again whenever a failure restarts
 * the worker, so one process per key added up to minutes per CI run.
 */
export function snapshotOptions( keys: string[] ): Record< string, string > {
	if ( ! keys.length ) return {};
	// Same reading as `wp option get`: a missing option is '', arrays and
	// objects come back as their var_export(), scalars as plain text.
	const out = wpEvalWithData(
		`
			$snapshot = array();
			foreach ( $data as $key ) {
				$value = get_option( $key );
				if ( false === $value ) {
					$snapshot[ $key ] = '';
				} elseif ( is_array( $value ) || is_object( $value ) ) {
					$snapshot[ $key ] = var_export( $value, true );
				} else {
					$snapshot[ $key ] = (string) $value;
				}
			}
			echo wp_json_encode( $snapshot );
		`,
		keys
	);
	const lines = out.split( '\n' ).filter( ( line ) => line.trim() );
	return JSON.parse( lines[ lines.length - 1 ] ) as Record< string, string >;
}

export function applyOptions( options: Record< string, string > ): void {
	if ( ! Object.keys( options ).length ) return;
	wpEvalWithData(
		`foreach ( $data as $key => $value ) { update_option( $key, $value ); }`,
		options
	);
}

export function restoreOptions(
	snapshot: Record< string, string >
): void {
	if ( ! Object.keys( snapshot ).length ) return;
	wpEvalWithData(
		`
			foreach ( $data as $key => $value ) {
				if ( '' === $value ) {
					delete_option( $key );
				} else {
					update_option( $key, $value );
				}
			}
		`,
		snapshot
	);
}
