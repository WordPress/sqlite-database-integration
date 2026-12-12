<?php
/**
 * Model Playground's lazy wpdb replacement during WordPress bootstrap.
 *
 * @see https://github.com/WordPress/wordpress-playground/blob/trunk/packages/playground/wordpress/src/sqlite-preload-loader.ts
 */
class WP_SQLite_Test_Lazy_Loader {

	/**
	 * @var string
	 */
	private $dropin_path;

	public function __construct( $dropin_path ) {
		$this->dropin_path = $dropin_path;
	}

	public function __call( $name, $arguments ) {
		return call_user_func_array( array( $this->load(), $name ), $arguments );
	}

	public function __get( $name ) {
		return $this->load()->$name;
	}

	public function __set( $name, $value ) {
		$this->load()->$name = $value;
	}

	private function load() {
		require_once $this->dropin_path;
		if ( $GLOBALS['wpdb'] === $this ) {
			throw new RuntimeException( 'The SQLite drop-in did not replace the lazy wpdb loader.' );
		}
		return $GLOBALS['wpdb'];
	}
}

// Match Playground's preload when PHP has no MySQL extension.
if ( ! function_exists( 'mysqli_connect' ) ) {
	function mysqli_connect() {
		throw new RuntimeException( 'The lazy SQLite loader must not connect to MySQL.' );
	}
}
