<?php
/**
 * Internationalisation: every i18n call names the literal text domain, never translates a
 * variable, and a placeholder has a translators comment; counted nouns use plural forms.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Scan_Status;

/**
 * Source checks over the plugin's PHP, and the plural forms.
 */
class I18nTest extends WP_UnitTestCase {

	/**
	 * The plugin's PHP files outside vendor-prefixed/.
	 *
	 * @return array<string, string> Path => source.
	 */
	private function sources() {
		$out   = array();
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( SOFTGLAZE_PDFT_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$path = $file->getPathname();
			if ( 'php' === $file->getExtension() && false === strpos( $path, '/vendor-prefixed/' ) ) {
				$out[ $path ] = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the plugin's own source.
			}
		}
		$this->assertNotEmpty( $out );
		return $out;
	}

	/**
	 * Every i18n call: the literal text domain, a literal first argument, and a translators
	 * comment above any string with a placeholder.
	 */
	public function test_every_call_uses_the_literal_domain_and_literal_text() {
		$calls = 0;
		foreach ( $this->sources() as $path => $source ) {
			$tokens = token_get_all( $source );
			$count  = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || ! in_array( $tokens[ $i ][1], array( '__', '_e', '_x', '_ex', '_n', '_nx', 'esc_html__', 'esc_html_e', 'esc_html_x', 'esc_attr__', 'esc_attr_e', 'esc_attr_x' ), true ) ) {
					continue;
				}
				$j = $i + 1;
				while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
					++$j;
				}
				if ( '(' !== $tokens[ $j ] ) {
					continue;
				}
				++$calls;
				$where = basename( $path ) . ':' . $tokens[ $i ][2];
				$args  = array();
				$depth = 0;
				$arg   = array();
				for ( $k = $j + 1; $k < $count; $k++ ) {
					$t = $tokens[ $k ];
					if ( '(' === $t || '[' === $t ) {
						++$depth;
					} elseif ( ')' === $t || ']' === $t ) {
						if ( 0 === $depth ) {
							break;
						}
						--$depth;
					} elseif ( ',' === $t && 0 === $depth ) {
						$args[] = $arg;
						$arg    = array();
						continue;
					}
					if ( ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
						$arg[] = $t;
					}
				}
				$args[] = $arg;
				$last   = end( $args );
				$this->assertCount( 1, $last, $where . ': the text domain is one literal' );
				$this->assertSame( "'foliosift-pdf-accessibility-scanner'", $last[0][1], $where );
				$this->assertSame( T_CONSTANT_ENCAPSED_STRING, $args[0][0][0], $where . ': the text is a literal, never a variable' );
				$this->assertCount( 1, $args[0], $where . ': the text is one literal' );

				$text = $args[0][0][1];
				if ( preg_match( '/%(\d+\$)?[sd]/', $text ) ) {
					$before = '';
					for ( $b = $i - 1; $b >= 0 && $b > $i - 400; $b-- ) {
						if ( is_array( $tokens[ $b ] ) && T_COMMENT === $tokens[ $b ][0] ) {
							$before = $tokens[ $b ][1];
							break;
						}
					}
					$this->assertStringContainsString( 'translators:', $before, $where . ': a placeholder needs a translators comment' );
				}
			}
		}
		$this->assertGreaterThan( 300, $calls );
	}

	/**
	 * Counted nouns use plural forms: one file, one site.
	 */
	public function test_plural_forms() {
		$state = array_merge(
			\SoftGlaze\PdfTriage\Queue_Runner::default_state(),
			array(
				'phase'         => 'finishing',
				'step'          => 'suggest',
				'mode'          => 'recompute',
				'run_id'        => 'abcdefabcdef',
				'suggest_done'  => 0,
				'suggest_total' => 1,
			)
		);
		$this->assertStringContainsString( '0 of 1 file done.', Scan_Status::summary( $state )['message'] );
		$state['suggest_total'] = 3;
		$this->assertStringContainsString( '0 of 3 files done.', Scan_Status::summary( $state )['message'] );
	}
}
