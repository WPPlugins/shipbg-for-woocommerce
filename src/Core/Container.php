<?php
/**
 * Container file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Simple service container for dependency injection
 */
class Container {

	/**
	 * Services
	 *
	 * @var array<string, array{factory: callable, singleton: bool}>
	 */
	private $services = array();

	/**
	 * Singletons
	 *
	 * @var array<string, mixed>
	 */
	private $singletons = array();

	/**
	 * Register a service
	 *
	 * @param string   $id       Service ID.
	 * @param callable $factory  Factory function.
	 * @param bool     $singleton Whether to cache the instance.
	 *
	 * @return void
	 */
	public function register( $id, $factory, $singleton = true ) {
		$this->services[ $id ] = array(
			'factory'   => $factory,
			'singleton' => $singleton,
		);
	}

	/**
	 * Get a service.
	 *
	 * @param string $id Service ID.
	 *
	 * @throws \Exception If service not found.
	 *
	 * @return mixed
	 */
	public function get( $id ) {
		if ( ! isset( $this->services[ $id ] ) ) {
			throw new \Exception( esc_html( "Service '{$id}' not found in container." ) );
		}

		$service = $this->services[ $id ];

		if ( $service['singleton'] ) {
			if ( ! isset( $this->singletons[ $id ] ) ) {
				$this->singletons[ $id ] = call_user_func( $service['factory'], $this );
			}
			return $this->singletons[ $id ];
		}

		return call_user_func( $service['factory'], $this );
	}

	/**
	 * Check if service exists
	 *
	 * @param string $id Service ID.
	 *
	 * @return bool
	 */
	public function has( $id ) {
		return isset( $this->services[ $id ] );
	}
}
