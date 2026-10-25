<?php
/**
 * Normalises a URL found in content and maps it to a document (blueprint sections 7.3 and 7.4).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides what a link to a PDF points at: an attachment, a file inside the uploads folder, a
 * place on this site outside uploads, or another website. Nothing here ever requests a URL:
 * files on other hosts are listed, never downloaded (D8), and local files are only located,
 * never opened (D9).
 *
 * Identity: every variant of one address (http or https, www. or not, protocol-relative,
 * root-relative, a host from the also_local_hosts setting, a query, a fragment, percent-encoding,
 * an upper-case .PDF) gives one key, so one file is one document.
 */
final class Url_Mapper {

	/**
	 * Longest URL handled; longer values are not links anyone typed.
	 */
	const MAX_URL_LENGTH = 2048;

	/**
	 * Most attachment-page lookups remembered per request.
	 */
	const MAX_REMEMBERED_PAGES = 500;

	/**
	 * Scheme of home_url().
	 *
	 * @var string
	 */
	private $home_scheme = 'http';

	/**
	 * Host of home_url() with its port when that is not the default, such as example.org or example.org:8080.
	 *
	 * @var string
	 */
	private $home_authority = '';

	/**
	 * Authorities that are this site: home, site and uploads URLs, each with and without www.
	 *
	 * @var array<string, true>
	 */
	private $local_authorities = array();

	/**
	 * Hosts from also_local_hosts, with and without www., matched on any port.
	 *
	 * @var array<string, true>
	 */
	private $local_hosts = array();

	/**
	 * Decoded path of the uploads base URL without a trailing slash, or null when uploads are unavailable.
	 *
	 * @var string|null
	 */
	private $uploads_path = null;

	/**
	 * The uploads base URL, for attachment_url_to_postid().
	 *
	 * @var string
	 */
	private $uploads_url = '';

	/**
	 * Attachment-page lookups of this mapper: "blog URL" => attachment ID or 0.
	 *
	 * @var array<string, int>
	 */
	private $pages = array();

	/**
	 * Reads the site's addresses and the also_local_hosts setting.
	 *
	 * @param string[]|null $also_local_hosts Extra host names; the setting when null.
	 */
	public function __construct( $also_local_hosts = null ) {
		$home = wp_parse_url( home_url( '/' ) );
		if ( is_array( $home ) && ! empty( $home['host'] ) ) {
			$this->home_scheme    = isset( $home['scheme'] ) && 'https' === strtolower( $home['scheme'] ) ? 'https' : 'http';
			$this->home_authority = self::authority( strtolower( $home['host'] ), isset( $home['port'] ) ? (int) $home['port'] : 0, $this->home_scheme );
		}

		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['error'] ) && ! empty( $uploads['baseurl'] ) ) {
			$this->uploads_url  = untrailingslashit( $uploads['baseurl'] );
			$path               = wp_parse_url( $this->uploads_url, PHP_URL_PATH );
			$this->uploads_path = untrailingslashit( rawurldecode( is_string( $path ) ? $path : '' ) );
		}

		foreach ( array( home_url( '/' ), site_url( '/' ), $this->uploads_url ) as $address ) {
			$parts = wp_parse_url( $address );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				continue;
			}
			$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : $this->home_scheme;
			$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
			foreach ( self::www_variants( strtolower( $parts['host'] ) ) as $host ) {
				$this->local_authorities[ self::authority( $host, $port, $scheme ) ] = true;
			}
		}

		$hosts = null === $also_local_hosts ? Settings::get( 'also_local_hosts' ) : $also_local_hosts;
		foreach ( (array) $hosts as $host ) {
			if ( is_string( $host ) && '' !== $host ) {
				foreach ( self::www_variants( strtolower( $host ) ) as $variant ) {
					$this->local_hosts[ $variant ] = true;
				}
			}
		}
	}

	/**
	 * The normalised form of a URL (section 7.3), or null when it is not an http or https
	 * address this plugin handles.
	 *
	 * Protocol-relative and root-relative URLs are resolved against home_url(); a
	 * document-relative path (no leading slash) is ignored, because its base depends on the
	 * page it is shown on. Scheme and host are lower-cased, default ports dropped, query and
	 * fragment removed, the path decoded once and its case kept, except the .pdf extension,
	 * which is lower-cased so that agenda.PDF and agenda.pdf are one file (F4). Dot segments and
	 * backslashes are kept as they are; the containment check refuses them.
	 *
	 * @param mixed $url URL as found.
	 * @return array{url: string, key: string, hash: string, path: string, raw_path: string, query: string, local: bool, is_pdf: bool}|null
	 */
	public function normalise( $url ) {
		if ( ! is_string( $url ) || '' === $this->home_authority ) {
			return null;
		}
		// Browsers drop tabs and line breaks inside a URL, and white space around it.
		$url = trim( str_replace( array( "\t", "\n", "\r" ), '', $url ) );
		if ( '' === $url || strlen( $url ) > self::MAX_URL_LENGTH || 1 === preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
			return null;
		}

		if ( 0 === strpos( $url, '//' ) ) {
			$url = $this->home_scheme . ':' . $url;
		} elseif ( '/' === $url[0] ) {
			$url = $this->home_scheme . '://' . $this->home_authority . $url;
		} elseif ( 1 !== preg_match( '#^https?://#i', $url ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = rtrim( strtolower( $parts['host'] ), '.' );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || 1 === preg_match( '/[\s\/\\\\@]/', $host ) ) {
			return null;
		}

		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		$raw  = rawurldecode( $path );
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			return null;
		}
		$is_pdf  = strlen( $raw ) > 4 && '.pdf' === strtolower( substr( $raw, -4 ) );
		$decoded = $is_pdf ? substr( $raw, 0, -4 ) . '.pdf' : $raw;

		$port      = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$authority = self::authority( $host, $port, $scheme );
		$local     = isset( $this->local_authorities[ $authority ] ) || isset( $this->local_hosts[ $host ] );
		if ( $local ) {
			// Every name of this site collapses to the home address, so the variants share one key.
			$authority = $this->home_authority;
			$scheme    = $this->home_scheme;
		}
		$key = '//' . $authority . $decoded;

		return array(
			'url'      => $scheme . '://' . $authority . self::encode_path( $decoded ),
			'key'      => $key,
			'hash'     => sha1( $key ),
			'path'     => $decoded,
			'raw_path' => $raw,
			'query'    => isset( $parts['query'] ) ? (string) $parts['query'] : '',
			'local'    => $local,
			'is_pdf'   => $is_pdf,
		);
	}

	/**
	 * Maps a link to a PDF file to what it points at (section 7.4), or null when the URL is not
	 * a link to a PDF this plugin handles.
	 *
	 * Kinds: `media` (an attachment; its own row is used), `linked_local` (a file inside the
	 * uploads folder that is not an attachment; `reason` is null when it can be read, `missing`
	 * or `not_pdf_extension` otherwise), `outside_uploads` (this site, but not inside uploads, or
	 * a path that tries to leave it) and `external` (another host, never requested).
	 *
	 * @param mixed $url URL as found.
	 * @return array{kind: string, key: string, url_hash: string, url: string, attachment_id: int, file_rel_path: string|null, path: string|null, reason: string|null}|null
	 */
	public function map( $url ) {
		$normal = $this->normalise( $url );
		if ( null === $normal || ! $normal['is_pdf'] ) {
			return null;
		}
		if ( ! $normal['local'] ) {
			return self::entry( 'external', $normal );
		}

		$relative = $this->uploads_relative( $normal['path'] );
		if ( null === $relative ) {
			return self::entry( 'outside_uploads', $normal );
		}

		// The file as linked, then with the lower-cased extension the key uses.
		$candidates = array_values( array_unique( array( substr( $relative, 0, -4 ) . substr( $normal['raw_path'], -4 ), $relative ) ) );
		$located    = null;
		$found_at   = $relative;
		foreach ( $candidates as $candidate ) {
			$result = $this->contained_file( $candidate );
			if ( 'outside_uploads' === $result['reason'] ) {
				return self::entry( 'outside_uploads', $normal );
			}
			if ( null === $located || null !== $result['path'] ) {
				$located  = $result;
				$found_at = $candidate;
			}
			if ( null !== $result['path'] ) {
				break;
			}
		}

		foreach ( $candidates as $candidate ) {
			$attachment_id = $this->pdf_attachment_for( $candidate );
			if ( $attachment_id > 0 ) {
				return $this->map_attachment( $attachment_id );
			}
		}

		$entry                  = self::entry( 'linked_local', $normal );
		$entry['file_rel_path'] = $found_at;
		$entry['path']          = $located['path'];
		$entry['reason']        = $located['reason'];
		return $entry;
	}

	/**
	 * The entry of a PDF attachment, whose document is its own media row.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{kind: string, key: string, url_hash: string, url: string, attachment_id: int, file_rel_path: string|null, path: string|null, reason: string|null}
	 */
	public function map_attachment( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		$url           = wp_get_attachment_url( $attachment_id );

		return array(
			'kind'          => 'media',
			'key'           => 'attachment:' . $attachment_id,
			'url_hash'      => Repository::attachment_key( $attachment_id ),
			'url'           => is_string( $url ) ? $url : '',
			'attachment_id' => $attachment_id,
			'file_rel_path' => null,
			'path'          => null,
			'reason'        => null,
		);
	}

	/**
	 * The PDF attachment whose attachment page a link on this site opens (section 7.2 step 3),
	 * resolved with url_to_postid(); 0 for any other link.
	 *
	 * Only links that look like pages are looked up (no file extension, or .php or .html), and
	 * each address once per mapper.
	 *
	 * @param mixed $url URL as found.
	 * @return int Attachment ID, or 0.
	 */
	public function attachment_page_id( $url ) {
		$normal = $this->normalise( $url );
		if ( null === $normal || ! $normal['local'] || $normal['is_pdf'] ) {
			return 0;
		}
		$extension = strtolower( pathinfo( $normal['raw_path'], PATHINFO_EXTENSION ) );
		if ( '' !== $extension && ! in_array( $extension, array( 'php', 'html', 'htm' ), true ) ) {
			return 0;
		}

		$address  = $this->home_scheme . '://' . $this->home_authority . self::encode_path( $normal['raw_path'] ) . ( '' === $normal['query'] ? '' : '?' . $normal['query'] );
		$memo_key = get_current_blog_id() . ' ' . $address;
		if ( isset( $this->pages[ $memo_key ] ) ) {
			return $this->pages[ $memo_key ];
		}

		$post_id = url_to_postid( $address );
		$found   = $post_id > 0 && self::is_pdf_attachment( $post_id ) ? (int) $post_id : 0;

		if ( count( $this->pages ) >= self::MAX_REMEMBERED_PAGES ) {
			$this->pages = array();
		}
		$this->pages[ $memo_key ] = $found;
		return $found;
	}

	/**
	 * Whether a post is a PDF attachment that is not in the trash.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_pdf_attachment( $post_id ) {
		$post = get_post( absint( $post_id ) );
		return $post instanceof \WP_Post && 'attachment' === $post->post_type && 'application/pdf' === $post->post_mime_type && 'trash' !== $post->post_status;
	}

	/**
	 * The path relative to the uploads folder when a decoded URL path is inside the uploads base path.
	 *
	 * @param string $path Decoded URL path.
	 * @return string|null
	 */
	private function uploads_relative( $path ) {
		if ( null === $this->uploads_path || 0 !== strpos( $path, $this->uploads_path . '/' ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $this->uploads_path ) + 1 );
		// On a network's main site, uploads/sites/N/ holds the files of the other sites, which are not this site's.
		if ( '' === $relative || ( is_multisite() && is_main_site() && 1 === preg_match( '#^sites/\d+/#', $relative ) ) ) {
			return null;
		}
		return $relative;
	}

	/**
	 * Locates a path relative to uploads without opening it (blueprint D9).
	 *
	 * NUL bytes, backslashes, `.` and `..` segments and absolute paths are refused before any
	 * filesystem call, so a link written as ../, %2e%2e%2f (decoded once) or ..\ never reaches
	 * the disk; then Upload_Path::resolve() requires realpath() to stay inside the resolved
	 * uploads folder, which also refuses a symbolic link that leads out of it.
	 *
	 * @param string $relative Path relative to the uploads folder, from a link.
	 * @return array{path: string|null, reason: string|null} reason null, missing, outside_uploads or not_pdf_extension.
	 */
	private function contained_file( $relative ) {
		$refused = array(
			'path'   => null,
			'reason' => 'outside_uploads',
		);
		if ( '' === $relative || '/' === $relative[0] || false !== strpbrk( $relative, "\\\0" ) ) {
			return $refused;
		}
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return $refused;
			}
		}

		return Upload_Path::resolve( $relative );
	}

	/**
	 * The PDF attachment stored at a path relative to uploads, through attachment_url_to_postid().
	 *
	 * @param string $relative Path relative to the uploads folder.
	 * @return int Attachment ID, or 0.
	 */
	private function pdf_attachment_for( $relative ) {
		if ( '' === $this->uploads_url ) {
			return 0;
		}
		$attachment_id = attachment_url_to_postid( $this->uploads_url . '/' . $relative );
		return $attachment_id > 0 && self::is_pdf_attachment( $attachment_id ) ? (int) $attachment_id : 0;
	}

	/**
	 * An entry of a kind other than media.
	 *
	 * @param string               $kind   linked_local, outside_uploads or external.
	 * @param array<string, mixed> $normal From normalise().
	 * @return array{kind: string, key: string, url_hash: string, url: string, attachment_id: int, file_rel_path: string|null, path: string|null, reason: string|null}
	 */
	private static function entry( $kind, array $normal ) {
		return array(
			'kind'          => $kind,
			'key'           => $normal['key'],
			'url_hash'      => $normal['hash'],
			'url'           => $normal['url'],
			'attachment_id' => 0,
			'file_rel_path' => null,
			'path'          => null,
			'reason'        => null,
		);
	}

	/**
	 * Host with the port when it is not the scheme's default.
	 *
	 * @param string $host   Lower-case host.
	 * @param int    $port   Port, 0 for none.
	 * @param string $scheme http or https.
	 * @return string
	 */
	private static function authority( $host, $port, $scheme ) {
		if ( 0 === $port || ( 80 === $port && 'http' === $scheme ) || ( 443 === $port && 'https' === $scheme ) ) {
			return $host;
		}
		return $host . ':' . $port;
	}

	/**
	 * A host with and without its leading www.
	 *
	 * @param string $host Lower-case host.
	 * @return string[]
	 */
	private static function www_variants( $host ) {
		$host = rtrim( $host, '.' );
		return 0 === strpos( $host, 'www.' ) ? array( $host, substr( $host, 4 ) ) : array( $host, 'www.' . $host );
	}

	/**
	 * A decoded path encoded again segment by segment, for a URL that can be printed and opened.
	 *
	 * @param string $path Decoded path.
	 * @return string
	 */
	private static function encode_path( $path ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}
}
