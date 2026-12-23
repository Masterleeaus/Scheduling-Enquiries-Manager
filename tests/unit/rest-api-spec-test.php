<?php
/**
 * The REST API spec (docs/api/openapi.json) matches the routes the plugin registers (TZSEM_REST_API::routes()).
 * Pure PHP, no WordPress needed: php tests/unit/rest-api-spec-test.php
 * Exits 1 if any check fails.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
$repo = dirname( __DIR__, 2 );
require_once $repo . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-rest-api.php';

$fails  = 0;
$passes = 0;
$check  = function ( $ok, $name, $detail = '' ) use ( &$fails, &$passes ) {
	if ( $ok ) {
		++$passes;
	} else {
		++$fails;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
};

$spec = json_decode( (string) file_get_contents( $repo . '/docs/api/openapi.json' ), true );
$check( is_array( $spec ) && isset( $spec['openapi'], $spec['paths'], $spec['components'] ), 'docs/api/openapi.json is valid JSON with paths and components' );
$spec  = is_array( $spec ) ? $spec : array( 'paths' => array(), 'components' => array() );
$check( 0 === strpos( (string) ( $spec['servers'][0]['url'] ?? '' ), '{site}/wp-json/' . TZSEM_REST_API::NS ), 'the spec server is the tzsem/v1 namespace', (string) ( $spec['servers'][0]['url'] ?? '' ) );

// Code paths in OpenAPI form: (?P<id>\d+) becomes {id}.
$code = array();
foreach ( TZSEM_REST_API::routes() as $path => $endpoints ) {
	$open = preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $path );
	foreach ( $endpoints as $endpoint ) {
		foreach ( explode( ',', (string) $endpoint['methods'] ) as $method ) {
			$code[ $open ][ strtolower( trim( $method ) ) ] = $endpoint;
		}
	}
}
$spec_ops = array();
foreach ( $spec['paths'] as $path => $ops ) {
	foreach ( $ops as $method => $op ) {
		$spec_ops[ $path ][ $method ] = $op;
	}
}
$code_keys = array();
foreach ( $code as $p => $ms ) { foreach ( $ms as $m => $e ) { $code_keys[] = strtoupper( $m ) . ' ' . $p; } }
$spec_keys = array();
foreach ( $spec_ops as $p => $ms ) { foreach ( $ms as $m => $e ) { $spec_keys[] = strtoupper( $m ) . ' ' . $p; } }
sort( $code_keys );
sort( $spec_keys );
$check( $code_keys === $spec_keys, 'every registered route and method is in the spec, and nothing else', 'code: ' . implode( ', ', array_diff( $code_keys, $spec_keys ) ) . ' | spec: ' . implode( ', ', array_diff( $spec_keys, $code_keys ) ) );

foreach ( $code as $path => $methods ) {
	foreach ( $methods as $method => $endpoint ) {
		$op = $spec_ops[ $path ][ $method ] ?? null;
		if ( ! is_array( $op ) ) {
			continue;
		}
		$label  = strtoupper( $method ) . ' ' . $path;
		$params = array();
		foreach ( (array) ( $op['parameters'] ?? array() ) as $param ) {
			$params[ $param['name'] ] = $param;
		}
		$args = isset( $endpoint['args'] ) ? array_keys( $endpoint['args'] ) : array();
		sort( $args );
		$names = array_keys( $params );
		sort( $names );
		$check( $args === $names, $label . ': spec parameters match the route arguments', implode( ',', $args ) . ' vs ' . implode( ',', $names ) );
		foreach ( (array) ( $endpoint['args'] ?? array() ) as $name => $arg ) {
			$schema = $params[ $name ]['schema'] ?? array();
			$same   = ( $schema['type'] ?? null ) === ( $arg['type'] ?? null ) && ( $schema['enum'] ?? null ) === ( $arg['enum'] ?? null ) &&
				( $schema['minimum'] ?? null ) === ( $arg['minimum'] ?? null ) && ( $schema['maximum'] ?? null ) === ( $arg['maximum'] ?? null );
			$check( $same, $label . ': ' . $name . ' has the same type and limits in code and spec' );
		}
		$responses = array_map( 'strval', array_keys( (array) ( $op['responses'] ?? array() ) ) );
		$check( ! array_diff( array( '200', '400', '401', '403' ), $responses ), $label . ': documents 200, 400, 401 and 403', implode( ',', $responses ) );
		if ( false !== strpos( $path, '{id}' ) ) {
			$check( in_array( '404', $responses, true ), $label . ': documents 404 for another business or an unknown id' );
		}
	}
}

// Every $ref points at something defined.
$refs = array();
array_walk_recursive( $spec, function ( $value, $key ) use ( &$refs ) {
	if ( '$ref' === $key ) {
		$refs[] = $value;
	}
} );
$missing = array();
foreach ( array_unique( $refs ) as $ref ) {
	$parts = explode( '/', substr( (string) $ref, 2 ) );
	$node  = $spec;
	foreach ( $parts as $part ) {
		if ( ! is_array( $node ) || ! array_key_exists( $part, $node ) ) {
			$missing[] = $ref;
			break;
		}
		$node = $node[ $part ];
	}
}
$check( array() === $missing, 'every $ref in the spec resolves', implode( ', ', $missing ) );

// The human guide names every route.
$guide = (string) @file_get_contents( $repo . '/docs/API.md' );
$absent = array();
foreach ( $code_keys as $key ) {
	if ( false === strpos( $guide, $key ) ) {
		$absent[] = $key;
	}
}
$check( '' !== $guide && array() === $absent, 'docs/API.md lists every route', implode( ', ', $absent ) );

echo "Summary (rest-api-spec): $passes passed, $fails failed\n";
exit( $fails > 0 ? 1 : 0 );
