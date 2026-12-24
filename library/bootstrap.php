<?php
// The only file a plugin includes. Every copy registers itself, and on plugins_loaded the newest one is loaded.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Defined by whichever copy loads first, for all of them, so it stays small and never changes shape.
if ( ! class_exists( 'UnleashWP_Fields_Versions', false ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- shared across UnleashWP plugins
	final class UnleashWP_Fields_Versions {

		private static ?UnleashWP_Fields_Versions $instance = null;

		/** @var array<string,string> version => load.php */
		private array $copies = array();

		private ?string $loaded = null;

		private bool $hooked = false;

		public static function instance(): UnleashWP_Fields_Versions {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		public function register( string $version, string $load ): void {
			// A copy whose version cannot be compared could win against any other, so it is skipped.
			if ( 1 !== preg_match( '/^\d+(\.\d+)*$/D', $version ) || isset( $this->copies[ $version ] ) ) {
				return;
			}
			$this->copies[ $version ] = $load;
		}

		public function latest(): ?string {
			$latest = null;
			foreach ( array_keys( $this->copies ) as $version ) {
				$version = (string) $version;
				if ( null === $latest || version_compare( $version, $latest, '>' ) ) {
					$latest = $version;
				}
			}
			return $latest;
		}

		public function load(): void {
			$latest = $this->latest();
			if ( null !== $this->loaded || null === $latest ) {
				return;
			}
			$this->loaded = $latest;
			require_once $this->copies[ $latest ];
		}

		// A copy that arrives late (a theme) loads at once if none has.
		public function hook(): void {
			if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) ) {
				$this->load();
				return;
			}
			if ( ! $this->hooked && function_exists( 'add_action' ) ) {
				$this->hooked = true;
				add_action( 'plugins_loaded', array( $this, 'load' ), 1 );
			}
		}

		public function loaded(): ?string {
			return $this->loaded;
		}
	}
}

UnleashWP_Fields_Versions::instance()->register( (string) require __DIR__ . '/version.php', __DIR__ . '/load.php' );

UnleashWP_Fields_Versions::instance()->hook();
