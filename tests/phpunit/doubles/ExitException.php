<?php
/**
 * Test double for WP-CLI's WP_CLI\ExitException (thrown by WP_CLI::halt() when exits are captured).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI's own namespace.

namespace WP_CLI;

/**
 * An exit, with the exit code as the exception code.
 */
class ExitException extends \Exception {}
