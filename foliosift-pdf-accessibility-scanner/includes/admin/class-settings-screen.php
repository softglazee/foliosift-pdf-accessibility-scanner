<?php
/**
 * Settings tab of Media > PDF Accessibility.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Rule_Profiles;
use SoftGlaze\PdfTriage\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sections of the settings form (blueprint sections 11.5 and 15): Rule profile, Archive area,
 * Discovery, Analysis limits, Background analysis, Export and Data on uninstall. Every setting is
 * a value; none takes code.
 *
 * The form posts to options.php, which checks the softglaze_pdft-options nonce and the
 * capability from option_page_capability_softglaze_pdft, then runs Settings::sanitize(). A new
 * profile, cut-off or archive area works the suggestions out again in the background
 * (Settings::on_changed()).
 */
final class Settings_Screen {

	/**
	 * Page identifier for add_settings_section() and do_settings_sections().
	 */
	const PAGE = 'softglaze-pdft-settings';

	/**
	 * Registers the sections and fields shown on the tab.
	 *
	 * @return void
	 */
	public function register_fields() {
		add_settings_section(
			'softglaze_pdft_profile',
			__( 'Rule profile', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'profile_intro' ),
			self::PAGE
		);
		add_settings_field(
			'rule_profile',
			__( 'Rule profile', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_profile' ),
			self::PAGE,
			'softglaze_pdft_profile'
		);
		add_settings_field(
			'custom_cutoff',
			__( 'Custom cut-off date', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_custom_cutoff' ),
			self::PAGE,
			'softglaze_pdft_profile',
			array( 'label_for' => 'softglaze-pdft-custom-cutoff' )
		);
		add_settings_field(
			'quoted_rule_text',
			__( 'The rule text', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_quotes' ),
			self::PAGE,
			'softglaze_pdft_profile'
		);

		add_settings_section(
			'softglaze_pdft_archive',
			__( 'Archive area', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'archive_intro' ),
			self::PAGE
		);
		add_settings_field(
			'archive_prefixes',
			__( 'Archive area paths', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_prefixes' ),
			self::PAGE,
			'softglaze_pdft_archive',
			array( 'label_for' => 'softglaze-pdft-archive-prefixes' )
		);

		add_settings_section(
			'softglaze_pdft_discovery',
			__( 'Discovery', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'discovery_intro' ),
			self::PAGE
		);
		add_settings_field(
			'scan_post_types',
			__( 'Content types to search', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_post_types' ),
			self::PAGE,
			'softglaze_pdft_discovery'
		);
		add_settings_field(
			'scan_menus_widgets',
			__( 'Menus and widgets', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_checkbox' ),
			self::PAGE,
			'softglaze_pdft_discovery',
			array(
				'key'         => 'scan_menus_widgets',
				'legend'      => __( 'Menus and widgets', 'foliosift-pdf-accessibility-scanner' ),
				'text'        => __( 'Search navigation menu links and block widgets', 'foliosift-pdf-accessibility-scanner' ),
				'description' => '',
			)
		);
		add_settings_field(
			'scan_custom_fields',
			__( 'Custom fields', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_checkbox' ),
			self::PAGE,
			'softglaze_pdft_discovery',
			array(
				'key'         => 'scan_custom_fields',
				'legend'      => __( 'Custom fields', 'foliosift-pdf-accessibility-scanner' ),
				'text'        => __( 'Search custom fields for links to PDF files', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'Slower on large sites, because every custom field that mentions .pdf is read.', 'foliosift-pdf-accessibility-scanner' ),
			)
		);
		add_settings_field(
			'also_local_hosts',
			__( 'Other host names of this site', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'field_hosts' ),
			self::PAGE,
			'softglaze_pdft_discovery',
			array( 'label_for' => 'softglaze-pdft-also-local-hosts' )
		);

		add_settings_section(
			'softglaze_pdft_limits',
			__( 'Analysis limits', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'limits_intro' ),
			self::PAGE
		);
		$numbers = array(
			'max_parse_mb'        => array(
				'unit'        => __( 'MB', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'Larger files are listed with the facts read from their first and last bytes, and are not read in full.', 'foliosift-pdf-accessibility-scanner' ),
			),
			'sample_pages'        => array(
				'unit'        => __( 'pages', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'The text check reads this many pages from the start of each file.', 'foliosift-pdf-accessibility-scanner' ),
			),
			'batch_size'          => array(
				'unit'        => __( 'files', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'How many files one background batch reads at most.', 'foliosift-pdf-accessibility-scanner' ),
			),
			'time_budget_seconds' => array(
				'unit'        => __( 'seconds', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'A batch starts no new file after this time and continues in the next batch.', 'foliosift-pdf-accessibility-scanner' ),
			),
		);
		foreach ( $numbers as $key => $field ) {
			add_settings_field(
				$key,
				Settings::label( $key ),
				array( $this, 'field_number' ),
				self::PAGE,
				'softglaze_pdft_limits',
				array(
					'key'         => $key,
					'label_for'   => self::field_id( $key ),
					'unit'        => $field['unit'],
					'description' => $field['description'],
				)
			);
		}

		add_settings_section(
			'softglaze_pdft_background',
			__( 'Background analysis', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'background_intro' ),
			self::PAGE
		);
		$checkboxes = array(
			'auto_analyse_uploads'     => array(
				'section'     => 'softglaze_pdft_background',
				'label'       => __( 'New uploads', 'foliosift-pdf-accessibility-scanner' ),
				'text'        => __( 'Read a new PDF upload in the background about a minute after it is uploaded', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'When this is off, new uploads are listed and wait for the next scan.', 'foliosift-pdf-accessibility-scanner' ),
			),
			'weekly_rescan'            => array(
				'section'     => 'softglaze_pdft_background',
				'label'       => __( 'Weekly scan', 'foliosift-pdf-accessibility-scanner' ),
				'text'        => __( 'Run a full scan once a week through WP-Cron', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'The first weekly scan runs a week after you turn this on. A scan already in progress is left to finish.', 'foliosift-pdf-accessibility-scanner' ),
			),
			'csv_bom'                  => array(
				'section'     => 'softglaze_pdft_export',
				'label'       => __( 'Byte order mark', 'foliosift-pdf-accessibility-scanner' ),
				'text'        => __( 'Start CSV files with a UTF-8 byte order mark', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'Spreadsheet programs such as Excel use it to read accented and non-Latin characters correctly.', 'foliosift-pdf-accessibility-scanner' ),
			),
			'delete_data_on_uninstall' => array(
				'section'     => 'softglaze_pdft_uninstall',
				'label'       => __( 'Delete data', 'foliosift-pdf-accessibility-scanner' ),
				'text'        => __( 'Delete all Foliosift data from this site when the plugin is deleted', 'foliosift-pdf-accessibility-scanner' ),
				'description' => __( 'This removes the list, the answers, the decisions, the notes and the history. Your PDF files and the Media Library are never touched. Leave it unticked to keep the data.', 'foliosift-pdf-accessibility-scanner' ),
			),
		);
		add_settings_section(
			'softglaze_pdft_export',
			__( 'Export', 'foliosift-pdf-accessibility-scanner' ),
			'__return_false',
			self::PAGE
		);
		add_settings_section(
			'softglaze_pdft_uninstall',
			__( 'Data on uninstall', 'foliosift-pdf-accessibility-scanner' ),
			array( $this, 'uninstall_intro' ),
			self::PAGE
		);
		foreach ( $checkboxes as $key => $field ) {
			add_settings_field(
				$key,
				$field['label'],
				array( $this, 'field_checkbox' ),
				self::PAGE,
				$field['section'],
				array(
					'key'         => $key,
					'legend'      => $field['label'],
					'text'        => $field['text'],
					'description' => $field['description'],
				)
			);
		}
	}

	/**
	 * Prints the tab.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}
		?>
		<div class="wrap softglaze-pdft-wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php Menu::render_tabs( 'settings' ); ?>
			<?php settings_errors(); ?>
			<h2><?php esc_html_e( 'Foliosift Settings', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php self::render_recompute_note(); ?>
			<form method="post" action="options.php" class="softglaze-pdft-settings-form">
				<?php
				settings_fields( Settings::GROUP );
				do_settings_sections( self::PAGE );
				submit_button();
				?>
			</form>
			<?php Menu::render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * Says when the suggestions are being worked out again after a change saved here.
	 *
	 * @return void
	 */
	private static function render_recompute_note() {
		$state = Queue_Runner::get_state();
		if ( ! $state['recompute'] && ( 'idle' === $state['phase'] || 'recompute' !== $state['mode'] ) ) {
			return;
		}
		?>
		<div class="notice inline notice-info">
			<p><?php esc_html_e( 'The suggestions are being worked out again in the background with these settings. No file is read again. The Overview shows the progress.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Introduction of the Rule profile section: the section 2.5 help text.
	 *
	 * @return void
	 */
	public function profile_intro() {
		echo '<p id="softglaze-pdft-profile-help">' . esc_html( Rule_Profiles::settings_help() ) . '</p>';
	}

	/**
	 * The rule profiles as one radio group.
	 *
	 * @return void
	 */
	public function field_profile() {
		$current = Settings::get( 'rule_profile' );
		$current = Rule_Profiles::exists( $current ) ? $current : '';
		?>
		<fieldset class="softglaze-pdft-radio-group softglaze-pdft-profile-choice" aria-describedby="softglaze-pdft-profile-help softglaze-pdft-profile-recompute">
			<legend class="screen-reader-text"><?php esc_html_e( 'Rule profile', 'foliosift-pdf-accessibility-scanner' ); ?></legend>
			<?php foreach ( Rule_Profiles::keys() as $key ) : ?>
				<?php $id = self::field_id( 'rule_profile-' . ( '' === $key ? 'none' : $key ) ); ?>
				<span class="softglaze-pdft-radio softglaze-pdft-radio-block">
					<input type="radio" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( 'rule_profile' ) ); ?>" value="<?php echo esc_attr( $key ); ?>"<?php checked( $current, $key ); ?> />
					<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( Rule_Profiles::label( $key ) ); ?></label>
				</span>
			<?php endforeach; ?>
			<p class="description" id="softglaze-pdft-profile-recompute"><?php esc_html_e( 'A change works the suggestions of every file out again in the background, without reading the files again. Decisions your staff recorded never change.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * The cut-off date of the custom profile.
	 *
	 * @return void
	 */
	public function field_custom_cutoff() {
		$id = self::field_id( 'custom_cutoff' );
		?>
		<input type="date" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( 'custom_cutoff' ) ); ?>" value="<?php echo esc_attr( (string) Settings::get( 'custom_cutoff' ) ); ?>" min="<?php echo esc_attr( Settings::CUTOFF_MIN ); ?>" max="<?php echo esc_attr( Settings::CUTOFF_MAX ); ?>" aria-describedby="<?php echo esc_attr( $id . '-description' ); ?>" />
		<p class="description" id="<?php echo esc_attr( $id . '-description' ); ?>">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: earliest date, 2: latest date, both as YYYY-MM-DD. */
					__( 'Used only by the profile "Title II logic with a date you enter". A date from %1$s to %2$s. "Before the cut-off" means before 00:00 on this date in the site\'s time zone.', 'foliosift-pdf-accessibility-scanner' ),
					Settings::CUTOFF_MIN,
					Settings::CUTOFF_MAX
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * The quoted dates and exceptions the help text refers to, each block with the label and its
	 * citation (blueprint sections 2.1 to 2.3 and 2.5).
	 *
	 * @return void
	 */
	public function field_quotes() {
		$guidance = Rule_Profiles::ada_guidance();
		foreach ( array_keys( Rule_Profiles::quotes() ) as $quote_id ) {
			?>
			<div class="softglaze-pdft-quoted">
				<p class="softglaze-pdft-legal-label"><?php echo esc_html( Rule_Profiles::not_legal_advice_label() ); ?></p>
				<?php Document_Screen::render_quote( $quote_id ); ?>
			</div>
			<?php
		}
		?>
		<p class="softglaze-pdft-guidance">
			<strong><?php echo esc_html( $guidance['label'] . ':' ); ?></strong>
			<?php echo esc_html( $guidance['text'] ); ?>
			<a href="<?php echo esc_url( $guidance['url'] ); ?>"><?php esc_html_e( 'Fact sheet on ADA.gov', 'foliosift-pdf-accessibility-scanner' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Introduction of the Background analysis section.
	 *
	 * @return void
	 */
	public function background_intro() {
		echo '<p>' . esc_html__( 'Work that runs without anyone starting it. Every file is read on this server only.', 'foliosift-pdf-accessibility-scanner' ) . '</p>';
	}

	/**
	 * Introduction of the Archive area section.
	 *
	 * @return void
	 */
	public function archive_intro() {
		echo '<p>' . esc_html__( 'If your site keeps old documents in a dedicated archive section, list the start of its page addresses here. Links from pages in that section are recorded but not counted as use on published pages.', 'foliosift-pdf-accessibility-scanner' ) . '</p>';
	}

	/**
	 * The archive area paths, one per line.
	 *
	 * @return void
	 */
	public function field_prefixes() {
		$id      = self::field_id( 'archive_prefixes' );
		$help_id = $id . '-description';
		?>
		<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( 'archive_prefixes' ) ); ?>" rows="4" cols="40" class="regular-text code" aria-describedby="<?php echo esc_attr( $help_id ); ?>"><?php echo esc_textarea( implode( "\n", (array) Settings::get( 'archive_prefixes' ) ) ); ?></textarea>
		<p class="description" id="<?php echo esc_attr( $help_id ); ?>">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: the most paths allowed. */
					__( 'One path per line, starting with /, for example /archive/ or /minutes/old/. A page counts as inside the archive area when its address on this site starts with one of these paths. Up to %d. A change is applied in the background to the links already found, and the suggestions are worked out again.', 'foliosift-pdf-accessibility-scanner' ),
					Settings::MAX_LIST_ITEMS
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * Introduction of the Data on uninstall section (blueprint section 16).
	 *
	 * @return void
	 */
	public function uninstall_intro() {
		$items = array(
			__( 'Deactivating the plugin never deletes data.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'When the plugin is deleted, Foliosift keeps its list, answers, decisions, notes and history unless the box below is ticked, so a reinstall shows everything again.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Deleting the plugin always removes its scheduled background tasks.', 'foliosift-pdf-accessibility-scanner' ),
		);
		if ( is_multisite() ) {
			$items[] = __( 'On a multisite network, each site follows its own setting.', 'foliosift-pdf-accessibility-scanner' );
		}
		echo '<ul class="softglaze-pdft-list">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Introduction of the Discovery section.
	 *
	 * @return void
	 */
	public function discovery_intro() {
		echo '<p>' . esc_html__( 'Besides the Media Library, Foliosift looks for links to PDF files in these places on this site. Files on other websites are listed, never downloaded.', 'foliosift-pdf-accessibility-scanner' ) . '</p>';
	}

	/**
	 * Introduction of the Analysis limits section.
	 *
	 * @return void
	 */
	public function limits_intro() {
		echo '<p>' . esc_html__( 'These limits keep PDF analysis within what this server allows. Every file is read on this server only.', 'foliosift-pdf-accessibility-scanner' ) . '</p>';
	}

	/**
	 * The content type checkboxes.
	 *
	 * @return void
	 */
	public function field_post_types() {
		$selected = (array) Settings::get( 'scan_post_types' );
		$types    = array_values( array_unique( array_merge( Settings::defaults()['scan_post_types'], $selected ) ) );
		$help_id  = self::field_id( 'scan_post_types' ) . '-description';
		?>
		<fieldset aria-describedby="<?php echo esc_attr( $help_id ); ?>">
			<legend class="screen-reader-text"><?php esc_html_e( 'Content types to search', 'foliosift-pdf-accessibility-scanner' ); ?></legend>
			<?php // Sent even when every box is unticked, so that an empty choice is saved. ?>
			<input type="hidden" name="<?php echo esc_attr( self::field_name( 'scan_post_types' ) ); ?>[]" value="" />
			<ul class="softglaze-pdft-checkbox-list">
				<?php
				foreach ( $types as $type ) :
					$object = get_post_type_object( $type );
					if ( null === $object ) {
						continue;
					}
					$id = self::field_id( 'scan_post_types-' . $type );
					?>
					<li>
						<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( 'scan_post_types' ) ); ?>[]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, $selected, true ) ); ?> />
						<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $object->labels->name ); ?> <code><?php echo esc_html( $type ); ?></code></label>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="description" id="<?php echo esc_attr( $help_id ); ?>"><?php esc_html_e( 'Foliosift reads the content of these types for links to PDF files. Revisions, autosaves, trashed items and the descriptions of media files are skipped; for a PDF in the Media Library, the post it is attached to is recorded.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * One on/off setting.
	 *
	 * @param array{key: string, legend: string, text: string, description: string} $args Field arguments.
	 * @return void
	 */
	public function field_checkbox( $args ) {
		$key     = $args['key'];
		$id      = self::field_id( $key );
		$help_id = $id . '-description';
		?>
		<fieldset<?php echo '' !== $args['description'] ? ' aria-describedby="' . esc_attr( $help_id ) . '"' : ''; ?>>
			<legend class="screen-reader-text"><?php echo esc_html( $args['legend'] ); ?></legend>
			<?php // The hidden field sends 0 when the box is unticked; a ticked box sends 1 after it. ?>
			<input type="hidden" name="<?php echo esc_attr( self::field_name( $key ) ); ?>" value="0" />
			<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( $key ) ); ?>" value="1" <?php checked( (bool) Settings::get( $key ) ); ?> />
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $args['text'] ); ?></label>
			<?php if ( '' !== $args['description'] ) : ?>
				<p class="description" id="<?php echo esc_attr( $help_id ); ?>"><?php echo esc_html( $args['description'] ); ?></p>
			<?php endif; ?>
		</fieldset>
		<?php
	}

	/**
	 * The extra host names, one per line.
	 *
	 * @return void
	 */
	public function field_hosts() {
		$id      = self::field_id( 'also_local_hosts' );
		$help_id = $id . '-description';
		?>
		<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( 'also_local_hosts' ) ); ?>" rows="4" cols="40" class="regular-text code" aria-describedby="<?php echo esc_attr( $help_id ); ?>"><?php echo esc_textarea( implode( "\n", (array) Settings::get( 'also_local_hosts' ) ) ); ?></textarea>
		<p class="description" id="<?php echo esc_attr( $help_id ); ?>">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: the most host names allowed. */
					__( 'One host name per line, for example an old domain that still points to this site. Links to these hosts count as links to this site. Up to %d.', 'foliosift-pdf-accessibility-scanner' ),
					Settings::MAX_LIST_ITEMS
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * One whole-number setting with its unit and range.
	 *
	 * @param array{key: string, unit: string, description: string} $args Field arguments.
	 * @return void
	 */
	public function field_number( $args ) {
		$key               = $args['key'];
		$id                = self::field_id( $key );
		list( $min, $max ) = Settings::RANGES[ $key ];
		?>
		<input type="number" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( $key ) ); ?>" value="<?php echo esc_attr( (string) Settings::get( $key ) ); ?>" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" step="1" class="small-text" aria-describedby="<?php echo esc_attr( $id . '-unit ' . $id . '-description' ); ?>" />
		<span class="softglaze-pdft-unit" id="<?php echo esc_attr( $id . '-unit' ); ?>"><?php echo esc_html( $args['unit'] ); ?></span>
		<p class="description" id="<?php echo esc_attr( $id . '-description' ); ?>">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: what the setting does, 2: smallest allowed number, 3: largest allowed number. */
					__( '%1$s From %2$d to %3$d.', 'foliosift-pdf-accessibility-scanner' ),
					$args['description'],
					$min,
					$max
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * The form field name of a setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private static function field_name( $key ) {
		return Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * The HTML id of a setting's control.
	 *
	 * @param string $key Setting key, optionally with a suffix.
	 * @return string
	 */
	private static function field_id( $key ) {
		return 'softglaze-pdft-' . str_replace( '_', '-', $key );
	}
}
