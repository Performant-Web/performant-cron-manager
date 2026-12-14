<?php
/**
 * C8 Copy diagnostics: the plain-text block every Performant plugin prints the same way
 * (SPEC §9 component 16, §13; factory CORE.md C8).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\Diagnostics;

use Throwable;

/**
 * Builds the block from the shared environment sections plus the sections a plugin adds. No hooks and
 * no option reads of its own: callers pass only what may be printed, and every value passes sanitise(),
 * so nothing personal (emails, URLs, server paths) reaches a support thread.
 */
final class DiagnosticsBlock {

	private const MAX_VALUE_LENGTH = 300;
	private const UNKNOWN          = 'unknown';

	/**
	 * Sections the plugin added: title and lines.
	 *
	 * @var array<int, array{0: string, 1: array<int|string, mixed>}>
	 */
	private array $sections = array();

	/**
	 * Start a block for one plugin.
	 *
	 * @param string $plugin_name    Plugin name, printed in the first line.
	 * @param string $plugin_version Plugin version.
	 */
	public function __construct( private string $plugin_name, private string $plugin_version ) {
	}

	/**
	 * Add a section after the shared ones.
	 *
	 * @param string                  $title Section title.
	 * @param array<int|string,mixed> $lines `label => value` (string, int or bool), or a list of plain lines.
	 */
	public function add_section( string $title, array $lines ): self {
		$this->sections[] = array( $title, $lines );
		return $this;
	}

	/**
	 * The whole block, ending in a newline.
	 */
	public function text(): string {
		// The first and last lines stay untranslated so the block is recognisable in any language.
		$out   = array( '=== ' . $this->sanitise( $this->plugin_name ) . ' diagnostics ===' );
		$out[] = $this->line( __( 'Generated', 'performant-cron-manager' ), gmdate( 'Y-m-d H:i' ) . ' UTC' );

		// The shared sections arrive rendered (each line already sanitised); the plugin's are rendered here.
		$shared = array(
			array( __( 'Environment', 'performant-cron-manager' ), $this->environment() ),
			array( __( 'Active plugins', 'performant-cron-manager' ), $this->plugins() ),
			array( __( 'Theme', 'performant-cron-manager' ), $this->theme() ),
		);
		foreach ( $shared as list( $title, $lines ) ) {
			array_push( $out, '', '-- ' . $this->sanitise( $title ) . ' --', ...$lines );
		}
		foreach ( $this->sections() as list( $title, $lines ) ) {
			array_push( $out, '', '-- ' . $title . ' --' );
			foreach ( $lines as list( $label, $value ) ) {
				$out[] = null === $label ? $value : $label . ': ' . $value;
			}
		}

		$out[] = '';
		$out[] = '=== End of diagnostics ===';
		return implode( "\n", $out ) . "\n";
	}

	/**
	 * The sections the plugin added, sanitised as text() prints them: the title, then each line as
	 * a label (null for a plain line) and a value. For other screens that list the same facts.
	 *
	 * @return array<int, array{0: string, 1: array<int, array{0: string|null, 1: string}>}>
	 */
	public function sections(): array {
		$sections = array();
		foreach ( $this->sections as list( $title, $lines ) ) {
			$rendered = array();
			foreach ( $lines as $label => $value ) {
				$rendered[] = array( is_int( $label ) ? null : $this->sanitise( $label ), $this->sanitise( $value ) );
			}
			$sections[] = array( $this->sanitise( $title ), $rendered );
		}
		return $sections;
	}

	/**
	 * The environment facts, one rendered line each.
	 *
	 * @return string[]
	 */
	private function environment(): array {
		$wordpress = sprintf(
			/* translators: 1: WordPress version, 2: "yes" or "no". */
			__( '%1$s (multisite: %2$s)', 'performant-cron-manager' ),
			get_bloginfo( 'version' ),
			is_multisite() ? 'yes' : 'no'
		);
		return array(
			$this->line( __( 'Plugin version', 'performant-cron-manager' ), $this->plugin_version ),
			$this->line( __( 'WordPress', 'performant-cron-manager' ), $wordpress ),
			$this->line( __( 'PHP', 'performant-cron-manager' ), PHP_VERSION ),
			$this->line( __( 'Database', 'performant-cron-manager' ), $this->database() ),
			$this->line( __( 'Web server', 'performant-cron-manager' ), $this->web_server() ),
			// The one URL allowed through: site() already cut it to scheme and host.
			$this->sanitise( __( 'Site', 'performant-cron-manager' ) ) . ': ' . $this->site(),
		);
	}

	/**
	 * Database product and version from the server info string.
	 */
	private function database(): string {
		global $wpdb;
		try {
			$info = (string) $wpdb->db_server_info();
		} catch ( Throwable ) {
			return self::UNKNOWN;
		}
		if ( '' === $info ) {
			return self::UNKNOWN;
		}
		// MariaDB reports "5.5.5-10.11.6-MariaDB-…" (before 11) or "11.4.2-MariaDB-…": the version is next to the name.
		if ( false !== stripos( $info, 'MariaDB' ) ) {
			return preg_match( '/(\d+\.\d+(?:\.\d+)?)-MariaDB/i', $info, $m ) ? 'MariaDB ' . $m[1] : 'MariaDB ' . self::UNKNOWN;
		}
		return preg_match( '/^\d+\.\d+(?:\.\d+)?/', $info, $m ) ? 'MySQL ' . $m[0] : 'MySQL ' . self::UNKNOWN;
	}

	/**
	 * The web server, or unknown when there is none (WP-CLI, cron from the command line).
	 */
	private function web_server(): string {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		return '' === $software ? self::UNKNOWN : $software;
	}

	/**
	 * The home URL's scheme and host only: no credentials, port, path or query.
	 */
	private function site(): string {
		$parts = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return self::UNKNOWN;
		}
		return strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] );
	}

	/**
	 * Active plugins (site and network), then must-use plugins under their own heading line.
	 *
	 * @return string[] Plain lines.
	 */
	private function plugins(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$active = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( is_plugin_active( $file ) ) {
				$active[] = $data;
			}
		}
		$lines = $this->plugin_lines( $active );
		if ( ! $lines ) {
			$lines[] = __( 'None', 'performant-cron-manager' );
		}
		$must_use = $this->plugin_lines( get_mu_plugins() );
		if ( $must_use ) {
			$lines[] = __( 'Must-use:', 'performant-cron-manager' );
			array_push( $lines, ...$must_use );
		}
		return $lines;
	}

	/**
	 * "Name: version" lines from plugin headers, sorted by name.
	 *
	 * @param array<int|string, array<string, string>> $plugins Plugin header data.
	 * @return string[]
	 */
	private function plugin_lines( array $plugins ): array {
		$lines = array();
		foreach ( $plugins as $data ) {
			$lines[] = $this->line( $data['Name'] ?? '', $data['Version'] ?? '' );
		}
		natcasesort( $lines );
		return array_values( $lines );
	}

	/**
	 * The active theme, and its parent for a child theme.
	 *
	 * @return string[] Plain lines.
	 */
	private function theme(): array {
		$theme = wp_get_theme();
		if ( ! $theme->exists() ) {
			return array( self::UNKNOWN );
		}
		$line   = $this->line( (string) $theme->get( 'Name' ), (string) $theme->get( 'Version' ) );
		$parent = $theme->parent();
		if ( $parent ) {
			$line .= ' ' . sprintf(
				/* translators: 1: parent theme name, 2: parent theme version. */
				__( '(child of %1$s %2$s)', 'performant-cron-manager' ),
				$this->sanitise( (string) $parent->get( 'Name' ) ),
				$this->sanitise( (string) $parent->get( 'Version' ) )
			);
		}
		return array( $line );
	}

	/**
	 * One sanitised "label: value" line.
	 *
	 * @param string $label Label.
	 * @param mixed  $value Value.
	 */
	private function line( string $label, mixed $value ): string {
		return $this->sanitise( $label ) . ': ' . $this->sanitise( $value );
	}

	/**
	 * The single gate for printed values (CORE C8, STANDARDS §9.3): one line, no emails, no URLs,
	 * no server paths, at most 300 characters. Bools print yes/no; anything unreadable prints unknown.
	 *
	 * @param mixed $value Value.
	 */
	private function sanitise( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return self::UNKNOWN;
		}
		$text = trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ' ', (string) $value ) );
		$text = (string) preg_replace( '#\bhttps?://[^\s"\'<>]+#i', '[url]', $text );
		$text = (string) preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $text );
		$text = $this->mask_paths( $text );
		if ( '' === $text ) {
			return self::UNKNOWN;
		}
		return mb_substr( $text, 0, self::MAX_VALUE_LENGTH );
	}

	/**
	 * Replace the install's directories, which often hold an account name, with placeholders.
	 *
	 * @param string $text Text.
	 */
	private function mask_paths( string $text ): string {
		$abspath = rtrim( ABSPATH, '/\\' ) . '/';
		$content = rtrim( WP_CONTENT_DIR, '/\\' ) . '/';
		if ( ! str_starts_with( $content, $abspath ) ) {
			$text = str_replace( $content, '<WP_CONTENT_DIR>/', $text );
		}
		return str_replace( $abspath, '<ABSPATH>/', $text );
	}
}
