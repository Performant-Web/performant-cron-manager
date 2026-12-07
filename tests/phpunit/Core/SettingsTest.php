<?php
/**
 * C2 Settings (factory CORE.md): typed registry with schema, defaults, validation and autoload off.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use InvalidArgumentException;
use Performant\CronManager\Core\Settings\Field;
use Performant\CronManager\Core\Settings\Settings;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Core\Settings\Settings and Field.
 */
class SettingsTest extends WP_UnitTestCase {

	private const OPTION = 'perfcron_test_settings';

	/**
	 * Settings under test.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	public function set_up() {
		parent::set_up();
		delete_option( self::OPTION );
		$this->settings = new Settings(
			self::OPTION,
			Field::boolean( 'alerts', true, 'Email me when cron stops' ),
			Field::integer( 'after_hours', 2, 1, 24, 'Hours without cron before alerting' ),
			Field::enum( 'mode', 'simple', array( 'simple', 'detailed' ), 'Mode' ),
			Field::email( 'recipient', '', 'Recipient' )
		);
	}

	public function test_defaults_before_anything_is_saved() {
		$this->assertSame(
			array(
				'alerts'      => true,
				'after_hours' => 2,
				'mode'        => 'simple',
				'recipient'   => '',
			),
			$this->settings->all()
		);
		$this->assertTrue( $this->settings->get( 'alerts' ) );
		$this->assertFalse( get_option( self::OPTION ), 'reading defaults writes nothing' );
	}

	public function test_unknown_key_throws() {
		$this->expectException( InvalidArgumentException::class );
		$this->settings->get( 'nope' );
	}

	public function test_partial_update_keeps_the_other_values() {
		$this->assertTrue( $this->settings->update( array( 'after_hours' => 6 ) ) );
		$this->assertTrue( $this->settings->update( array( 'alerts' => false ) ) );

		$this->assertSame( 6, $this->settings->get( 'after_hours' ) );
		$this->assertFalse( $this->settings->get( 'alerts' ) );
		$this->assertSame( 'simple', $this->settings->get( 'mode' ) );
	}

	public function test_values_are_sanitized_to_their_type() {
		$this->assertTrue(
			$this->settings->update(
				array(
					'after_hours' => '12',
					'alerts'      => 'false',
				)
			)
		);
		$this->assertSame( 12, $this->settings->get( 'after_hours' ) );
		$this->assertFalse( $this->settings->get( 'alerts' ) );
	}

	/**
	 * Invalid values.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public function invalid_changes(): array {
		return array(
			'integer below minimum' => array( array( 'after_hours' => 0 ), 'after_hours' ),
			'integer above maximum' => array( array( 'after_hours' => 25 ), 'after_hours' ),
			'integer not a number'  => array( array( 'after_hours' => 'soon' ), 'after_hours' ),
			'enum not allowed'      => array( array( 'mode' => 'chaos' ), 'mode' ),
			'not an email'          => array( array( 'recipient' => 'not-an-email' ), 'recipient' ),
			'unknown key'           => array( array( 'surprise' => 1 ), 'surprise' ),
			'one bad among good'    => array(
				array(
					'alerts'      => false,
					'after_hours' => 99,
				),
				'after_hours',
			),
		);
	}

	/**
	 * Nothing is written when any value is invalid, and the error names the field.
	 *
	 * @dataProvider invalid_changes
	 *
	 * @param array<string, mixed> $changes Changes to apply.
	 * @param string               $field   Field the error must name.
	 */
	public function test_invalid_changes_are_rejected_and_nothing_is_written( array $changes, string $field ) {
		$result = $this->settings->update( $changes );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfcron_invalid_setting', $result->get_error_code() );
		$this->assertSame( $field, $result->get_error_data()['field'] );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertFalse( get_option( self::OPTION ) );
	}

	public function test_the_option_is_not_autoloaded() {
		$this->settings->update( array( 'after_hours' => 3 ) );

		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( self::OPTION, wp_load_alloptions() );
	}

	public function test_stored_values_outside_the_schema_fall_back_to_defaults() {
		// An older version or a manual edit may have left junk behind.
		update_option(
			self::OPTION,
			array(
				'after_hours' => 500,
				'mode'        => 'simple',
				'gone'        => 'old key',
			),
			false
		);

		$this->assertSame( 2, $this->settings->get( 'after_hours' ) );
		$this->assertSame( 'simple', $this->settings->get( 'mode' ) );
		$this->assertArrayNotHasKey( 'gone', $this->settings->all() );
	}

	public function test_schema_describes_every_field_for_rest() {
		$schema = $this->settings->schema();

		$this->assertSame( 'object', $schema['type'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'alerts', 'after_hours', 'mode', 'recipient' ), array_keys( $schema['properties'] ) );
		$this->assertSame( 'integer', $schema['properties']['after_hours']['type'] );
		$this->assertSame( 1, $schema['properties']['after_hours']['minimum'] );
		$this->assertSame( 24, $schema['properties']['after_hours']['maximum'] );
		$this->assertSame( 2, $schema['properties']['after_hours']['default'] );
		$this->assertSame( array( 'simple', 'detailed' ), $schema['properties']['mode']['enum'] );
		$this->assertSame( 'email', $schema['properties']['recipient']['format'] );
		$this->assertSame( 'Email me when cron stops', $schema['properties']['alerts']['description'] );
	}

	public function test_delete_removes_the_option() {
		$this->settings->update( array( 'alerts' => false ) );
		$this->settings->delete();

		$this->assertFalse( get_option( self::OPTION ) );
		$this->assertTrue( $this->settings->get( 'alerts' ) );
	}

	public function test_duplicate_keys_are_refused() {
		$this->expectException( InvalidArgumentException::class );
		new Settings( 'perfcron_dupes', Field::boolean( 'a', true, 'A' ), Field::boolean( 'a', false, 'A again' ) );
	}
}
