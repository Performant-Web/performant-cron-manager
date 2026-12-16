<?php
/**
 * Maps a cron hook to who handles it (SPEC §9 component 2, §8 F2).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;

/**
 * Resolves hook -> callbacks -> files -> owner, by reflection. Never calls a callback.
 */
final class OwnerResolver {

	/**
	 * Owners found so far in this request, by hook.
	 *
	 * @var array<string, array{type: string, slug: string, label: string, also: list<string>}>
	 */
	private array $cache = array();

	/**
	 * Plugin file => name, read on first use.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $plugin_names = null;

	/**
	 * Who handles this hook. Core wins when any callback is core's: core hooks only hooks it defines,
	 * so a plugin that also hooks one doesn't make it the plugin's (#226). Otherwise a plugin, theme
	 * or mu-plugin beats unknown. `also` lists the other owners' labels, once each, in callback order.
	 *
	 * @param string $hook Hook name.
	 * @return array{type: string, slug: string, label: string, also: list<string>}
	 */
	public function resolve( string $hook ): array {
		if ( isset( $this->cache[ $hook ] ) ) {
			return $this->cache[ $hook ];
		}

		$owners = array();
		foreach ( $this->callbacks( $hook ) as $callback ) {
			$owners[] = $this->owner_for_file( $this->file_of( $callback ) );
		}

		$owner = $owners ? $this->main_owner( $owners ) : $this->owner(
			'orphaned',
			'',
			__( 'Orphaned: nothing handles this event', 'performant-cron-manager' )
		);
		$owner = $this->filter_label( $owner, $hook );

		$this->cache[ $hook ] = $owner + array( 'also' => $this->others( $owners, $owner ) );
		return $this->cache[ $hook ];
	}

	/**
	 * The owner that counts among several: core first, then a plugin, theme or mu-plugin, then the first.
	 *
	 * @param non-empty-list<array{type: string, slug: string, label: string}> $owners One per callback.
	 * @return array{type: string, slug: string, label: string}
	 */
	private function main_owner( array $owners ): array {
		foreach ( array( array( 'core' ), array( 'plugin', 'theme', 'mu-plugin' ) ) as $types ) {
			foreach ( $owners as $candidate ) {
				if ( in_array( $candidate['type'], $types, true ) ) {
					return $candidate;
				}
			}
		}
		return $owners[0];
	}

	/**
	 * Labels of the owners other than the main one, once each, in callback order.
	 *
	 * @param list<array{type: string, slug: string, label: string}> $owners One per callback.
	 * @param array{type: string, slug: string, label: string}       $main   The main owner.
	 * @return list<string>
	 */
	private function others( array $owners, array $main ): array {
		$also = array();
		foreach ( $owners as $candidate ) {
			if ( $candidate['type'] !== $main['type'] || $candidate['slug'] !== $main['slug'] ) {
				$also[ $candidate['label'] ] = true;
			}
		}
		return array_map( 'strval', array_keys( $also ) );
	}

	/**
	 * Let developers rename the owner label (SPEC §9). Type and slug stay ours: filters and status use them.
	 *
	 * @param array{type: string, slug: string, label: string} $owner Owner.
	 * @param string                                           $hook  Hook name.
	 * @return array{type: string, slug: string, label: string}
	 */
	private function filter_label( array $owner, string $hook ): array {
		/**
		 * Filters the owner label shown for a cron hook.
		 *
		 * @param string                                           $label Label, such as "Plugin: WooCommerce".
		 * @param string                                           $hook  Hook name.
		 * @param array{type: string, slug: string, label: string} $owner The resolved owner.
		 */
		$label = apply_filters( 'perfcron_owner_resolved', $owner['label'], $hook, $owner );
		// A third-party filter can return anything, whatever the docblock promises.
		if ( is_string( $label ) && '' !== $label ) { // @phpstan-ignore function.alreadyNarrowedType
			$owner['label'] = $label;
		}
		return $owner;
	}

	/**
	 * Classify a source file by where it lives.
	 *
	 * @param string $file Absolute path ('' when unknown).
	 * @return array{type: string, slug: string, label: string}
	 */
	public function owner_for_file( string $file ): array {
		$file = wp_normalize_path( $file );

		$slug = $this->first_segment_under( $file, WP_PLUGIN_DIR );
		if ( null !== $slug ) {
			/* translators: %s: plugin name. */
			return $this->owner( 'plugin', $slug, sprintf( __( 'Plugin: %s', 'performant-cron-manager' ), $this->plugin_name( $slug ) ) );
		}
		$slug = $this->first_segment_under( $file, WPMU_PLUGIN_DIR );
		if ( null !== $slug ) {
			/* translators: %s: must-use plugin file or folder. */
			return $this->owner( 'mu-plugin', $slug, sprintf( __( 'Must-use plugin: %s', 'performant-cron-manager' ), $slug ) );
		}
		$slug = $this->first_segment_under( $file, get_theme_root() );
		if ( null !== $slug ) {
			$theme = wp_get_theme( $slug );
			/* translators: %s: theme name. */
			return $this->owner( 'theme', $slug, sprintf( __( 'Theme: %s', 'performant-cron-manager' ), $theme->exists() ? (string) $theme->get( 'Name' ) : $slug ) );
		}
		foreach ( array( ABSPATH . 'wp-includes/', ABSPATH . 'wp-admin/' ) as $core_dir ) {
			if ( str_starts_with( $file, wp_normalize_path( $core_dir ) ) ) {
				return $this->owner( 'core', '', __( 'WordPress core', 'performant-cron-manager' ) );
			}
		}
		return $this->owner( 'unknown', '', __( 'Unknown', 'performant-cron-manager' ) );
	}

	/**
	 * The value the run log stores for an owner: its slug, else its type (TickRecorder, SafeRunner).
	 *
	 * @param array{type: string, slug: string, label: string} $owner Owner from resolve().
	 */
	public static function stored( array $owner ): string {
		return substr( '' !== $owner['slug'] ? $owner['slug'] : $owner['type'], 0, 191 );
	}

	/**
	 * Labels for owners as the run log stores them, the same as Events shows (#230): a type gets
	 * its label, a slug its plugin, must-use plugin or theme label when one is installed, otherwise
	 * the slug as stored. The installed plugins are read fresh: a log page is not a cron request.
	 *
	 * @param array<int, string> $stored Stored owner values.
	 * @return array<string, string> Label by stored value ('' stays '').
	 */
	public function stored_labels( array $stored ): array {
		$this->plugin_names = null;
		$types              = array(
			'core'     => __( 'WordPress core', 'performant-cron-manager' ),
			'orphaned' => __( 'Orphaned: nothing handles this event', 'performant-cron-manager' ),
			'unknown'  => __( 'Unknown', 'performant-cron-manager' ),
		);
		$labels             = array();
		foreach ( array_unique( $stored ) as $value ) {
			$labels[ $value ] = $types[ $value ] ?? $this->slug_label( $value );
		}
		return $labels;
	}

	/**
	 * Label for a stored slug: the plugin, must-use plugin or theme that has it, else the slug.
	 *
	 * @param string $slug Stored slug.
	 */
	private function slug_label( string $slug ): string {
		if ( '' === $slug || str_contains( $slug, '/' ) || str_contains( $slug, '..' ) ) {
			return $slug;
		}
		if ( $this->is_plugin_slug( $slug ) ) {
			/* translators: %s: plugin name. */
			return sprintf( __( 'Plugin: %s', 'performant-cron-manager' ), $this->plugin_name( $slug ) );
		}
		if ( file_exists( trailingslashit( WPMU_PLUGIN_DIR ) . $slug ) ) {
			/* translators: %s: must-use plugin file or folder. */
			return sprintf( __( 'Must-use plugin: %s', 'performant-cron-manager' ), $slug );
		}
		$theme = wp_get_theme( $slug );
		if ( $theme->exists() ) {
			/* translators: %s: theme name. */
			return sprintf( __( 'Theme: %s', 'performant-cron-manager' ), (string) $theme->get( 'Name' ) );
		}
		return $slug;
	}

	/**
	 * Whether an installed plugin has this folder or single-file name.
	 *
	 * @param string $slug Plugin folder or single-file name.
	 */
	private function is_plugin_slug( string $slug ): bool {
		$this->plugin_name( $slug );
		return isset( $this->plugin_names[ $slug ] );
	}

	/**
	 * Build an owner record.
	 *
	 * @param string $type  Owner type.
	 * @param string $slug  Folder or file name.
	 * @param string $label Human label.
	 * @return array{type: string, slug: string, label: string}
	 */
	private function owner( string $type, string $slug, string $label ): array {
		return array(
			'type'  => $type,
			'slug'  => $slug,
			'label' => $label,
		);
	}

	/**
	 * The first path segment of $file below $root, or null when it isn't below it.
	 *
	 * @param string $file Normalised file path.
	 * @param string $root Directory.
	 */
	private function first_segment_under( string $file, string $root ): ?string {
		$prefix = trailingslashit( wp_normalize_path( $root ) );
		if ( '' === $file || ! str_starts_with( $file, $prefix ) ) {
			return null;
		}
		$segment = strtok( substr( $file, strlen( $prefix ) ), '/' );
		return false === $segment ? null : $segment;
	}

	/**
	 * Plugin name from its header; falls back to the folder name.
	 *
	 * @param string $slug Plugin folder or single-file name.
	 */
	private function plugin_name( string $slug ): string {
		if ( null === $this->plugin_names ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$this->plugin_names = array();
			foreach ( get_plugins() as $path => $data ) {
				$this->plugin_names[ strtok( $path, '/' ) ?: $path ] = $data['Name'] ?? $path; // phpcs:ignore Universal.Operators.DisallowShortTernary
			}
		}
		return '' !== ( $this->plugin_names[ $slug ] ?? '' ) ? $this->plugin_names[ $slug ] : $slug;
	}

	/**
	 * Every callback registered on a hook, at any priority.
	 *
	 * @param string $hook Hook name.
	 * @return array<int, mixed>
	 */
	private function callbacks( string $hook ): array {
		global $wp_filter;
		$list = array();
		// Another plugin can put anything in $wp_filter; only a WP_Hook has ->callbacks.
		if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return $list;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority ) {
			foreach ( $priority as $registered ) {
				$list[] = $registered['function'];
			}
		}
		return $list;
	}

	/**
	 * Source file of a callback ('' when it can't be reflected, such as an undefined function).
	 *
	 * @param mixed $callback Function name, closure, array, "Class::method" or invokable object.
	 */
	private function file_of( mixed $callback ): string {
		try {
			if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$method = new ReflectionMethod( $callback[0], (string) $callback[1] );
				return (string) $method->getFileName();
			}
			if ( is_object( $callback ) && ! ( $callback instanceof \Closure ) ) {
				return (string) ( new ReflectionMethod( $callback, '__invoke' ) )->getFileName();
			}
			if ( is_string( $callback ) || $callback instanceof \Closure ) {
				return (string) ( new ReflectionFunction( $callback ) )->getFileName();
			}
		} catch ( ReflectionException ) {
			return '';
		}
		return '';
	}
}
