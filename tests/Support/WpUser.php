<?php
// phpcs:ignoreFile -- test double: a minimal WP_User.
declare( strict_types=1 );

if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		public int $ID              = 0;
		public string $display_name = '';

		/** @param array<string,mixed> $props */
		public function __construct( array $props = [] ) {
			foreach ( $props as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}
