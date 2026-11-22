<?php
/**
 * A test double of the parts of WP-CLI 2.x the plugin's command uses, so CliTest can call the
 * command class inside PHPUnit. Never shipped. The names and signatures match WP-CLI's own:
 * WP_CLI::add_command(), line(), log(), success(), warning(), error( $message, $exit = true ),
 * WP_CLI\ExitException, WP_CLI\Utils\format_items( $format, $items, $fields ) and
 * WP_CLI\Utils\get_flag_value( $assoc_args, $flag, $default = null ).
 *
 * The WP_CLI constant is not defined here, so the plugin does not register its command by itself.
 *
 * @package SoftGlaze\PdfTriage
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals -- a test double of another project's API.

namespace {

	if ( ! class_exists( 'WP_CLI', false ) ) {
		/**
		 * Records what the command prints; error() throws instead of exiting.
		 */
		class WP_CLI {

			/**
			 * Every message, as array( type, text ).
			 *
			 * @var array<int, array{0: string, 1: mixed}>
			 */
			public static $log = array();

			/**
			 * Registered commands: name => callable.
			 *
			 * @var array<string, mixed>
			 */
			public static $commands = array();

			/**
			 * Forgets the messages.
			 *
			 * @return void
			 */
			public static function reset() {
				self::$log = array();
			}

			/**
			 * Registers a command.
			 *
			 * @param string $name     Command name.
			 * @param mixed  $callable Class or callable.
			 * @param array  $args     Options.
			 * @return bool
			 */
			public static function add_command( $name, $callable, $args = array() ) {
				self::$commands[ $name ] = $callable;
				return true;
			}

			/**
			 * Plain line.
			 *
			 * @param string $message Text.
			 * @return void
			 */
			public static function line( $message = '' ) {
				self::$log[] = array( 'line', (string) $message );
			}

			/**
			 * Informational line.
			 *
			 * @param string $message Text.
			 * @return void
			 */
			public static function log( $message ) {
				self::$log[] = array( 'log', (string) $message );
			}

			/**
			 * Success line.
			 *
			 * @param string $message Text.
			 * @return void
			 */
			public static function success( $message ) {
				self::$log[] = array( 'success', (string) $message );
			}

			/**
			 * Warning line.
			 *
			 * @param string $message Text.
			 * @return void
			 */
			public static function warning( $message ) {
				self::$log[] = array( 'warning', (string) $message );
			}

			/**
			 * Error: recorded, then thrown as WP-CLI does when it captures exits.
			 *
			 * @param string   $message Text.
			 * @param bool|int $exit    Whether to stop (or the exit code).
			 * @return void
			 * @throws \WP_CLI\ExitException When $exit is true or a code.
			 */
			public static function error( $message, $exit = true ) {
				self::$log[] = array( 'error', (string) $message );
				if ( true === $exit || ( is_int( $exit ) && $exit >= 1 ) ) {
					throw new \WP_CLI\ExitException( (string) $message, true === $exit ? 1 : (int) $exit );
				}
			}

			/**
			 * The texts of one type.
			 *
			 * @param string $type line, log, success, warning or error.
			 * @return string[]
			 */
			public static function messages( $type ) {
				$out = array();
				foreach ( self::$log as $entry ) {
					if ( $type === $entry[0] ) {
						$out[] = $entry[1];
					}
				}
				return $out;
			}
		}
	}
}

namespace WP_CLI {

	if ( ! class_exists( 'WP_CLI\ExitException', false ) ) {
		/**
		 * Thrown by the double's error().
		 */
		class ExitException extends \Exception {
		}
	}
}

namespace WP_CLI\Utils {

	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		/**
		 * Records a table instead of printing it.
		 *
		 * @param string $format Output format.
		 * @param array  $items  Rows.
		 * @param array  $fields Columns.
		 * @return void
		 */
		function format_items( $format, $items, $fields ) {
			\WP_CLI::$log[] = array(
				'format_items',
				array(
					'format' => $format,
					'items'  => $items,
					'fields' => $fields,
				),
			);
		}
	}

	if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
		/**
		 * A flag's value, or the default.
		 *
		 * @param array  $assoc_args Options.
		 * @param string $flag       Flag.
		 * @param mixed  $default    Default.
		 * @return mixed
		 */
		function get_flag_value( $assoc_args, $flag, $default = null ) {
			return isset( $assoc_args[ $flag ] ) ? $assoc_args[ $flag ] : $default;
		}
	}
}
