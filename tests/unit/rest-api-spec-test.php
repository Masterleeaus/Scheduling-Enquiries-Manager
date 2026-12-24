<?php
/**
 * The REST API spec (docs/api/openapi.json) matches the routes the plugin registers (TZSEM_Local_REST_API::definitions()).
 * Pure PHP, no WordPress needed: php tests/unit/rest-api-spec-test.php
 * Exits 1 if any check fails.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
$repo = dirname( __DIR__, 2 );
require_once $repo . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-rest-api.php';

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
$check( (string) ( $spec['servers'][0]['url'] ?? '' ) === '{site}/wp-json/' . TZSEM_Local_REST_API::REST_NAMESPACE, 'the spec server is the canonical management namespace', (string) ( $spec['servers'][0]['url'] ?? '' ) );

// Code paths in OpenAPI form: (?P<id>\d+) becomes {id}.
$code = array();
foreach ( TZSEM_Local_REST_API::definitions() as $path => $definition ) {
	$open = TZSEM_Local_REST_API::BASE . preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $path );
	$code[ $open ][ strtolower( $definition[0] ) ] = array( 'args' => $definition[3], 'permission' => $definition[2] );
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
		$expected_caps = 'can_read' === $endpoint['permission'] ? array( 'tz_sem_access' ) : array( 'tz_sem_access', 'manage_options' );
		$check( $expected_caps === ( $op['x-required-wordpress-capabilities'] ?? array() ), $label . ': permission capabilities match source' );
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
			$same = true;
			foreach ( array( 'type', 'enum', 'minimum', 'maximum', 'default', 'pattern', 'minLength', 'maxLength' ) as $field ) {
				$same = $same && ( $schema[ $field ] ?? null ) === ( $arg[ $field ] ?? null );
			}
			$required = ! empty( $params[ $name ]['required'] );
			if ( 'post' === $method && 'status' === $name ) {
				foreach ( array( 'application/json', 'application/x-www-form-urlencoded' ) as $content_type ) {
					$body = $op['requestBody']['content'][ $content_type ]['schema'] ?? array();
					$check( in_array( 'status', $body['required'] ?? array(), true ) && ( $body['properties']['status'] ?? null ) === $schema, $label . ': status body matches route schema for ' . $content_type );
				}
				$required = true; // query or body, either supplies the required status.
			}
			$check( $same && $required === ! empty( $arg['required'] ), $label . ': ' . $name . ' schema and requiredness match code' );
		}
		$responses = array_map( 'strval', array_keys( (array) ( $op['responses'] ?? array() ) ) );
		$check( ! array_diff( array( '200', '400', '401', '403', '503' ), $responses ), $label . ': documents 200, 400, 401, 403 and 503', implode( ',', $responses ) );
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
