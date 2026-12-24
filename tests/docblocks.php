<?php
/**
 * Require documentation for every runtime class, constant and method.
 *
 * @package WPAgentReadiness
 */

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ABSPATH', __DIR__ . '/' );
$count = 0;
foreach ( glob( dirname( __DIR__ ) . '/src/*.php' ) as $source ) {
	require_once $source;
	$class = new ReflectionClass( 'WPAgentReadiness\\' . basename( $source, '.php' ) );
	foreach ( array_merge( array( $class ), $class->getReflectionConstants(), $class->getMethods() ) as $member ) {
		$comment = $member->getDocComment();
		$name    = $class->getShortName() . '::' . $member->getName();
		if ( ! $comment ) {
			throw new RuntimeException( 'Missing DocBlock for ' . $name );
		}
		if ( $member instanceof ReflectionMethod ) {
			if ( ! str_contains( $comment, '@return ' ) ) {
				throw new RuntimeException( 'Missing @return for ' . $name );
			}
			foreach ( $member->getParameters() as $parameter ) {
				if ( ! preg_match( '/@param [^\n]+\$' . $parameter->getName() . '\b/', $comment ) ) {
					throw new RuntimeException( 'Missing @param for ' . $name . ' $' . $parameter->getName() );
				}
			}
		}
		++$count;
	}
}
printf( "Verified %d runtime DocBlocks.\n", $count );
