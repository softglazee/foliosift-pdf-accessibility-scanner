<?php
/**
 * The plugin's settings option (blueprint section 15).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers softglaze_pdft_settings, supplies its defaults and validates every key.
 *
 * Every setting is a value (a date, a path, a host name, a number, a boolean or a key from an
 * allow-list); there is no free-form code field. Keys missing from the stored array take their
 * default, so a new key never changes what an existing site does.
 */
final class Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'softglaze_pdft_settings';

	/**
	 * Settings API option group, as used by options.php and settings_fields().
	 */
	const GROUP = 'softglaze_pdft';

	/**
	 * Allowed rule profiles: "Not set" and the profiles shipped in 1.0.0 (no EU profile, blueprint O7).
	 */
	const RULE_PROFILES = array( '', 'us_title2_large', 'us_title2_small', 'custom' );

	/**
	 * Integer settings: key => array( minimum, maximum ).
	 */
	const RANGES = array(
		'max_parse_mb'        => array( 1, 256 ),
		'sample_pages'        => array( 1, 20 ),
		'batch_size'          => array( 1, 100 ),
		'time_budget_seconds' => array( 5, 60 ),
	);

	/**
	 * Boolean settings.
	 */
	const BOOLEANS = array(
		'scan_menus_widgets',
		'scan_custom_fields',
		'auto_analyse_uploads',
		'weekly_rescan',
		'csv_bom',
		'delete_data_on_uninstall',
	);

	/**
	 * Most entries in archive_prefixes and in also_local_hosts.
	 */
	const MAX_LIST_ITEMS = 20;

	/**
	 * Earliest custom cut-off date.
	 */
	const CUTOFF_MIN = '2018-01-01';

	/**
	 * Latest custom cut-off date.
	 */
	const CUTOFF_MAX = '2035-12-31';

	/**
	 * Post types added to the public ones in the default scan list.
	 */
	const EXTRA_POST_TYPES = array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' );

	/**
	 * Hooks the registration and the capability options.php checks for this group.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( Plugin::class, 'capability' ) );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'on_added' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'on_updated' ), 10, 2 );
	}

	/**
	 * Callback of add_option_softglaze_pdft_settings (the first save).
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Saved value.
	 * @return void
	 */
	public static function on_added( $option, $value ) {
		unset( $option );
		self::on_changed( array(), $value );
	}

	/**
	 * Callback of update_option_softglaze_pdft_settings.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     Saved value.
	 * @return void
	 */
	public static function on_updated( $old_value, $value ) {
		self::on_changed( $old_value, $value );
	}

	/**
	 * What a saved change starts, wherever it was saved (Settings tab, WP-CLI, code): a new rule
	 * profile, custom cut-off or archive area works the suggestions out again in the background
	 * (blueprint section 15), and weekly_rescan schedules or clears the weekly scan.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     Saved value.
	 * @return void
	 */
	private static function on_changed( $old_value, $value ) {
		$defaults = self::defaults();
		$old      = array_merge( $defaults, is_array( $old_value ) ? array_intersect_key( $old_value, $defaults ) : array() );
		$new      = array_merge( $defaults, is_array( $value ) ? array_intersect_key( $value, $defaults ) : array() );

		$archive = array_values( (array) $old['archive_prefixes'] ) !== array_values( (array) $new['archive_prefixes'] );
		if ( $archive || $old['rule_profile'] !== $new['rule_profile'] || $old['custom_cutoff'] !== $new['custom_cutoff'] ) {
			( new Queue_Runner() )->request_recompute( $archive );
		}
		if ( (bool) $old['weekly_rescan'] !== (bool) $new['weekly_rescan'] || $new['weekly_rescan'] ) {
			Queue_Runner::sync_weekly( (bool) $new['weekly_rescan'] );
		}
	}

	/**
	 * Registers the option with its sanitize callback.
	 *
	 * On init rather than admin_init, so update_option() from WP-CLI, cron or REST code is
	 * validated too.
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Every key with its default value.
	 *
	 * The default post-type list is built from the post types registered when it is read, so it
	 * needs init to have run.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'rule_profile'             => '',
			'custom_cutoff'            => '',
			'archive_prefixes'         => array(),
			'also_local_hosts'         => array(),
			'scan_post_types'          => self::default_post_types(),
			'scan_menus_widgets'       => true,
			'scan_custom_fields'       => false,
			'auto_analyse_uploads'     => true,
			'weekly_rescan'            => false,
			'max_parse_mb'             => 20,
			'sample_pages'             => 5,
			'batch_size'               => 10,
			'time_budget_seconds'      => 20,
			'csv_bom'                  => true,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * The stored settings over the defaults, limited to known keys. Reading never writes.
	 *
	 * @return array<string, mixed>
	 */
	public static function all() {
		$defaults = self::defaults();
		$stored   = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		return array_merge( $defaults, array_intersect_key( $stored, $defaults ) );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed The value, or null for an unknown key.
	 */
	public static function get( $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * The sanitize callback: validates each submitted key and keeps every other stored value.
	 *
	 * A form that shows only some sections sends only those keys, so a key that is not in the
	 * input keeps its stored value. An invalid scalar keeps its previous value; invalid list
	 * entries are left out. Each problem adds a settings error that the Settings tab shows.
	 * Running the callback on its own output returns the same array (add_option() runs it a
	 * second time on the first save).
	 *
	 * @param mixed $input Submitted value.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ) {
		$current = self::all();
		if ( ! is_array( $input ) ) {
			return $current;
		}

		$clean = $current;
		foreach ( array_keys( $current ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$clean[ $key ] = self::sanitize_value( $key, $input[ $key ], $current[ $key ] );
			}
		}
		return $clean;
	}

	/**
	 * Validates one key.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $value    Submitted value.
	 * @param mixed  $previous Current value.
	 * @return mixed
	 */
	private static function sanitize_value( $key, $value, $previous ) {
		if ( isset( self::RANGES[ $key ] ) ) {
			return self::sanitize_int( $key, $value, $previous );
		}
		if ( in_array( $key, self::BOOLEANS, true ) ) {
			return self::to_bool( $value );
		}

		switch ( $key ) {
			case 'rule_profile':
				if ( is_string( $value ) && in_array( $value, self::RULE_PROFILES, true ) ) {
					return $value;
				}
				self::error( $key, __( 'Rule profile: choose one of the listed profiles. The previous profile was kept.', 'foliosift-pdf-accessibility-scanner' ) );
				return $previous;

			case 'custom_cutoff':
				return self::sanitize_date( $key, $value, $previous );

			case 'archive_prefixes':
				return self::sanitize_prefixes( $key, $value );

			case 'also_local_hosts':
				return self::sanitize_hosts( $key, $value );

			case 'scan_post_types':
				return self::sanitize_post_types( $key, $value );
		}

		return $previous;
	}

	/**
	 * A whole number inside the key's range, or the previous value.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $value    Submitted value.
	 * @param mixed  $previous Current value.
	 * @return int
	 */
	private static function sanitize_int( $key, $value, $previous ) {
		list( $min, $max ) = self::RANGES[ $key ];

		if ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^\d{1,6}$/', trim( $value ) ) ) ) {
			$number = (int) $value;
			if ( $number >= $min && $number <= $max ) {
				return $number;
			}
		}

		self::error(
			$key,
			sprintf(
				/* translators: 1: setting label, 2: smallest allowed number, 3: largest allowed number. */
				__( '%1$s: enter a whole number from %2$d to %3$d. The previous value was kept.', 'foliosift-pdf-accessibility-scanner' ),
				self::label( $key ),
				$min,
				$max
			)
		);
		return (int) $previous;
	}

	/**
	 * Empty, or a real Y-m-d date from CUTOFF_MIN to CUTOFF_MAX.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $value    Submitted value.
	 * @param mixed  $previous Current value.
	 * @return string
	 */
	private static function sanitize_date( $key, $value, $previous ) {
		$value = is_string( $value ) ? trim( $value ) : null;
		if ( '' === $value ) {
			return '';
		}

		if ( null !== $value && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
			&& $value >= self::CUTOFF_MIN && $value <= self::CUTOFF_MAX ) {
			return $value;
		}

		self::error(
			$key,
			sprintf(
				/* translators: 1: earliest allowed date, 2: latest allowed date, both as YYYY-MM-DD. */
				__( 'Custom cut-off date: enter a date from %1$s to %2$s as YYYY-MM-DD. The previous date was kept.', 'foliosift-pdf-accessibility-scanner' ),
				self::CUTOFF_MIN,
				self::CUTOFF_MAX
			)
		);
		return is_string( $previous ) ? $previous : '';
	}

	/**
	 * URL paths that start with one slash and carry no query or fragment; at most 20, no duplicates.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Submitted list, or text with one entry per line.
	 * @return string[]
	 */
	private static function sanitize_prefixes( $key, $value ) {
		$clean   = array();
		$invalid = false;

		foreach ( self::to_list( $value ) as $entry ) {
			$entry = trim( $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( '/' !== $entry[0] || 0 === strpos( $entry, '//' ) || false !== strpbrk( $entry, '?#\\' ) ) {
				$invalid = true;
				continue;
			}
			$path = esc_url_raw( $entry );
			if ( '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' ) ) {
				$invalid = true;
				continue;
			}
			$clean[] = $path;
		}

		return self::finish_list( $key, $clean, $invalid, __( 'Archive area: each entry must be a path on this site that starts with /, without ? or #.', 'foliosift-pdf-accessibility-scanner' ) );
	}

	/**
	 * Lower-case host names made of a-z, 0-9, dots and hyphens; at most 20, no duplicates.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Submitted list, or text with one entry per line.
	 * @return string[]
	 */
	private static function sanitize_hosts( $key, $value ) {
		$clean   = array();
		$invalid = false;

		foreach ( self::to_list( $value ) as $entry ) {
			$entry = strtolower( trim( $entry ) );
			if ( '' === $entry ) {
				continue;
			}
			if ( strlen( $entry ) > 253 || 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $entry ) || false !== strpos( $entry, '..' ) ) {
				$invalid = true;
				continue;
			}
			$clean[] = $entry;
		}

		return self::finish_list( $key, $clean, $invalid, __( 'Other host names: enter host names only, such as old.example.org, without https:// or a path.', 'foliosift-pdf-accessibility-scanner' ) );
	}

	/**
	 * Registered post type names, without duplicates. An empty list is a valid choice.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Submitted list.
	 * @return string[]
	 */
	private static function sanitize_post_types( $key, $value ) {
		$clean   = array();
		$invalid = false;

		foreach ( self::to_list( $value ) as $entry ) {
			if ( '' === $entry ) {
				continue;
			}
			$type = sanitize_key( $entry );
			if ( '' === $type || ! post_type_exists( $type ) ) {
				$invalid = true;
				continue;
			}
			if ( ! in_array( $type, $clean, true ) ) {
				$clean[] = $type;
			}
		}

		if ( $invalid ) {
			self::error( $key, __( 'Content types: a content type that does not exist on this site was left out.', 'foliosift-pdf-accessibility-scanner' ) );
		}
		return $clean;
	}

	/**
	 * Removes duplicates, applies the 20-entry limit and reports what was left out.
	 *
	 * @param string   $key     Setting key.
	 * @param string[] $clean   Valid entries in input order.
	 * @param bool     $invalid Whether any entry was invalid.
	 * @param string   $message What a valid entry looks like.
	 * @return string[]
	 */
	private static function finish_list( $key, array $clean, $invalid, $message ) {
		$clean = array_values( array_unique( $clean ) );

		if ( count( $clean ) > self::MAX_LIST_ITEMS ) {
			$clean = array_slice( $clean, 0, self::MAX_LIST_ITEMS );
			self::error(
				$key . '_count',
				sprintf(
					/* translators: 1: setting label, 2: the most entries allowed. */
					_n( '%1$s: only the first %2$d entry was kept.', '%1$s: only the first %2$d entries were kept.', self::MAX_LIST_ITEMS, 'foliosift-pdf-accessibility-scanner' ),
					self::label( $key ),
					self::MAX_LIST_ITEMS
				)
			);
		}
		if ( $invalid ) {
			self::error( $key, $message . ' ' . __( 'Entries that did not fit were left out.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		return $clean;
	}

	/**
	 * Turns a submitted list (an array, or text with one entry per line) into strings.
	 *
	 * @param mixed $value Submitted value.
	 * @return string[]
	 */
	private static function to_list( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\r\n|\r|\n/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$list = array();
		foreach ( $value as $entry ) {
			if ( is_string( $entry ) ) {
				$list[] = $entry;
			}
		}
		return $list;
	}

	/**
	 * True only for the values a ticked checkbox or a boolean field sends.
	 *
	 * @param mixed $value Submitted value.
	 * @return bool
	 */
	private static function to_bool( $value ) {
		return in_array( $value, array( true, 1, '1', 'on', 'yes', 'true' ), true );
	}

	/**
	 * The public post types plus the block-theme types, in registration order.
	 *
	 * @return string[]
	 */
	private static function default_post_types() {
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		foreach ( self::EXTRA_POST_TYPES as $type ) {
			if ( post_type_exists( $type ) && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}
		return $types;
	}

	/**
	 * The label used for a key in error messages.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function label( $key ) {
		$labels = array(
			'archive_prefixes'    => __( 'Archive area', 'foliosift-pdf-accessibility-scanner' ),
			'also_local_hosts'    => __( 'Other host names', 'foliosift-pdf-accessibility-scanner' ),
			'max_parse_mb'        => __( 'Largest file to read in full', 'foliosift-pdf-accessibility-scanner' ),
			'sample_pages'        => __( 'Pages sampled for text', 'foliosift-pdf-accessibility-scanner' ),
			'batch_size'          => __( 'Files per batch', 'foliosift-pdf-accessibility-scanner' ),
			'time_budget_seconds' => __( 'Time per batch', 'foliosift-pdf-accessibility-scanner' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * Records a validation problem for the Settings tab.
	 *
	 * @param string $key     Setting key; the error code is the prefixed key.
	 * @param string $message Plain text.
	 * @return void
	 */
	private static function error( $key, $message ) {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, 'softglaze_pdft_' . $key, $message, 'error' );
		}
	}
}
