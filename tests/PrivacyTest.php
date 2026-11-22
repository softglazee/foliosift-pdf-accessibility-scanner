<?php
/**
 * The suggested privacy policy text and the notes hint.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Privacy;

/**
 * Privacy text registered in wp-admin on admin_init.
 */
class PrivacyTest extends WP_UnitTestCase {

	/**
	 * The policy content core holds.
	 *
	 * @return array<int, array{plugin_name: string, policy_text: string}>
	 */
	private static function policy_content() {
		if ( ! class_exists( 'WP_Privacy_Policy_Content' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		}
		$property = new ReflectionProperty( 'WP_Privacy_Policy_Content', 'policy_content' );
		$property->setAccessible( true );
		return (array) $property->getValue();
	}

	/**
	 * Clears core's list.
	 */
	public function tear_down() {
		if ( class_exists( 'WP_Privacy_Policy_Content' ) ) {
			$property = new ReflectionProperty( 'WP_Privacy_Policy_Content', 'policy_content' );
			$property->setAccessible( true );
			$property->setValue( null, array() );
		}
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * The text is the section 17 sentence, registered on admin_init in wp-admin only.
	 */
	public function test_policy_text_is_registered_on_admin_init() {
		$this->assertSame( 'Foliosift stores, in your database, facts about the PDF files on this site and notes written by your staff. It does not collect information about visitors and does not send data to any external service.', Privacy::text() );

		set_current_screen( 'dashboard' );
		Privacy::register_hooks();
		$this->assertSame( 10, has_action( 'admin_init', array( Privacy::class, 'add_policy_content' ) ) );

		$GLOBALS['wp_current_filter'][] = 'admin_init';
		Privacy::add_policy_content();
		array_pop( $GLOBALS['wp_current_filter'] );

		$found = array_values(
			array_filter(
				self::policy_content(),
				static function ( $entry ) {
					return 'Foliosift' === $entry['plugin_name'];
				}
			)
		);
		$this->assertCount( 1, $found );
		$this->assertSame( '<p>' . esc_html( Privacy::text() ) . '</p>', $found[0]['policy_text'] );
		remove_action( 'admin_init', array( Privacy::class, 'add_policy_content' ) );
	}

	/**
	 * The plugin registers the hook only in wp-admin (front-end requests add nothing).
	 */
	public function test_hook_only_in_wp_admin() {
		$this->assertFalse( has_action( 'admin_init', array( Privacy::class, 'add_policy_content' ) ), 'tests run as a front-end request' );
		$source = (string) file_get_contents( SOFTGLAZE_PDFT_DIR . 'includes/class-plugin.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the plugin's own source.
		$admin  = strpos( $source, 'if ( is_admin() ) {' );
		$this->assertNotFalse( $admin );
		$this->assertGreaterThan( $admin, strpos( $source, 'Privacy::register_hooks();' ) );
		$this->assertTrue( method_exists( Plugin::class, 'init' ) );
	}

	/**
	 * Every field where staff type a note carries the hint.
	 */
	public function test_notes_hint_on_every_note_field() {
		foreach ( array( 'class-document-screen.php' => 2, 'class-bulk-screen.php' => 1 ) as $file => $count ) {
			$source = (string) file_get_contents( SOFTGLAZE_PDFT_DIR . 'includes/admin/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the plugin's own source.
			$this->assertSame( $count, substr_count( $source, 'Do not put personal information about members of the public in notes.' ), $file );
			$this->assertSame( $count, substr_count( $source, '<textarea' ), $file . ': one hint per note field' );
		}
	}
}
