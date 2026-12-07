<?php
/**
 * Reads the plugin's register_rest_route() calls straight from the source.
 *
 * The unit suites do not boot WordPress, so there is no live route table to
 * compare the admin "REST API Endpoints Health" list against. This scanner
 * gives the next best thing: every route the code can register, with its
 * HTTP methods and whether it is public, derived from the calls themselves.
 *
 * Only what the diagnostics list needs is resolved: string literals, and the
 * `$rest_base` / `$this->rest_base` pieces a controller concatenates. A route
 * built from anything else is reported under `unresolved` and never counted
 * as registered. Every route in the plugin lives in `storedash/v1`.
 *
 * @package StoreDash\Tests\Admin
 */

final class Registered_Route_Scanner {

	const REST_NAMESPACE = 'storedash/v1';

	/**
	 * @param string $dir Directory to scan (the plugin's inc/).
	 * @return array{routes: array<string, array{methods: string[], public: bool, files: string[]}>, unresolved: string[]}
	 */
	public static function scan( string $dir ): array {
		$routes     = array();
		$unresolved = array();

		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = file_get_contents( $file->getPathname() );
			if ( false === strpos( $source, 'register_rest_route' ) ) {
				continue;
			}
			foreach ( self::calls_in( $source ) as $call_args ) {
				if ( count( $call_args ) < 3 ) {
					continue;
				}
				$path = self::resolve_route( $call_args[1], $source );
				if ( null === $path ) {
					$unresolved[] = $file->getFilename() . ': ' . $call_args[1];
					continue;
				}
				$route = '/' . self::REST_NAMESPACE . '/' . ltrim( $path, '/' );
				if ( ! isset( $routes[ $route ] ) ) {
					$routes[ $route ] = array(
						'methods' => array(),
						'public'  => false,
						'files'   => array(),
					);
				}
				$routes[ $route ]['methods'] = array_values( array_unique( array_merge( $routes[ $route ]['methods'], self::methods_in( $call_args[2] ) ) ) );
				$routes[ $route ]['public']  = $routes[ $route ]['public'] || false !== strpos( $call_args[2], '__return_true' );
				$routes[ $route ]['files'][] = $file->getFilename();
			}
		}

		ksort( $routes );
		return array(
			'routes'     => $routes,
			'unresolved' => $unresolved,
		);
	}

	/**
	 * Top-level arguments (as source text) of every register_rest_route() call.
	 *
	 * @return array<int, string[]>
	 */
	private static function calls_in( string $source ): array {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );
		$calls  = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || 'register_rest_route' !== $tokens[ $i ][1] ) {
				continue;
			}
			$j = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				++$j;
			}
			if ( $j >= $count || '(' !== $tokens[ $j ] ) {
				continue;
			}

			$depth = 0;
			$args  = array( '' );
			for ( ; $j < $count; $j++ ) {
				$token = $tokens[ $j ];
				$text  = is_array( $token ) ? $token[1] : $token;

				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				if ( in_array( $text, array( '(', '[', '{' ), true ) ) {
					++$depth;
					if ( 1 === $depth ) {
						continue; // The call's own opening parenthesis.
					}
				} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
					--$depth;
					if ( 0 === $depth ) {
						break;
					}
				} elseif ( ',' === $text && 1 === $depth ) {
					$args[] = '';
					continue;
				}
				$args[ count( $args ) - 1 ] .= $text;
			}

			$calls[] = array_map( 'trim', $args );
			$i       = $j;
		}

		return $calls;
	}

	/**
	 * Evaluate a route expression made of string literals and rest_base.
	 *
	 * @return string|null Null when the expression uses anything else.
	 */
	private static function resolve_route( string $expression, string $source ) {
		$path = '';
		foreach ( array_map( 'trim', explode( ' . ', $expression ) ) as $piece ) {
			if ( preg_match( "/^'((?:[^'\\\\]|\\\\.)*)'$/", $piece, $m ) ) {
				// Single-quoted PHP string: only \\ and \' are escapes.
				$path .= str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $m[1] );
			} elseif ( in_array( $piece, array( '$rest_base', '$this->rest_base' ), true ) && preg_match( "/rest_base\s*=\s*'([^']+)'/", $source, $m ) ) {
				$path .= $m[1];
			} else {
				return null;
			}
		}
		return $path;
	}

	/**
	 * HTTP methods named by the `'methods' => …` entries of a route definition.
	 *
	 * @return string[]
	 */
	private static function methods_in( string $definition ): array {
		$constants = array(
			'READABLE'   => array( 'GET' ),
			'CREATABLE'  => array( 'POST' ),
			'EDITABLE'   => array( 'POST', 'PUT', 'PATCH' ),
			'DELETABLE'  => array( 'DELETE' ),
			'ALLMETHODS' => array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ),
		);

		$methods = array();
		preg_match_all( "/'methods'\s*=>\s*([^,]+),/", $definition, $matches );
		foreach ( $matches[1] as $value ) {
			if ( preg_match_all( '/WP_REST_Server::([A-Z]+)/', $value, $named ) ) {
				foreach ( $named[1] as $name ) {
					$methods = array_merge( $methods, isset( $constants[ $name ] ) ? $constants[ $name ] : array() );
				}
			}
			if ( preg_match_all( '/\b(GET|POST|PUT|PATCH|DELETE)\b/', $value, $literal ) ) {
				$methods = array_merge( $methods, $literal[1] );
			}
		}
		return array_values( array_unique( $methods ) );
	}
}
