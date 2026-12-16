<?php
/**
 * SPEC §8 F2 / §12 (P3): every event's owner is resolved from its callbacks' files.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers OwnerResolver.
 */
class OwnerResolverTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_owner_hook';

	/**
	 * Resolver under test.
	 *
	 * @var OwnerResolver
	 */
	private OwnerResolver $resolver;

	public function set_up() {
		parent::set_up();
		$this->resolver = new OwnerResolver();
		remove_all_actions( self::HOOK );
	}

	public function test_file_in_a_plugin_folder_is_a_plugin(): void {
		$owner = $this->resolver->owner_for_file( WP_PLUGIN_DIR . '/some-plugin/includes/class.php' );
		$this->assertSame( 'plugin', $owner['type'] );
		$this->assertSame( 'some-plugin', $owner['slug'] );
		$this->assertSame( 'Plugin: some-plugin', $owner['label'] );
	}

	public function test_single_file_plugin_is_a_plugin(): void {
		$owner = $this->resolver->owner_for_file( WP_PLUGIN_DIR . '/solo.php' );
		$this->assertSame( 'plugin', $owner['type'] );
		$this->assertSame( 'solo.php', $owner['slug'] );
	}

	public function test_file_in_mu_plugins_is_a_mu_plugin(): void {
		$owner = $this->resolver->owner_for_file( WPMU_PLUGIN_DIR . '/loader.php' );
		$this->assertSame( 'mu-plugin', $owner['type'] );
		$this->assertSame( 'Must-use plugin: loader.php', $owner['label'] );
	}

	public function test_file_in_a_theme_is_a_theme(): void {
		$owner = $this->resolver->owner_for_file( get_theme_root() . '/some-theme/functions.php' );
		$this->assertSame( 'theme', $owner['type'] );
		$this->assertSame( 'some-theme', $owner['slug'] );
	}

	public function test_wordpress_files_are_core(): void {
		$this->assertSame( 'core', $this->resolver->owner_for_file( ABSPATH . WPINC . '/default-filters.php' )['type'] );
		$this->assertSame( 'core', $this->resolver->owner_for_file( ABSPATH . 'wp-admin/includes/update.php' )['type'] );
	}

	public function test_other_files_are_unknown(): void {
		$this->assertSame( 'unknown', $this->resolver->owner_for_file( '/elsewhere/code.php' )['type'] );
		$this->assertSame( 'unknown', $this->resolver->owner_for_file( '' )['type'] );
	}

	public function test_a_hook_without_callbacks_is_orphaned(): void {
		$owner = $this->resolver->resolve( self::HOOK );
		$this->assertSame( 'orphaned', $owner['type'] );
		$this->assertSame( 'Orphaned: nothing handles this event', $owner['label'] );
	}

	public function test_closure_is_resolved_from_its_file_without_fatal(): void {
		add_action( self::HOOK, static function (): void {} );
		$owner = $this->resolver->resolve( self::HOOK );
		$this->assertSame( $this->resolver->owner_for_file( __FILE__ ) + array( 'also' => array() ), $owner );
	}

	public function test_function_method_static_and_invokable_callbacks_are_resolved(): void {
		$expected  = $this->resolver->owner_for_file( __FILE__ ) + array( 'also' => array() );
		$callbacks = array(
			__NAMESPACE__ . '\\perfcron_test_owner_function',
			array( $this, 'a_method' ),
			array( self::class, 'a_static' ),
			self::class . '::a_static',
			new class() {
				/**
				 * Callback.
				 */
				public function __invoke(): void {}
			},
		);
		foreach ( $callbacks as $callback ) {
			remove_all_actions( self::HOOK );
			add_action( self::HOOK, $callback );
			$this->assertSame( $expected, ( new OwnerResolver() )->resolve( self::HOOK ), 'Callback type: ' . gettype( $callback ) );
		}
	}

	public function test_a_callback_that_cannot_be_reflected_is_unknown_not_orphaned(): void {
		add_action( self::HOOK, 'perfcron_test_missing_function' );
		$this->assertSame( 'unknown', $this->resolver->resolve( self::HOOK )['type'] );
	}

	/**
	 * #226: a hook with a callback in core is core's, whoever else hooks it, in either order.
	 */
	public function test_core_wins_over_a_plugin_on_the_same_hook_in_either_order(): void {
		$plugin = $this->resolver->owner_for_file( __FILE__ );
		$this->assertSame( 'plugin', $plugin['type'] );

		add_action( self::HOOK, 'wp_version_check' );
		add_action( self::HOOK, static function (): void {} );
		$owner = $this->resolver->resolve( self::HOOK );
		$this->assertSame( 'core', $owner['type'] );
		$this->assertSame( 'WordPress core', $owner['label'] );
		$this->assertSame( array( $plugin['label'] ), $owner['also'] );

		remove_all_actions( self::HOOK );
		add_action( self::HOOK, static function (): void {} );
		add_action( self::HOOK, 'wp_version_check' );
		$owner = ( new OwnerResolver() )->resolve( self::HOOK );
		$this->assertSame( 'core', $owner['type'] );
		$this->assertSame( array( $plugin['label'] ), $owner['also'] );
	}

	public function test_also_lists_other_owners_once_in_callback_order(): void {
		add_action( self::HOOK, array( $this, 'a_method' ) );
		add_action( self::HOOK, 'perfcron_test_missing_function' );
		add_action( self::HOOK, 'wp_version_check' );
		add_action( self::HOOK, static function (): void {} );
		add_action( self::HOOK, 'wp_update_plugins' );
		$owner = $this->resolver->resolve( self::HOOK );
		$this->assertSame( 'core', $owner['type'] );
		$this->assertSame( array( $this->resolver->owner_for_file( __FILE__ )['label'], 'Unknown' ), $owner['also'] );
	}

	public function test_a_plugin_still_beats_unknown_and_has_no_also_of_its_own(): void {
		add_action( self::HOOK, 'perfcron_test_missing_function' );
		add_action( self::HOOK, static function (): void {} );
		add_action( self::HOOK, array( $this, 'a_method' ) );
		$owner = $this->resolver->resolve( self::HOOK );
		$this->assertSame( 'plugin', $owner['type'] );
		$this->assertSame( array( 'Unknown' ), $owner['also'] );

		remove_all_actions( self::HOOK );
		add_action( self::HOOK, static function (): void {} );
		$this->assertSame( array(), ( new OwnerResolver() )->resolve( self::HOOK )['also'] );
	}

	public function test_a_hook_with_only_core_callbacks_has_no_also(): void {
		add_action( self::HOOK, 'wp_version_check' );
		add_action( self::HOOK, 'wp_update_plugins' );
		$owner = $this->resolver->resolve( self::HOOK );
		$this->assertSame( 'core', $owner['type'] );
		$this->assertSame( array(), $owner['also'] );
		$this->assertSame( array(), $this->resolver->resolve( 'perfcron_test_nobody_here' )['also'] );
	}

	public function test_core_hook_is_core(): void {
		$this->assertSame( 'core', $this->resolver->resolve( 'wp_version_check' )['type'] );
	}

	public function test_result_is_cached_per_request(): void {
		add_action( self::HOOK, static function (): void {} );
		$first = $this->resolver->resolve( self::HOOK );
		remove_all_actions( self::HOOK );
		$this->assertSame( $first, $this->resolver->resolve( self::HOOK ) );
	}

	public function test_a_non_hook_entry_in_wp_filter_is_orphaned_without_a_warning(): void {
		global $wp_filter;
		$wp_filter[ self::HOOK ] = array( 'callbacks' => 'not a WP_Hook' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$warnings                = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $errno, string $message ) use ( &$warnings ): bool {
				$warnings[] = $message;
				return true;
			}
		);
		try {
			$owner = $this->resolver->resolve( self::HOOK );
		} finally {
			restore_error_handler();
			unset( $wp_filter[ self::HOOK ] );
		}
		$this->assertSame( array(), $warnings );
		$this->assertSame( 'orphaned', $owner['type'] );
	}

	public function test_the_owner_label_can_be_filtered(): void {
		add_action( self::HOOK, 'wp_version_check' );
		$seen   = array();
		$filter = static function ( string $label, string $hook, array $owner ) use ( &$seen ): string {
			$seen = array( $hook, $owner['type'] );
			return 'Custom: ' . $label;
		};
		add_filter( 'perfcron_owner_resolved', $filter, 10, 3 );
		$owner = $this->resolver->resolve( self::HOOK );
		remove_filter( 'perfcron_owner_resolved', $filter, 10 );

		$this->assertSame( 'Custom: WordPress core', $owner['label'] );
		$this->assertSame( 'core', $owner['type'] );
		$this->assertSame( array( self::HOOK, 'core' ), $seen );
	}

	public function test_a_non_string_filtered_label_is_ignored(): void {
		$filter = static fn() => array( 'oops' );
		add_filter( 'perfcron_owner_resolved', $filter );
		$owner  = $this->resolver->resolve( self::HOOK );
		remove_filter( 'perfcron_owner_resolved', $filter );
		$this->assertSame( 'Orphaned: nothing handles this event', $owner['label'] );
	}

	/**
	 * #230: a stored owner (slug, else type) gets the label Events shows.
	 */
	public function test_labels_for_stored_owners(): void {
		wp_cache_set( 'plugins', array( '' => array( 'woocommerce/woocommerce.php' => array( 'Name' => 'WooCommerce' ) ) ), 'plugins' );
		$theme  = get_stylesheet();
		$labels = $this->resolver->stored_labels( array( 'woocommerce', 'core', 'orphaned', 'unknown', 'gone-plugin', '', $theme ) );
		wp_cache_delete( 'plugins', 'plugins' );

		$this->assertSame( 'Plugin: WooCommerce', $labels['woocommerce'] );
		$this->assertSame( 'WordPress core', $labels['core'] );
		$this->assertSame( 'Orphaned: nothing handles this event', $labels['orphaned'] );
		$this->assertSame( 'Unknown', $labels['unknown'] );
		$this->assertSame( 'gone-plugin', $labels['gone-plugin'] );
		$this->assertSame( '', $labels[''] );
		$this->assertSame( 'Theme: ' . wp_get_theme( $theme )->get( 'Name' ), $labels[ $theme ] );
	}

	public function test_a_stored_mu_plugin_slug_is_labelled_as_one(): void {
		$dir  = WPMU_PLUGIN_DIR;
		$file = $dir . '/perfcron-test-mu.php';
		$made = ! is_dir( $dir ) && wp_mkdir_p( $dir );
		file_put_contents( $file, '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture.
		$label = $this->resolver->stored_labels( array( 'perfcron-test-mu.php' ) )['perfcron-test-mu.php'];
		wp_delete_file( $file );
		if ( $made ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		$this->assertSame( 'Must-use plugin: perfcron-test-mu.php', $label );
	}

	/**
	 * Callback fixture.
	 */
	public function a_method(): void {}

	/**
	 * Callback fixture.
	 */
	public static function a_static(): void {}
}

/**
 * Callback fixture.
 *
 * @param mixed ...$unused Ignored.
 */
function perfcron_test_owner_function( ...$unused ): void {} // phpcs:ignore Universal.Files.SeparateFunctionsFromOO, WordPress.NamingConventions.PrefixAllGlobals
