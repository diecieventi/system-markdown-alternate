<?php
/**
 * Local tests for pure plugin logic, without WordPress or PHPUnit.
 *
 * Usage:  php tests/run-tests.php
 *
 * Covers independently testable classes (AcceptNegotiator, BlockCleaner,
 * MetadataBuilder::markdown_url/description/build_front_matter) through minimal
 * stubs of the used WordPress functions.
 * Exits with code 1 when at least one assertion fails.
 *
 * @package Diecieventi\SystemMarkdownAlternate
 */

// ─── Environment ────────────────────────────────────────────────────────────────

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'SYSMDA_VERSION', '0.0.0-test' ); // Only used by the cache-validator tests.
define( 'SYSMDA_PLUGIN_URL', 'https://example.com/wp-content/plugins/system-markdown-alternate/' );

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

// Buffer everything this runner prints, flushed automatically on exit.
// Under the CLI SAPI `headers_sent()` becomes true as soon as any output
// reaches the SAPI, and MarkdownController::send_not_modified() returns early
// when it does. So a single failing assertion — or one deprecation notice from
// a newer PHP — printed above the conditional-request tests silently stopped
// the 304 from being recorded and produced a phantom extra failure, which is
// exactly the "CLI header observation" flakiness reported against PHP 8.5.
// Buffering keeps the status observable no matter what ran before.
ob_start();

// ─── WordPress stubs (only what the tested classes need) ─────────────

$GLOBALS['sysmda_test_posts']       = array(); // id → WP_Post
$GLOBALS['sysmda_test_parsed']      = array(); // content → blocks
$GLOBALS['sysmda_test_registered_filters'] = array(); // hook → registered priorities
$GLOBALS['sysmda_test_options']     = array(); // option → value
$GLOBALS['sysmda_test_meta']        = array(); // post ID => meta key => value
$GLOBALS['sysmda_test_fields']      = array(); // post ID => ACF field key => value
$GLOBALS['sysmda_test_authors']     = array(); // user ID => display name
$GLOBALS['sysmda_test_attachments'] = array(); // attachment ID => image URL
$GLOBALS['sysmda_test_terms']       = array(); // post ID => taxonomy => term objects
$GLOBALS['sysmda_test_taxonomies']  = array(); // post type => taxonomy slug => object
$GLOBALS['sysmda_test_filters']     = array(); // filter tag => forced return value
$GLOBALS['sysmda_test_status']      = array(); // status codes sent by status_header()
$GLOBALS['sysmda_test_users']       = array(); // user ID => user object (display_name)
$GLOBALS['sysmda_test_logged_in']   = false;   // whether the current visitor is authenticated
$GLOBALS['sysmda_test_post_types']  = array(); // post type => registered object (overrides the public default)

/**
 * Stub: filters return the default value, unless a test forced a return value
 * for that tag in $GLOBALS['sysmda_test_filters'] (used to drive opt-in
 * features, which read their toggle through a filter).
 */
function apply_filters( $tag, $value ) {
	return array_key_exists( $tag, $GLOBALS['sysmda_test_filters'] )
		? $GLOBALS['sysmda_test_filters'][ $tag ]
		: $value;
}

function get_post( $id = null ) {
	return isset( $GLOBALS['sysmda_test_posts'][ $id ] ) ? $GLOBALS['sysmda_test_posts'][ $id ] : null;
}

function parse_blocks( $content ) {
	return isset( $GLOBALS['sysmda_test_parsed'][ $content ] ) ? $GLOBALS['sysmda_test_parsed'][ $content ] : array();
}

/** Stub matching core: block content is content carrying a block delimiter. */
function has_blocks( $content ) {
	return false !== strpos( (string) $content, '<!-- wp:' );
}

/**
 * Stub: reassembles the markup of a block list.
 *
 * Core re-emits the delimiter comments as well; here the inner HTML is enough,
 * because every caller of this in the plugin feeds the result to a pass that
 * strips comments anyway. What the tests need from it is precisely what core
 * guarantees: the blocks that survived cleaning keep their markup, and the ones
 * that were removed contribute nothing.
 */
function serialize_blocks( $blocks ) {
	$out = '';

	foreach ( (array) $blocks as $block ) {
		$out .= isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';

		if ( ! empty( $block['innerBlocks'] ) ) {
			$out .= serialize_blocks( $block['innerBlocks'] );
		}
	}

	return $out;
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['sysmda_test_options'] ) ? $GLOBALS['sysmda_test_options'][ $name ] : $default;
}

/** Stub: option writes land in the map the get_option() stub reads. */
function update_option( $name, $value ) {
	$GLOBALS['sysmda_test_options'][ $name ] = $value;

	return true;
}

/**
 * Stub: the registered post type. Types are public unless a test registers them
 * otherwise, which is what an inactive-then-changed provider looks like.
 */
function get_post_type_object( $type ) {
	if ( array_key_exists( $type, $GLOBALS['sysmda_test_post_types'] ) ) {
		return $GLOBALS['sysmda_test_post_types'][ $type ];
	}

	return (object) array(
		'name'   => $type,
		'public' => true,
	);
}

/**
 * Stub: whether a visitor is authenticated. Drives the split between the shared
 * public representation and a request that may render in a visitor's context.
 */
function is_user_logged_in() {
	return ! empty( $GLOBALS['sysmda_test_logged_in'] );
}

/** Stub: user objects, read when a display-name change invalidates the cache. */
function get_userdata( $user_id ) {
	return isset( $GLOBALS['sysmda_test_users'][ $user_id ] ) ? $GLOBALS['sysmda_test_users'][ $user_id ] : false;
}

function get_permalink( $post ) {
	return $post->permalink;
}

function get_post_meta( $post_id, $key, $single = false ) {
	return isset( $GLOBALS['sysmda_test_meta'][ $post_id ][ $key ] )
		? $GLOBALS['sysmda_test_meta'][ $post_id ][ $key ]
		: ( $single ? '' : array() );
}

/**
 * Stub: whether the row exists at all, which is NOT the same question as
 * whether the value is truthy — an empty string is a stored value, and the
 * extra-meta fingerprint turns on exactly this distinction.
 */
function metadata_exists( $meta_type, $object_id, $meta_key ) {
	return isset( $GLOBALS['sysmda_test_meta'][ $object_id ][ $meta_key ] );
}

/**
 * Stub: ACF field values, available only where a fixture sets one.
 *
 * array_key_exists(), not isset(): ACF returns null for a key it cannot resolve,
 * and isset() is false for a stored null — so a fixture pinning that behaviour
 * would never reach the code under test.
 */
function get_field( $key, $post_id = false ) {
	return array_key_exists( $key, $GLOBALS['sysmda_test_fields'][ $post_id ] ?? array() )
		? $GLOBALS['sysmda_test_fields'][ $post_id ][ $key ]
		: false;
}

function has_excerpt( $post ) {
	return '' !== trim( (string) $post->post_excerpt );
}

function get_the_excerpt( $post ) {
	return $post->post_excerpt;
}

function strip_shortcodes( $content ) {
	return $content;
}

/**
 * Stub: expands the single tag the pipeline tests use. Core short-circuits on
 * content carrying no bracket at all, and so does the caller, so the stub only
 * has to be faithful about *what* it rewrites — deliberately with no notion of
 * markup, which is the property the code-masking pass exists to compensate for.
 */
function do_shortcode( $content ) {
	return str_replace( '[demo]', 'EXPANDED', $content );
}

/**
 * Stub: an approximation of core's paragraph wrapping, faithful for the shapes
 * these fixtures use and no further. It models the two behaviours the tests
 * turn on — splitting on blank lines, and leaving existing block-level markup
 * alone while wrapping bare text in a paragraph — and nothing else. Named as an
 * approximation on purpose: a stub that pretended to be complete would be the
 * more dangerous kind, and the escaping this enables was ultimately confirmed
 * against real WordPress on staging rather than here.
 */
function wpautop( $text, $br = true ) {
	$text = trim( (string) $text );

	if ( '' === $text ) {
		return '';
	}

	$out = '';
	foreach ( preg_split( '~\n\s*\n~', $text ) as $chunk ) {
		$chunk = trim( $chunk );

		if ( '' === $chunk ) {
			continue;
		}

		$out .= preg_match( '~^<(p|div|figure|ul|ol|table|pre|blockquote|h[1-6])\b~i', $chunk )
			? $chunk
			: '<p>' . $chunk . '</p>';
	}

	return $out;
}

/**
 * Stub: core returns a static block's saved markup, which is what the render
 * pipeline concatenates. Dynamic blocks (a callback) are out of scope here.
 */
function render_block( $block ) {
	return isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
}

function wp_strip_all_tags( $text ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
	return strip_tags( $text );
}

function wp_parse_url( $url, $component = -1 ) {
	return -1 === $component ? parse_url( $url ) : parse_url( $url, $component );
}

function untrailingslashit( $value ) {
	return rtrim( $value, '/' );
}

/** Stub: site origin used as the fallback base for unparseable permalinks. */
function home_url( $path = '' ) {
	return 'https://example.com' . $path;
}

function add_query_arg( $key, $value, $url ) {
	$sep = ( false === strpos( $url, '?' ) ) ? '?' : '&';
	return $url . $sep . $key . '=' . $value;
}

function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	$atts = (array) $atts;
	$out  = array();

	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}

	return $out;
}

/**
 * Stub: transliteration of accented Latin characters, used to build the download
 * file name. Only the accents the tests exercise; anything else is left as-is,
 * exactly like core, so the ASCII filter in download_filename() is what has to
 * drop the rest.
 */
function remove_accents( $text ) {
	return strtr(
		$text,
		array(
			'à' => 'a',
			'á' => 'a',
			'è' => 'e',
			'é' => 'e',
			'ì' => 'i',
			'í' => 'i',
			'ò' => 'o',
			'ó' => 'o',
			'ù' => 'u',
			'ú' => 'u',
			'ç' => 'c',
			'ñ' => 'n',
		)
	);
}

/**
 * Stub: core's file-name sanitizer, reduced to the characters that matter here —
 * the ones that must not survive into the `download` attribute.
 */
function sanitize_file_name( $name ) {
	$name = str_replace( array( '?', '[', ']', '/', '\\', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%', '+', chr( 0 ) ), '', $name );
	$name = preg_replace( '/[\r\n\t -]+/', '-', $name );
	return trim( $name, '.-_' );
}

function get_shortcode_regex( $tags = null ) {
	// Simplified core regex, sufficient for the tested tags.
	$tagregexp = implode( '|', array_map( 'preg_quote', (array) $tags ) );
	return '(\\[)(' . $tagregexp . ')(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)';
}

/**
 * Stub matching WordPress core `sanitize_html_class()` for the relevant subset:
 * strip %-octets, then keep only A-Z a-z 0-9 _ - (normalizes, does not reject).
 */
function sanitize_html_class( $class, $fallback = '' ) {
	$sanitized = preg_replace( '|%[a-fA-F0-9][a-fA-F0-9]|', '', (string) $class );
	$sanitized = preg_replace( '/[^A-Za-z0-9_-]/', '', $sanitized );
	if ( '' === $sanitized && '' !== (string) $fallback ) {
		return sanitize_html_class( $fallback );
	}
	return $sanitized;
}

/**
 * Stub matching WordPress core `sanitize_key()`: lowercase, then keep only
 * a-z 0-9 _ - (used for the taxonomy-selection slugs).
 */
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

/** Stub: strip tags, collapse whitespace, trim (keeps slashes/colons/URLs). */
function sanitize_text_field( $str ) {
	$str = strip_tags( (string) $str );
	$str = preg_replace( '/[\r\n\t ]+/', ' ', $str );
	return trim( $str );
}

/** Stub: title from the post object. */
function get_the_title( $post ) {
	return $post->post_title;
}

/** Stub: published/modified time; the tests preset ISO strings on the post. */
function get_post_time( $format, $gmt, $post ) {
	return $post->sysmda_published;
}

function get_post_modified_time( $format, $gmt, $post ) {
	return $post->sysmda_modified;
}

/** Stub: author display name from the authors map (missing => empty string). */
function get_the_author_meta( $field, $user_id ) {
	return isset( $GLOBALS['sysmda_test_authors'][ $user_id ] ) ? $GLOBALS['sysmda_test_authors'][ $user_id ] : '';
}

/** Stub: featured-image attachment ID from the post (0 => none). */
function get_post_thumbnail_id( $post ) {
	return $post->sysmda_thumb_id;
}

/** Stub: attachment URL from the attachments map (missing => false). */
function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
	return isset( $GLOBALS['sysmda_test_attachments'][ $id ] ) ? $GLOBALS['sysmda_test_attachments'][ $id ] : false;
}

/** Stub: post terms from the terms map (missing => false, like core). */
function get_the_terms( $post, $taxonomy ) {
	return isset( $GLOBALS['sysmda_test_terms'][ $post->ID ][ $taxonomy ] )
		? $GLOBALS['sysmda_test_terms'][ $post->ID ][ $taxonomy ]
		: false;
}

/** Stub: no magic quotes to strip in the tests. */
function post_password_required( $post ) {
	// Real WordPress semantics, which this stub used to get wrong: the answer is
	// "does THIS VISITOR still have to supply the password", not "is the post
	// protected". A valid wp-postpass_* cookie makes it false while the post is
	// still protected. Modelling it correctly is what exposes the 0.26.3 defect;
	// the previous version returned `! empty( $post->post_password )` and so
	// quietly encoded the assumption the code was making.
	if ( ! empty( $GLOBALS['sysmda_test_password_cookie'] ) ) {
		return false;
	}

	return ! empty( $post->post_password );
}

/** Stub: post format, driven by a test-only property (false = standard format). */
function get_post_format( $post = null ) {
	return isset( $post->post_format ) ? $post->post_format : false;
}

function esc_url_raw( $url ) {
	return $url;
}

function wp_unslash( $value ) {
	return $value;
}

/*
 * Escaping stubs. Modelled on the real functions closely enough for the markup
 * assertions to mean something: esc_attr/esc_html encode the characters that
 * would break out of an attribute or a text node, and esc_url additionally drops
 * anything that is not an http(s) URL — so a test feeding `javascript:` a URL
 * still sees it rejected.
 */
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( $url ) {
	$url = (string) $url;

	if ( 1 !== preg_match( '#^(https?:)?//#i', $url ) ) {
		return '';
	}

	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}

/** Stub: no translation catalogs in the harness, the source string is returned. */
function __( $text, $domain = 'default' ) {
	return $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return esc_html( $text );
}

function esc_attr__( $text, $domain = 'default' ) {
	return esc_attr( $text );
}

/** Stub: unique IDs for multiple shortcode instances on one page. */
function wp_unique_id( $prefix = '' ) {
	static $id = 0;
	++$id;
	return $prefix . $id;
}

/** Asset stubs used by the shortcode's lazy registration path. */
function wp_style_is( $handle, $status = 'enqueued' ) {
	return ! empty( $GLOBALS['sysmda_test_assets']['styles'][ $handle ][ $status ] );
}

function wp_script_is( $handle, $status = 'enqueued' ) {
	return ! empty( $GLOBALS['sysmda_test_assets']['scripts'][ $handle ][ $status ] );
}

function wp_register_style( $handle, $src, $deps = array(), $ver = false, $media = 'all' ) {
	$GLOBALS['sysmda_test_assets']['styles'][ $handle ] = array(
		'registered' => true,
		'enqueued'   => false,
		'src'        => $src,
	);
	return true;
}

function wp_register_script( $handle, $src, $deps = array(), $ver = false, $args = array() ) {
	$GLOBALS['sysmda_test_assets']['scripts'][ $handle ] = array(
		'registered' => true,
		'enqueued'   => false,
		'src'        => $src,
	);
	return true;
}

function wp_localize_script( $handle, $object_name, $l10n ) {
	return true;
}

function wp_enqueue_style( $handle ) {
	$GLOBALS['sysmda_test_assets']['styles'][ $handle ]['enqueued'] = true;
	return true;
}

function wp_enqueue_script( $handle ) {
	$GLOBALS['sysmda_test_assets']['scripts'][ $handle ]['enqueued'] = true;
	return true;
}

function did_action( $hook_name ) {
	return isset( $GLOBALS['sysmda_test_did_actions'][ $hook_name ] )
		? $GLOBALS['sysmda_test_did_actions'][ $hook_name ]
		: 0;
}

function doing_action( $hook_name = null ) {
	return isset( $GLOBALS['sysmda_test_doing_action'] ) && $hook_name === $GLOBALS['sysmda_test_doing_action'];
}

function add_action( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['sysmda_test_actions'][ $hook_name ][ $priority ][] = $callback;
	return true;
}

/**
 * Stub: records the registration only. Dispatch is not modelled — apply_filters()
 * above serves forced values — but WHERE a callback sits in the priority order
 * is a property of the registration, and it is the property that was wrong: a
 * callback that REPLACES its input has to run before site code, or it discards
 * whatever that code returned.
 */
function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['sysmda_test_registered_filters'][ $hook_name ][] = $priority;
	return true;
}

/** Stub: dispatches registered callbacks by priority and tracks nested hooks. */
function do_action( $hook_name, ...$args ) {
	$GLOBALS['sysmda_test_did_actions'][ $hook_name ] = did_action( $hook_name ) + 1;

	$had_previous = array_key_exists( 'sysmda_test_doing_action', $GLOBALS );
	$previous     = $had_previous ? $GLOBALS['sysmda_test_doing_action'] : null;
	$GLOBALS['sysmda_test_doing_action'] = $hook_name;

	if ( isset( $GLOBALS['sysmda_test_actions'][ $hook_name ] ) ) {
		ksort( $GLOBALS['sysmda_test_actions'][ $hook_name ], SORT_NUMERIC );

		foreach ( $GLOBALS['sysmda_test_actions'][ $hook_name ] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				call_user_func_array( $callback, $args );
			}
		}
	}

	if ( $had_previous ) {
		$GLOBALS['sysmda_test_doing_action'] = $previous;
	} else {
		unset( $GLOBALS['sysmda_test_doing_action'] );
	}
}

function wp_print_styles( $handles = false ) {
	$handles = is_array( $handles ) ? $handles : array( $handles );

	foreach ( $handles as $handle ) {
		if ( isset( $GLOBALS['sysmda_test_assets']['styles'][ $handle ] ) ) {
			$GLOBALS['sysmda_test_assets']['styles'][ $handle ]['done'] = true;
			$GLOBALS['sysmda_test_assets']['styles'][ $handle ]['print_count'] =
				isset( $GLOBALS['sysmda_test_assets']['styles'][ $handle ]['print_count'] )
					? $GLOBALS['sysmda_test_assets']['styles'][ $handle ]['print_count'] + 1
					: 1;
		}
	}

	return array();
}

function wp_print_scripts( $handles = false ) {
	$handles = is_array( $handles ) ? $handles : array( $handles );

	foreach ( $handles as $handle ) {
		if ( isset( $GLOBALS['sysmda_test_assets']['scripts'][ $handle ] ) ) {
			$GLOBALS['sysmda_test_assets']['scripts'][ $handle ]['done'] = true;
			$GLOBALS['sysmda_test_assets']['scripts'][ $handle ]['print_count'] =
				isset( $GLOBALS['sysmda_test_assets']['scripts'][ $handle ]['print_count'] )
					? $GLOBALS['sysmda_test_assets']['scripts'][ $handle ]['print_count'] + 1
					: 1;
		}
	}

	return $handles;
}

/**
 * Stub: records the status codes the conditional-request logic would send, so a
 * 304 can be asserted without a real HTTP response ($GLOBALS reset per test).
 */
function status_header( $code ) {
	$GLOBALS['sysmda_test_status'][] = (int) $code;
}

/** Stub: taxonomies registered for a post type (always called with 'objects'). */
function get_object_taxonomies( $post_type, $output = 'names' ) {
	return isset( $GLOBALS['sysmda_test_taxonomies'][ $post_type ] )
		? $GLOBALS['sysmda_test_taxonomies'][ $post_type ]
		: array();
}

/** Stub: JSON encoding used to fingerprint the taxonomy data. */
function wp_json_encode( $data ) {
	return json_encode( $data );
}

/** Minimal WP_Error stub: get_the_terms returns one for unknown taxonomies. */
class WP_Error {
	public function __construct( $code = '', $message = '' ) {}
}

/** Stub: pluck a field from a list of objects/arrays. */
function wp_list_pluck( $list, $field ) {
	$out = array();
	foreach ( (array) $list as $item ) {
		if ( is_object( $item ) ) {
			$out[] = $item->$field;
		} elseif ( is_array( $item ) ) {
			$out[] = $item[ $field ];
		}
	}
	return $out;
}

/** Minimal WP_Post stub (in the global namespace, as in WordPress). */
class WP_Post {
	public $ID           = 0;
	public $post_type    = 'post';
	public $post_status  = 'publish';
	public $post_title   = '';
	public $post_author  = 0;
	public $post_content = '';
	public $post_excerpt   = '';
	public $post_password  = '';
	public $post_name      = '';
	public $permalink      = '';
	/** GMT modification time: part of the cache validity hash / ETag. */
	public $post_modified_gmt = '';
	/** Test-only preset read by the get_post_format() stub (false = standard). */
	public $post_format = false;
	/** Test-only presets read by the get_post_time/thumbnail stubs above. */
	public $sysmda_published = '';
	public $sysmda_modified  = '';
	public $sysmda_thumb_id  = 0;

	public function __construct( array $props = array() ) {
		foreach ( $props as $k => $v ) {
			$this->$k = $v;
		}
	}
}

// ─── Classes under test ───────────────────────────────────────────────────────

/*
 * The Markdown conversion tests need league/html-to-markdown, which lives in
 * vendor/. Loaded when present; the few tests that need it are skipped with an
 * explicit notice otherwise, so `php tests/run-tests.php` still works in a bare
 * checkout. CI installs the dependencies, so they always run there.
 */
$GLOBALS['sysmda_has_vendor'] = is_readable( __DIR__ . '/../vendor/autoload.php' );

if ( $GLOBALS['sysmda_has_vendor'] ) {
	require __DIR__ . '/../vendor/autoload.php';
}

require __DIR__ . '/../src/AcceptNegotiator.php';
require __DIR__ . '/../src/CodeRegions.php';
require __DIR__ . '/../src/ShortcodeCleaner.php';
require __DIR__ . '/../src/BlockCleaner.php';
require __DIR__ . '/../src/ContentRenderer.php';
require __DIR__ . '/../src/CodeFence.php';
require __DIR__ . '/../src/MarkdownConverter.php';

// These implement a library interface, so they can only be loaded with vendor/
// present. MarkdownConverter references them inside a method body, which PHP
// resolves only when that method runs.
if ( $GLOBALS['sysmda_has_vendor'] ) {
	require __DIR__ . '/../src/CodeElementConverter.php';
	require __DIR__ . '/../src/SafeParagraphConverter.php';
	require __DIR__ . '/../src/SafeImageConverter.php';
	require __DIR__ . '/../src/SafeLinkConverter.php';
}
require __DIR__ . '/../src/BuilderDetector.php';
require __DIR__ . '/../src/BuilderCensus.php';
require __DIR__ . '/../src/BuilderAdapter.php';
require __DIR__ . '/../src/BricksAdapter.php';
require __DIR__ . '/../src/PostSupport.php';
require __DIR__ . '/../src/WooCommerceCompat.php';
require __DIR__ . '/../src/MetadataBuilder.php';
require __DIR__ . '/../src/MarkdownController.php';
require __DIR__ . '/../src/LiteSpeedCompat.php';
require __DIR__ . '/../src/HitCounter.php';
require __DIR__ . '/../src/AdminSettings.php';
require __DIR__ . '/../src/Shortcodes.php';
require __DIR__ . '/../src/MarkdownActions.php';
require __DIR__ . '/../src/AcfIntegration.php';
require __DIR__ . '/../src/MetaFields.php';
require __DIR__ . '/../src/CacheResponseInspector.php';
require __DIR__ . '/../src/CacheCheckVerdict.php';
require __DIR__ . '/../src/CacheCheckRunner.php';
require __DIR__ . '/../src/CacheCheckRetryGuard.php';

// Declared inside the plugin's namespace, so it shadows the built-in header()
// for the classes above and makes the emitted response headers assertable.
require __DIR__ . '/namespaced-stubs.php';

$GLOBALS['sysmda_test_headers'] = array(); // Captured header lines, reset per test.

use Diecieventi\SystemMarkdownAlternate\AcceptNegotiator;
use Diecieventi\SystemMarkdownAlternate\AcfIntegration;
use Diecieventi\SystemMarkdownAlternate\AdminSettings;
use Diecieventi\SystemMarkdownAlternate\BlockCleaner;
use Diecieventi\SystemMarkdownAlternate\BricksAdapter;
use Diecieventi\SystemMarkdownAlternate\BuilderAdapter;
use Diecieventi\SystemMarkdownAlternate\BuilderCensus;
use Diecieventi\SystemMarkdownAlternate\BuilderDetector;
use Diecieventi\SystemMarkdownAlternate\CacheCheckRunner;
use Diecieventi\SystemMarkdownAlternate\CacheCheckVerdict;
use Diecieventi\SystemMarkdownAlternate\CacheResponseInspector;
use Diecieventi\SystemMarkdownAlternate\CodeElementConverter;
use Diecieventi\SystemMarkdownAlternate\CodeFence;
use Diecieventi\SystemMarkdownAlternate\CodeRegions;
use Diecieventi\SystemMarkdownAlternate\ContentRenderer;
use Diecieventi\SystemMarkdownAlternate\PostSupport;
use Diecieventi\SystemMarkdownAlternate\HitCounter;
use Diecieventi\SystemMarkdownAlternate\LiteSpeedCompat;
use Diecieventi\SystemMarkdownAlternate\MarkdownController;
use Diecieventi\SystemMarkdownAlternate\MarkdownConverter;
use Diecieventi\SystemMarkdownAlternate\MarkdownActions;
use Diecieventi\SystemMarkdownAlternate\MetaFields;
use Diecieventi\SystemMarkdownAlternate\MetadataBuilder;
use Diecieventi\SystemMarkdownAlternate\SafeImageConverter;
use Diecieventi\SystemMarkdownAlternate\SafeLinkConverter;
use Diecieventi\SystemMarkdownAlternate\ShortcodeCleaner;
use Diecieventi\SystemMarkdownAlternate\Shortcodes;
use Diecieventi\SystemMarkdownAlternate\WooCommerceCompat;
use League\HTMLToMarkdown\Converter\ConverterInterface;
use League\HTMLToMarkdown\ElementInterface;
use League\HTMLToMarkdown\HtmlConverter;
use League\HTMLToMarkdown\PreConverterInterface;

// ─── Micro-framework ─────────────────────────────────────────────────────────

$GLOBALS['sysmda_failures'] = 0;
$GLOBALS['sysmda_asserts']  = 0;

function check( $label, $expected, $actual ) {
	++$GLOBALS['sysmda_asserts'];
	if ( $expected === $actual ) {
		return;
	}
	++$GLOBALS['sysmda_failures'];
	echo "FAIL: {$label}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
}

/**
 * Runs $callback with $_SERVER['REQUEST_METHOD'] set, and restores its absence
 * afterwards: the harness is not an HTTP request, and a method left behind would
 * silently change what every later test exercises.
 */
function sysmda_with_method( $method, callable $callback ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$result                    = $callback();
	unset( $_SERVER['REQUEST_METHOD'] );
	return $result;
}

/**
 * Creates an invokable reflection method across the supported PHP range.
 *
 * Private methods require setAccessible() through PHP 8.0. Since PHP 8.1 they
 * are invokable without it, and PHP 8.5 deprecates the now-no-op call.
 */
function sysmda_reflection_method( $class, $method ) {
	$reflection = new ReflectionMethod( $class, $method );

	if ( PHP_VERSION_ID < 80100 ) {
		$reflection->setAccessible( true );
	}

	return $reflection;
}

// ─── AcceptNegotiator ────────────────────────────────────────────────────────

// parse: default q, clamping, duplicates at maximum q, malformed ranges ignored.
check( 'parse: q default 1.0', array( 'text/html' => 1.0 ), AcceptNegotiator::parse( 'text/html' ) );
check( 'parse: explicit q', array( 'text/html' => 0.5 ), AcceptNegotiator::parse( 'text/html;q=0.5' ) );
check( 'parse: clamp to [0,1]', array( 'text/html' => 1.0 ), AcceptNegotiator::parse( 'text/html;q=7' ) );
// A non-numeric weight used to default to 1.0, i.e. the STRONGEST preference:
// `text/markdown;q=banana` then outranked `text/html` and served Markdown to a
// client that never asked for it. The range is dropped instead. A numeric
// weight is still kept and clamped, out of range included.
check( 'parse: non-numeric q drops the range', array(), AcceptNegotiator::parse( 'text/html;q=abc' ) );
check( 'parse: empty q drops the range', array(), AcceptNegotiator::parse( 'text/html;q=' ) );
check(
	'parse: malformed q cannot outrank a valid range',
	array( 'text/html' => 1.0 ),
	AcceptNegotiator::parse( 'text/html,text/markdown;q=banana' )
);
check(
	'quality: malformed markdown weight loses to html',
	0.0,
	AcceptNegotiator::quality( 'text/html,text/markdown;q=banana', 'text/markdown' )
);
check( 'parse: duplicate => maximum q', array( 'text/html' => 0.9 ), AcceptNegotiator::parse( 'text/html;q=0.2, text/html;q=0.9' ) );
check( 'parse: missing slash ignored', array(), AcceptNegotiator::parse( 'html, json' ) );
check( 'parse: empty', array(), AcceptNegotiator::parse( '' ) );
check( 'parse: case-insensitive', array( 'text/html' => 1.0 ), AcceptNegotiator::parse( 'TEXT/HTML' ) );

// quality: specificity: exact match > type/* > */*.
$accept = 'text/markdown;q=0.9, text/*;q=0.5, */*;q=0.1';
check( 'quality: exact match', 0.9, AcceptNegotiator::quality( $accept, 'text/markdown' ) );
check( 'quality: subtype wildcard', 0.5, AcceptNegotiator::quality( $accept, 'text/html' ) );
check( 'quality: full wildcard', 0.1, AcceptNegotiator::quality( $accept, 'image/png' ) );
check( 'quality: unaccepted type', 0.0, AcceptNegotiator::quality( 'text/html', 'application/json' ) );
check( 'quality: explicit q=0', 0.0, AcceptNegotiator::quality( 'text/html;q=0', 'text/html' ) );

// explicit_quality: no wildcard fallback.
check( 'explicit: listed', 0.9, AcceptNegotiator::explicit_quality( $accept, 'text/markdown' ) );
check( 'explicit: covered only by wildcard => null', null, AcceptNegotiator::explicit_quality( '*/*', 'text/markdown' ) );
check( 'explicit: absent => null', null, AcceptNegotiator::explicit_quality( 'text/html', 'text/markdown' ) );

// Key negotiation scenario: Accept "*/*" (curl) does NOT prefer Markdown.
check( 'negotiation: curl */* remains HTML', null, AcceptNegotiator::explicit_quality( '*/*', 'text/markdown' ) );
// Scenario: explicit Markdown with the same q as HTML → served (md >= html).
check(
	'negotiation: equal q => Markdown',
	true,
	AcceptNegotiator::explicit_quality( 'text/markdown, text/html', 'text/markdown' )
		>= AcceptNegotiator::quality( 'text/markdown, text/html', 'text/html' )
);

// ─── BlockCleaner ────────────────────────────────────────────────────────────

/** ShortcodeCleaner that changes nothing: expansion is tested separately. */
class PassthroughShortcodeCleaner extends ShortcodeCleaner {
	public function strip( string $content ): string {
		return $content;
	}
}

/**
 * A parsed block that carries saved markup, as post content does.
 *
 * make_block() below builds structure only (empty innerHTML): it exists for the
 * cleaning tests, which care about which blocks survive. The source-content
 * passes care about the text the survivors carry, so they need the markup too.
 */
function sysmda_source_block( $name, $inner_html, $attrs = array() ) {
	return array(
		'blockName'    => $name,
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerContent' => array( $inner_html ),
		'innerHTML'    => $inner_html,
	);
}

function make_block( $name, $inner_blocks = array(), $attrs = array() ) {
	$inner_content = array();
	foreach ( $inner_blocks as $ib ) {
		$inner_content[] = null;
	}
	return array(
		'blockName'    => $name,
		'attrs'        => $attrs,
		'innerBlocks'  => $inner_blocks,
		'innerContent' => $inner_content,
		'innerHTML'    => '',
	);
}

$cleaner = new BlockCleaner( new PassthroughShortcodeCleaner() );

// Exclusion by blockName.
$out = $cleaner->clean( array( make_block( 'core/paragraph' ), make_block( 'gravityforms/form' ) ) );
check( 'blocks: form excluded', 1, count( $out ) );
check( 'blocks: paragraph preserved', 'core/paragraph', $out[0]['blockName'] );

// Ninja Forms and Formidable form-embed blocks, verified against each
// plugin's own source rather than guessed at.
$out = $cleaner->clean( array( make_block( 'core/paragraph' ), make_block( 'ninja-forms/form' ), make_block( 'formidable/simple-form' ) ) );
check( 'blocks: ninja-forms/form excluded by default', 1, count( $out ) );
check( 'blocks: formidable/simple-form excluded by default', 'core/paragraph', $out[0]['blockName'] );

// Exclusion by className, including nested blocks, with innerContent realignment.
$group = make_block(
	'core/group',
	array(
		make_block( 'core/paragraph' ),
		make_block( 'core/paragraph', array(), array( 'className' => 'x md-exclude y' ) ),
		make_block( 'core/paragraph' ),
	)
);
$out = $cleaner->clean( array( $group ) );
check( 'blocks: inner block excluded by class', 2, count( $out[0]['innerBlocks'] ) );
check( 'blocks: innerContent realigned', 2, count( array_filter( $out[0]['innerContent'], 'is_null' ) ) );

// Preserve freeform content (null blockName).
$out = $cleaner->clean( array( array( 'blockName' => null, 'attrs' => array(), 'innerBlocks' => array(), 'innerContent' => array( '<p>x</p>' ), 'innerHTML' => '<p>x</p>' ) ) );
check( 'blocks: freeform preserved', 1, count( $out ) );

// core/block expansion: referenced content is cleaned.
$GLOBALS['sysmda_test_posts'][10] = new WP_Post(
	array(
		'ID'           => 10,
		'post_type'    => 'wp_block',
		'post_status'  => 'publish',
		'post_content' => 'PATTERN_A',
	)
);
$GLOBALS['sysmda_test_parsed']['PATTERN_A'] = array( make_block( 'core/paragraph' ), make_block( 'wpforms/form-selector' ) );

$out = $cleaner->clean( array( make_block( 'core/block', array(), array( 'ref' => 10 ) ) ) );
check( 'reusable: expanded and cleaned', 1, count( $out ) );
check( 'reusable: paragraph remains', 'core/paragraph', $out[0]['blockName'] );

// core/block pointing to a draft or missing post → discarded.
$GLOBALS['sysmda_test_posts'][11] = new WP_Post( array( 'ID' => 11, 'post_type' => 'wp_block', 'post_status' => 'draft', 'post_content' => 'X' ) );
check( 'reusable: draft discarded', array(), $cleaner->clean( array( make_block( 'core/block', array(), array( 'ref' => 11 ) ) ) ) );
check( 'reusable: nonexistent ref discarded', array(), $cleaner->clean( array( make_block( 'core/block', array(), array( 'ref' => 999 ) ) ) ) );

// A password-protected pattern has no Markdown representation, exactly as it has
// no HTML one: core's own render_block_core_block() refuses a reference whose
// post_password is set, so expanding it here published — anonymously, in the
// .md and in the front-matter description — text the
// page itself does not carry. The test is on the content, never on whether this
// visitor happens to hold the password.
$GLOBALS['sysmda_test_posts'][14] = new WP_Post(
	array(
		'ID'            => 14,
		'post_type'     => 'wp_block',
		'post_status'   => 'publish',
		'post_content'  => 'PATTERN_LOCKED',
		'post_password' => 'secret',
	)
);
$GLOBALS['sysmda_test_parsed']['PATTERN_LOCKED'] = array( make_block( 'core/paragraph' ) );
check( 'reusable: password-protected discarded', array(), $cleaner->clean( array( make_block( 'core/block', array(), array( 'ref' => 14 ) ) ) ) );

// "0" is a password like any other. Core's guard is `! empty()`, which reads it
// as unprotected; this one is deliberately stricter, and the difference is worth
// pinning rather than rediscovering.
$GLOBALS['sysmda_test_posts'][15] = new WP_Post(
	array(
		'ID'            => 15,
		'post_type'     => 'wp_block',
		'post_status'   => 'publish',
		'post_content'  => 'PATTERN_LOCKED',
		'post_password' => '0',
	)
);
check( 'reusable: password "0" is still a password', array(), $cleaner->clean( array( make_block( 'core/block', array(), array( 'ref' => 15 ) ) ) ) );

// The guard has to hold at every level of the expansion, not only at the first:
// a public pattern referencing a protected one keeps its own content and nothing
// of the protected reference.
$GLOBALS['sysmda_test_posts'][16] = new WP_Post(
	array(
		'ID'           => 16,
		'post_type'    => 'wp_block',
		'post_status'  => 'publish',
		'post_content' => 'PATTERN_WRAPPER',
	)
);
$GLOBALS['sysmda_test_parsed']['PATTERN_WRAPPER'] = array(
	make_block( 'core/paragraph' ),
	make_block( 'core/block', array(), array( 'ref' => 14 ) ),
);
$out = $cleaner->clean( array( make_block( 'core/block', array(), array( 'ref' => 16 ) ) ) );
check( 'nested reusable: protected reference dropped', 1, count( $out ) );
check( 'nested reusable: public sibling kept', 'core/paragraph', $out[0]['blockName'] );

// Recursion guard: a pattern that references itself.
$GLOBALS['sysmda_test_posts'][12] = new WP_Post( array( 'ID' => 12, 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_content' => 'PATTERN_SELF' ) );
$GLOBALS['sysmda_test_parsed']['PATTERN_SELF'] = array( make_block( 'core/paragraph' ), make_block( 'core/block', array(), array( 'ref' => 12 ) ) );
$out = $cleaner->clean( array( make_block( 'core/block', array(), array( 'ref' => 12 ) ) ) );
check( 'reusable: cycle stopped', 1, count( $out ) );

// Nested expansion inside a wrapper: placeholders are multiplied.
$GLOBALS['sysmda_test_parsed']['PATTERN_A2'] = array( make_block( 'core/paragraph' ), make_block( 'core/paragraph' ) );
$GLOBALS['sysmda_test_posts'][13] = new WP_Post( array( 'ID' => 13, 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_content' => 'PATTERN_A2' ) );
$out = $cleaner->clean( array( make_block( 'core/group', array( make_block( 'core/block', array(), array( 'ref' => 13 ) ) ) ) ) );
check( 'nested reusable: 2 innerBlocks', 2, count( $out[0]['innerBlocks'] ) );
check( 'nested reusable: 2 placeholders', 2, count( $out[0]['innerContent'] ) );

// ─── ContentRenderer::absolutize ─────────────────────────────────────────────
//
// absolutize() is private (an internal step of the render pipeline); it is
// exercised through reflection rather than widening the public API for tests.

$sysmda_renderer   = new ContentRenderer( new BlockCleaner( new ShortcodeCleaner() ), new ShortcodeCleaner() );
$sysmda_abs_method = sysmda_reflection_method( ContentRenderer::class, 'absolutize' );

$sysmda_abs = function ( $url ) use ( $sysmda_abs_method, $sysmda_renderer ) {
	return $sysmda_abs_method->invoke( $sysmda_renderer, $url, 'https://example.com/blog/my-post/' );
};

// Relative URLs are resolved against the permalink. The base ends with a
// slash (pretty permalinks do), so the permalink itself is the directory.
check( 'absolutize: document-relative', 'https://example.com/blog/my-post/other', $sysmda_abs( 'other' ) );
check( 'absolutize: root-relative', 'https://example.com/about', $sysmda_abs( '/about' ) );
check( 'absolutize: parent segment', 'https://example.com/blog/other', $sysmda_abs( '../other' ) );

// Absolute and protocol-relative URLs are left untouched (any case).
check( 'absolutize: absolute https', 'https://other.test/x', $sysmda_abs( 'https://other.test/x' ) );
check( 'absolutize: uppercase scheme', 'HTTPS://other.test/x', $sysmda_abs( 'HTTPS://other.test/x' ) );
check( 'absolutize: protocol-relative', '//cdn.test/x.png', $sysmda_abs( '//cdn.test/x.png' ) );

// Non-hierarchical schemes and fragments must survive verbatim. Scheme names
// are case-insensitive (RFC 3986), so the uppercase spellings must not be
// mistaken for relative paths and rewritten.
check( 'absolutize: mailto', 'mailto:info@example.com', $sysmda_abs( 'mailto:info@example.com' ) );
check( 'absolutize: MAILTO uppercase', 'MAILTO:info@example.com', $sysmda_abs( 'MAILTO:info@example.com' ) );
check( 'absolutize: Mailto mixed case', 'Mailto:info@example.com', $sysmda_abs( 'Mailto:info@example.com' ) );
check( 'absolutize: tel', 'tel:+390212345', $sysmda_abs( 'tel:+390212345' ) );
check( 'absolutize: TEL uppercase', 'TEL:+390212345', $sysmda_abs( 'TEL:+390212345' ) );
check( 'absolutize: data', 'data:image/png;base64,AAA', $sysmda_abs( 'data:image/png;base64,AAA' ) );
check( 'absolutize: DATA uppercase', 'DATA:image/png;base64,AAA', $sysmda_abs( 'DATA:image/png;base64,AAA' ) );
check( 'absolutize: fragment', '#section-2', $sysmda_abs( '#section-2' ) );

// Dot-segment removal applies to the path and to nothing else. A query or a
// fragment is opaque text: `?return=/a/../b` is a value that happens to look
// like a path, and normalizing it rewrote the value — and, in the fragment case,
// consumed the very document the link points at (`../asset#section/../other`
// resolved to `/blog/other`, with `asset` gone).
check( 'absolutize: dots inside a query are not path navigation', 'https://example.com/blog/asset?return=/a/../b', $sysmda_abs( '../asset?return=/a/../b' ) );
check( 'absolutize: dots inside a fragment are not path navigation', 'https://example.com/blog/asset#section/../other', $sysmda_abs( '../asset#section/../other' ) );
check( 'absolutize: query and fragment kept together', 'https://example.com/blog/my-post/x?y=1#z', $sysmda_abs( './x?y=1#z' ) );

// A dot segment in final position names a directory, so it leaves the trailing
// slash behind (RFC 3986 §5.2.4 step 2C replaces the last `/..` with a `/`).
check( 'absolutize: terminal .. keeps the trailing slash', 'https://example.com/blog/', $sysmda_abs( '..' ) );
check( 'absolutize: terminal . keeps the trailing slash', 'https://example.com/blog/my-post/', $sysmda_abs( '.' ) );

// The only empty segment `..` may not consume is the leading one carrying the
// root slash. Refusing to pop ANY empty segment also protected the one inside a
// doubled slash, and `/a//../b` came out `/a//b`.
check( 'absolutize: doubled slash before ..', 'https://example.com/a/b', $sysmda_abs( '/a//../b' ) );
check( 'absolutize: traversal above the root stops at it', 'https://example.com/up', $sysmda_abs( '../../../up' ) );

// Percent-encoded dots are a name, not a dot segment, and stay encoded.
check( 'absolutize: percent-encoded dots are not dot segments', 'https://example.com/blog/my-post/%2e%2e/x', $sysmda_abs( '%2e%2e/x' ) );

// Query-only references still resolve against the base PATH, not its directory.
check( 'absolutize: query-only against the base path', 'https://example.com/blog/my-post/?page=2', $sysmda_abs( '?page=2' ) );

// ─── ContentRenderer::expand_shortcodes ──────────────────────────────────────
//
// Shortcodes have to be expanded on both source branches — render_block() does
// not do it, and the pipeline skips the_content, which is what does it on the
// front end — while never being expanded inside a code region, where the text
// is the content rather than an instruction. Private, so exercised through
// reflection like absolutize() above.

$sysmda_expand_method = sysmda_reflection_method( ContentRenderer::class, 'expand_shortcodes' );

$sysmda_expand = function ( $html ) use ( $sysmda_expand_method, $sysmda_renderer ) {
	return $sysmda_expand_method->invoke( $sysmda_renderer, $html );
};

check( 'shortcodes: expanded in prose', '<p>EXPANDED</p>', $sysmda_expand( '<p>[demo]</p>' ) );
check( 'shortcodes: content without a bracket is returned as it is', '<p>plain</p>', $sysmda_expand( '<p>plain</p>' ) );

// The three shapes a code sample arrives in: a bare <pre>, an inline <code>,
// and the <pre><code> pair every core code block and highlighter produces.
check( 'shortcodes: protected inside pre', '<pre>[demo]</pre>', $sysmda_expand( '<pre>[demo]</pre>' ) );
check( 'shortcodes: protected inside inline code', '<p>see <code>[demo]</code></p>', $sysmda_expand( '<p>see <code>[demo]</code></p>' ) );
check(
	'shortcodes: protected inside pre > code',
	'<pre class="wp-block-code"><code class="language-php">[demo]</code></pre>',
	$sysmda_expand( '<pre class="wp-block-code"><code class="language-php">[demo]</code></pre>' )
);

// Tag names are matched case-insensitively, and the closing tag has to be the
// matching one: a backreference, not "the next closing tag of any kind".
check( 'shortcodes: protected inside uppercase PRE', '<PRE>[demo]</PRE>', $sysmda_expand( '<PRE>[demo]</PRE>' ) );

// Every region is restored, in its own place, with the prose around it expanded.
check(
	'shortcodes: prose expanded around protected regions',
	'<p>EXPANDED</p><pre>A [demo]</pre><p>EXPANDED</p><pre>B [demo]</pre>',
	$sysmda_expand( '<p>[demo]</p><pre>A [demo]</pre><p>[demo]</p><pre>B [demo]</pre>' )
);

// A `pre`-prefixed tag name is not a code region: \b must not match inside a word.
check( 'shortcodes: preview element is not a code region', '<preview>EXPANDED</preview>', $sysmda_expand( '<preview>[demo]</preview>' ) );

// ─── ContentRenderer::strip_excluded_content ─────────────────────────────────
//
// The exclusion rule applied outside the render pipeline, for the front-matter
// description fallback. Content that carries no excluded class must come back
// byte-identical: the description of an ordinary post may not change shape just
// because this pass exists.

check(
	'strip_excluded: region with the class removed',
	'<p>Keep</p><p>Keep too</p>',
	$sysmda_renderer->strip_excluded_content( '<p>Keep</p><div class="md-exclude"><p>Drop</p></div><p>Keep too</p>' )
);
check(
	'strip_excluded: nested element with the class removed',
	'<div class="wrapper"><p>Keep</p></div>',
	$sysmda_renderer->strip_excluded_content( '<div class="wrapper"><p>Keep</p><span class="no-md">Drop</span></div>' )
);
check(
	'strip_excluded: content without the class is untouched',
	'<p>Nothing to strip &amp; nothing to parse</p>',
	$sysmda_renderer->strip_excluded_content( '<p>Nothing to strip &amp; nothing to parse</p>' )
);

// The cheap substring guard says "maybe" for a class name that is only prose;
// the DOM pass then removes nothing, and the input must survive unchanged
// rather than come back through a serialization round trip.
check(
	'strip_excluded: class named in prose only is untouched',
	'<p>Mark a section with md-exclude &amp; it disappears</p>',
	$sysmda_renderer->strip_excluded_content( '<p>Mark a section with md-exclude &amp; it disappears</p>' )
);

// ─── PostSupport::sanitize_types ─────────────────────────────────────────────
//
// `attachment` must never be servable, whatever the filter returns — the
// settings page is not the only way into the supported-types list.

check( 'types: attachment removed', array( 'post', 'page' ), PostSupport::sanitize_types( array( 'post', 'attachment', 'page' ) ) );
check( 'types: attachment only => empty', array(), PostSupport::sanitize_types( array( 'attachment' ) ) );
check( 'types: normal list untouched', array( 'post', 'page', 'product' ), PostSupport::sanitize_types( array( 'post', 'page', 'product' ) ) );
check( 'types: empty input', array(), PostSupport::sanitize_types( array() ) );
check( 'types: duplicates dropped', array( 'post' ), PostSupport::sanitize_types( array( 'post', 'post' ) ) );
check( 'types: surrounding whitespace trimmed', array( 'post' ), PostSupport::sanitize_types( array( '  post  ' ) ) );
check( 'types: empty and non-string entries skipped', array( 'post' ), PostSupport::sanitize_types( array( 'post', '', '   ', 42, null, array( 'x' ) ) ) );
// The exclusion is exact: a CPT whose name merely contains "attachment" stays.
check( 'types: lookalike CPT preserved', array( 'attachment_note' ), PostSupport::sanitize_types( array( 'attachment_note' ) ) );
// Keys are not preserved: consumers use in_array(), a list is expected.
check( 'types: reindexed list', array( 0, 1 ), array_keys( PostSupport::sanitize_types( array( 5 => 'post', 9 => 'page' ) ) ) );

// ─── MetadataBuilder::markdown_url ───────────────────────────────────────────

$GLOBALS['sysmda_test_options']['permalink_structure'] = '/%postname%/';

$p = new WP_Post( array( 'permalink' => 'https://example.com/my-post/' ) );
check( 'url: pretty with trailing slash', 'https://example.com/my-post.md', MetadataBuilder::markdown_url( $p ) );

$p = new WP_Post( array( 'permalink' => 'https://example.com/blog/my-post' ) );
check( 'url: pretty without trailing slash', 'https://example.com/blog/my-post.md', MetadataBuilder::markdown_url( $p ) );

$p = new WP_Post( array( 'permalink' => 'https://example.com:8080/my-post/' ) );
check( 'url: port preserved', 'https://example.com:8080/my-post.md', MetadataBuilder::markdown_url( $p ) );

// Plain permalink: fall back to ?format=markdown.
$GLOBALS['sysmda_test_options']['permalink_structure'] = '';
$p = new WP_Post( array( 'permalink' => 'https://example.com/?p=123' ) );
check( 'url: plain → format=markdown', 'https://example.com/?p=123&format=markdown', MetadataBuilder::markdown_url( $p ) );

// Pretty structure but permalink with query (for example ?page_id): same fallback.
$GLOBALS['sysmda_test_options']['permalink_structure'] = '/%postname%/';
$p = new WP_Post( array( 'permalink' => 'https://example.com/?page_id=2' ) );
check( 'url: query string → format=markdown', 'https://example.com/?page_id=2&format=markdown', MetadataBuilder::markdown_url( $p ) );

// Homepage (path "/") → fallback, no /index.md.
$p = new WP_Post( array( 'permalink' => 'https://example.com/' ) );
check( 'url: homepage → format=markdown', 'https://example.com/?format=markdown', MetadataBuilder::markdown_url( $p ) );

// ─── MetadataBuilder::download_filename ──────────────────────────────────────

$GLOBALS['sysmda_test_options']['permalink_structure'] = '/%postname%/';

check( 'filename: from the slug', 'my-post.md', MetadataBuilder::download_filename( new WP_Post( array( 'post_name' => 'my-post' ) ) ) );

// Accents are transliterated rather than dropped, so the name stays readable.
check( 'filename: accents transliterated', 'perche-no.md', MetadataBuilder::download_filename( new WP_Post( array( 'post_name' => 'perché-no' ) ) ) );

// WordPress stores non-Latin slugs percent-encoded. Without the rawurldecode()
// the hex would survive as text and produce `d0bfd180d0b8.md`.
check(
	'filename: percent-encoded non-Latin slug → ID fallback',
	'post-42.md',
	MetadataBuilder::download_filename(
		new WP_Post(
			array(
				'ID'        => 42,
				'post_name' => '%d0%bf%d1%80%d0%b8',
			)
		)
	)
);

check( 'filename: empty slug → ID fallback', 'post-7.md', MetadataBuilder::download_filename( new WP_Post( array( 'ID' => 7 ) ) ) );

// What matters is the invariant, not the exact spelling: whatever a hostile slug
// contains, the result stays within the safe set, so it cannot break out of the
// attribute it is interpolated into. Asserted as a property so the test
// exercises download_filename()'s own filter rather than the
// sanitize_file_name() stub.
foreach (
	array(
		'quote'     => 'evil"; rm -rf /".md',
		'backslash' => 'back\\slash',
		'crlf'      => "line\r\nInjected: header",
		'non-latin' => 'привет-мир',
		'spaces'    => '  padded name  ',
	) as $sysmda_case => $sysmda_slug
) {
	$sysmda_name = MetadataBuilder::download_filename( new WP_Post( array( 'ID' => 3, 'post_name' => $sysmda_slug ) ) );
	check( 'filename: safe charset (' . $sysmda_case . ')', 1, preg_match( '/^[A-Za-z0-9._-]+\.md$/', $sysmda_name ) );
}

// ─── MetadataBuilder::description ─────────────────────────────────────

$metadata = new MetadataBuilder( new ShortcodeCleaner(), $sysmda_renderer );

$p = new WP_Post(
	array(
		'ID'           => 20,
		'post_content' => '<p>Cookie Policy</p><SCRIPT type="text/javascript">(function (w,d) { var loader = d.createElement("script"); })(window, document);</SCRIPT><p>Final text.</p>',
	)
);
check( 'description: script content removed', 'Cookie Policy Final text.', $metadata->description( $p ) );

$p = new WP_Post(
	array(
		'ID'           => 21,
		'post_content' => '<p>Introduction</p><style media="screen">.banner { display: none; }</style><iframe src="https://example.com/embed">Embedded fallback content</iframe><p>Conclusion</p>',
	)
);
check( 'description: style and iframe content removed', 'Introduction Conclusion', $metadata->description( $p ) );

// The fallback reads the post content, not the rendered body, so the exclusion
// rules have to be applied to it as well: whatever the body refuses to publish
// may not be summarised into the front matter either.
$p = new WP_Post(
	array(
		'ID'           => 22,
		'post_content' => '<p>Visible.</p><div class="md-exclude"><p>Confidential.</p></div><p>Also visible.</p>',
	)
);
check( 'description: md-exclude region omitted', 'Visible. Also visible.', $metadata->description( $p ) );

// Block markup takes the same path: the class is on the rendered element inside
// the block, and the block delimiters are stripped as the comments they are.
$sysmda_desc_src = '<!-- wp:paragraph --><p>Intro.</p><!-- /wp:paragraph --><!-- wp:paragraph {"className":"md-exclude"} --><p class="md-exclude">Confidential.</p><!-- /wp:paragraph -->';

$GLOBALS['sysmda_test_parsed'][ $sysmda_desc_src ] = array(
	sysmda_source_block( 'core/paragraph', '<p>Intro.</p>' ),
	sysmda_source_block( 'core/paragraph', '<p class="md-exclude">Confidential.</p>', array( 'className' => 'md-exclude' ) ),
);

$p = new WP_Post( array( 'ID' => 23, 'post_content' => $sysmda_desc_src ) );
check( 'description: md-exclude block omitted', 'Intro.', $metadata->description( $p ) );

// A block excluded by NAME. The shipped defaults are all dynamic blocks with no
// text of their own, which is what made this look safe to skip; but "Excluded
// blocks" is a settings-page field, so a site can exclude a static block whose
// text sits in the saved markup. The body drops it, and so must the fallback.
$sysmda_desc_src = '<!-- wp:paragraph --><p>Kept.</p><!-- /wp:paragraph --><!-- wp:pullquote --><blockquote>Excluded by name.</blockquote><!-- /wp:pullquote -->';

$GLOBALS['sysmda_test_parsed'][ $sysmda_desc_src ] = array(
	sysmda_source_block( 'core/paragraph', '<p>Kept.</p>' ),
	sysmda_source_block( 'core/pullquote', '<blockquote>Excluded by name.</blockquote>' ),
);
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_block_names'] = array( 'core/pullquote' );

$p = new WP_Post( array( 'ID' => 24, 'post_content' => $sysmda_desc_src ) );
check( 'description: block excluded by name omitted', 'Kept.', $metadata->description( $p ) );

unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_block_names'] );

// A block excluded through attrs.className whose saved inner HTML does NOT
// repeat the class attribute. The element-level pass cannot see it — there is no
// class to match on — so only the block-level pass removes it.
$sysmda_desc_src = '<!-- wp:acme/panel {"className":"md-exclude"} --><div>Hidden panel copy.</div><!-- /wp:acme/panel --><!-- wp:paragraph --><p>Shown.</p><!-- /wp:paragraph -->';

$GLOBALS['sysmda_test_parsed'][ $sysmda_desc_src ] = array(
	sysmda_source_block( 'acme/panel', '<div>Hidden panel copy.</div>', array( 'className' => 'md-exclude' ) ),
	sysmda_source_block( 'core/paragraph', '<p>Shown.</p>' ),
);

$p = new WP_Post( array( 'ID' => 25, 'post_content' => $sysmda_desc_src ) );
check( 'description: className block without a class attribute omitted', 'Shown.', $metadata->description( $p ) );

// Ordinary block content keeps the description it had before the block pass
// existed: nothing is excluded, so nothing is dropped.
$sysmda_desc_src = '<!-- wp:paragraph --><p>First.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Second.</p><!-- /wp:paragraph -->';

$GLOBALS['sysmda_test_parsed'][ $sysmda_desc_src ] = array(
	sysmda_source_block( 'core/paragraph', '<p>First.</p>' ),
	sysmda_source_block( 'core/paragraph', '<p>Second.</p>' ),
);

$p = new WP_Post( array( 'ID' => 26, 'post_content' => $sysmda_desc_src ) );
check( 'description: ordinary block content unaffected', 'First. Second.', $metadata->description( $p ) );

// The description fallback expands synced patterns, so the protected-pattern
// leak reached the front matter as well as the body —
// which is where it was actually observed. One guard in expand_reusable() closes
// all three, and this asserts the path rather than the guard: a post with no SEO
// description and no excerpt is summarised straight from the source.
$sysmda_desc_src = '<!-- wp:paragraph --><p>Public intro.</p><!-- /wp:paragraph --><!-- wp:block {"ref":14} /-->';

$GLOBALS['sysmda_test_parsed'][ $sysmda_desc_src ] = array(
	sysmda_source_block( 'core/paragraph', '<p>Public intro.</p>' ),
	sysmda_source_block( 'core/block', '', array( 'ref' => 14 ) ),
);
$GLOBALS['sysmda_test_parsed']['PATTERN_LOCKED'] = array( sysmda_source_block( 'core/paragraph', '<p>Members only.</p>' ) );

$p = new WP_Post( array( 'ID' => 27, 'post_content' => $sysmda_desc_src ) );
check( 'description: protected pattern text never reaches the front matter', 'Public intro.', $metadata->description( $p ) );

// The same reference without the password is expanded as it always was: the
// guard must not cost an ordinary synced pattern its content.
$GLOBALS['sysmda_test_posts'][14]->post_password = '';
check( 'description: an unprotected pattern is still expanded', 'Public intro. Members only.', $metadata->description( $p ) );
$GLOBALS['sysmda_test_posts'][14]->post_password = 'secret';

// ─── MetadataBuilder::build_front_matter (F1 golden conformance) ─────
//
// These golden strings pin the documented output format (docs/output-format.md):
// the exact front-matter keys, their order, which keys are conditional, and the
// YAML scalar escaping rules. An accidental reorder/removal/format change breaks
// them on purpose, so the contract cannot drift silently.

$GLOBALS['sysmda_test_options']['permalink_structure'] = '/%postname%/';

// (1) Full fixture: every conditional key present.
$GLOBALS['sysmda_test_authors'][7]      = 'Jane Doe';
$GLOBALS['sysmda_test_attachments'][55] = 'https://example.com/img.jpg';
$GLOBALS['sysmda_test_meta'][55]['_wp_attachment_image_alt'] = 'Cover alt';
$GLOBALS['sysmda_test_meta'][30]['rank_math_description']    = 'A concise summary.';
$GLOBALS['sysmda_test_terms'][30]['category'] = array( (object) array( 'name' => 'News' ), (object) array( 'name' => 'Updates' ) );
$GLOBALS['sysmda_test_terms'][30]['post_tag'] = array( (object) array( 'name' => 'alpha' ), (object) array( 'name' => 'beta' ) );

$sysmda_full_post = new WP_Post(
	array(
		'ID'              => 30,
		'post_title'      => 'Hello World',
		'post_author'     => 7,
		'permalink'       => 'https://example.com/hello-world/',
		'sysmda_published' => '2026-07-01T08:30:00+00:00',
		'sysmda_modified'  => '2026-07-10T12:00:00+00:00',
		'sysmda_thumb_id'  => 55,
	)
);
$sysmda_full_expected = implode(
	"\n",
	array(
		'---',
		'title: "Hello World"',
		'url: "https://example.com/hello-world/"',
		'markdown_url: "https://example.com/hello-world.md"',
		'date_published: "2026-07-01T08:30:00+00:00"',
		'date_modified: "2026-07-10T12:00:00+00:00"',
		'author: "Jane Doe"',
		'featured_image: "https://example.com/img.jpg"',
		'featured_image_alt: "Cover alt"',
		'categories:',
		'  - "News"',
		'  - "Updates"',
		'tags:',
		'  - "alpha"',
		'  - "beta"',
		'description: "A concise summary."',
		'---',
	)
) . "\n";
check( 'front matter: full fixture, keys and order', $sysmda_full_expected, $metadata->build_front_matter( $sysmda_full_post ) );

// (2) Minimal fixture: every conditional key absent (no author, thumbnail,
// terms or description) — proves the conditional presence of those keys.
$sysmda_min_post = new WP_Post(
	array(
		'ID'              => 31,
		'post_title'      => 'Bare',
		'post_author'     => 0,
		'permalink'       => 'https://example.com/bare/',
		'sysmda_published' => '2026-01-01T00:00:00+00:00',
		'sysmda_modified'  => '2026-01-01T00:00:00+00:00',
		'sysmda_thumb_id'  => 0,
	)
);
$sysmda_min_expected = implode(
	"\n",
	array(
		'---',
		'title: "Bare"',
		'url: "https://example.com/bare/"',
		'markdown_url: "https://example.com/bare.md"',
		'date_published: "2026-01-01T00:00:00+00:00"',
		'date_modified: "2026-01-01T00:00:00+00:00"',
		'---',
	)
) . "\n";
check( 'front matter: minimal fixture, conditional keys absent', $sysmda_min_expected, $metadata->build_front_matter( $sysmda_min_post ) );

// (2b) Opt-out: `sysmda_front_matter_enabled` suppresses the whole block. The
// filter must not leave a stray `---` behind, and the default must stay on.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_enabled'] = false;
check( 'front matter: filter off returns an empty block', '', $metadata->build_front_matter( $sysmda_min_post ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_front_matter_enabled'] );
check( 'front matter: on by default', $sysmda_min_expected, $metadata->build_front_matter( $sysmda_min_post ) );

// assemble_document: the blank line after the front matter belongs to the block,
// so suppressing it must start the document at `# `, not at an empty line. With
// the block present the layout is byte-identical to the pre-0.30.0 formula.
check(
	'assemble: front matter present, layout unchanged',
	"---\ntitle: \"X\"\n---\n\n# Title\n\nBody\n",
	MarkdownController::assemble_document( "---\ntitle: \"X\"\n---\n", 'Title', '', "Body\n" )
);
check(
	'assemble: no front matter, document starts with the H1',
	"# Title\n\nBody\n",
	MarkdownController::assemble_document( '', 'Title', '', "Body\n" )
);
check(
	'assemble: preamble sits between the H1 and the body',
	"# Title\n\n*Subtitle*\n\nBody\n",
	MarkdownController::assemble_document( '', 'Title', "*Subtitle*\n\n", "Body\n" )
);

// (3) Scalar escaping: the title line exercises MetadataBuilder::scalar()
// (entity-decode → strip tags → collapse whitespace → escape \ then ").
$sysmda_title_line = function ( $title ) use ( $metadata ) {
	$p = new WP_Post(
		array(
			'ID'              => 40,
			'post_title'      => $title,
			'post_author'     => 0,
			'permalink'       => 'https://example.com/x/',
			'sysmda_published' => '2026-01-01T00:00:00+00:00',
			'sysmda_modified'  => '2026-01-01T00:00:00+00:00',
		)
	);
	return explode( "\n", $metadata->build_front_matter( $p ) )[1]; // The `title:` line.
};
check( 'scalar: double quotes escaped', 'title: "He said \\"hi\\""', $sysmda_title_line( 'He said "hi"' ) );
check( 'scalar: backslash doubled', 'title: "a\\\\b"', $sysmda_title_line( 'a\\b' ) );
check( 'scalar: entities decoded', 'title: "Tom & Jerry"', $sysmda_title_line( 'Tom &amp; Jerry' ) );
check( 'scalar: entity quote decoded then escaped', 'title: "AT&T \\"deal\\""', $sysmda_title_line( 'AT&amp;T &quot;deal&quot;' ) );
check( 'scalar: embedded tags stripped', 'title: "Bold move"', $sysmda_title_line( '<strong>Bold</strong> move' ) );
check( 'scalar: whitespace collapsed and trimmed', 'title: "Line one Line two"', $sysmda_title_line( "  Line one\n\n\tLine   two  " ) );
// Control characters may not appear raw inside a YAML double-quoted scalar. Not
// reachable from wp-admin, but a title can arrive from an import, a REST write
// or one of this plugin's own filters, and the contract here is that the result
// parses whatever the source was.
check( 'scalar: NUL and BEL dropped', 'title: "ab"', $sysmda_title_line( "a\x00\x07b" ) );
check( 'scalar: ESC dropped', 'title: "ab"', $sysmda_title_line( "a\x1Bb" ) );
check( 'scalar: DEL dropped', 'title: "ab"', $sysmda_title_line( "a\x7Fb" ) );
check( 'scalar: C1 controls dropped', 'title: "ab"', $sysmda_title_line( "a\xC2\x85b" ) );
// …while multibyte characters, whose bytes are all >= 0x80, are untouched.
check( 'scalar: accented text preserved', 'title: "città è così"', $sysmda_title_line( 'città è così' ) );
check( 'scalar: emoji preserved', 'title: "ok 🎉"', $sysmda_title_line( 'ok 🎉' ) );

// ─── MetadataBuilder: custom taxonomies (F3.1) ───────────────────────
//
// normalize_taxonomies() is pure: filtering and ordering are tested directly.

// Ordering: taxonomy slugs and term names both come out alphabetical.
check(
	'taxonomies: slugs and names sorted',
	array(
		'genre' => array( 'Ambient', 'Techno' ),
		'topic' => array( 'Privacy' ),
	),
	MetadataBuilder::normalize_taxonomies(
		array(
			'topic' => array( 'Privacy' ),
			'genre' => array( 'Techno', 'Ambient' ),
		)
	)
);

// Core and presentational taxonomies never appear here.
check( 'taxonomies: category excluded', array(), MetadataBuilder::normalize_taxonomies( array( 'category' => array( 'News' ) ) ) );
check( 'taxonomies: post_tag excluded', array(), MetadataBuilder::normalize_taxonomies( array( 'post_tag' => array( 'alpha' ) ) ) );
check( 'taxonomies: post_format excluded', array(), MetadataBuilder::normalize_taxonomies( array( 'post_format' => array( 'post-format-aside' ) ) ) );

// A slug a filter could inject must never become a YAML key.
check( 'taxonomies: invalid slug dropped', array(), MetadataBuilder::normalize_taxonomies( array( 'bad slug!' => array( 'x' ) ) ) );
check( 'taxonomies: slug with colon dropped', array(), MetadataBuilder::normalize_taxonomies( array( 'a:b' => array( 'x' ) ) ) );
check( 'taxonomies: lookalike slug kept', array( 'category_extra' => array( 'x' ) ), MetadataBuilder::normalize_taxonomies( array( 'category_extra' => array( 'x' ) ) ) );

// Empty / malformed input.
check( 'taxonomies: empty input', array(), MetadataBuilder::normalize_taxonomies( array() ) );
check( 'taxonomies: taxonomy with no terms dropped', array(), MetadataBuilder::normalize_taxonomies( array( 'genre' => array() ) ) );
check( 'taxonomies: non-array terms dropped', array(), MetadataBuilder::normalize_taxonomies( array( 'genre' => 'Techno' ) ) );
check( 'taxonomies: non-string names skipped', array( 'genre' => array( 'Techno' ) ), MetadataBuilder::normalize_taxonomies( array( 'genre' => array( 'Techno', 42, null, array( 'x' ) ) ) ) );
check( 'taxonomies: empty names dropped', array( 'genre' => array( 'Techno' ) ), MetadataBuilder::normalize_taxonomies( array( 'genre' => array( '', '   ', 'Techno' ) ) ) );
check( 'taxonomies: names trimmed', array( 'genre' => array( 'Techno' ) ), MetadataBuilder::normalize_taxonomies( array( 'genre' => array( '  Techno  ' ) ) ) );
check( 'taxonomies: duplicate names dropped', array( 'genre' => array( 'Techno' ) ), MetadataBuilder::normalize_taxonomies( array( 'genre' => array( 'Techno', 'Techno' ) ) ) );

// ─── candidate_taxonomies / is_public_taxonomy (F3.2) ────────────────
//
// These two are pure and decide what the settings page OFFERS and how each row
// is labelled — never what is emitted, which is the saved selection alone.

$sysmda_tax_objects = array(
	'genre'    => (object) array(
		'public'             => true,
		'publicly_queryable' => true,
		'show_ui'            => true,
	),
	'internal' => (object) array( // Editorial-internal: public, no term archive.
		'public'             => true,
		'publicly_queryable' => false,
		'show_ui'            => true,
	),
	'hidden'   => (object) array( // Not public but editable: offerable, unticked.
		'public'             => false,
		'publicly_queryable' => false,
		'show_ui'            => true,
	),
	'plumbing' => (object) array( // Invisible everywhere: never offered.
		'public'             => false,
		'publicly_queryable' => false,
		'show_ui'            => false,
	),
	'category' => (object) array( // Public, but always excluded from this block.
		'public'             => true,
		'publicly_queryable' => true,
		'show_ui'            => true,
	),
);

check(
	'candidates: core and plumbing dropped, sorted by slug',
	array( 'genre', 'hidden', 'internal' ),
	array_keys( MetadataBuilder::filter_candidates( $sysmda_tax_objects ) )
);
check( 'candidates: empty input', array(), MetadataBuilder::filter_candidates( array() ) );
check( 'candidates: non-object dropped', array(), MetadataBuilder::filter_candidates( array( 'genre' => 'nope' ) ) );
check( 'candidates: invalid slug dropped', array(), MetadataBuilder::filter_candidates( array( 'bad slug!' => (object) array( 'public' => true ) ) ) );

// is_public_taxonomy: the advisory predicate behind the panel label and the
// migration seed. `publicly_queryable` is what the 0.24.x check was missing.
check( 'is_public_taxonomy: public and queryable', true, MetadataBuilder::is_public_taxonomy( $sysmda_tax_objects['genre'] ) );
check( 'is_public_taxonomy: public but not queryable', false, MetadataBuilder::is_public_taxonomy( $sysmda_tax_objects['internal'] ) );
check( 'is_public_taxonomy: queryable but not public', false, MetadataBuilder::is_public_taxonomy( (object) array( 'public' => false, 'publicly_queryable' => true ) ) );
check( 'is_public_taxonomy: neither', false, MetadataBuilder::is_public_taxonomy( $sysmda_tax_objects['plumbing'] ) );
check( 'is_public_taxonomy: properties missing', false, MetadataBuilder::is_public_taxonomy( (object) array() ) );
check( 'is_public_taxonomy: not an object', false, MetadataBuilder::is_public_taxonomy( 'genre' ) );

// candidate_taxonomies(): the union of the taxonomies of the given post types.
$GLOBALS['sysmda_test_taxonomies']['post'] = $sysmda_tax_objects;
$GLOBALS['sysmda_test_taxonomies']['page'] = array(
	'department' => (object) array(
		'public'             => true,
		'publicly_queryable' => true,
	),
);
check( 'candidates: union across post types', array( 'department', 'genre', 'hidden', 'internal' ), array_keys( MetadataBuilder::candidate_taxonomies( array( 'post', 'page' ) ) ) );
check( 'candidates: unknown post type', array(), MetadataBuilder::candidate_taxonomies( array( 'nope' ) ) );
check( 'candidates: no post types', array(), MetadataBuilder::candidate_taxonomies( array() ) );
check( 'candidates: non-string post type ignored', array(), MetadataBuilder::candidate_taxonomies( array( 0, '', null ) ) );

// ─── taxonomy_terms / fingerprint: explicit selection only (F3.2) ────
//
// The emitted list is the selection fed into `sysmda_front_matter_taxonomy_slugs`
// (by AdminSettings from the saved option; here by the filter stub). There is no
// auto-detection to test any more: registration alone must never publish.

$sysmda_tax_post = new WP_Post(
	array(
		'ID'               => 60,
		'post_type'        => 'post',
		'post_title'       => 'Tagged',
		'post_author'      => 0,
		'permalink'        => 'https://example.com/tagged/',
		'sysmda_published' => '2026-01-01T00:00:00+00:00',
		'sysmda_modified'  => '2026-01-01T00:00:00+00:00',
	)
);
$GLOBALS['sysmda_test_terms'][60]['genre']    = array( (object) array( 'name' => 'Techno' ), (object) array( 'name' => 'Ambient' ) );
$GLOBALS['sysmda_test_terms'][60]['internal'] = array( (object) array( 'name' => 'Hidden' ) );
$GLOBALS['sysmda_test_terms'][60]['category'] = array( (object) array( 'name' => 'News' ) );

// Nothing selected (the default): no data and no fingerprint, so the front
// matter and the cache validator stay as on a site without the feature — even
// though all three taxonomies are registered and have terms.
check( 'taxonomies: nothing selected => no data', array(), MetadataBuilder::taxonomy_terms( $sysmda_tax_post ) );
check( 'taxonomies: nothing selected => empty fingerprint', '', MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );

// A selection is all it takes: the gate's default is "something is selected",
// so there is no separate toggle to set.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre' );

check(
	'taxonomies: selection alone enables the block',
	array( 'genre' => array( 'Ambient', 'Techno' ) ),
	MetadataBuilder::taxonomy_terms( $sysmda_tax_post )
);

// The reported defect: `internal` is registered `public => true,
// publicly_queryable => false` and has a term, and 0.24.x published it on its
// own. Not selected now => it never reaches the output.
check( 'taxonomies: unselected internal taxonomy stays out', false, array_key_exists( 'internal', MetadataBuilder::taxonomy_terms( $sysmda_tax_post ) ) );

// Selecting it is still allowed: the panel labels such a taxonomy, it does not
// veto it, so an explicit choice is honoured.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'internal' );
check(
	'taxonomies: internal taxonomy emitted when deliberately selected',
	array( 'internal' => array( 'Hidden' ) ),
	MetadataBuilder::taxonomy_terms( $sysmda_tax_post )
);

// The always-excluded set and invalid slugs are stripped AFTER the selection, so
// neither the option nor a filter can duplicate categories/tags or break the YAML.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre', 'category', 'post_tag', 'post_format', 'bad slug!' );
check(
	'taxonomies: excluded and invalid slugs stripped after the selection',
	array( 'genre' => array( 'Ambient', 'Techno' ) ),
	MetadataBuilder::taxonomy_terms( $sysmda_tax_post )
);

// Kill switch: the boolean filter still wins over a non-empty selection.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomies'] = false;
check( 'taxonomies: kill switch beats the selection', array(), MetadataBuilder::taxonomy_terms( $sysmda_tax_post ) );
check( 'taxonomies: kill switch => empty fingerprint', '', MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomies'] );

$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre' );

$sysmda_fp = MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post );
check( 'taxonomies: selected => fingerprint present', true, '' !== $sysmda_fp );
check( 'taxonomies: fingerprint stable for same terms', $sysmda_fp, MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );

// Changing the selection changes the emitted body, so it must change the
// validator too (the settings-save salt bump is a second, independent layer).
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre', 'internal' );
check( 'taxonomies: fingerprint changes with the selection', true, $sysmda_fp !== MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre' );

// The fingerprint must move when the terms move: this is what makes the ETag
// change on a term reassignment or rename (post_modified_gmt does not).
$GLOBALS['sysmda_test_terms'][60]['genre'] = array( (object) array( 'name' => 'Techno' ), (object) array( 'name' => 'Dub' ) );
check( 'taxonomies: fingerprint changes on term change', true, $sysmda_fp !== MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );
$sysmda_terms_fp = MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post );

// A taxonomy the post has no terms in (false) or an unregistered one (WP_Error).
$GLOBALS['sysmda_test_terms'][60]['genre'] = false;
check( 'taxonomies: no terms => omitted', array(), MetadataBuilder::taxonomy_terms( $sysmda_tax_post ) );
check( 'taxonomies: selected empty state keeps a fingerprint', true, '' !== MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );
check( 'taxonomies: removing the last term moves the fingerprint', true, $sysmda_terms_fp !== MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );
$GLOBALS['sysmda_test_terms'][60]['genre'] = new WP_Error( 'invalid_taxonomy' );
check( 'taxonomies: WP_Error => omitted', array(), MetadataBuilder::taxonomy_terms( $sysmda_tax_post ) );
check( 'taxonomies: selected unavailable state keeps a fingerprint', true, '' !== MetadataBuilder::taxonomies_fingerprint( $sysmda_tax_post ) );

// ─── Front matter with the taxonomies block ──────────────────────────

$GLOBALS['sysmda_test_terms'][60]['genre'] = array( (object) array( 'name' => 'Techno' ), (object) array( 'name' => 'Ambient' ) );

check(
	'front matter: taxonomies appended after description',
	implode(
		"\n",
		array(
			'---',
			'title: "Tagged"',
			'url: "https://example.com/tagged/"',
			'markdown_url: "https://example.com/tagged.md"',
			'date_published: "2026-01-01T00:00:00+00:00"',
			'date_modified: "2026-01-01T00:00:00+00:00"',
			'categories:',
			'  - "News"',
			'taxonomies:',
			'  genre:',
			'    - "Ambient"',
			'    - "Techno"',
			'---',
		)
	) . "\n",
	$metadata->build_front_matter( $sysmda_tax_post )
);

// Term names go through the same YAML escaping as every other scalar.
$GLOBALS['sysmda_test_terms'][60]['genre'] = array( (object) array( 'name' => 'He said "hi"' ) );
check(
	'front matter: taxonomy term escaped',
	true,
	false !== strpos( $metadata->build_front_matter( $sysmda_tax_post ), '    - "He said \\"hi\\""' )
);

// ─── cache_version: the taxonomy fingerprint reaches the ETag ────────
//
// cache_version() is private and is both the cache-validity hash and the input
// to the weak ETag, so it is checked through reflection: this is the one place
// where an error would either invalidate every cached .md on upgrade (toggle
// off) or keep serving 304 with stale terms (toggle on).

$sysmda_controller  = new MarkdownController(
	new ContentRenderer( new BlockCleaner( new ShortcodeCleaner() ), new ShortcodeCleaner() ),
	new MarkdownConverter(),
	$metadata
);
$sysmda_cv_method = sysmda_reflection_method( MarkdownController::class, 'cache_version' );
$sysmda_cv        = function ( $post ) use ( $sysmda_cv_method, $sysmda_controller ) {
	return $sysmda_cv_method->invoke( $sysmda_controller, $post );
};

$sysmda_cv_post = new WP_Post(
	array(
		'ID'                => 61,
		'post_type'         => 'post',
		'permalink'         => 'https://example.com/cv/',
		'post_modified_gmt' => '2026-07-01 08:30:00',
	)
);
$GLOBALS['sysmda_test_taxonomies']['post'] = array(
	'genre' => (object) array(
		'public'             => true,
		'publicly_queryable' => true,
	),
);
$GLOBALS['sysmda_test_terms'][61]['genre'] = array( (object) array( 'name' => 'Techno' ) );

// Nothing selected: byte-identical to the pre-feature formula, so upgrading does
// not invalidate a single cached response or ETag.
$GLOBALS['sysmda_test_filters'] = array();
check(
	'cache_version: unchanged while nothing is selected',
	md5( '2026-07-01 08:30:00|' . SYSMDA_VERSION . '|0' ),
	$sysmda_cv( $sysmda_cv_post )
);

// Taxonomy selected: the validator now depends on the terms.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre' );
$sysmda_cv_on = $sysmda_cv( $sysmda_cv_post );
check( 'cache_version: changes once a taxonomy is selected', true, $sysmda_cv_on !== md5( '2026-07-01 08:30:00|' . SYSMDA_VERSION . '|0' ) );
check( 'cache_version: stable for unchanged terms', $sysmda_cv_on, $sysmda_cv( $sysmda_cv_post ) );

// The whole point: a term change moves the ETag even though post_modified_gmt
// is untouched, so a conditional request cannot answer 304 with stale terms.
$GLOBALS['sysmda_test_terms'][61]['genre'] = array( (object) array( 'name' => 'Ambient' ) );
check( 'cache_version: term rename changes the ETag', true, $sysmda_cv_on !== $sysmda_cv( $sysmda_cv_post ) );

// ─── cache_version: dependencies outside the post row ────────────────
//
// Same failure mode as the taxonomies above, found by the 0.26.3 review (H1):
// a synced pattern, the featured image, the Rank Math description and ACF
// fields all change the emitted Markdown while `post_modified_gmt` stays put.
// Without them in the validator a conditional request answers 304 with stale
// content — body cache or not. Each assertion below fails against 0.26.3.

$GLOBALS['sysmda_test_filters'] = array();

// A post whose only content is a reference to a synced pattern.
$sysmda_dep_post = new WP_Post(
	array(
		'ID'                => 62,
		'post_type'         => 'post',
		'post_content'      => 'DEP',
		'permalink'         => 'https://example.com/dep/',
		'post_modified_gmt' => '2026-07-01 08:30:00',
	)
);
$GLOBALS['sysmda_test_parsed']['DEP'] = array(
	array(
		'blockName'   => 'core/block',
		'attrs'       => array( 'ref' => 99 ),
		'innerHTML'   => '',
		'innerBlocks' => array(),
	),
);
$GLOBALS['sysmda_test_posts'][99] = new WP_Post(
	array(
		'ID'                => 99,
		'post_type'         => 'wp_block',
		'post_content'      => 'PATTERN V1',
		'post_modified_gmt' => '2026-07-01 09:00:00',
	)
);

$sysmda_dep_before = $sysmda_cv( $sysmda_dep_post );

// The editor saves the synced pattern. The article is NOT touched.
$GLOBALS['sysmda_test_posts'][99]->post_modified_gmt = '2026-07-02 11:00:00';
check(
	'cache_version: editing a synced pattern moves the ETag',
	true,
	$sysmda_dep_before !== $sysmda_cv( $sysmda_dep_post )
);

// Transitive references: the article points at pattern 99, which itself embeds
// pattern 98. BlockCleaner expands both, so editing only 98 changes the body
// while the article AND pattern 99 stay untouched.
$GLOBALS['sysmda_test_posts'][99]->post_content = 'PATTERN V1';
$GLOBALS['sysmda_test_parsed']['PATTERN V1']    = array(
	array(
		'blockName'   => 'core/block',
		'attrs'       => array( 'ref' => 98 ),
		'innerHTML'   => '',
		'innerBlocks' => array(),
	),
);
$GLOBALS['sysmda_test_posts'][98] = new WP_Post(
	array(
		'ID'                => 98,
		'post_type'         => 'wp_block',
		'post_content'      => 'NESTED',
		'post_modified_gmt' => '2026-07-01 09:00:00',
	)
);

$sysmda_nested_before = $sysmda_cv( $sysmda_dep_post );
$GLOBALS['sysmda_test_posts'][98]->post_modified_gmt = '2026-07-03 12:00:00';
check(
	'cache_version: editing a nested synced pattern moves the ETag',
	true,
	$sysmda_nested_before !== $sysmda_cv( $sysmda_dep_post )
);

// A reference cycle must not recurse forever: 98 points back at 99.
$GLOBALS['sysmda_test_posts'][98]->post_content = 'CYCLE';
$GLOBALS['sysmda_test_parsed']['CYCLE']         = array(
	array(
		'blockName'   => 'core/block',
		'attrs'       => array( 'ref' => 99 ),
		'innerHTML'   => '',
		'innerBlocks' => array(),
	),
);
check( 'cache_version: reference cycle terminates', true, '' !== $sysmda_cv( $sysmda_dep_post ) );

// A post with a featured image: swapping the image or rewriting its alt text
// changes the front matter without touching the post row.
$sysmda_img_post = new WP_Post(
	array(
		'ID'                => 63,
		'post_type'         => 'post',
		'permalink'         => 'https://example.com/img/',
		'post_modified_gmt' => '2026-07-01 08:30:00',
		'sysmda_thumb_id'   => 77,
	)
);
$GLOBALS['sysmda_test_posts'][77] = new WP_Post(
	array(
		'ID'                => 77,
		'post_type'         => 'attachment',
		'post_modified_gmt' => '2026-06-01 07:00:00',
	)
);
$GLOBALS['sysmda_test_meta'][77]['_wp_attachment_image_alt'] = 'Before';

$GLOBALS['sysmda_test_meta'][77]['_wp_attached_file']        = '2026/06/before.jpg';

$sysmda_img_before = $sysmda_cv( $sysmda_img_post );
$GLOBALS['sysmda_test_meta'][77]['_wp_attachment_image_alt'] = 'After';
check(
	'cache_version: featured-image alt change moves the ETag',
	true,
	$sysmda_img_before !== $sysmda_cv( $sysmda_img_post )
);

// What the front matter prints is the resolved URL, not the attachment ID, so a
// plugin swapping the file behind an existing attachment rewrites
// `featured_image` while leaving the attachment row and its alt text alone.
$sysmda_img_file_before                               = $sysmda_cv( $sysmda_img_post );
$GLOBALS['sysmda_test_meta'][77]['_wp_attached_file'] = '2026/06/after.jpg';
check(
	'cache_version: replacing the attached file moves the ETag',
	true,
	$sysmda_img_file_before !== $sysmda_cv( $sysmda_img_post )
);

// The description comes from post meta, which update_post_meta() writes without
// moving post_modified_gmt.
$sysmda_desc_before = $sysmda_cv( $sysmda_cv_post );
$GLOBALS['sysmda_test_meta'][61]['rank_math_description'] = 'A brand new description';
check(
	'cache_version: description meta change moves the ETag',
	true,
	$sysmda_desc_before !== $sysmda_cv( $sysmda_cv_post )
);
// Leave post 61 dependency-free: the conditional-request tests below use it as
// the post whose date IS a strong validator, which a lingering description
// would silently turn into the opposite case.
unset( $GLOBALS['sysmda_test_meta'][61]['rank_math_description'] );

// Generic ACF source fields join post_content before the block branch runs. A
// synced pattern referenced there is therefore rendered exactly like one in
// the post row, and must share the same transitive dependency fingerprint.
$sysmda_acf_pattern_markup = '<!-- wp:block {"ref":97} /-->';
$sysmda_acf_post           = new WP_Post(
	array(
		'ID'                => 64,
		'post_type'         => 'post',
		'post_content'      => '',
		'permalink'         => 'https://example.com/acf-pattern/',
		'post_modified_gmt' => '2026-07-01 08:30:00',
	)
);
$GLOBALS['sysmda_test_fields'][64]['layout']            = $sysmda_acf_pattern_markup;
$GLOBALS['sysmda_test_parsed'][ $sysmda_acf_pattern_markup ] = array(
	array(
		'blockName'   => 'core/block',
		'attrs'       => array( 'ref' => 97 ),
		'innerHTML'   => '',
		'innerBlocks' => array(),
	),
);
$GLOBALS['sysmda_test_posts'][97] = new WP_Post(
	array(
		'ID'                => 97,
		'post_type'         => 'wp_block',
		'post_content'      => 'ACF PATTERN',
		'post_modified_gmt' => '2026-07-01 09:00:00',
	)
);
$GLOBALS['sysmda_test_filters']['sysmda_acf_field_keys'] = array( 'layout' );

$sysmda_acf_pattern_before = $sysmda_cv( $sysmda_acf_post );
$GLOBALS['sysmda_test_posts'][97]->post_modified_gmt = '2026-07-04 10:00:00';
check(
	'cache_version: editing a pattern referenced by ACF moves the ETag',
	true,
	$sysmda_acf_pattern_before !== $sysmda_cv( $sysmda_acf_post )
);

unset(
	$GLOBALS['sysmda_test_filters']['sysmda_acf_field_keys'],
	$GLOBALS['sysmda_test_fields'][64],
	$sysmda_acf_pattern_before,
	$sysmda_acf_pattern_markup,
	$sysmda_acf_post
);

// Escape hatch for output this plugin cannot fingerprint (dynamic blocks,
// shortcodes, site filters reading options or remote data).
$sysmda_extra_before = $sysmda_cv( $sysmda_img_post );
$GLOBALS['sysmda_test_filters']['sysmda_markdown_cache_dependencies'] = array( 'stock:42' );
check(
	'cache_version: sysmda_markdown_cache_dependencies reaches the ETag',
	true,
	$sysmda_extra_before !== $sysmda_cv( $sysmda_img_post )
);
$GLOBALS['sysmda_test_filters'] = array();

// ─── should_reject_unacceptable: a broken Accept is not a 406 ────────
//
// Dropping a malformed range can leave nothing parseable. That is a broken
// client, not one refusing HTML, so it must keep getting the HTML page rather
// than an error page.
$sysmda_406_method = sysmda_reflection_method( MarkdownController::class, 'should_reject_unacceptable' );
$sysmda_406 = function ( $accept ) use ( $sysmda_406_method, $sysmda_controller ) {
	$_SERVER['HTTP_ACCEPT'] = $accept;
	$result                 = $sysmda_406_method->invoke( $sysmda_controller );
	unset( $_SERVER['HTTP_ACCEPT'] );
	return $result;
};

check( '406: unparseable Accept is not rejected', false, $sysmda_406( 'text/html;q=abc' ) );
check( '406: Accept refusing both is still rejected', true, $sysmda_406( 'application/json' ) );
check( '406: normal browser Accept is not rejected', false, $sysmda_406( 'text/html,*/*;q=0.8' ) );

// The `format` override switches the 406 off only for the value that actually
// names a representation. Testing for the parameter's mere PRESENCE meant
// `?format=banana` — or any stray parameter of that name — silently disabled it.
$_GET['format'] = 'markdown';
check( '406: ?format=markdown suppresses the rejection', false, $sysmda_406( 'application/json' ) );
$_GET['format'] = 'banana';
check( '406: an unrecognized format does not suppress it', true, $sysmda_406( 'application/json' ) );
$_GET['format'] = array( 'markdown' );
check( '406: an array format does not suppress it', true, $sysmda_406( 'application/json' ) );
unset( $_GET['format'] );

// ─── vary_covers_accept: field names, not substrings ─────────────────
//
// `Vary: Accept` is what stops a cache from handing the HTML of a permalink to
// a Markdown-preferring request (and the reverse). The check that decides
// whether it still has to be sent used to look for the substring "accept"
// anywhere in an existing Vary header, so `Accept-Encoding` — which practically
// every compressing stack emits — read as "already covered" and the header was
// never added at all.
check( 'vary: nothing sent yet', false, MarkdownController::vary_covers_accept( array() ) );
check( 'vary: Accept-Encoding does not cover Accept', false, MarkdownController::vary_covers_accept( array( 'Vary: Accept-Encoding' ) ) );
check( 'vary: Accept-Language does not cover Accept', false, MarkdownController::vary_covers_accept( array( 'Vary: Accept-Language' ) ) );
check( 'vary: a comma list of neighbours does not cover it', false, MarkdownController::vary_covers_accept( array( 'Vary: Accept-Encoding, Accept-Language' ) ) );
check( 'vary: exact Accept covers it', true, MarkdownController::vary_covers_accept( array( 'Vary: Accept' ) ) );
check( 'vary: Accept inside a comma list covers it', true, MarkdownController::vary_covers_accept( array( 'Vary: Accept-Encoding, Accept' ) ) );
check( 'vary: matching is case-insensitive', true, MarkdownController::vary_covers_accept( array( 'vary: accept' ) ) );
check( 'vary: a second Vary header is inspected too', true, MarkdownController::vary_covers_accept( array( 'Vary: User-Agent', 'Vary: Accept' ) ) );
check( 'vary: the * wildcard covers everything', true, MarkdownController::vary_covers_accept( array( 'Vary: *' ) ) );
check( 'vary: other headers are ignored', false, MarkdownController::vary_covers_accept( array( 'X-Accept: yes', 'Content-Type: text/html' ) ) );

// ─── Link alternate: append without duplicating discovery metadata ──
//
// WordPress, a theme or another plugin may already have emitted one or more
// Link fields. The Markdown alternate is appended, never allowed to overwrite
// them, but the exact relation/target must not be repeated. Link's grammar also
// permits commas inside a URI or quoted parameter, so a plain explode(',') is
// not sufficient for the duplicate check.
$sysmda_alternate = 'https://example.com/article.md';
check( 'Link alternate: nothing sent yet', false, MarkdownController::link_header_has_relation( array(), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: X-Link is not a Link field', false, MarkdownController::link_header_has_relation( array( 'X-Link: <https://example.com/article.md>; rel="alternate"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: canonical is not alternate', false, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/article.md>; rel="canonical"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: a different target is not a duplicate', false, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/other.md>; rel="alternate"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: typed alternate is detected', true, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/article.md>; rel="alternate"; type="text/markdown"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: field and relation matching is case-insensitive', true, MarkdownController::link_header_has_relation( array( 'lInK: <https://example.com/article.md>; ReL="AlTeRnAtE"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: relation token list is detected', true, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/article.md>; rel="next alternate"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: an untyped alternate still deduplicates', true, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/article.md>; rel=alternate' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: repeated Link fields are inspected', true, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/>; rel="canonical"', 'Link: <https://example.com/article.md>; rel="alternate"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: comma-separated link-values are inspected', true, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/>; rel="canonical", <https://example.com/article.md>; rel="alternate"' ), $sysmda_alternate, 'alternate' ) );
check( 'Link alternate: comma inside the URI is not a separator', true, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/article.md?parts=one,two>; rel="alternate"' ), 'https://example.com/article.md?parts=one,two', 'alternate' ) );
check( 'Link alternate: comma inside a quoted parameter is not a separator', true, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/article.md>; title="One, two"; rel="alternate"' ), $sysmda_alternate, 'alternate' ) );

// The cross-relation guard, both ways: the same target under another relation
// is never a duplicate, so a site whose theme advertises the `.md` URL under a
// relation of its own does not lose the field this plugin owes.
check( 'Link cross-relation: an alternate does not satisfy canonical', false, MarkdownController::link_header_has_relation( array( 'Link: <https://example.com/article.md>; rel="alternate"' ), $sysmda_alternate, 'canonical' ) );

// ─── handle_conditional: If-Modified-Since must not go stale ─────────
//
// The ETag carries the taxonomy fingerprint, but Last-Modified is derived from
// post_modified_gmt, which a term change does NOT touch. A client sending only
// If-Modified-Since would therefore be told "304 Not Modified" while its copy
// has outdated terms, so the date is only honoured while it is a strong
// validator for the representation.

$sysmda_hc_method = sysmda_reflection_method( MarkdownController::class, 'handle_conditional' );
$sysmda_ad_method = sysmda_reflection_method( MarkdownController::class, 'advertised_modified_timestamp' );

// The steady state every request after an upgrade's first one sees: the running
// version is already recorded. The pending-upgrade case is asserted on its own
// below; without this every date assertion here would be testing it by accident.
$GLOBALS['sysmda_test_options'][ AdminSettings::OPTION_VERSION ] = SYSMDA_VERSION;

/** The modification timestamp the response would advertise for this post. */
$sysmda_advertised = function ( $post ) use ( $sysmda_ad_method, $sysmda_controller ) {
	return (int) $sysmda_ad_method->invoke( $sysmda_controller, $post );
};

/**
 * Runs handle_conditional() the way serve_markdown() does: the advertised
 * modification time is decided ONCE by the caller and handed in, so what the
 * conditional path compares against is by construction what the response
 * carries. Calling the method with an independently computed date would test a
 * wiring the plugin no longer has.
 */
$sysmda_hc = function ( $post ) use ( $sysmda_hc_method, $sysmda_controller, $sysmda_cv, $sysmda_advertised ) {
	return $sysmda_hc_method->invoke( $sysmda_controller, $post, $sysmda_cv( $post ), $sysmda_advertised( $post ) );
};

/** Runs handle_conditional() with only an If-Modified-Since header set. */
$sysmda_ims = function ( $post, $since ) use ( $sysmda_hc ) {
	$GLOBALS['sysmda_test_status'] = array();
	unset( $_SERVER['HTTP_IF_NONE_MATCH'] );
	$_SERVER['HTTP_IF_MODIFIED_SINCE'] = $since;
	$result = $sysmda_hc( $post );
	unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
	return $result;
};

// The client already holds a copy newer than the post's modification date.
$sysmda_fresh_since = gmdate( 'D, d M Y H:i:s', strtotime( '2026-07-01 08:30:00 GMT' ) ) . ' GMT';

// Nothing selected: the date fully determines the body, so a 304 is correct and
// the existing behaviour is preserved.
$GLOBALS['sysmda_test_filters'] = array();
check( 'conditional: IMS honoured while no taxonomy is selected', true, $sysmda_ims( $sysmda_cv_post, $sysmda_fresh_since ) );
check( 'conditional: 304 actually sent', array( 304 ), $GLOBALS['sysmda_test_status'] );

// Taxonomy selected: the date can no longer prove the body is unchanged, so the
// full response must be served instead of a stale 304.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre' );
check( 'conditional: IMS ignored when taxonomies are emitted', false, $sysmda_ims( $sysmda_cv_post, $sysmda_fresh_since ) );
check( 'conditional: no 304 sent', array(), $GLOBALS['sysmda_test_status'] );

// Removing the last selected term must not make the date strong again: the
// removal can happen outside the post row, so its timestamp may still describe
// the old body. The selected-but-empty fingerprint preserves that history.
$sysmda_saved_genre_terms = $GLOBALS['sysmda_test_terms'][61]['genre'];
unset( $GLOBALS['sysmda_test_terms'][61]['genre'] );
check( 'conditional: IMS remains ignored after the last selected term is removed', false, $sysmda_ims( $sysmda_cv_post, $sysmda_fresh_since ) );
check( 'conditional: no stale 304 after the last selected term is removed', array(), $GLOBALS['sysmda_test_status'] );
$GLOBALS['sysmda_test_terms'][61]['genre'] = $sysmda_saved_genre_terms;
unset( $sysmda_saved_genre_terms );

// If-None-Match still works with the block on: the ETag is taxonomy-aware, so
// it remains a reliable validator (this is the common browser/crawler case).
$GLOBALS['sysmda_test_status'] = array();
unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
$_SERVER['HTTP_IF_NONE_MATCH'] = '"' . $sysmda_cv( $sysmda_cv_post ) . '"';
check( 'conditional: matching ETag still yields 304', true, $sysmda_hc( $sysmda_cv_post ) );
// The tag this version issues comes back in its weak form, and revalidates too.
$_SERVER['HTTP_IF_NONE_MATCH'] = 'W/"' . $sysmda_cv( $sysmda_cv_post ) . '"';
check( 'conditional: the weak tag we issue yields 304', true, $sysmda_hc( $sysmda_cv_post ) );
$_SERVER['HTTP_IF_NONE_MATCH'] = '"stale-validator"';
check( 'conditional: stale ETag yields the full body', false, $sysmda_hc( $sysmda_cv_post ) );
unset( $_SERVER['HTTP_IF_NONE_MATCH'] );

// A `304` answers a GET/HEAD revalidation. On any other method the same header
// is a precondition, whose failure is a `412` and never a "not modified" — and
// an anonymous `POST` carrying `If-None-Match: *` was answered `304`, i.e. a
// body-less reply to a request that had not asked for a body. The wildcard is
// what makes the case sharp: etag_matches() returns true for it without
// comparing anything, so nothing else could stop the 304.
$_SERVER['HTTP_IF_NONE_MATCH'] = '*';

$sysmda_hc_with_method = function ( $method ) use ( $sysmda_hc, $sysmda_cv_post ) {
	$GLOBALS['sysmda_test_status'] = array();
	$_SERVER['REQUEST_METHOD']     = $method;
	$result                        = $sysmda_hc( $sysmda_cv_post );
	unset( $_SERVER['REQUEST_METHOD'] );
	return $result;
};

check( 'conditional: POST is never answered 304', false, $sysmda_hc_with_method( 'POST' ) );
check( 'conditional: no 304 status sent on POST', array(), $GLOBALS['sysmda_test_status'] );
check( 'conditional: PUT is never answered 304', false, $sysmda_hc_with_method( 'PUT' ) );
check( 'conditional: OPTIONS is never answered 304', false, $sysmda_hc_with_method( 'OPTIONS' ) );

// The two methods that do revalidate keep working, whatever case they arrive in.
check( 'conditional: GET still revalidates', true, $sysmda_hc_with_method( 'GET' ) );
check( 'conditional: HEAD still revalidates', true, $sysmda_hc_with_method( 'HEAD' ) );
check( 'conditional: 304 actually sent on HEAD', array( 304 ), $GLOBALS['sysmda_test_status'] );
check( 'conditional: lowercase method still revalidates', true, $sysmda_hc_with_method( 'get' ) );

// No method at all means no HTTP request — WP-CLI, cron, this harness — and must
// keep behaving like a read, or the endpoint would lose the conditional path
// outside a request context.
$GLOBALS['sysmda_test_status'] = array();
check( 'conditional: a missing method reads as GET', true, $sysmda_hc( $sysmda_cv_post ) );

unset( $_SERVER['HTTP_IF_NONE_MATCH'] );
check( 'is_read_request: GET', true, sysmda_with_method( 'GET', array( MarkdownController::class, 'is_read_request' ) ) );
check( 'is_read_request: HEAD', true, sysmda_with_method( 'HEAD', array( MarkdownController::class, 'is_read_request' ) ) );
check( 'is_read_request: POST', false, sysmda_with_method( 'POST', array( MarkdownController::class, 'is_read_request' ) ) );
check( 'is_read_request: DELETE', false, sysmda_with_method( 'DELETE', array( MarkdownController::class, 'is_read_request' ) ) );
check( 'is_read_request: absent', true, MarkdownController::is_read_request() );

// The same rule for the out-of-post dependencies, and it is NOT covered by the
// taxonomy check above: a client sending only If-Modified-Since never presents
// the ETag, so folding synced patterns, the featured image, the description and
// ACF into the ETag alone still answered 304 with a stale body. Reported as a P1
// on the PR that introduced the fingerprint. Fails when date_is_strong_validator()
// looks at the taxonomy fingerprint only.
$GLOBALS['sysmda_test_filters'] = array();
$sysmda_dep_since               = gmdate( 'D, d M Y H:i:s', strtotime( '2026-07-05 08:30:00 GMT' ) ) . ' GMT';
check(
	'conditional: IMS ignored while the post has out-of-post dependencies',
	false,
	$sysmda_ims( $sysmda_dep_post, $sysmda_dep_since )
);
check( 'conditional: no 304 for a post with dependencies', array(), $GLOBALS['sysmda_test_status'] );
check(
	'conditional: IMS still honoured for a post with none',
	true,
	$sysmda_ims( $sysmda_cv_post, $sysmda_dep_since )
);

// The third input the two fingerprints cannot describe: the salt. It moves for
// reasons that belong to no post — a settings save, the permalink structure,
// the home URL, the site timezone, an author rename, a category or tag rename —
// and each of those rewrites the output of posts whose post_modified_gmt has
// not moved. A client sending only If-Modified-Since presents no ETag, so
// without this the date answered 304 with a body the salt had already
// invalidated, for every post older than the change.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = (string) ( strtotime( '2026-07-02 00:00:00 GMT' ) . '-a1b2c3d4' );
check(
	'conditional: IMS ignored once the salt is newer than the post',
	false,
	$sysmda_ims( $sysmda_cv_post, $sysmda_fresh_since )
);
check( 'conditional: no stale 304 after a salt bump', array(), $GLOBALS['sysmda_test_status'] );

// Equality is ambiguous at one-second resolution: a post save and a site-wide
// invalidation landing in the same second are indistinguishable, and if the
// salt came second the date is already lying. Ambiguity resolves against the
// date.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = (string) ( strtotime( '2026-07-01 08:30:00 GMT' ) . '-a1b2c3d4' );
check(
	'conditional: IMS ignored when salt and post share a second',
	false,
	$sysmda_ims( $sysmda_cv_post, $sysmda_fresh_since )
);

// A salt older than the post's own modification date says nothing about it: the
// post has been rebuilt since, so the date is trustworthy again. This is what
// keeps a single settings save from disabling the IMS path for good.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = (string) ( strtotime( '2026-06-01 00:00:00 GMT' ) . '-a1b2c3d4' );
check(
	'conditional: IMS honoured again once the post is newer than the salt',
	true,
	$sysmda_ims( $sysmda_cv_post, $sysmda_fresh_since )
);

// An authenticated request is rebuilt rather than served from the shared cache,
// so it must not be answered 304 on a validator that describes that shared
// body: the browser would reuse a copy built for everyone, off an If-None-Match
// kept from an earlier anonymous fetch.
$GLOBALS['sysmda_test_status'] = array();
$GLOBALS['sysmda_test_logged_in'] = true;
$_SERVER['HTTP_IF_NONE_MATCH']    = 'W/"' . $sysmda_cv( $sysmda_cv_post ) . '"';
check(
	'conditional: an authenticated request is never answered 304',
	false,
	$sysmda_hc( $sysmda_cv_post )
);
check( 'conditional: no 304 sent to an authenticated visitor', array(), $GLOBALS['sysmda_test_status'] );
// The very same request, anonymous, still revalidates — the split is the only
// thing deciding it.
$GLOBALS['sysmda_test_logged_in'] = false;
check(
	'conditional: the same request anonymous still yields 304',
	true,
	$sysmda_hc( $sysmda_cv_post )
);
unset( $_SERVER['HTTP_IF_NONE_MATCH'] );
$GLOBALS['sysmda_test_status'] = array();

// ─── A refused date validator is not advertised either ────────────────
//
// date_is_strong_validator() decides whether `post_modified_gmt` knows about
// every input; until 0.51.0 that decision governed only the plugin's OWN
// conditional handling, while `Last-Modified` went out regardless. It is a
// validator in the response, so an intermediary may revalidate against it —
// and one does: measured on an ordinary nginx-in-front-of-PHP stack, the
// always-on not_modified filter turned this plugin's fresh 200 into a bodyless
// 304 whenever the client echoed back the date it had been given, on a post
// whose dependency fingerprint had already switched the date off here. The
// header is therefore withheld exactly when the plugin would refuse it.

$sysmda_sh_method = sysmda_reflection_method( MarkdownController::class, 'send_headers' );

/** Sends the response headers for a post and returns the Last-Modified value ('' = not sent). */
$sysmda_last_modified_header = function ( $post ) use ( $sysmda_sh_method, $sysmda_controller, $sysmda_cv, $sysmda_advertised ) {
	$GLOBALS['sysmda_test_headers'] = array();
	$sysmda_sh_method->invoke( $sysmda_controller, $post, $sysmda_cv( $post ), $sysmda_advertised( $post ) );
	return \Diecieventi\SystemMarkdownAlternate\sysmda_test_header( 'Last-Modified' );
};

// Nothing selected, salt older than the post: the date is a validator, so it is
// both honoured and advertised. This is the unchanged, ordinary case.
$GLOBALS['sysmda_test_filters']                      = array();
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = (string) ( strtotime( '2026-06-01 00:00:00 GMT' ) . '-a1b2c3d4' );
check( 'headers: Last-Modified is advertised while the date is a validator', true, '' !== $sysmda_last_modified_header( $sysmda_cv_post ) );
check( 'headers: ETag is always advertised', true, '' !== \Diecieventi\SystemMarkdownAlternate\sysmda_test_header( 'ETag' ) );

// A taxonomy is emitted, so a term change moves the body without moving the
// date. The plugin already refused the date here; now it stops sending it.
$GLOBALS['sysmda_test_filters']['sysmda_front_matter_taxonomy_slugs'] = array( 'genre' );
check( 'headers: no Last-Modified once taxonomies make the date unusable', '', $sysmda_last_modified_header( $sysmda_cv_post ) );
check( 'headers: the ETag is still sent as the sole validator', true, '' !== \Diecieventi\SystemMarkdownAlternate\sysmda_test_header( 'ETag' ) );

// Same rule for the site-wide half: a salt newer than the post refuses the date.
$GLOBALS['sysmda_test_filters']                      = array();
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = (string) ( strtotime( '2026-07-02 00:00:00 GMT' ) . '-a1b2c3d4' );
check( 'headers: no Last-Modified once the salt is newer than the post', '', $sysmda_last_modified_header( $sysmda_cv_post ) );

// An upgrade the site has not finished recording (0.53.1). The bump is only
// MARKED in memory and written at shutdown, so the request that detects the
// upgrade still reads the pre-upgrade salt — older than the post — and trusted
// the date: measured on both staging sites, the first request after 0.51.0 →
// 0.53.0 answered a pre-upgrade If-Modified-Since with a bodyless 304. The
// stored version is what tells this request an upgrade is in flight.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt']              = (string) ( strtotime( '2026-06-01 00:00:00 GMT' ) . '-a1b2c3d4' );
$GLOBALS['sysmda_test_options'][ AdminSettings::OPTION_VERSION ] = '0.0.1-previous';
check( 'headers: no Last-Modified while an upgrade is not yet recorded', '', $sysmda_last_modified_header( $sysmda_cv_post ) );
check( 'conditional: IMS ignored while an upgrade is not yet recorded', false, $sysmda_ims( $sysmda_cv_post, $sysmda_fresh_since ) );
check( 'conditional: no stale 304 while an upgrade is not yet recorded', array(), $GLOBALS['sysmda_test_status'] );

// Never recorded at all is the same situation: a fresh install, or an upgrade
// from a release older than the option (0.50.x and earlier).
unset( $GLOBALS['sysmda_test_options'][ AdminSettings::OPTION_VERSION ] );
check( 'headers: no Last-Modified before any version was recorded', '', $sysmda_last_modified_header( $sysmda_cv_post ) );

// And once the running version is recorded, the date is a validator again.
$GLOBALS['sysmda_test_options'][ AdminSettings::OPTION_VERSION ] = SYSMDA_VERSION;
check( 'headers: Last-Modified returns once the running version is recorded', true, '' !== $sysmda_last_modified_header( $sysmda_cv_post ) );

// Back to the salt-newer state the ETag-matched 304 below is written against.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = (string) ( strtotime( '2026-07-02 00:00:00 GMT' ) . '-a1b2c3d4' );

// And an ETag-matched 304 must not re-advertise it either: handing the date
// back on the 304 arms the very next request's revalidation against it.
$GLOBALS['sysmda_test_headers'] = array();
$GLOBALS['sysmda_test_status']  = array();
$_SERVER['HTTP_IF_NONE_MATCH']  = 'W/"' . $sysmda_cv( $sysmda_cv_post ) . '"';
check( 'conditional: the ETag still yields 304 with the date refused', true, $sysmda_hc( $sysmda_cv_post ) );
check( 'conditional: that 304 carries no Last-Modified', '', \Diecieventi\SystemMarkdownAlternate\sysmda_test_header( 'Last-Modified' ) );
check( 'conditional: that 304 still carries the ETag', true, '' !== \Diecieventi\SystemMarkdownAlternate\sysmda_test_header( 'ETag' ) );
unset( $_SERVER['HTTP_IF_NONE_MATCH'] );

$GLOBALS['sysmda_test_headers'] = array();
unset( $GLOBALS['sysmda_test_options']['sysmda_cache_salt'] );

// Back to the default state so later assertions are unaffected.
$GLOBALS['sysmda_test_filters'] = array();
$GLOBALS['sysmda_test_taxonomies'] = array();
$GLOBALS['sysmda_test_status'] = array();
unset( $GLOBALS['sysmda_test_terms'][60], $GLOBALS['sysmda_test_terms'][61] );
unset( $GLOBALS['sysmda_test_options']['sysmda_cache_salt'] );

// ─── PERF1: no body is built for a HEAD request ───────────────────────
//
// serve_markdown() exits, so the wiring itself is a staging check
// (docs/staging-acceptance.md); what is pure logic here is the predicate that
// decides it. Deliberately the OPPOSITE of is_read_request() on an absent
// method: no method at all means no HTTP request — cron, WP-CLI, this harness
// — and those callers want the document, so an absent method is never a HEAD.

$sysmda_method_before = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;

$_SERVER['REQUEST_METHOD'] = 'HEAD';
check( 'head: HEAD is a head request', true, MarkdownController::is_head_request() );
check( 'head: HEAD is still a read request', true, MarkdownController::is_read_request() );

$_SERVER['REQUEST_METHOD'] = 'head';
check( 'head: the method is case-insensitive', true, MarkdownController::is_head_request() );

$_SERVER['REQUEST_METHOD'] = 'GET';
check( 'head: GET is not a head request', false, MarkdownController::is_head_request() );

$_SERVER['REQUEST_METHOD'] = 'POST';
check( 'head: POST is not a head request', false, MarkdownController::is_head_request() );

unset( $_SERVER['REQUEST_METHOD'] );
check( 'head: an absent method is not a head request', false, MarkdownController::is_head_request() );
check( 'head: an absent method is still a read request', true, MarkdownController::is_read_request() );

if ( null !== $sysmda_method_before ) {
	$_SERVER['REQUEST_METHOD'] = $sysmda_method_before;
}

// ─── PERF2: the two fingerprints are computed once per response ───────
//
// Both validators need the same pair, and 0.51.0 made the second evaluation
// unconditional in exchange for them agreeing — so the pair was computed twice
// per request. dependencies_fingerprint() is not the cheap hash it looks like
// (parse_blocks() over the whole post_content, and again over every referenced
// synced pattern), so serve_markdown() now takes the tuple once and hands it to
// both. What is asserted here is exactly that: given the tuple, neither callee
// recomputes — and without it, both still do, which is what keeps every other
// caller (prewarm(), and the reflection-driven tests above) free to omit it.

class SysmdaCountingMetadata extends MetadataBuilder {
	public $dependency_calls = 0;

	public function dependencies_fingerprint( WP_Post $post ): string {
		$this->dependency_calls++;

		return parent::dependencies_fingerprint( $post );
	}
}

$sysmda_counting_metadata   = new SysmdaCountingMetadata( new ShortcodeCleaner(), $sysmda_renderer );
$sysmda_counting_controller = new MarkdownController(
	new ContentRenderer( new BlockCleaner( new ShortcodeCleaner() ), new ShortcodeCleaner() ),
	new MarkdownConverter(),
	$sysmda_counting_metadata
);

$sysmda_fp_method = sysmda_reflection_method( MarkdownController::class, 'fingerprints' );

$sysmda_perf_post = new WP_Post(
	array(
		'ID'                => 62,
		'post_type'         => 'post',
		'permalink'         => 'https://example.com/perf/',
		'post_modified_gmt' => '2026-07-01 08:30:00',
	)
);

// The shape serve_markdown() uses: one evaluation, then two consumers that ask
// for nothing further.
$sysmda_counting_metadata->dependency_calls = 0;
$sysmda_snapshot                            = $sysmda_fp_method->invoke( $sysmda_counting_controller, $sysmda_perf_post );

check( 'perf2: the snapshot is the (taxonomies, dependencies) pair', 2, count( $sysmda_snapshot ) );

$sysmda_cv_method->invoke( $sysmda_counting_controller, $sysmda_perf_post, $sysmda_snapshot );
$sysmda_ad_method->invoke( $sysmda_counting_controller, $sysmda_perf_post, $sysmda_snapshot );

check( 'perf2: a handed-in snapshot is not recomputed by either consumer', 1, $sysmda_counting_metadata->dependency_calls );

// Omitting it keeps the old behaviour, which is what lets a single-shot caller
// like prewarm() stay as it is.
$sysmda_counting_metadata->dependency_calls = 0;
$sysmda_cv_method->invoke( $sysmda_counting_controller, $sysmda_perf_post );
$sysmda_ad_method->invoke( $sysmda_counting_controller, $sysmda_perf_post );
check( 'perf2: without a snapshot each consumer computes its own', 2, $sysmda_counting_metadata->dependency_calls );

// The value must be identical either way, or the optimisation would be a
// behaviour change wearing a performance label.
check(
	'perf2: the ETag is byte-identical with and without the snapshot',
	$sysmda_cv_method->invoke( $sysmda_counting_controller, $sysmda_perf_post ),
	$sysmda_cv_method->invoke( $sysmda_counting_controller, $sysmda_perf_post, $sysmda_snapshot )
);

// ─── Cache-Control on the URLs the plugin owns ────────────────────────
//
// Sending nothing was never "always revalidate": RFC 9111 §4.2.2 lets a cache
// invent a lifetime, and on this route WordPress had already sent its own
// no-store set before the plugin ran. The default grants storage and refuses
// reuse, which is the only combination that cannot outlive an edit.

check(
	'cache-control: default grants storage and forbids reuse',
	'public, max-age=0, must-revalidate',
	MarkdownController::cache_control_value()
);

$GLOBALS['sysmda_test_filters']['sysmda_cache_control'] = 'public, s-maxage=600';
check( 'cache-control: a site may impose its own freshness', 'public, s-maxage=600', MarkdownController::cache_control_value() );

$GLOBALS['sysmda_test_filters']['sysmda_cache_control'] = '';
check( 'cache-control: empty means no header at all', '', MarkdownController::cache_control_value() );

// Hostile filter values are sanitized before reaching header(): a line break
// would take the response down with a fatal error.
$GLOBALS['sysmda_test_filters']['sysmda_cache_control'] = "public\r\nX-Injected: 1";
check( 'cache-control: header injection stripped', true, false === strpos( MarkdownController::cache_control_value(), "\n" ) );

$GLOBALS['sysmda_test_filters']['sysmda_cache_control'] = array( 'not', 'a', 'string' );
check( 'cache-control: a non-string filter value sends nothing', '', MarkdownController::cache_control_value() );

// A request that is not the shared public representation is never publicly
// cacheable, and the site filter must not be able to make it so — the body may
// have been rendered in that visitor's context by a dynamic block or shortcode.
$GLOBALS['sysmda_test_filters']['sysmda_cache_control'] = 'public, s-maxage=600';
check(
	'cache-control: an authenticated request is private and unstorable',
	'private, no-store, must-revalidate',
	MarkdownController::cache_control_value( false )
);
$GLOBALS['sysmda_test_filters']['sysmda_cache_control'] = '';
check(
	'cache-control: the filter cannot publish a personalized response',
	'private, no-store, must-revalidate',
	MarkdownController::cache_control_value( false )
);
unset( $GLOBALS['sysmda_test_filters']['sysmda_cache_control'] );

// The split itself: anonymous traffic — the audience this endpoint exists for —
// keeps the full shared-cache behaviour, and only an authenticated request
// leaves it.
check( 'shared: an anonymous request is the public representation', true, MarkdownController::representation_is_shared() );
$GLOBALS['sysmda_test_logged_in'] = true;
check( 'shared: an authenticated request is not', false, MarkdownController::representation_is_shared() );
check(
	'cache-control: the default follows the visitor',
	'private, no-store, must-revalidate',
	MarkdownController::cache_control_value( MarkdownController::representation_is_shared() )
);
$GLOBALS['sysmda_test_logged_in'] = false;
$GLOBALS['sysmda_test_filters'] = array();

// ─── MarkdownController::etag_matches ────────────────────────────────────────

check( 'etag: wildcard *', true, MarkdownController::etag_matches( '*', '"abc"' ) );
check( 'etag: exact match', true, MarkdownController::etag_matches( '"abc"', '"abc"' ) );
check( 'etag: no match', false, MarkdownController::etag_matches( '"xyz"', '"abc"' ) );
check( 'etag: list containing match', true, MarkdownController::etag_matches( '"xyz", "abc"', '"abc"' ) );
check( 'etag: weak W/ prefix', true, MarkdownController::etag_matches( 'W/"abc"', '"abc"' ) );
check( 'etag: empty header', false, MarkdownController::etag_matches( '', '"abc"' ) );

// The response tag is weak (the validator is computed from metadata, never from
// the bytes, so byte-for-byte identity cannot be promised — see etag()).
$sysmda_etag_method = sysmda_reflection_method( MarkdownController::class, 'etag' );
check( 'etag: the emitted tag is weak', 'W/"abc"', $sysmda_etag_method->invoke( null, 'abc' ) );

// Weak comparison ignores the flag on BOTH sides (RFC 9110 §8.8.3.2). The first
// case is the upgrade path: a client still holding the strong tag issued before
// this version must keep revalidating instead of re-downloading forever.
check( 'etag: strong client tag vs weak resource tag', true, MarkdownController::etag_matches( '"abc"', 'W/"abc"' ) );
check( 'etag: weak on both sides', true, MarkdownController::etag_matches( 'W/"abc"', 'W/"abc"' ) );
check( 'etag: weak tags still compare by value', false, MarkdownController::etag_matches( 'W/"xyz"', 'W/"abc"' ) );

// Apache rewrites the tag of a compressed response by appending the coding
// inside the quotes (`DeflateAlterETag AddSuffix` / `BrotliAlterETag`, both the
// default). The client echoes back what it received, so ignoring the suffix is
// what keeps 304 working at all on a stock Apache serving gzip.
check( 'etag: mod_deflate -gzip suffix', true, MarkdownController::etag_matches( '"abc-gzip"', 'W/"abc"' ) );
check( 'etag: mod_brotli -br suffix', true, MarkdownController::etag_matches( 'W/"abc-br"', 'W/"abc"' ) );
check( 'etag: suffix in a list', true, MarkdownController::etag_matches( '"xyz", W/"abc-gzip"', 'W/"abc"' ) );
// Only a trailing suffix, and only those two: nothing else may be trimmed off a
// validator before comparing it.
check( 'etag: -gzip not stripped mid-value', false, MarkdownController::etag_matches( '"abc-gzip-x"', 'W/"abc"' ) );
check( 'etag: unknown suffix is not stripped', false, MarkdownController::etag_matches( '"abc-zstd"', 'W/"abc"' ) );

// ─── LiteSpeedCompat ─────────────────────────────────────────────────────────

// is_litespeed: case-insensitive signature match on the given string.
check( 'litespeed: LiteSpeed signature', true, LiteSpeedCompat::is_litespeed( 'LiteSpeed' ) );
check( 'litespeed: lowercase signature', true, LiteSpeedCompat::is_litespeed( 'litespeed/6.3 (Enterprise)' ) );
check( 'litespeed: Apache is not LiteSpeed', false, LiteSpeedCompat::is_litespeed( 'Apache/2.4.62' ) );
check( 'litespeed: nginx is not LiteSpeed', false, LiteSpeedCompat::is_litespeed( 'nginx/1.27.0' ) );
check( 'litespeed: empty signature', false, LiteSpeedCompat::is_litespeed( '' ) );

// htaccess_rules: guarded by <IfModule LiteSpeed>, bypasses the page cache on
// Markdown negotiation and on nothing else.
$sysmda_ls_rules = LiteSpeedCompat::htaccess_rules();
check( 'litespeed rules: IfModule guard opens', '<IfModule LiteSpeed>', $sysmda_ls_rules[0] );
check( 'litespeed rules: IfModule guard closes', '</IfModule>', $sysmda_ls_rules[ count( $sysmda_ls_rules ) - 1 ] );
check( 'litespeed rules: markdown condition', true, in_array( 'RewriteCond %{HTTP:Accept} text/markdown [NC]', $sysmda_ls_rules, true ) );
check( 'litespeed rules: single no-cache env', 1, count( array_keys( $sysmda_ls_rules, 'RewriteRule ^ - [E=Cache-Control:no-cache]', true ) ) );

// Regression (0.30.0): the 406 bypass is gone. `RewriteRule ^` matches every
// URL, so those conditions let any request with an arbitrary media type skip the
// page cache site-wide — the cache-busting vector of keying on a raw Accept —
// to serve a 406 to clients that do not exist in practice. Must not come back.
$sysmda_ls_406_conds = array(
	'RewriteCond %{HTTP:Accept} !^$',
	'RewriteCond %{HTTP:Accept} !text/html [NC]',
	'RewriteCond %{HTTP:Accept} !text/\* [NC]',
	'RewriteCond %{HTTP:Accept} !\*/\* [NC]',
);
check( 'litespeed rules: no 406 cache bypass', array(), array_values( array_intersect( $sysmda_ls_406_conds, $sysmda_ls_rules ) ) );

// A manual block with the SAME directives but different comments/indentation
// must be recognized as equivalent (directive-only comparison in sync).
$sysmda_ls_manual = array(
	'<IfModule LiteSpeed>',
	'    RewriteEngine On',
	'',
	'    # Le richieste che citano Markdown devono arrivare a WordPress.',
	'    RewriteCond %{HTTP:Accept} text/markdown [NC]',
	'    RewriteRule ^ - [E=Cache-Control:no-cache]',
	'</IfModule>',
);
$sysmda_directives = function ( array $lines ): array {
	$out = array();
	foreach ( $lines as $line ) {
		$line = trim( (string) $line );
		if ( '' !== $line && '#' !== $line[0] ) {
			$out[] = $line;
		}
	}
	return $out;
};
check( 'litespeed rules: manual block with same directives is equivalent', $sysmda_directives( LiteSpeedCompat::htaccess_rules() ), $sysmda_directives( $sysmda_ls_manual ) );

// strip_rules: removes the whole marker block, leaves the rest untouched.
$sysmda_ls_block = "# BEGIN System Markdown Alternate\n<IfModule LiteSpeed>\nRewriteRule .* - [E=Cache-Control:no-cache]\n</IfModule>\n# END System Markdown Alternate";
check(
	'litespeed strip: block removed, neighbours preserved',
	"# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n",
	LiteSpeedCompat::strip_rules( "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n" . $sysmda_ls_block . "\n" )
);
check( 'litespeed strip: no block => unchanged', "# BEGIN WordPress\n# END WordPress\n", LiteSpeedCompat::strip_rules( "# BEGIN WordPress\n# END WordPress\n" ) );
check( 'litespeed strip: block-only file => empty, no leading blank', '', LiteSpeedCompat::strip_rules( $sysmda_ls_block ) );

// Block at the top followed by a blank line and other content: removal must
// not leave leading blank lines (regression: two blank lines at the top).
check(
	'litespeed strip: top block leaves no leading blank lines',
	"<IfModule mod_headers.c>\nHeader set X 1\n</IfModule>\n",
	LiteSpeedCompat::strip_rules( $sysmda_ls_block . "\n\n<IfModule mod_headers.c>\nHeader set X 1\n</IfModule>\n" )
);
check( 'litespeed strip: other markers untouched', "# BEGIN Other Plugin\nfoo\n# END Other Plugin\n", LiteSpeedCompat::strip_rules( "# BEGIN Other Plugin\nfoo\n# END Other Plugin\n" ) );

// prepend_rules: the block must land at the TOP (before # BEGIN WordPress,
// whose [L] rules would otherwise stop rewrite processing before our rules).
$sysmda_ls_expected_block = "# BEGIN System Markdown Alternate\n" . implode( "\n", LiteSpeedCompat::htaccess_rules() ) . "\n# END System Markdown Alternate\n";
$sysmda_wp_block          = "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n";

check( 'litespeed prepend: empty file', $sysmda_ls_expected_block, LiteSpeedCompat::prepend_rules( '' ) );
check(
	'litespeed prepend: block goes before WordPress',
	$sysmda_ls_expected_block . "\n" . $sysmda_wp_block,
	LiteSpeedCompat::prepend_rules( $sysmda_wp_block )
);
check(
	'litespeed prepend: bottom copy moved to top, single copy',
	$sysmda_ls_expected_block . "\n" . $sysmda_wp_block,
	LiteSpeedCompat::prepend_rules( $sysmda_wp_block . $sysmda_ls_block . "\n" )
);
check(
	'litespeed prepend: idempotent',
	LiteSpeedCompat::prepend_rules( $sysmda_wp_block ),
	LiteSpeedCompat::prepend_rules( LiteSpeedCompat::prepend_rules( $sysmda_wp_block ) )
);

// block_is_before_wordpress: position check used by rules_present().
check( 'litespeed position: before WordPress', true, LiteSpeedCompat::block_is_before_wordpress( $sysmda_ls_expected_block . "\n" . $sysmda_wp_block ) );
check( 'litespeed position: after WordPress', false, LiteSpeedCompat::block_is_before_wordpress( $sysmda_wp_block . $sysmda_ls_block . "\n" ) );
check( 'litespeed position: no WordPress block', true, LiteSpeedCompat::block_is_before_wordpress( $sysmda_ls_expected_block ) );
check( 'litespeed position: block absent', false, LiteSpeedCompat::block_is_before_wordpress( $sysmda_wp_block ) );

// ─── HitCounter ──────────────────────────────────────────────────────────────

// is_bot: an empty/missing UA is a bot (every browser sends one).
check( 'hits is_bot: null UA', true, HitCounter::is_bot( null ) );
check( 'hits is_bot: empty UA', true, HitCounter::is_bot( '' ) );
check( 'hits is_bot: whitespace UA', true, HitCounter::is_bot( '   ' ) );

// is_bot: real browser UAs are human.
check( 'hits is_bot: Chrome', false, HitCounter::is_bot( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36' ) );
check( 'hits is_bot: Firefox', false, HitCounter::is_bot( 'Mozilla/5.0 (X11; Linux x86_64; rv:127.0) Gecko/20100101 Firefox/127.0' ) );
check( 'hits is_bot: Safari iPhone', false, HitCounter::is_bot( 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1' ) );
check( 'hits is_bot: Edge', false, HitCounter::is_bot( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0' ) );

// is_bot: crawlers, HTTP clients and AI agents (case-insensitive substring).
check( 'hits is_bot: Googlebot', true, HitCounter::is_bot( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ) );
check( 'hits is_bot: curl', true, HitCounter::is_bot( 'curl/8.5.0' ) );
check( 'hits is_bot: wget', true, HitCounter::is_bot( 'Wget/1.21.4' ) );
check( 'hits is_bot: python-requests', true, HitCounter::is_bot( 'python-requests/2.32.0' ) );
check( 'hits is_bot: Go http client', true, HitCounter::is_bot( 'Go-http-client/2.0' ) );
check( 'hits is_bot: headless Chrome', true, HitCounter::is_bot( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/126.0.0.0 Safari/537.36' ) );
check( 'hits is_bot: GPTBot', true, HitCounter::is_bot( 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot' ) );
check( 'hits is_bot: ClaudeBot', true, HitCounter::is_bot( 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' ) );
check( 'hits is_bot: PerplexityBot case-insensitive', true, HitCounter::is_bot( 'MOZILLA/5.0 (COMPATIBLE; PERPLEXITYBOT/1.0)' ) );

// prune: buckets older than the retention window (90 days) are dropped.
$sysmda_hits = array(
	'2026-07-16' => array( 'bot' => 1, 'human' => 2 ),           // Today: kept.
	'2026-04-17' => array( 'bot' => 3, 'human' => 0 ),           // 90 days old: kept (cutoff is exclusive).
	'2026-04-16' => array( 'bot' => 4, 'human' => 4 ),           // 91 days old: dropped.
	'2025-01-01' => array( 'bot' => 9, 'human' => 9 ),           // Ancient: dropped.
	'not-a-date' => array( 'bot' => 1, 'human' => 1 ),           // Malformed key: dropped.
);
$sysmda_pruned = HitCounter::prune( $sysmda_hits, '2026-07-16' );
check( 'hits prune: surviving buckets', array( '2026-07-16', '2026-04-17' ), array_keys( $sysmda_pruned ) );
check( 'hits prune: counters untouched', array( 'bot' => 1, 'human' => 2 ), $sysmda_pruned['2026-07-16'] );
check( 'hits prune: empty input', array(), HitCounter::prune( array(), '2026-07-16' ) );

// totals: window includes today, excludes older buckets and future/malformed keys.
$sysmda_hits = array(
	'2026-07-16' => array( 'bot' => 1, 'human' => 2 ),  // Today.
	'2026-07-10' => array( 'bot' => 10, 'human' => 20 ), // 6 days ago: inside "last 7".
	'2026-07-09' => array( 'bot' => 100, 'human' => 200 ), // 7 days ago: outside "last 7", inside "last 30".
	'2026-06-17' => array( 'bot' => 1000, 'human' => 2000 ), // 29 days ago: inside "last 30".
	'2026-06-16' => array( 'bot' => 5000, 'human' => 5000 ), // 30 days ago: outside "last 30".
	'2026-08-01' => array( 'bot' => 7, 'human' => 7 ),   // Future (clock skew): ignored.
);
check( 'hits totals: today only', array( 'bot' => 1, 'human' => 2 ), HitCounter::totals( $sysmda_hits, '2026-07-16', 1 ) );
check( 'hits totals: last 7 days', array( 'bot' => 11, 'human' => 22 ), HitCounter::totals( $sysmda_hits, '2026-07-16', 7 ) );
check( 'hits totals: last 30 days', array( 'bot' => 1111, 'human' => 2222 ), HitCounter::totals( $sysmda_hits, '2026-07-16', 30 ) );
check( 'hits totals: zero-day window', array( 'bot' => 0, 'human' => 0 ), HitCounter::totals( $sysmda_hits, '2026-07-16', 0 ) );

// named_bot: the curated list matches training crawlers and their user-initiated variants.
check( 'hits named_bot: ClaudeBot', 'ClaudeBot', HitCounter::named_bot( 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' ) );
check( 'hits named_bot: Claude-User (user-initiated)', 'ClaudeBot', HitCounter::named_bot( 'Mozilla/5.0 (compatible; Claude-User/1.0; +https://www.anthropic.com/claude-user)' ) );
check( 'hits named_bot: GPTBot', 'GPTBot', HitCounter::named_bot( 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot' ) );
check( 'hits named_bot: ChatGPT-User (user-initiated)', 'GPTBot', HitCounter::named_bot( 'Mozilla/5.0 (compatible; ChatGPT-User/1.0; +https://openai.com/bot)' ) );
check( 'hits named_bot: OAI-SearchBot', 'GPTBot', HitCounter::named_bot( 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)' ) );
check( 'hits named_bot: PerplexityBot case-insensitive', 'PerplexityBot', HitCounter::named_bot( 'MOZILLA/5.0 (COMPATIBLE; PERPLEXITYBOT/1.0)' ) );
check( 'hits named_bot: Perplexity-User (user-initiated)', 'PerplexityBot', HitCounter::named_bot( 'Mozilla/5.0 (compatible; Perplexity-User/1.0)' ) );
check( 'hits named_bot: CCBot', 'CCBot', HitCounter::named_bot( 'CCBot/2.0 (+http://commoncrawl.org/faq/)' ) );

// named_bot: classified as a bot by is_bot(), but not one of the curated names.
check( 'hits named_bot: Googlebot is unnamed', null, HitCounter::named_bot( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ) );
check( 'hits named_bot: curl is unnamed', null, HitCounter::named_bot( 'curl/8.5.0' ) );

// named_bot: a real browser UA is never named (it is not even a bot).
check( 'hits named_bot: Chrome is unnamed', null, HitCounter::named_bot( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36' ) );

// named_bot: empty/missing UA never names anything (is_bot() treats it as a bot, but an unnamed one).
check( 'hits named_bot: null UA', null, HitCounter::named_bot( null ) );
check( 'hits named_bot: empty UA', null, HitCounter::named_bot( '' ) );

// named_totals: sums the 'named' sub-bucket across the window; a bucket
// predating this breakdown (no 'named' key at all) contributes nothing rather
// than erroring, and buckets outside the window (too old or in the future)
// are excluded exactly like totals().
$sysmda_hits = array(
	'2026-07-16' => array(
		'bot'   => 5,
		'human' => 1,
		'named' => array(
			'ClaudeBot' => 2,
			'GPTBot'    => 1,
		),
	),
	'2026-07-10' => array( 'bot' => 4, 'human' => 0 ), // 6 days ago, pre-breakdown shape: no 'named' key.
	'2026-06-17' => array(
		'bot'   => 3,
		'human' => 0,
		'named' => array( 'ClaudeBot' => 3 ),
	), // 29 days ago: inside "last 30", outside "last 7".
	'2026-06-16' => array(
		'bot'   => 9,
		'human' => 0,
		'named' => array( 'GPTBot' => 9 ),
	), // 30 days ago: outside "last 30".
	'2026-08-01' => array(
		'bot'   => 2,
		'human' => 0,
		'named' => array( 'CCBot' => 2 ),
	), // Future (clock skew): ignored.
);
check( 'hits named_totals: today only', array( 'ClaudeBot' => 2, 'GPTBot' => 1 ), HitCounter::named_totals( $sysmda_hits, '2026-07-16', 1 ) );
check( 'hits named_totals: last 7 days (no-named-key bucket contributes nothing)', array( 'ClaudeBot' => 2, 'GPTBot' => 1 ), HitCounter::named_totals( $sysmda_hits, '2026-07-16', 7 ) );
check( 'hits named_totals: last 30 days sums across buckets', array( 'ClaudeBot' => 5, 'GPTBot' => 1 ), HitCounter::named_totals( $sysmda_hits, '2026-07-16', 30 ) );
check( 'hits named_totals: zero-day window', array(), HitCounter::named_totals( $sysmda_hits, '2026-07-16', 0 ) );
check( 'hits named_totals: no data at all', array(), HitCounter::named_totals( array(), '2026-07-16', 30 ) );

// record(): end-to-end through the real get_option()/update_option() stubs,
// not just the pure named_bot()/named_totals() helpers above — this is the
// only place the new nested write (record() -> named_bot() -> the 'named'
// sub-bucket) is actually exercised, per the AGENTS.md rule that a guard is
// not done until it has been seen to fire. Caught by Codex on PR #112: the
// pure-function tests alone never called record() at all.
$sysmda_today = gmdate( 'Y-m-d' );

$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ] = array();
HitCounter::record( 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' );
check(
	'hits record: a named bot increments bot AND the named sub-bucket',
	array(
		'bot'   => 1,
		'human' => 0,
		'named' => array( 'ClaudeBot' => 1 ),
	),
	$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ][ $sysmda_today ]
);

// The documented veto case: a site's own sysmda_md_hits_bot_patterns filter
// decides a GPTBot-shaped UA is NOT a bot. named_bot() is never even asked,
// so the human count moves and no 'named' key is created at all.
$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ] = array();
$GLOBALS['sysmda_test_filters']['sysmda_md_hits_bot_patterns'] = array(); // Nothing matches: any non-empty UA is human.
HitCounter::record( 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)' );
unset( $GLOBALS['sysmda_test_filters']['sysmda_md_hits_bot_patterns'] );
check(
	'hits record: a bot-patterns override to human never reaches the named bucket',
	array(
		'bot'   => 0,
		'human' => 1,
	),
	$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ][ $sysmda_today ]
);

// A generic, unnamed bot still increments 'bot' with no 'named' key at all.
$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ] = array();
HitCounter::record( 'curl/8.5.0' );
check(
	'hits record: an unnamed bot has no named key',
	array(
		'bot'   => 1,
		'human' => 0,
	),
	$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ][ $sysmda_today ]
);

// outcome(): one type per request, method decided first.
check( 'hits outcome: GET 200', HitCounter::OUTCOME_FULL, HitCounter::outcome( 'GET', false ) );
check( 'hits outcome: GET 304', HitCounter::OUTCOME_NOT_MODIFIED, HitCounter::outcome( 'GET', true ) );
check( 'hits outcome: HEAD', HitCounter::OUTCOME_HEAD, HitCounter::outcome( 'HEAD', false ) );
check( 'hits outcome: HEAD 304 is still HEAD', HitCounter::OUTCOME_HEAD, HitCounter::outcome( 'HEAD', true ) );
check( 'hits outcome: lowercase/padded method', HitCounter::OUTCOME_HEAD, HitCounter::outcome( ' head ', false ) );
check( 'hits outcome: POST is other', HitCounter::OUTCOME_OTHER, HitCounter::outcome( 'POST', false ) );
check( 'hits outcome: POST claimed 304 is still other', HitCounter::OUTCOME_OTHER, HitCounter::outcome( 'POST', true ) );
check( 'hits outcome: missing method reads as GET', HitCounter::OUTCOME_FULL, HitCounter::outcome( '', false ) );
check( 'hits outcome: missing method 304', HitCounter::OUTCOME_NOT_MODIFIED, HitCounter::outcome( '', true ) );

// record() with a type: one increment to the total AND one to exactly one type,
// in the same bucket.
$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ] = array();
HitCounter::record( 'curl/8.5.0', HitCounter::OUTCOME_FULL );
HitCounter::record( 'curl/8.5.0', HitCounter::OUTCOME_NOT_MODIFIED );
HitCounter::record( 'Mozilla/5.0 (X11; Linux x86_64; rv:127.0) Gecko/20100101 Firefox/127.0', HitCounter::OUTCOME_HEAD );
check(
	'hits record: response types counted beside bot/human',
	array(
		'bot'      => 2,
		'human'    => 1,
		'outcomes' => array(
			HitCounter::OUTCOME_FULL         => 1,
			HitCounter::OUTCOME_NOT_MODIFIED => 1,
			HitCounter::OUTCOME_HEAD         => 1,
		),
	),
	$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ][ $sysmda_today ]
);

// An unknown type is never stored as a key (fixed cardinality); the total
// still moves, and that request shows up as unclassified.
$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ] = array();
HitCounter::record( 'curl/8.5.0', 'PROPFIND' );
check(
	'hits record: unknown type stores no outcomes key',
	array(
		'bot'   => 1,
		'human' => 0,
	),
	$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ][ $sysmda_today ]
);

// outcome_totals(): a fully typed day sums to bot + human with nothing
// unclassified; a legacy day (no 'outcomes') is wholly unclassified; a mixed
// upgrade day is partly unclassified; a malformed day (types exceeding the
// total) never produces a negative.
$sysmda_hits = array(
	'2026-07-16' => array(
		'bot'      => 3,
		'human'    => 1,
		'outcomes' => array(
			'full'         => 2,
			'not_modified' => 1,
			'head'         => 1,
		),
	),
	'2026-07-15' => array(
		'bot'      => 5,
		'human'    => 1,
		'outcomes' => array(
			'full'  => 2,
			'other' => 1,
			'bogus' => 50,
		),
	),
	'2026-07-12' => array(
		'bot'   => 10,
		'human' => 0,
	),
	'2026-06-20' => array(
		'bot'      => 1,
		'human'    => 0,
		'outcomes' => array( 'full' => 4 ),
	),
);
check(
	'hits outcome_totals: today, fully typed, nothing unclassified',
	array(
		'full'         => 2,
		'not_modified' => 1,
		'head'         => 1,
		'other'        => 0,
		'unclassified' => 0,
	),
	HitCounter::outcome_totals( $sysmda_hits, '2026-07-16', 1 )
);
check(
	'hits outcome_totals: 7 days with a mixed and a legacy day (unknown key ignored)',
	array(
		'full'         => 4,
		'not_modified' => 1,
		'head'         => 1,
		'other'        => 1,
		'unclassified' => 13,
	),
	HitCounter::outcome_totals( $sysmda_hits, '2026-07-16', 7 )
);
check(
	'hits outcome_totals: 30 days, malformed day never goes negative',
	array(
		'full'         => 8,
		'not_modified' => 1,
		'head'         => 1,
		'other'        => 1,
		'unclassified' => 13,
	),
	HitCounter::outcome_totals( $sysmda_hits, '2026-07-16', 30 )
);
check(
	'hits outcome_totals: zero-day window',
	array(
		'full'         => 0,
		'not_modified' => 0,
		'head'         => 0,
		'other'        => 0,
		'unclassified' => 0,
	),
	HitCounter::outcome_totals( $sysmda_hits, '2026-07-16', 0 )
);

// The invariant end to end: on a day recorded entirely through record() with
// a type, the types sum to bot + human.
$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ] = array();
foreach ( array( 'GET', 'GET', 'HEAD', 'POST', '' ) as $sysmda_i => $sysmda_method ) {
	HitCounter::record( 0 === $sysmda_i % 2 ? 'curl/8.5.0' : 'Mozilla/5.0 Firefox/127.0', HitCounter::outcome( $sysmda_method, 1 === $sysmda_i ) );
}
$sysmda_day_totals = HitCounter::totals( $GLOBALS['sysmda_test_options'][ HitCounter::OPTION ], $sysmda_today, 1 );
$sysmda_day_types  = HitCounter::outcome_totals( $GLOBALS['sysmda_test_options'][ HitCounter::OPTION ], $sysmda_today, 1 );
check( 'hits invariant: types sum to bot + human', $sysmda_day_totals['bot'] + $sysmda_day_totals['human'], array_sum( $sysmda_day_types ) );
check( 'hits invariant: nothing unclassified on a typed day', 0, $sysmda_day_types['unclassified'] );

$GLOBALS['sysmda_test_options'][ HitCounter::OPTION ] = array();

// ─── AdminSettings sanitizers ──────────────────────────────────────────────────

$sysmda_admin = new AdminSettings(); // No boot(): sanitizers are pure, no hooks needed.

// sanitize_class_lines: normalizes CSS-class tokens (does NOT reject/validate).
check(
	'class_lines: valid defaults unchanged',
	"no-md\nmd-exclude\nexclude-from-markdown",
	$sysmda_admin->sanitize_class_lines( "no-md\nmd-exclude\nexclude-from-markdown" )
);
check(
	'class_lines: whitespace-separated tokens split',
	"foo\nbar\nbaz",
	$sysmda_admin->sanitize_class_lines( "foo bar\tbaz" )
);
check(
	'class_lines: dedupe across lines/spaces',
	"foo\nbar",
	$sysmda_admin->sanitize_class_lines( "foo\r\nfoo\nbar" )
);
check(
	'class_lines: punctuation normalized, not rejected',
	"notice\ncustom",
	$sysmda_admin->sanitize_class_lines( ".notice\n<custom>" )
);
check(
	'class_lines: punctuation-only dropped, hyphen/underscore kept',
	"---\n___",
	$sysmda_admin->sanitize_class_lines( "...\n---\n___" )
);
check( 'class_lines: empty input', '', $sysmda_admin->sanitize_class_lines( '' ) );
check( 'class_lines: whitespace-only input', '', $sysmda_admin->sanitize_class_lines( "  \t\n " ) );

// sanitize_taxonomy_slugs: the taxonomy selection saved by the panel.
check(
	'taxonomy_slugs: valid slugs kept and sorted',
	array( 'department', 'genre' ),
	$sysmda_admin->sanitize_taxonomy_slugs( array( 'genre', 'department' ) )
);
check( 'taxonomy_slugs: nothing ticked (null) => empty', array(), $sysmda_admin->sanitize_taxonomy_slugs( null ) );
check( 'taxonomy_slugs: empty array', array(), $sysmda_admin->sanitize_taxonomy_slugs( array() ) );
check( 'taxonomy_slugs: non-array => empty', array(), $sysmda_admin->sanitize_taxonomy_slugs( 'genre' ) );
check( 'taxonomy_slugs: duplicates dropped', array( 'genre' ), $sysmda_admin->sanitize_taxonomy_slugs( array( 'genre', 'genre' ) ) );
check( 'taxonomy_slugs: non-string entries skipped', array( 'genre' ), $sysmda_admin->sanitize_taxonomy_slugs( array( 'genre', 42, null, array( 'x' ) ) ) );
check( 'taxonomy_slugs: always-excluded taxonomies rejected', array(), $sysmda_admin->sanitize_taxonomy_slugs( array( 'category', 'post_tag', 'post_format' ) ) );
check( 'taxonomy_slugs: punctuation normalized away', array( 'genre' ), $sysmda_admin->sanitize_taxonomy_slugs( array( 'gen re!' ) ) );
check( 'taxonomy_slugs: punctuation-only dropped', array(), $sysmda_admin->sanitize_taxonomy_slugs( array( '///' ) ) );
// An unregistered slug is deliberately KEPT: a temporarily inactive plugin must
// not silently erase the choice on the next save.
check( 'taxonomy_slugs: unknown slug preserved', array( 'not_registered_yet' ), $sysmda_admin->sanitize_taxonomy_slugs( array( 'not_registered_yet' ) ) );

// Regression: the generic multiline sanitizer was NOT replaced globally — it must
// still preserve values with slashes/colons/URLs (block names, key content, …).
check(
	'lines: slashes/colons/URL preserved',
	"gravityforms/form\nhttps://example.com/a:b",
	$sysmda_admin->sanitize_lines( "gravityforms/form\nhttps://example.com/a:b" )
);

// ─── AdminSettings: the cache salt follows site-wide output inputs ────────────
//
// The `author:` front-matter key prints a user's display name, and `url:` /
// `markdown_url:` (plus every absolute link in the body) are built from the
// permalink structure and the home URL. None of those live in a post row, so
// nothing moves `post_modified_gmt` when they change: without a salt bump a
// client holding the old ETag is told `304` for good — staleness no TTL bounds.
//
// The bump is recorded by bump_cache_salt() and written by flush_cache_salt()
// on `shutdown`, so "did it bump" is always asked after an explicit flush: a
// settings save writes its options one at a time, and a salt written before the
// last of them lets a concurrent front-end request cache half-old output under
// the final salt, where nothing would ever invalidate it.

$sysmda_now                                          = time();
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
$GLOBALS['sysmda_test_users'][7]                     = (object) array( 'display_name' => 'Jamie Rivers' );

// A profile save that leaves the display name alone: the output cannot change,
// and on a store with customer accounts this fires constantly.
$sysmda_admin->maybe_bump_for_author( 7, (object) array( 'display_name' => 'Jamie Rivers' ) );
$sysmda_admin->flush_cache_salt();
check( 'salt: unchanged display name does not bump', '0', get_option( 'sysmda_cache_salt' ) );

// Hooks that pass no user object at all (or an unknown user) must be inert too.
$sysmda_admin->maybe_bump_for_author( 7, null );
$sysmda_admin->maybe_bump_for_author( 999, (object) array( 'display_name' => 'Ghost' ) );
$sysmda_admin->flush_cache_salt();
check( 'salt: a profile update without usable data does not bump', '0', get_option( 'sysmda_cache_salt' ) );

// Options that are not ours, and the two of ours that must never bump.
$sysmda_admin->maybe_bump_cache_salt( 'blogname' );
$sysmda_admin->maybe_bump_cache_salt( 'sysmda_cache_salt' );
$sysmda_admin->maybe_bump_cache_salt( HitCounter::OPTION );

// The builder census is rewritten on every settings-page load once its short
// TTL has expired. With a persistent object cache it never reaches wp_options
// at all; on the transient fallback it does — and it must still not invalidate
// a single cached Markdown body, exactly like the hit-counter buckets. What
// keeps it out is the `_transient_` prefix the option name carries, which is
// why this is asserted rather than assumed: storing the census in a plain
// option would flush the whole site every few minutes, silently.
$sysmda_census_option = '_transient_' . BuilderCensus::CACHE_KEY . '_0a1b2c3d';
$sysmda_admin->maybe_bump_cache_salt( $sysmda_census_option );
$sysmda_admin->maybe_bump_cache_salt( '_transient_timeout_' . BuilderCensus::CACHE_KEY . '_0a1b2c3d' );
$sysmda_admin->flush_cache_salt();
check( 'salt: unrelated and excluded options do not bump', '0', get_option( 'sysmda_cache_salt' ) );

// Terms of a taxonomy that is NOT printed under its own front-matter key: the
// optional custom taxonomies are hashed by name in taxonomies_fingerprint(), so
// a rename already moves the validator and a salt bump would flush the whole
// site for nothing.
$sysmda_admin->maybe_bump_for_term( 11, 11, 'genre' );
$sysmda_admin->flush_cache_salt();
check( 'salt: a custom-taxonomy term edit does not bump', '0', get_option( 'sysmda_cache_salt' ) );

// Non-empty featured-image and Rank Math values remain represented by the
// per-post dependency fingerprint, so their ordinary updates need no global
// invalidation. When the last value vanishes, however, the fingerprint becomes
// empty and the salt must preserve that invalidation history for IMS-only
// clients whose post timestamp did not move.
$sysmda_admin->maybe_bump_for_empty_dependency_meta( 1, 61, '_thumbnail_id', 77 );
$sysmda_admin->maybe_bump_for_empty_dependency_meta( 2, 61, 'rank_math_description', 'Fresh summary' );
$sysmda_admin->flush_cache_salt();
check( 'salt: non-empty dependency meta updates do not bump', '0', get_option( 'sysmda_cache_salt' ) );

$sysmda_admin->bump_for_deleted_dependency_meta( array( 2 ), 61, 'rank_math_description', 'Old summary' );
$sysmda_admin->flush_cache_salt();
check( 'salt: deleting the last Rank Math dependency bumps', true, '0' !== get_option( 'sysmda_cache_salt' ) );

$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
$sysmda_admin->maybe_bump_for_empty_dependency_meta( 1, 61, '_thumbnail_id', 0 );
$sysmda_admin->flush_cache_salt();
check( 'salt: emptying the featured-image dependency bumps', true, '0' !== get_option( 'sysmda_cache_salt' ) );

// ─── An upgrade is a site-wide invalidation (0.51.0) ──────────────────────
//
// An upgrade can change how existing content converts while no post row moves —
// 0.50.1 did it twice. `SYSMDA_VERSION` is already inside cache_version(), so
// the cached bodies and the ETags were invalidated; what was missing is the
// salt's other consequence, the one date_is_strong_validator() reads. Without
// it an If-Modified-Since-only client kept the pre-upgrade body against a post
// date that had not moved.
$sysmda_version_check = sysmda_reflection_method( AdminSettings::class, 'maybe_bump_for_plugin_version' );

// A site that has never recorded a version (a fresh install, or the upgrade
// that introduces this) records it and invalidates once.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
unset( $GLOBALS['sysmda_test_options'][ AdminSettings::OPTION_VERSION ] );
$sysmda_version_check->invoke( $sysmda_admin );
$sysmda_admin->flush_cache_salt();
check( 'version: an unrecorded version bumps the salt', true, '0' !== get_option( 'sysmda_cache_salt' ) );
check( 'version: the running version is recorded', SYSMDA_VERSION, get_option( AdminSettings::OPTION_VERSION ) );

// The steady state, which is every request after the first: no bump, no write.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
$sysmda_version_check->invoke( $sysmda_admin );
$sysmda_admin->flush_cache_salt();
check( 'version: an unchanged version does not bump', '0', get_option( 'sysmda_cache_salt' ) );

// The upgrade itself: a stored version older than the running one.
$GLOBALS['sysmda_test_options'][ AdminSettings::OPTION_VERSION ] = '0.0.1-previous';
$sysmda_version_check->invoke( $sysmda_admin );
$sysmda_admin->flush_cache_salt();
check( 'version: a changed version bumps the salt', true, '0' !== get_option( 'sysmda_cache_salt' ) );
check( 'version: the new version replaces the stored one', SYSMDA_VERSION, get_option( AdminSettings::OPTION_VERSION ) );

// Recording the version must not itself look like a settings change: the option
// carries the `sysmda_` prefix every panel option has, and updated_option fires
// for it. Left unexcluded it re-arms the bump on the request that just
// performed one — harmless today only because the flush has already run, which
// is precisely the kind of "harmless by accident" this excludes on purpose.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
$sysmda_admin->maybe_bump_cache_salt( AdminSettings::OPTION_VERSION );
$sysmda_admin->flush_cache_salt();
check( 'version: recording the version is not a settings change', '0', get_option( 'sysmda_cache_salt' ) );

// ─── Filter registration priorities (0.47.0) ──────────────────────────────
//
// hook_filters() is private and inert (the closures read their options only when
// a filter actually runs), so a reflection call registers without side effects.
$sysmda_hook_filters = sysmda_reflection_method( AdminSettings::class, 'hook_filters' );
$sysmda_hook_filters->invoke( $sysmda_admin );

// The one that was wrong. This callback REPLACES the incoming list, so at the
// usual priority 20 it runs after site code hooking at the default 10 and throws
// that code's additions away — while both the panel article and docs/filters.md
// promise the opposite. Priority 5 makes the saved list the filter's *default*,
// which is what lets site code narrow or extend it.
check(
	'filters: the extra meta keys are fed in before site code',
	array( 5 ),
	$GLOBALS['sysmda_test_registered_filters']['sysmda_markdown_extra_meta_keys'] ?? array()
);

// Same shape, same reason — the precedent this follows.
check(
	'filters: the taxonomy slugs are fed in before site code',
	array( 5 ),
	$GLOBALS['sysmda_test_registered_filters']['sysmda_front_matter_taxonomy_slugs'] ?? array()
);

// And the contrast that makes the rule legible: the exclusion lists MERGE, so
// running after site code preserves whatever it added. 20 is correct for them.
check(
	'filters: an accumulating exclusion list is fed in after site code',
	array( 20 ),
	$GLOBALS['sysmda_test_registered_filters']['sysmda_markdown_excluded_classes'] ?? array()
);

$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';

// An extra custom field is the one dependency whose part appears only while the
// post HAS the key, so deleting the last value can return the whole fingerprint
// to empty — and date_is_strong_validator() would start trusting a
// post_modified_gmt that a meta deletion never moved. Deletion therefore bumps.
$GLOBALS['sysmda_test_options']['sysmda_extra_meta_keys'] = "spec\nintro";

$sysmda_admin->bump_for_deleted_dependency_meta( array( 3 ), 61, 'spec', 'Old value' );
$sysmda_admin->flush_cache_salt();
check( 'salt: deleting a configured extra field bumps', true, '0' !== get_option( 'sysmda_cache_salt' ) );

// …and nothing else does. Every meta deletion on the site reaches this hook, so
// a check that bumps for unrelated keys would flush the whole Markdown cache on
// routine writes — the failure this list exists to prevent.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
$sysmda_admin->bump_for_deleted_dependency_meta( array( 4 ), 61, '_edit_lock', '123' );
$sysmda_admin->flush_cache_salt();
check( 'salt: deleting an unconfigured meta key does not bump', '0', get_option( 'sysmda_cache_salt' ) );

// Emptying an extra field deliberately does NOT bump: the row survives, so
// metadata_exists() stays true, the part is still emitted as the hash of an
// empty value, and the ETag moves on its own.
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
$sysmda_admin->maybe_bump_for_empty_dependency_meta( 5, 61, 'spec', '' );
$sysmda_admin->flush_cache_salt();
check( 'salt: emptying an extra field does not bump', '0', get_option( 'sysmda_cache_salt' ) );

unset( $GLOBALS['sysmda_test_options']['sysmda_extra_meta_keys'] );
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';

// The rename itself: the author line of every post by that user changes.
$GLOBALS['sysmda_test_users'][7]->display_name = 'Jamie R.';
$sysmda_admin->maybe_bump_for_author( 7, (object) array( 'display_name' => 'Jamie Rivers' ) );
$sysmda_admin->flush_cache_salt();
check( 'salt: a display-name change bumps the salt', true, '0' !== get_option( 'sysmda_cache_salt' ) );

// `categories:`/`tags:` are always emitted and are the two taxonomies
// taxonomies_fingerprint() leaves out, so a term rename or deletion reaches the
// validator through the salt or not at all.
foreach ( array( 'category', 'post_tag' ) as $sysmda_tax ) {
	$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = '0';
	$sysmda_admin->maybe_bump_for_term( 5, 5, $sysmda_tax );
	$sysmda_admin->flush_cache_salt();
	check( "salt: a {$sysmda_tax} term edit bumps the salt", true, '0' !== get_option( 'sysmda_cache_salt' ) );
}

// One bump per request, whatever else fires afterwards (a settings save can
// write a dozen options; each would otherwise reissue every ETag again).
$sysmda_admin->flush_cache_salt();
$GLOBALS['sysmda_test_options']['sysmda_cache_salt'] = 'already-bumped';
$sysmda_admin->flush_cache_salt();
check( 'salt: nothing is written without a pending bump', 'already-bumped', get_option( 'sysmda_cache_salt' ) );

// Two invalidations in the same second must still produce different salts. A
// bare `time()` did not: update_option() short-circuits on an unchanged value,
// so the second bump silently left stale bodies and ETags valid.
$sysmda_admin->bump_cache_salt();
$sysmda_admin->flush_cache_salt();
$sysmda_salt_a = get_option( 'sysmda_cache_salt' );
$sysmda_admin->bump_cache_salt();
$sysmda_admin->flush_cache_salt();
check( 'salt: two bumps in the same second differ', true, $sysmda_salt_a !== get_option( 'sysmda_cache_salt' ) );

// The leading field stays a Unix timestamp: MarkdownController reads it to
// decide whether `post_modified_gmt` is still a trustworthy validator.
check(
	'salt: the value starts with a Unix timestamp',
	true,
	(int) get_option( 'sysmda_cache_salt' ) >= $sysmda_now - 60
);

unset(
	$GLOBALS['sysmda_test_options']['sysmda_cache_salt'],
	$GLOBALS['sysmda_test_users'][7],
	$sysmda_tax,
	$sysmda_salt_a
);

// ─── ContentRenderer::process_dom (DOM pipeline) ──────────────────────────────

// The DOM pass is where the body is assembled, so it gets golden coverage: the
// bugs it used to hide (silent truncation, glued tables, collapsed code) were all
// invisible to the pure-logic tests that only reached absolutize().
$sysmda_dom_method = sysmda_reflection_method( ContentRenderer::class, 'process_dom' );

$sysmda_dom = static function ( $html, $base = 'https://example.com/blog/my-post/' ) use ( $sysmda_renderer, $sysmda_dom_method ) {
	return $sysmda_dom_method->invoke( $sysmda_renderer, $html, $base );
};

// The wrapper element must not be closeable by the content itself. A stray
// </div> — custom HTML blocks, migrated content, legacy column shortcodes —
// used to close the wrapper early and silently drop everything after it.
check( 'dom: stray </div> mid-content keeps the rest', '<p>a</p><p>b</p><p>c</p>', $sysmda_dom( '<p>a</p></div><p>b</p><p>c</p>' ) );
check( 'dom: leading </div> keeps everything', '<p>a</p>', $sysmda_dom( '</div><p>a</p>' ) );
check( 'dom: stray </section> harmless', '<p>a</p><p>b</p>', $sysmda_dom( '<p>a</p></section><p>b</p>' ) );
check( 'dom: legitimate div preserved', '<div class="k"><p>a</p></div><p>b</p>', $sysmda_dom( '<div class="k"><p>a</p></div><p>b</p>' ) );

// Class exclusion still empties the body when that is the point: the
// "parse came back empty" fallback must never republish excluded content.
check( 'dom: excluded wrapper empties the body', '', trim( $sysmda_dom( '<div class="md-exclude"><p>secret</p></div>' ) ) );
check( 'dom: excluded node removed, sibling kept', '<p>keep</p>', $sysmda_dom( '<p>keep</p><div class="no-md"><p>drop</p></div>' ) );

// A class that cannot be interpolated into XPath is skipped instead of taking
// the response down: query() returns false and iterator_to_array() fatals on it.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_classes'] = array( "it's-bad", 'no-md' );
check( 'dom: unsafe class skipped, safe one still applied', '<p>keep</p>', $sysmda_dom( '<p>keep</p><span class="no-md">x</span>' ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_classes'] );

// Figures become paragraphs (blank-line separation around images), EXCEPT when
// they hold a block element: a <table> inside a <p> is invalid nesting.
check( 'dom: image figure unwrapped to p', '<p><img src="https://example.com/a.png" alt="x"></p>', $sysmda_dom( '<figure class="wp-block-image"><img src="/a.png" alt="x"/></figure>' ) );
// The empty <thead> is normalize_tables() doing its job on a table with no
// header of its own: what this case asserts is the FIGURE, which still is not
// rewritten to a <p> because it holds a block element.
check(
	'dom: table figure left alone',
	'<figure class="wp-block-table"><table><thead><tr><th></th></tr></thead><tr><td>c</td></tr></table></figure>',
	$sysmda_dom( '<figure class="wp-block-table"><table><tr><td>c</td></tr></table></figure>' )
);

// Captions (0.38.0): <figcaption> is another tag the converter does not know,
// so with strip_tags on its text was emitted flush against the media it
// captioned — "![Alt](url)My caption" on one line. Promoted to a sibling
// paragraph it separates, and the same fix covers every captioned construct.
check(
	'dom: image caption promoted to its own paragraph',
	'<p><img src="https://example.com/a.png" alt="x"></p><p>Cap</p>',
	$sysmda_dom( '<figure class="wp-block-image"><img src="/a.png" alt="x"/><figcaption>Cap</figcaption></figure>' )
);
check(
	'dom: table caption promoted out of the figure',
	'<figure class="wp-block-table"><table><thead><tr><th></th></tr></thead><tr><td>c</td></tr></table></figure><p>Cap</p>',
	$sysmda_dom( '<figure class="wp-block-table"><table><tr><td>c</td></tr></table><figcaption>Cap</figcaption></figure>' )
);
check(
	'dom: caption inline markup survives promotion',
	'<p><img src="https://example.com/a.png" alt="x"></p><p>See <a href="https://example.com/blog/my-post/x">this</a></p>',
	$sysmda_dom( '<figure><img src="/a.png" alt="x"/><figcaption>See <a href="x">this</a></figcaption></figure>' )
);
check(
	'dom: empty caption leaves nothing behind',
	'<p><img src="https://example.com/a.png" alt="x"></p>',
	$sysmda_dom( '<figure><img src="/a.png" alt="x"/><figcaption></figcaption></figure>' )
);

// Embeds (0.43.0): what a core/embed block renders to depends on whether
// anything resolved it. Unresolved, it is the stored URL as loose text; once
// resolved it is the provider's frame, and `iframe` is in the converter's
// remove_nodes — so an embedded video used to leave nothing at all behind it.
// Both shapes become a link to the resource.
check(
	'dom: unresolved embed becomes a link to its source URL',
	'<p><a href="https://www.youtube.com/watch?v=abc">https://www.youtube.com/watch?v=abc</a></p>',
	$sysmda_dom( '<figure class="wp-block-embed is-type-video wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . "\n" . 'https://www.youtube.com/watch?v=abc' . "\n" . '</div></figure>' )
);
check(
	'dom: framed embed keeps its address instead of vanishing',
	'<p><a href="https://player.vimeo.com/video/123">https://player.vimeo.com/video/123</a></p>',
	$sysmda_dom( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper"><iframe src="https://player.vimeo.com/video/123" width="640" height="360"></iframe></div></figure>' )
);
// The fallback markup of a rich embed carries the resource's own link, which is
// closer to the resource than the player frame is.
check(
	'dom: rich embed prefers the resource link over the frame',
	'<p><a href="https://example.social/@a/1">https://example.social/@a/1</a></p>',
	$sysmda_dom( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper"><a href="https://example.social/@a/1"></a><iframe src="https://example.social/embed/1"></iframe></div></figure>' )
);
check(
	'dom: embed caption survives as its own paragraph',
	'<p><a href="https://example.com/v/1">https://example.com/v/1</a></p><p>Cap</p>',
	$sysmda_dom( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/v/1</div><figcaption>Cap</figcaption></figure>' )
);
// Replacing the element is only safe while the URL is all it says. A quoted
// tweet's text is the content, and dropping it to keep the link would be a
// worse answer than the one this pass exists to fix.
check(
	'dom: embed carrying real text is left alone',
	'<figure class="wp-block-embed"><blockquote class="twitter-tweet"><p>The quoted text.</p><a href="https://twitter.com/a/status/1">Original</a></blockquote></figure>',
	$sysmda_dom( '<figure class="wp-block-embed"><blockquote class="twitter-tweet"><p>The quoted text.</p><a href="https://twitter.com/a/status/1">Original</a></blockquote></figure>' )
);
// …and it is left alone because the anchor already carries the address into the
// document, frame or no frame — not because text outranks the URL.
check(
	'dom: quoted tweet keeps its text and its own link',
	'<figure class="wp-block-embed"><blockquote class="twitter-tweet"><p>Quoted.</p><a href="https://twitter.com/a/status/1">Original</a></blockquote><iframe src="https://platform.twitter.com/embed/1"></iframe></figure>',
	$sysmda_dom( '<figure class="wp-block-embed"><blockquote class="twitter-tweet"><p>Quoted.</p><a href="https://twitter.com/a/status/1">Original</a></blockquote><iframe src="https://platform.twitter.com/embed/1"></iframe></figure>' )
);
// When the address lives ONLY in the frame, bailing out would lose it to
// remove_nodes a step later — the very defect this pass exists to fix. The
// frame alone is replaced, so the text and the address both survive.
check(
	'dom: framed embed beside real text keeps both',
	'<figure class="wp-block-embed"><div><p><a href="https://player.example.com/v/1">https://player.example.com/v/1</a></p><span>Watch the video</span></div></figure>',
	$sysmda_dom( '<figure class="wp-block-embed"><div><iframe src="https://player.example.com/v/1"></iframe><span>Watch the video</span></div></figure>' )
);
// A frame is not covered by absolutize_urls() (which only sees `a` and `img`)
// and is removed before anything else could resolve it, so its reference is
// resolved here — including the protocol-relative form, which is a working link
// in a browser and useless in a document read anywhere else.
check(
	'dom: protocol-relative frame takes the permalink scheme',
	'<figure class="wp-block-embed"><div class="wp-block-embed__wrapper"><p><a href="https://player.example.com/v/9">https://player.example.com/v/9</a></p></div><p>Intro</p></figure>',
	$sysmda_dom( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper"><iframe src="//player.example.com/v/9"></iframe></div><p>Intro</p></figure>' )
);
check(
	'dom: root-relative frame resolved against the permalink',
	'<p><a href="https://example.com/video/123">https://example.com/video/123</a></p>',
	$sysmda_dom( '<figure class="wp-block-embed"><div><iframe src="/video/123"></iframe></div></figure>' )
);
// The stored URL is read per text node, never from a flattened textContent:
// a wrapper followed by a sibling paragraph reads as ".../v/1Note", which
// passes for a URL, is not one, and would take the paragraph down with it.
// The same flattening would also hand the element a URL it does not have and
// let it outrank the frame, which is where the address is actually kept.
check(
	'dom: a fabricated URL does not outrank the frame',
	'<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/v/1<p><a href="https://player.example.com/v/1">https://player.example.com/v/1</a></p></div><p>Note</p></figure>',
	$sysmda_dom( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/v/1<iframe src="https://player.example.com/v/1"></iframe></div><p>Note</p></figure>' )
);
check(
	'dom: text glued across elements is not read as a URL',
	'<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/v/1</div><p>Note</p></figure>',
	$sysmda_dom( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/v/1</div><p>Note</p></figure>' )
);
// Only the embed construct is claimed: a bare frame elsewhere in the content is
// not an embed block, and the converter still removes it.
check(
	'dom: bare iframe outside an embed block untouched',
	'<p>a</p><iframe src="https://example.com/x"></iframe><p>b</p>',
	$sysmda_dom( '<p>a</p><iframe src="https://example.com/x"></iframe><p>b</p>' )
);
check(
	'dom: embed naming no URL at all is left alone',
	'<figure class="wp-block-embed"><div class="wp-block-embed__wrapper"></div></figure>',
	$sysmda_dom( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper"></div></figure>' )
);
// The class is matched as a whole token: the provider suffix classes core adds
// alongside it must not be mistaken for it.
check(
	'dom: provider suffix class alone is not an embed',
	'<figure class="wp-block-embed-youtube"><div>https://example.com/v/2</div></figure>',
	$sysmda_dom( '<figure class="wp-block-embed-youtube"><div>https://example.com/v/2</div></figure>' )
);

// Named links (0.44.0): a card whose whole surface is clickable is built as an
// empty overlay anchor with the text in sibling elements — the "stretched link"
// idiom, and a common one. The converter emitted `[](url "Name")`: a link with
// no text at all, while the name the markup does carry sat in a paragraph of
// its own further down, so nothing tied the name to the address. An anchor that
// renders nothing still has to declare an accessible name, and HTML has exactly
// two places for it, so that name becomes the link text.
check(
	'dom: empty anchor takes its title as link text',
	'<a href="https://example.com/x">The Name</a>',
	$sysmda_dom( '<a href="https://example.com/x" title="The Name"></a>' )
);
// The consumed attribute goes: the library emits `title` as a Markdown link
// title, so leaving it would produce `[The Name](url "The Name")`.
check(
	'dom: aria-label outranks title, which is left to the library',
	'<a href="https://example.com/x" aria-label="Accessible name" title="Tooltip">Accessible name</a>',
	$sysmda_dom( '<a href="https://example.com/x" aria-label="Accessible name" title="Tooltip"></a>' )
);
check(
	'dom: whitespace-only anchor counts as empty',
	'<a href="https://example.com/x">The Name</a>',
	$sysmda_dom( '<a href="https://example.com/x" title="The Name">   </a>' )
);
// Emptiness is about what the anchor renders, not about text: an image names
// the link through its own alt, and that shape already converts correctly.
check(
	'dom: anchor wrapping an image is not empty',
	'<a href="https://example.com/x" title="Tip"><img src="https://example.com/a.png" alt="Alt"></a>',
	$sysmda_dom( '<a href="https://example.com/x" title="Tip"><img src="/a.png" alt="Alt"/></a>' )
);
check(
	'dom: anchor carrying real text is left alone',
	'<a href="https://example.com/x" title="Tip">Real text</a>',
	$sysmda_dom( '<a href="https://example.com/x" title="Tip">Real text</a>' )
);
// No declared name means the markup says nothing about the link, and inventing
// one from the href would turn decorative anchors — "#top", JS hooks, skip
// links — into visible URLs in documents that read cleanly today.
check(
	'dom: nameless empty anchor is left exactly as it was',
	'<a href="https://example.com/x"></a>',
	$sysmda_dom( '<a href="https://example.com/x"></a>' )
);
// Code is quoted, never rewritten — the same rule the exclusion passes follow.
// A <pre> is already reduced to its own text by normalize_code_blocks, so the
// empty anchor leaves nothing behind either way; what this pins is that the
// name is not injected first, which would publish "The Name" into the sample.
check(
	'dom: empty anchor inside <pre> contributes no text',
	'<pre><code></code></pre>',
	$sysmda_dom( '<pre><code><a href="https://example.com/x" title="The Name"></a></code></pre>' )
);
check(
	'dom: empty anchor inside an inline code span untouched',
	'<p><code><a href="https://example.com/x" title="The Name"></a></code></p>',
	$sysmda_dom( '<p><code><a href="https://example.com/x" title="The Name"></a></code></p>' )
);
// The shape this pass was written for, as a link-preview plugin emits it: the
// anchor is an overlay covering the card, and every visible part is a sibling.
check(
	'dom: stretched-link card keeps name and address together',
	'<div class="card"><a href="https://example.com/post/">Post title</a><div class="card-title">Post title</div><div class="card-summary">A summary.</div></div>',
	$sysmda_dom( '<div class="card"><a href="https://example.com/post/" title="Post title"></a><div class="card-title">Post title</div><div class="card-summary">A summary.</div></div>' )
);

// An anchor filled with an invisible character renders nothing, so it is the
// same defect wearing a disguise (0.46.1). XPath 1.0's normalize-space() knows
// only XML whitespace, so `&nbsp;` — what a card generator reaches for when a
// link needs a body it does not have — was never selected, and the converter
// trimmed it back to the unnamed link this pass exists to prevent.
check(
	'dom: nbsp-only anchor counts as empty',
	'<a href="https://example.com/x">The Name</a>',
	$sysmda_dom( '<a href="https://example.com/x" title="The Name">&nbsp;</a>' )
);
check(
	'dom: literal U+00A0 anchor counts as empty',
	'<a href="https://example.com/x">The Name</a>',
	$sysmda_dom( "<a href=\"https://example.com/x\" title=\"The Name\">\xc2\xa0</a>" )
);
check(
	'dom: zero-width space anchor counts as empty',
	'<a href="https://example.com/x" aria-label="Accessible name">Accessible name</a>',
	$sysmda_dom( '<a href="https://example.com/x" aria-label="Accessible name">&#8203;</a>' )
);
check(
	'dom: nbsp mixed with spaces still counts as empty',
	'<a href="https://example.com/x">The Name</a>',
	$sysmda_dom( '<a href="https://example.com/x" title="The Name"> &nbsp; </a>' )
);
// The widened test claims no anchor that renders something: a nbsp *between*
// two words is a rendered space, not an empty link.
check(
	'dom: nbsp between words is not an empty anchor',
	"<a href=\"https://example.com/x\" title=\"Tip\">Real\xc2\xa0text</a>",
	$sysmda_dom( '<a href="https://example.com/x" title="Tip">Real&nbsp;text</a>' )
);
// An icon font draws its glyph from a private-use code point, which is
// invisible to a whitespace test but not to a reader — which is why the
// zero-width characters are listed rather than swept up as \p{C}.
check(
	'dom: private-use glyph is rendered content',
	"<a href=\"https://example.com/x\" title=\"Menu\">\xef\x83\x89</a>",
	$sysmda_dom( "<a href=\"https://example.com/x\" title=\"Menu\">\xef\x83\x89</a>" )
);
// And an invisible-only anchor with no declared name stays exactly as it was:
// widening what counts as empty must not widen what gets a name invented.
check(
	'dom: nameless nbsp anchor is left alone',
	"<a href=\"https://example.com/x\">\xc2\xa0</a>",
	$sysmda_dom( '<a href="https://example.com/x">&nbsp;</a>' )
);

// Disclosures (0.38.0): core/details came out as "MoreHidden body" — summary
// and body concatenated with nothing between them.
check(
	'dom: details flattened to bold summary + body',
	'<p><strong>More</strong></p><p>Hidden body</p>',
	$sysmda_dom( '<details class="wp-block-details"><summary>More</summary><p>Hidden body</p></details>' )
);
check(
	'dom: details without a summary keeps its body',
	'<p>Body only</p>',
	$sysmda_dom( '<details><p>Body only</p></details>' )
);

// Definition lists: the converter has no dl support and strip_tags is on, so an
// untouched <dl> came out as "TermDefinition".
check(
	'dom: dl flattened to bold term + paragraphs',
	'<p><strong>Term</strong></p><p>Def</p>',
	$sysmda_dom( '<dl><dt>Term</dt><dd>Def</dd></dl>' )
);

// The standard also allows each pair to be wrapped in a `div` child of the list,
// which is what hand-written HTML and theme markup produce. Recognizing only
// direct dt/dd children left the fragment empty, and the empty branch REMOVED
// the list: term and definition both disappeared from the document.
//
// The surrounding prose is load-bearing in this fixture. Without it the whole
// document comes back empty and process_dom()'s fallback republishes the raw
// text ("TermDefinition"), so a list-only test passes while the defect is
// intact — which is exactly how it survived.
check(
	'dom: div-grouped dl flattened, with prose around it',
	'<p>Before</p><p><strong>Term</strong></p><p>Definition</p><p>After</p>',
	$sysmda_dom( '<p>Before</p><dl><div><dt>Term</dt><dd>Definition</dd></div></dl><p>After</p>' )
);
check(
	'dom: several div-grouped entries keep their order',
	'<p><strong>A</strong></p><p>1</p><p><strong>B</strong></p><p>2</p>',
	$sysmda_dom( '<dl><div><dt>A</dt><dd>1</dd></div><div><dt>B</dt><dd>2</dd></div></dl>' )
);
check(
	'dom: grouped and direct entries in one list',
	'<p><strong>A</strong></p><p>1</p><p><strong>B</strong></p><p>2</p>',
	$sysmda_dom( '<dl><dt>A</dt><dd>1</dd><div><dt>B</dt><dd>2</dd></div></dl>' )
);
check(
	'dom: one term with several definitions',
	'<p><strong>Term</strong></p><p>1</p><p>2</p>',
	$sysmda_dom( '<dl><div><dt>Term</dt><dd>1</dd><dd>2</dd></div></dl>' )
);

// A shape this pass does not recognize is left to the converter, never deleted:
// an imperfect conversion beats losing the text.
check(
	'dom: unrecognized dl content is kept',
	'<p>Before</p><dl><p>Loose text</p></dl><p>After</p>',
	$sysmda_dom( '<p>Before</p><dl><p>Loose text</p></dl><p>After</p>' )
);
check(
	'dom: a genuinely empty dl is still removed',
	'<p>Before</p><p>After</p>',
	$sysmda_dom( '<p>Before</p><dl></dl><p>After</p>' )
);

// Code blocks: a highlighter that wraps each line in its own element and relies
// on CSS for the breaks has no newline in its text at all.
check(
	'dom: per-line spans regain their newlines',
	"<pre class=\"shiki\"><code>echo 1;\necho 2;</code></pre>",
	$sysmda_dom( '<pre class="shiki"><code><span class="line">echo 1;</span><span class="line">echo 2;</span></code></pre>' )
);
check(
	'dom: markup with real newlines untouched',
	"<pre><code class=\"language-php\">echo 1;\necho 2;</code></pre>",
	$sysmda_dom( "<pre><code class=\"language-php\">echo 1;\necho 2;</code></pre>" )
);
// Not a clean line-per-element structure: keep the flat text rather than guess.
check(
	'dom: mixed inline spans stay on one line',
	'<pre><code class="language-js">let a = 1;</code></pre>',
	$sysmda_dom( '<pre><code class="language-js">let <span>a</span> = 1;</code></pre>' )
);
// A class merely CONTAINING "line" is not a line wrapper. The substring test
// this replaced accepted `inline-token`, `underline`, `baseline` and `outline`,
// so adjacent token spans — which have no text node between them to bail out on
// — were each treated as a rendered line and one source line was silently split
// into several.
foreach ( array( 'inline-token', 'underline', 'baseline', 'outline' ) as $sysmda_not_line ) {
	check(
		"dom: class \"{$sysmda_not_line}\" is not a code line",
		'<pre><code class="language-js">let a = 1;</code></pre>',
		$sysmda_dom(
			'<pre><code class="language-js"><span class="' . $sysmda_not_line . '">let </span>'
			. '<span class="' . $sysmda_not_line . '">a = 1;</span></code></pre>'
		)
	);
}
// …while the shapes highlighters actually use still are, whatever they prefix.
foreach ( array( 'line', 'code-line', 'token-line', 'line-number highlighted' ) as $sysmda_is_line ) {
	check(
		"dom: class \"{$sysmda_is_line}\" is a code line",
		"<pre><code class=\"language-js\">echo 1;\necho 2;</code></pre>",
		$sysmda_dom(
			'<pre><code class="language-js"><span class="' . $sysmda_is_line . '">echo 1;</span>'
			. '<span class="' . $sysmda_is_line . '">echo 2;</span></code></pre>'
		)
	);
}
unset( $sysmda_not_line, $sysmda_is_line );

// ─── ContentRenderer::absolutize (schemes and query-only references) ─────────

// Any scheme, not just http(s), is an absolute reference: resolving one as a
// path produced URLs like "https://example.com/blog/my-post/ftp://host/file".
check( 'absolutize: ftp scheme preserved', 'ftp://host/file', $sysmda_abs( 'ftp://host/file' ) );
check( 'absolutize: sms scheme preserved', 'sms:+390212345', $sysmda_abs( 'sms:+390212345' ) );
check( 'absolutize: whatsapp scheme preserved', 'whatsapp://send?text=x', $sysmda_abs( 'whatsapp://send?text=x' ) );
check( 'absolutize: callto scheme preserved', 'callto:123', $sysmda_abs( 'callto:123' ) );
check( 'absolutize: webcal scheme preserved', 'webcal://example.com/c.ics', $sysmda_abs( 'webcal://example.com/c.ics' ) );

// A query-only reference keeps the base path (RFC 3986 §5.3) instead of being
// resolved against the base *directory*.
check( 'absolutize: query-only, trailing-slash base', 'https://example.com/blog/my-post/?page=2', $sysmda_abs( '?page=2' ) );
$sysmda_abs_flat = static function ( $url ) use ( $sysmda_renderer, $sysmda_abs_method ) {
	return $sysmda_abs_method->invoke( $sysmda_renderer, $url, 'https://example.com/blog/my-post' );
};
check( 'absolutize: query-only, no trailing slash', 'https://example.com/blog/my-post?page=2', $sysmda_abs_flat( '?page=2' ) );
check( 'absolutize: document-relative, no trailing slash', 'https://example.com/blog/other', $sysmda_abs_flat( 'other' ) );

// ─── PostSupport::is_servable (post formats) ──────────────────────────────────

$GLOBALS['sysmda_test_options']['sysmda_supported_post_types'] = array( 'post', 'page' );
$GLOBALS['sysmda_test_filters']['sysmda_markdown_supported_post_types'] = array( 'post', 'page' );

$sysmda_mk_post = static function ( $overrides = array() ) {
	$post = new WP_Post(
		array_merge(
			array(
				'ID'          => 900,
				'post_type'   => 'post',
				'post_status' => 'publish',
			),
			$overrides
		)
	);
	return $post;
};

check( 'servable: standard format post', true, PostSupport::is_servable( $sysmda_mk_post() ) );
check( 'servable: unsupported type', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_type' => 'product' ) ) ) );
check( 'servable: draft', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_status' => 'draft' ) ) ) );
check( 'servable: password protected', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_password' => 'x' ) ) ) );

// The whole point of reading post_password directly: a reader who has already
// entered the password holds a valid wp-postpass_* cookie, which makes
// post_password_required() return false. Protected content still has no
// Markdown representation — not through .md, not through the alternate link,
// the shortcode or the dynamic tag. Fails against 0.26.3.
$GLOBALS['sysmda_test_password_cookie'] = true;
check(
	'servable: password protected, cookie supplied',
	false,
	PostSupport::is_servable( $sysmda_mk_post( array( 'post_password' => 'x' ) ) )
);
check(
	'servable: unprotected post unaffected by the cookie',
	true,
	PostSupport::is_servable( $sysmda_mk_post() )
);
$GLOBALS['sysmda_test_password_cookie'] = false;

// Non-standard post formats are snippets, not documents: excluded everywhere
// is_servable() is consulted (.md, alternate link, shortcode, dynamic tag).
foreach ( array( 'aside', 'status', 'quote', 'link', 'gallery', 'image', 'video', 'audio', 'chat' ) as $sysmda_format ) {
	check( "servable: {$sysmda_format} format excluded", false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_format' => $sysmda_format ) ) ) );
}
// The standard format is the ABSENCE of a format, so it must never be excluded.
check( 'servable: standard format not excluded', false, PostSupport::has_excluded_post_format( $sysmda_mk_post() ) );
check( 'servable: unknown format value ignored', true, PostSupport::is_servable( $sysmda_mk_post( array( 'post_format' => 'something-else' ) ) ) );

// The exclusion list is filterable: an empty list serves every format again.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_post_formats'] = array();
check( 'servable: filter can opt formats back in', true, PostSupport::is_servable( $sysmda_mk_post( array( 'post_format' => 'aside' ) ) ) );
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_post_formats'] = array( 'status' );
check( 'servable: filter can shorten the list (aside)', true, PostSupport::is_servable( $sysmda_mk_post( array( 'post_format' => 'aside' ) ) ) );
check( 'servable: filter can shorten the list (status)', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_format' => 'status' ) ) ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_post_formats'] );

// The public policy applies to the SAVED SELECTION, which AdminSettings filters
// through here before feeding it to sysmda_markdown_supported_post_types.
// sanitize_post_types() keeps a slug whose provider is temporarily inactive, so
// an afternoon of deactivation does not turn the endpoint off — but a type
// re-registered as public => false, or replaced by an internal one of the same
// name, must not stay servable on the strength of a stale option.
$GLOBALS['sysmda_test_post_types']['secret_records'] = (object) array(
	'name'               => 'secret_records',
	'public'             => false,
	'publicly_queryable' => false,
);
check( 'public policy: a non-public type is rejected', false, PostSupport::type_is_public( 'secret_records' ) );

$GLOBALS['sysmda_test_post_types']['gone'] = null;
check( 'public policy: an unregistered type is rejected', false, PostSupport::type_is_public( 'gone' ) );
check( 'public policy: a public type passes', true, PostSupport::type_is_public( 'post' ) );

// …and it is NOT applied to the filter's result. Site code adding a non-public
// CPT through sysmda_markdown_supported_post_types is making an explicit
// request, and widening what is served is that filter's documented job;
// enforcing the policy afterwards would silently overrule it. A stale saved
// slug is not a request — that is the whole distinction.
// Whatever reached supported_post_types() got there either from the saved
// option — already filtered by the callback above — or from an explicit
// site-code opt-in through the filter, and both have been decided by then.
// Re-applying the policy here would silently overrule the second one, so a type
// that is in the list is servable even when it is not public.
$GLOBALS['sysmda_test_post_types']['post'] = (object) array(
	'name'   => 'post',
	'public' => false,
);
check(
	'servable: the emission path does not re-apply the public policy',
	true,
	PostSupport::is_servable( $sysmda_mk_post() )
);
unset(
	$GLOBALS['sysmda_test_post_types']['post'],
	$GLOBALS['sysmda_test_post_types']['secret_records'],
	$GLOBALS['sysmda_test_post_types']['gone']
);

// A membership or paywall plugin protects a PUBLISHED post from a later
// template_redirect callback or a the_content filter, and neither reaches this
// endpoint: it runs at template_redirect priority 0 and exits, and it renders
// cleaned blocks instead of the_content by design. sysmda_post_is_servable is
// how such a plugin denies one post, everywhere at once.
$GLOBALS['sysmda_test_filters']['sysmda_post_is_servable'] = false;
check( 'servable: a site filter can veto a single post', false, PostSupport::is_servable( $sysmda_mk_post() ) );

// Veto ONLY. It is consulted just when the built-in rules already said yes, so
// returning true can never publish a draft, protected content, or a type the
// site has not enabled.
$GLOBALS['sysmda_test_filters']['sysmda_post_is_servable'] = true;
check( 'servable: the veto filter cannot publish a draft', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_status' => 'draft' ) ) ) );
check( 'servable: the veto filter cannot publish protected content', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_password' => 'x' ) ) ) );
check( 'servable: the veto filter cannot publish an unsupported type', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_type' => 'product' ) ) ) );
check( 'servable: the veto filter cannot publish an excluded format', false, PostSupport::is_servable( $sysmda_mk_post( array( 'post_format' => 'aside' ) ) ) );
check( 'servable: an allowed post is unaffected', true, PostSupport::is_servable( $sysmda_mk_post() ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_post_is_servable'] );

// ─── PostSupport::is_servable (WooCommerce utility pages) ─────────────────────

/*
 * WooCommerce is not installed in this harness, so wc_get_page_id() does not
 * exist yet: WooCommerceCompat falls back to reading the "woocommerce_*_page_id"
 * options directly. That is also the path that matters most in practice —
 * deactivating WooCommerce leaves those options, and the pages they point to,
 * exactly as they were.
 */
check( 'servable: unaffected with no WooCommerce options set', true, PostSupport::is_servable( $sysmda_mk_post( array() ) ) );

$GLOBALS['sysmda_test_options']['woocommerce_cart_page_id']      = 950;
$GLOBALS['sysmda_test_options']['woocommerce_checkout_page_id']  = 951;
$GLOBALS['sysmda_test_options']['woocommerce_myaccount_page_id'] = 952;

check( 'servable: WooCommerce cart page excluded', false, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 950 ) ) ) );
check( 'servable: WooCommerce checkout page excluded', false, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 951 ) ) ) );
check( 'servable: WooCommerce my-account page excluded', false, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 952 ) ) ) );

// The shop page is deliberately NOT in the default list: it is real content,
// not infrastructure, so a post with a different ID is unaffected.
check( 'servable: a post with a different ID is unaffected', true, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 953 ) ) ) );

// The exclusion list is filterable: an empty list serves every WooCommerce
// page again, same shape as sysmda_markdown_excluded_post_formats.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_woocommerce_pages'] = array();
check( 'servable: filter can opt WooCommerce pages back in', true, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 950 ) ) ) );

// …and can narrow which keys are excluded.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_woocommerce_pages'] = array( 'cart' );
check( 'servable: filter can shorten the list (cart still excluded)', false, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 950 ) ) ) );
check( 'servable: filter can shorten the list (checkout served again)', true, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 951 ) ) ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_woocommerce_pages'] );

// Veto only, same as every other built-in rule: the general per-post filter
// cannot publish what WooCommerceCompat has already denied.
$GLOBALS['sysmda_test_filters']['sysmda_post_is_servable'] = true;
check( 'servable: the veto filter cannot publish a WooCommerce utility page', false, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 950 ) ) ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_post_is_servable'] );

unset(
	$GLOBALS['sysmda_test_options']['woocommerce_cart_page_id'],
	$GLOBALS['sysmda_test_options']['woocommerce_checkout_page_id'],
	$GLOBALS['sysmda_test_options']['woocommerce_myaccount_page_id']
);

/*
 * When WooCommerce IS active, wc_get_page_id() is consulted instead of the
 * raw options — and its own filtering is respected, not bypassed. Declared
 * here, guarded, rather than earlier: PHP hoists an unconditional top-level
 * function declaration to compile time, which would have made it exist for
 * every test above and defeated the whole point of testing the fallback
 * against a site that genuinely has no WooCommerce installed.
 */
if ( ! function_exists( 'wc_get_page_id' ) ) {
	function wc_get_page_id( $page ) {
		return isset( $GLOBALS['sysmda_test_wc_pages'][ $page ] ) ? $GLOBALS['sysmda_test_wc_pages'][ $page ] : -1;
	}
}
$GLOBALS['sysmda_test_wc_pages'] = array( 'cart' => 960 );
check( 'servable: wc_get_page_id() is consulted when WooCommerce is active', false, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 960 ) ) ) );

// A stale option is ignored once wc_get_page_id() answers: WooCommerce itself
// is the source of truth while it is active, options fallback or not.
$GLOBALS['sysmda_test_options']['woocommerce_cart_page_id'] = 961;
check( 'servable: a stale option is ignored once wc_get_page_id() exists', true, PostSupport::is_servable( $sysmda_mk_post( array( 'ID' => 961 ) ) ) );
unset( $GLOBALS['sysmda_test_options']['woocommerce_cart_page_id'], $GLOBALS['sysmda_test_wc_pages'] );

// ─── BuilderDetector: the page-builder veto ───────────────────────────────────

/*
 * A post rendered by a builder with no adapter has no Markdown representation,
 * so it is denied in is_servable() and disappears from every consumer at once.
 * Three properties carry the whole design, and each is asserted here against
 * the input that would break it:
 *
 *   - detection is PER POST (nothing here is keyed on the post type);
 *   - it reads the RENDER MODE, not the presence of builder data;
 *   - it reads META, never post_content.
 */

$sysmda_builder_post = static function ( $meta = array(), $content = '' ) use ( $sysmda_mk_post ) {
	$GLOBALS['sysmda_test_meta'][ 901 ] = $meta;

	return $sysmda_mk_post(
		array(
			'ID'           => 901,
			'post_content' => $content,
		)
	);
};

check( 'builder: an ordinary post is claimed by nobody', '', BuilderDetector::detect( $sysmda_builder_post() ) );
check( 'builder: an ordinary post stays servable', true, PostSupport::is_servable( $sysmda_builder_post() ) );

// Every builder, through the meta that declares it renders the front end.
// Detection itself does not care whether an adapter exists — that is a
// question for the veto list, checked separately below.
$sysmda_builder_modes = array(
	'bricks'         => array( '_bricks_editor_mode' => 'bricks' ),
	'elementor'      => array( '_elementor_edit_mode' => 'builder' ),
	'divi'           => array( '_et_pb_use_builder' => 'on' ),
	'wpbakery'       => array( '_wpb_vc_js_status' => 'true' ),
	'beaver-builder' => array( '_fl_builder_enabled' => '1' ),
	'oxygen'         => array( 'ct_builder_shortcodes' => '[ct_section][/ct_section]' ),
	'breakdance'     => array( '_breakdance_data' => '{"root":{}}' ),
);

foreach ( $sysmda_builder_modes as $sysmda_builder => $sysmda_meta ) {
	check( "builder: {$sysmda_builder} detected", $sysmda_builder, BuilderDetector::detect( $sysmda_builder_post( $sysmda_meta ) ) );

	// Bricks shipped an adapter (Phase 2) and is in neither veto list: a
	// bricks-mode post is no longer vetoed by is_servable() on its own —
	// PostSupport has no notion of "adapter active", only ContentRenderer's
	// matching_builder_adapter() does (is_active() && handles()), which is
	// exactly the asymmetry docs/page-builders-plan.md §3.2 describes. Every
	// other detectable builder stays vetoed.
	$sysmda_builder_expected_servable = ( 'bricks' === $sysmda_builder );

	check(
		"builder: {$sysmda_builder} is " . ( $sysmda_builder_expected_servable ? 'servable' : 'not servable' ),
		$sysmda_builder_expected_servable,
		PostSupport::is_servable( $sysmda_builder_post( $sysmda_meta ) )
	);
}

// Rule 2, the one that would silently deny ordinary posts if it were wrong:
// data present + mode switched back to WordPress = the visitor sees
// post_content, so the ordinary pipeline is the CORRECT answer. Bricks and
// Elementor both document that switch, and both leave the tree stored.
check(
	'builder: Bricks data with the mode set back to WordPress is not claimed',
	'',
	BuilderDetector::detect(
		$sysmda_builder_post(
			array(
				'_bricks_editor_mode'     => 'wordpress',
				'_bricks_template_type'   => 'content',
				'_bricks_page_content_2'  => 'a:1:{i:0;a:2:{s:2:"id";s:6:"abc123";s:4:"name";s:4:"text";}}',
			)
		)
	)
);
check(
	'builder: Elementor data with no edit mode is not claimed',
	'',
	BuilderDetector::detect( $sysmda_builder_post( array( '_elementor_data' => '[{"elType":"section"}]' ) ) )
);
check(
	'builder: a post that kept its Bricks data still serves Markdown',
	true,
	PostSupport::is_servable(
		$sysmda_builder_post(
			array(
				'_bricks_editor_mode'    => 'wordpress',
				'_bricks_page_content_2' => 'a:1:{i:0;a:0:{}}',
			)
		)
	)
);

// The exact-match traps. `_wpb_vc_js_status` stores the STRING "false", which
// is perfectly truthy; `_et_pb_use_builder` stores "off"; Beaver Builder stores
// an empty value when the builder is disabled for the post. A presence test, or
// a loose truthiness test, claims all three and 404s a normal page.
check( 'builder: WPBakery "false" is not a claim', '', BuilderDetector::detect( $sysmda_builder_post( array( '_wpb_vc_js_status' => 'false' ) ) ) );
check( 'builder: Divi "off" is not a claim', '', BuilderDetector::detect( $sysmda_builder_post( array( '_et_pb_use_builder' => 'off' ) ) ) );
check( 'builder: Beaver Builder disabled is not a claim', '', BuilderDetector::detect( $sysmda_builder_post( array( '_fl_builder_enabled' => '' ) ) ) );
check( 'builder: Beaver Builder "0" is not a claim', '', BuilderDetector::detect( $sysmda_builder_post( array( '_fl_builder_enabled' => '0' ) ) ) );
check( 'builder: an empty Oxygen payload is not a claim', '', BuilderDetector::detect( $sysmda_builder_post( array( 'ct_builder_shortcodes' => '' ) ) ) );

// Rule 3: detection reads meta, never post_content. An article documenting Divi
// or WPBakery quotes their shortcodes in a code sample; sniffing the content
// would make that article unservable through its own example — the same defect
// CodeRegions exists to prevent, one level up.
check(
	'builder: an article quoting builder shortcodes is not claimed',
	'',
	BuilderDetector::detect(
		$sysmda_builder_post(
			array(),
			'<pre><code>[et_pb_section][et_pb_row][/et_pb_row][/et_pb_section]' . "\n" . '[vc_row][vc_column][/vc_column][/vc_row]</code></pre>'
		)
	)
);
check(
	'builder: that article is still servable',
	true,
	PostSupport::is_servable( $sysmda_builder_post( array(), '<p>Divi uses [et_pb_section] wrappers.</p>' ) )
);

// A post migrated between builders can hold two payloads. Which one is reported
// must not depend on how PHP happens to walk an array: the constant's order is
// the tested order.
check(
	'builder: two payloads resolve in the declared order',
	'bricks',
	BuilderDetector::detect(
		$sysmda_builder_post(
			array(
				'_et_pb_use_builder'  => 'on',
				'_bricks_editor_mode' => 'bricks',
			)
		)
	)
);

// The escape hatch. Dropping a key serves that builder's posts again (with
// whatever the ordinary pipeline makes of them, which is the caller's choice);
// an empty list switches the veto off entirely. Elementor is the fixture here
// (not Bricks, which is unconditionally servable since Phase 2 and would
// prove nothing about the filter).
$GLOBALS['sysmda_test_filters']['sysmda_markdown_unsupported_builders'] = array( 'divi', 'wpbakery', 'oxygen', 'beaver-builder', 'breakdance' );
check(
	'builder: the filter can opt one builder back in',
	true,
	PostSupport::is_servable( $sysmda_builder_post( array( '_elementor_edit_mode' => 'builder' ) ) )
);
check(
	'builder: the others stay vetoed',
	false,
	PostSupport::is_servable( $sysmda_builder_post( array( '_et_pb_use_builder' => 'on' ) ) )
);

$GLOBALS['sysmda_test_filters']['sysmda_markdown_unsupported_builders'] = array();
check(
	'builder: an empty list switches the veto off',
	true,
	PostSupport::is_servable( $sysmda_builder_post( array( '_et_pb_use_builder' => 'on' ) ) )
);

// Naming a builder the plugin cannot detect changes nothing — detect() only
// ever returns a key it knows. sysmda_post_is_servable is the general veto.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_unsupported_builders'] = array( 'some-other-builder' );
check(
	'builder: an unknown key has no effect',
	true,
	PostSupport::is_servable( $sysmda_builder_post( array( '_et_pb_use_builder' => 'on' ) ) )
);
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_unsupported_builders'] );

// The veto list must cover every builder the detector can name, except the
// ones that shipped an adapter (currently only Bricks) — or an UNSHIPPED
// builder would be detected and then served anyway, the silent half-failure
// this invariant exists to catch. Naming the exception here rather than
// widening it to "any builder not in the list" keeps the guard live: it still
// fails the moment some OTHER builder falls through.
check(
	'builder: every detectable builder without a shipped adapter is vetoed by default',
	array(),
	array_diff(
		array_keys( BuilderDetector::RENDER_MODE_META ),
		array_merge( BuilderDetector::NEVER_SUPPORTED, array( 'bricks' ) )
	)
);
check(
	'builder: every detectable builder has a label',
	array(),
	array_diff( array_keys( BuilderDetector::RENDER_MODE_META ), array_keys( BuilderDetector::LABELS ) )
);
// Elementor is vetoed permanently, not pending (decided September 2026). The
// assertion is on NEVER_SUPPORTED specifically, not on the veto's outcome:
// a post is vetoed either way, so only the list it sits in records that no
// adapter is coming.
check( 'builder: elementor is vetoed permanently', true, in_array( 'elementor', BuilderDetector::NEVER_SUPPORTED, true ) );
check( 'builder: label lookup', 'WPBakery Page Builder', BuilderDetector::label( 'wpbakery' ) );
check( 'builder: unknown label falls back to the key', 'mystery', BuilderDetector::label( 'mystery' ) );

unset( $GLOBALS['sysmda_test_meta'][901] );

// ─── BuilderCensus: the panel breakdown ───────────────────────────────────────

/*
 * Advisory only: it never filters, enables or disables anything. tally() is the
 * half that can be tested without a database — the SQL that feeds it classifies
 * each published post with a CASE chain built from RENDER_MODE_META, in the same
 * order the detector tests it, so the census and the veto cannot disagree.
 */

$sysmda_census_rows = array(
	array(
		'post_type' => 'page',
		'kind'      => 'gutenberg',
		'n'         => '3',
	),
	array(
		'post_type' => 'page',
		'kind'      => 'bricks',
		'n'         => '12',
	),
	array(
		'post_type' => 'post',
		'kind'      => 'classic',
		'n'         => '2',
	),
	array(
		'post_type' => 'post',
		'kind'      => 'gutenberg',
		'n'         => '148',
	),
);

$sysmda_census = BuilderCensus::tally( $sysmda_census_rows, array( 'post', 'page', 'case_study' ) );

// Builder counts come first, so the part carrying a warning is the part the eye
// reaches first — and the order is the detector's, not the query's.
check(
	'census: builders are listed before ordinary content',
	array( 'bricks' => 12, 'gutenberg' => 3 ),
	$sysmda_census['page']
);
check(
	'census: an all-Gutenberg type reports no builder',
	array( 'gutenberg' => 148, 'classic' => 2 ),
	$sysmda_census['post']
);

// A type with no published post keeps an empty entry, so the panel says nothing
// beside it rather than implying the census failed.
check( 'census: a type with no posts is present and empty', array(), $sysmda_census['case_study'] );

// Rows for a type nobody asked about are dropped rather than added to the map:
// the caller decides which types it is describing.
check(
	'census: an unrequested type is ignored',
	array( 'post' => array() ),
	BuilderCensus::tally(
		array(
			array(
				'post_type' => 'product',
				'kind'      => 'divi',
				'n'         => '4',
			),
		),
		array( 'post' )
	)
);

// Counts arrive from the database as strings, and a malformed or empty row must
// not create a phantom kind.
check(
	'census: counts are integers and empty rows are skipped',
	array( 'post' => array( 'divi' => 4 ) ),
	BuilderCensus::tally(
		array(
			array(
				'post_type' => 'post',
				'kind'      => 'divi',
				'n'         => '4',
			),
			array(
				'post_type' => 'post',
				'kind'      => '',
				'n'         => '9',
			),
			array( 'post_type' => 'post' ),
			array(),
		),
		array( 'post' )
	)
);

// ─── Phase 2: the Bricks adapter ───────────────────────────────────────────

check( 'builder: bricks is not vetoed', false, in_array( 'bricks', BuilderDetector::NEVER_SUPPORTED, true ) );

/*
 * BricksAdapter's pure logic: everything that does not need \Bricks\Frontend
 * or \Bricks\Database, neither of which exists in this harness. render() and
 * the the_content-suppression mechanics are validated on staging instead
 * (docs/staging-acceptance.md) — including the lazy-load guard itself, which
 * needs a real WordPress attachment to reproduce at all (a raw external URL
 * never enters Bricks' own wp_get_attachment_image_attributes hook, so it
 * never exercises the bug; that gap is exactly why this was verified live
 * rather than assumed from the reconnaissance notes).
 */

$sysmda_bricks = new BricksAdapter();

check( 'bricks adapter: inactive in a harness with no Bricks classes', false, $sysmda_bricks->is_active() );
check( 'bricks adapter: default excluded-element selectors', BricksAdapter::DEFAULT_EXCLUDED_ELEMENTS, $sysmda_bricks->element_selectors() );

$sysmda_bricks_post = static function ( $tree, $mode = 'bricks', $id = 950 ) {
	$GLOBALS['sysmda_test_meta'][ $id ] = array(
		'_bricks_editor_mode'    => $mode,
		'_bricks_page_content_2' => $tree,
	);

	return new WP_Post(
		array(
			'ID'           => $id,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			// Deliberately stale: a real Bricks post's post_content is either
			// empty or leftover prose from before it was rebuilt. The
			// description-fallback test below asserts this is never read.
			'post_content' => 'STALE PROSE FROM BEFORE THE REBUILD',
		)
	);
};

$sysmda_bricks_tree = array(
	array(
		'id'       => 'h1',
		'name'     => 'heading',
		'settings' => array( 'text' => 'A heading' ),
	),
	array(
		'id'       => 'ex1',
		'name'     => 'text-basic',
		'settings' => array(
			'text'        => 'Hidden text',
			'_cssClasses' => 'md-exclude',
		),
	),
	// No 'text' setting: contributes nothing to source_text(), same as a real
	// form element (its fields carry no simple text leaf).
	array(
		'id'       => 'form1',
		'name'     => 'form',
		'settings' => array(),
	),
);

$sysmda_bricks_page = $sysmda_bricks_post( $sysmda_bricks_tree );

check( 'bricks adapter: handles a post in bricks render mode', true, $sysmda_bricks->handles( $sysmda_bricks_page ) );

// Rule 2 (BuilderDetector): a post switched back to "Render with WordPress"
// keeps its tree but must not be claimed.
$sysmda_wp_mode_page = $sysmda_bricks_post( $sysmda_bricks_tree, 'wordpress', 951 );
check( 'bricks adapter: does not handle a post switched to Render with WordPress', false, $sysmda_bricks->handles( $sysmda_wp_mode_page ) );

// source_text(): only the claimed text leaves, each wrapped in the same
// brxe-{name} class (plus any custom class) Bricks itself emits, so the
// shared exclusion pass — not a separate one — can reach md-exclude here too.
check(
	'bricks adapter: source_text extracts brxe-classed spans for the leaves that carry text',
	'<span class="brxe-heading">A heading</span> <span class="brxe-text-basic md-exclude">Hidden text</span>',
	$sysmda_bricks->source_text( $sysmda_bricks_page )
);
check( 'bricks adapter: source_text is empty for a post it does not handle', '', $sysmda_bricks->source_text( $sysmda_wp_mode_page ) );

// ─── R2: an exclusion on an ancestor reaches the leaf ────────────────
//
// Bricks stores a FLAT element array with parent/children links, so a container
// marked md-exclude is a separate entry from the text inside it. Wrapping each
// leaf in its own classes alone left the exclusion pass nothing to match on:
// the body correctly dropped the subtree while the front-matter description and
// the front-matter description kept its text. What the body excludes is
// excluded everywhere.
$sysmda_bricks_nested = $sysmda_bricks_post(
	array(
		array(
			'id'       => 'sec',
			'name'     => 'section',
			'parent'   => 0,
			'settings' => array( '_cssClasses' => 'md-exclude' ),
		),
		array(
			'id'       => 'box',
			'name'     => 'container',
			'parent'   => 'sec',
			'settings' => array(),
		),
		// Two levels below the exclusion: the case a parent-only walk misses.
		array(
			'id'       => 'deep',
			'name'     => 'text-basic',
			'parent'   => 'box',
			'settings' => array( 'text' => 'EXCLUDED_GRANDCHILD' ),
		),
		array(
			'id'       => 'ok',
			'name'     => 'text-basic',
			'parent'   => 0,
			'settings' => array( 'text' => 'Public text' ),
		),
	),
	'bricks',
	960
);

$sysmda_nested_markup = $sysmda_bricks->source_text( $sysmda_bricks_nested );
check( 'bricks R2: an excluded ancestor class reaches the leaf span', true, false !== strpos( $sysmda_nested_markup, 'md-exclude' ) );
check( 'bricks R2: the ancestor element class is carried too', true, false !== strpos( $sysmda_nested_markup, 'brxe-section' ) );
check( 'bricks R2: a visible sibling keeps only its own classes', true, false !== strpos( $sysmda_nested_markup, '<span class="brxe-text-basic">Public text</span>' ) );

// The point of carrying the classes at all: the SHARED exclusion pass, not a
// second implementation, must now drop the subtree.
$sysmda_bricks_stripper = new ContentRenderer( new BlockCleaner( new ShortcodeCleaner() ), new ShortcodeCleaner(), array() );
$sysmda_nested_stripped = $sysmda_bricks_stripper->strip_excluded_content( $sysmda_nested_markup );
check( 'bricks R2: the excluded grandchild is stripped from the description source', false, false !== strpos( $sysmda_nested_stripped, 'EXCLUDED_GRANDCHILD' ) );
check( 'bricks R2: the visible sibling survives the strip', true, false !== strpos( $sysmda_nested_stripped, 'Public text' ) );

// Malformed ancestry is stored data, not an invariant. A parent naming an
// element that is not in the tree, and a cycle, must both end the walk rather
// than loop — the leaf simply keeps what could be resolved.
$sysmda_bricks_broken = $sysmda_bricks_post(
	array(
		array(
			'id'       => 'orphan',
			'name'     => 'text-basic',
			'parent'   => 'does-not-exist',
			'settings' => array( 'text' => 'Orphan text' ),
		),
		array(
			'id'       => 'a',
			'name'     => 'container',
			'parent'   => 'b',
			'settings' => array( '_cssClasses' => 'ring-a' ),
		),
		array(
			'id'       => 'b',
			'name'     => 'container',
			'parent'   => 'a',
			'settings' => array( '_cssClasses' => 'ring-b' ),
		),
		array(
			'id'       => 'inring',
			'name'     => 'text-basic',
			'parent'   => 'a',
			'settings' => array( 'text' => 'Text inside the cycle' ),
		),
	),
	'bricks',
	961
);

$sysmda_broken_markup = $sysmda_bricks->source_text( $sysmda_bricks_broken );
check( 'bricks R2: a missing parent does not lose the leaf', true, false !== strpos( $sysmda_broken_markup, 'Orphan text' ) );
check( 'bricks R2: a cyclic ancestry terminates and keeps the leaf', true, false !== strpos( $sysmda_broken_markup, 'Text inside the cycle' ) );
check( 'bricks R2: the cycle contributes each ancestor once', 1, substr_count( $sysmda_broken_markup, 'ring-b' ) );

// fingerprint(): empty when unclaimed (contributes nothing to a post it does
// not render); mode + a blob hash when claimed.
check( 'bricks adapter: fingerprint is empty when not handled', array(), $sysmda_bricks->fingerprint( $sysmda_wp_mode_page ) );

$sysmda_fp1 = $sysmda_bricks->fingerprint( $sysmda_bricks_page );
check( 'bricks adapter: fingerprint carries the render mode', 'bricks', isset( $sysmda_fp1['mode'] ) ? $sysmda_fp1['mode'] : null );
check( 'bricks adapter: fingerprint carries a blob hash', true, isset( $sysmda_fp1['blob'] ) && '' !== $sysmda_fp1['blob'] );
check( 'bricks adapter: fingerprint has no templates key without a template element', false, isset( $sysmda_fp1['templates'] ) );

// Stable for an unchanged tree — a different post ID carrying the identical
// tree and mode must reproduce it exactly, or the validator would drift on
// every request for no reason.
check(
	'bricks adapter: fingerprint is stable for an unchanged tree',
	$sysmda_fp1,
	$sysmda_bricks->fingerprint( $sysmda_bricks_post( $sysmda_bricks_tree, 'bricks', 952 ) )
);

// A tree edit that touches only a setting source_text() never reads must
// still move the blob hash: the rendered output can change from it.
$sysmda_bricks_tree_2                            = $sysmda_bricks_tree;
$sysmda_bricks_tree_2[0]['settings']['text']      = 'A different heading';
$sysmda_fp2                                       = $sysmda_bricks->fingerprint( $sysmda_bricks_post( $sysmda_bricks_tree_2, 'bricks', 953 ) );
check( 'bricks adapter: fingerprint moves when the tree changes', true, $sysmda_fp1['blob'] !== $sysmda_fp2['blob'] );

// Edge case 11: a referenced `template` element's own post is out-of-post
// data (confirmed live: the `template` element's `settings.template` holds
// the referenced post ID), so its modification date has to enter the
// fingerprint the same way a synced pattern's does in MetadataBuilder.
$GLOBALS['sysmda_test_posts'][777] = new WP_Post(
	array(
		'ID'                => 777,
		'post_type'         => 'bricks_template',
		'post_modified_gmt' => '2026-08-01 10:00:00',
	)
);
$sysmda_tpl_tree = array(
	array(
		'id'       => 't1',
		'name'     => 'template',
		'settings' => array( 'template' => 777 ),
	),
);

$sysmda_tpl_page   = $sysmda_bricks_post( $sysmda_tpl_tree, 'bricks', 954 );
$sysmda_tpl_before = $sysmda_bricks->fingerprint( $sysmda_tpl_page );
check( 'bricks adapter: fingerprint carries a referenced template', true, isset( $sysmda_tpl_before['templates'] ) && '' !== $sysmda_tpl_before['templates'] );

$GLOBALS['sysmda_test_posts'][777]->post_modified_gmt = '2026-08-02 11:00:00';
check(
	'bricks adapter: editing the referenced template moves the fingerprint even though the page tree is untouched',
	true,
	$sysmda_tpl_before['templates'] !== $sysmda_bricks->fingerprint( $sysmda_tpl_page )['templates']
);

// tree_has_post_content_element(): gates whether the_content suppression is
// even attempted (see maybe_suppress_content_filters(), validated on staging
// — it needs live WP_Hook/add_filter/remove_all_filters, none of which this
// harness has).
$sysmda_has_pc_method = sysmda_reflection_method( BricksAdapter::class, 'tree_has_post_content_element' );
check( 'bricks adapter: detects a post-content element', true, $sysmda_has_pc_method->invoke( null, array( array( 'name' => 'post-content' ) ) ) );
check( 'bricks adapter: an ordinary tree has none', false, $sysmda_has_pc_method->invoke( null, $sysmda_bricks_tree ) );

// ─── B1: a NESTED template is a dependency too ──────────────────────────────
//
// Measured on a real Bricks 2.3.12 install before this was written (see
// docs/review-followup-plan.md §1): on a `page -> outer -> inner` chain,
// editing ONLY the inner template changed the rendered document while
// fingerprint() stayed byte-identical, so the `.md` served the stale body for
// the full TTL and answered a conditional request 304. The rendering half is
// Bricks' own — Element_Template::render() loads the referenced template's
// tree and renders it through [bricks_template], which walks a nested
// `template` element the same way — so the dependency walk has to recurse too.
//
// Negative control for the whole block: reverting collect_template_refs() to a
// single pass over the page's own elements flips the four "moves" assertions.

/** Registers a bricks_template post with its own stored tree. */
$sysmda_bricks_template = static function ( $id, $modified, array $tree ) {
	$GLOBALS['sysmda_test_posts'][ $id ] = new WP_Post(
		array(
			'ID'                => $id,
			'post_type'         => 'bricks_template',
			'post_modified_gmt' => $modified,
		)
	);
	$GLOBALS['sysmda_test_meta'][ $id ]  = array( '_bricks_page_content_2' => $tree );
};

/** A tree whose single element references $id through a `template` element. */
$sysmda_bricks_ref = static function ( $id, $element_id = 'tpl' ) {
	return array(
		array(
			'id'       => $element_id,
			'name'     => 'template',
			'settings' => array( 'template' => $id ),
		),
	);
};

$sysmda_bricks_template( 881, '2026-09-01 10:00:00', $sysmda_bricks_ref( 882, 'inner-ref' ) ); // outer -> inner
$sysmda_bricks_template( 882, '2026-09-01 10:00:00', array( array( 'id' => 'leaf', 'name' => 'heading', 'settings' => array( 'text' => 'INNER_SENTINEL_V1' ) ) ) );

$sysmda_nested_page   = $sysmda_bricks_post( $sysmda_bricks_ref( 881 ), 'bricks', 970 );
$sysmda_nested_fp_v1  = $sysmda_bricks->fingerprint( $sysmda_nested_page );

check( 'bricks B1: a nested chain still produces a templates part', true, isset( $sysmda_nested_fp_v1['templates'] ) && '' !== $sysmda_nested_fp_v1['templates'] );

// The measured defect itself: only the INNER template is edited. The page's
// tree, the page's post row and the outer template are all untouched.
$GLOBALS['sysmda_test_posts'][882]->post_modified_gmt = '2026-09-01 11:30:00';
check(
	'bricks B1: editing only the nested template moves the fingerprint',
	true,
	$sysmda_nested_fp_v1['templates'] !== $sysmda_bricks->fingerprint( $sysmda_nested_page )['templates']
);

// The page's own tree hash must NOT move for any of this: the whole point is
// that the templates part is the only thing carrying out-of-post state.
check(
	'bricks B1: the page tree hash is untouched by a template edit',
	$sysmda_nested_fp_v1['blob'],
	$sysmda_bricks->fingerprint( $sysmda_nested_page )['blob']
);

// Reassigning the outer template to a different inner one is a different
// document with the same dates, so the part has to move on the reference too.
$sysmda_nested_fp_v2 = $sysmda_bricks->fingerprint( $sysmda_nested_page );
$sysmda_bricks_template( 883, '2026-09-01 10:00:00', array() );
$GLOBALS['sysmda_test_meta'][881]['_bricks_page_content_2'] = $sysmda_bricks_ref( 883, 'inner-ref' );
check(
	'bricks B1: reassigning the nested reference moves the fingerprint',
	true,
	$sysmda_nested_fp_v2['templates'] !== $sysmda_bricks->fingerprint( $sysmda_nested_page )['templates']
);

// A reference to a template that does not exist records `missing` rather than
// being skipped: creating it later changes the rendered body, and a skipped
// reference would leave the validator exactly where it was.
$GLOBALS['sysmda_test_meta'][881]['_bricks_page_content_2'] = $sysmda_bricks_ref( 884, 'inner-ref' );
$sysmda_missing_fp = $sysmda_bricks->fingerprint( $sysmda_nested_page );
$sysmda_bricks_template( 884, '2026-09-01 10:00:00', array() );
check(
	'bricks B1: creating a previously missing nested template moves the fingerprint',
	true,
	$sysmda_missing_fp['templates'] !== $sysmda_bricks->fingerprint( $sysmda_nested_page )['templates']
);

// Deleting it moves it back the other way, for the same reason.
unset( $GLOBALS['sysmda_test_posts'][884] );
check(
	'bricks B1: deleting a nested template moves the fingerprint',
	true,
	$sysmda_missing_fp['templates'] === $sysmda_bricks->fingerprint( $sysmda_nested_page )['templates']
);

// Malformed stored data, exactly as in lineage_classes(): a ring of templates
// must end the walk instead of recursing forever. `$seen` is the guard, and it
// is also the deduplicator — a template referenced twice is one dependency.
$sysmda_bricks_template( 891, '2026-09-01 10:00:00', $sysmda_bricks_ref( 892, 'ring-b' ) );
$sysmda_bricks_template( 892, '2026-09-01 10:00:00', $sysmda_bricks_ref( 891, 'ring-a' ) );
$sysmda_ring_page = $sysmda_bricks_post( $sysmda_bricks_ref( 891 ), 'bricks', 971 );
check( 'bricks B1: a cyclic template chain terminates', true, '' !== $sysmda_bricks->fingerprint( $sysmda_ring_page )['templates'] );

// A template that references itself is the degenerate ring.
$sysmda_bricks_template( 893, '2026-09-01 10:00:00', $sysmda_bricks_ref( 893, 'self' ) );
$sysmda_self_page = $sysmda_bricks_post( $sysmda_bricks_ref( 893 ), 'bricks', 972 );
check( 'bricks B1: a self-referencing template terminates', true, '' !== $sysmda_bricks->fingerprint( $sysmda_self_page )['templates'] );

// Deduplication: the same template referenced twice on one page is one
// dependency, so both pages below describe the same dependency set.
$sysmda_bricks_template( 894, '2026-09-01 10:00:00', array() );
$sysmda_twice_page = $sysmda_bricks_post(
	array_merge( $sysmda_bricks_ref( 894, 'a' ), $sysmda_bricks_ref( 894, 'b' ) ),
	'bricks',
	973
);
$sysmda_once_page = $sysmda_bricks_post( $sysmda_bricks_ref( 894, 'a' ), 'bricks', 974 );
check(
	'bricks B1: a template referenced twice contributes once',
	$sysmda_bricks->fingerprint( $sysmda_once_page )['templates'],
	$sysmda_bricks->fingerprint( $sysmda_twice_page )['templates']
);

// MAX_TEMPLATE_DEPTH is the backstop behind `$seen`, for a chain the set cannot
// describe. A chain longer than the cap terminates and keeps everything it
// reached; the elements beyond it are the pre-fix behaviour for that branch.
$sysmda_deep_first = 900;
for ( $sysmda_i = 0; $sysmda_i < BricksAdapter::MAX_TEMPLATE_DEPTH + 3; $sysmda_i++ ) {
	$sysmda_bricks_template(
		$sysmda_deep_first + $sysmda_i,
		'2026-09-01 10:00:00',
		$sysmda_bricks_ref( $sysmda_deep_first + $sysmda_i + 1, 'next' )
	);
}
$sysmda_deep_page = $sysmda_bricks_post( $sysmda_bricks_ref( $sysmda_deep_first ), 'bricks', 975 );
$sysmda_deep_fp   = $sysmda_bricks->fingerprint( $sysmda_deep_page );
check( 'bricks B1: an over-deep chain terminates and still fingerprints', true, '' !== $sysmda_deep_fp['templates'] );

// The cap truncates rather than failing: a template within the cap still moves
// the value, one beyond it does not. Asserting both is what makes the cap a
// documented boundary rather than an unverified constant.
$GLOBALS['sysmda_test_posts'][ $sysmda_deep_first + 1 ]->post_modified_gmt = '2026-09-02 12:00:00';
check(
	'bricks B1: a template inside the depth cap still moves the fingerprint',
	true,
	$sysmda_deep_fp['templates'] !== $sysmda_bricks->fingerprint( $sysmda_deep_page )['templates']
);

$sysmda_deep_fp2 = $sysmda_bricks->fingerprint( $sysmda_deep_page );
$GLOBALS['sysmda_test_posts'][ $sysmda_deep_first + BricksAdapter::MAX_TEMPLATE_DEPTH + 1 ]->post_modified_gmt = '2026-09-03 12:00:00';
check(
	'bricks B1: beyond the depth cap the walk has stopped (documented boundary)',
	$sysmda_deep_fp2['templates'],
	$sysmda_bricks->fingerprint( $sysmda_deep_page )['templates']
);

// A post the adapter does not claim contributes nothing, nested or not.
check(
	'bricks B1: an unclaimed post still fingerprints to nothing',
	array(),
	$sysmda_bricks->fingerprint( $sysmda_bricks_post( $sysmda_bricks_ref( 881 ), 'wordpress', 976 ) )
);

// ─── ContentRenderer: the page-builder adapter seam ────────────────────────

/*
 * The tests below feed render() a post the fake adapter claims, so they exercise
 * the adapter branch alone; "no adapter claims this post" is covered through the
 * public builder_* accessors.
 *
 * render_block() and wpautop() went unstubbed until 0.47.0, because nothing had
 * exercised the full public render() on the other two branches. The
 * appended-content tests further down do, so both now have stubs — approximate
 * ones, documented as such where they are defined.
 */
class SysmdaFakeBuilderAdapter implements BuilderAdapter {
	public $active      = true;
	public $claims_id   = null;
	public $rendered    = '<p>FAKE BUILDER OUTPUT</p>';
	public $fingerprint = array();
	public $text        = '';
	public $selectors   = array();

	public function is_active(): bool {
		return $this->active;
	}

	public function handles( \WP_Post $post ): bool {
		return $post->ID === $this->claims_id;
	}

	public function render( \WP_Post $post ): string {
		return $this->rendered;
	}

	public function fingerprint( \WP_Post $post ): array {
		return $this->handles( $post ) ? $this->fingerprint : array();
	}

	public function source_text( \WP_Post $post ): string {
		return $this->handles( $post ) ? $this->text : '';
	}

	public function element_selectors(): array {
		return $this->selectors;
	}
}

$sysmda_fake_adapter            = new SysmdaFakeBuilderAdapter();
$sysmda_fake_adapter->claims_id = 960;

$sysmda_adapter_renderer = new ContentRenderer( new BlockCleaner( new ShortcodeCleaner() ), new ShortcodeCleaner(), array( $sysmda_fake_adapter ) );

$sysmda_claimed_post = new WP_Post(
	array(
		'ID'           => 960,
		'permalink'    => 'https://example.com/claimed/',
		'post_content' => 'IGNORED: THE ADAPTER RENDERS INSTEAD',
	)
);
$sysmda_unclaimed_post = new WP_Post(
	array(
		'ID'        => 961,
		'permalink' => 'https://example.com/other/',
	)
);

check(
	'renderer: a claimed post is rendered through the adapter, not has_blocks()/wpautop()',
	'<p>FAKE BUILDER OUTPUT</p>',
	$sysmda_adapter_renderer->render( $sysmda_claimed_post )
);

// is_active() gates the adapter just as much as handles() does: with the
// vendor "unavailable", the ordinary pipeline is the correct answer — the
// asymmetry docs/page-builders-plan.md §3.2 describes (adapter needs the
// vendor active; the veto does not).
$sysmda_fake_adapter->active = false;
check( 'renderer: builder_handles is false when the adapter reports inactive', false, $sysmda_adapter_renderer->builder_handles( $sysmda_claimed_post ) );
$sysmda_fake_adapter->active = true;
check( 'renderer: builder_handles is true for a claimed, active adapter', true, $sysmda_adapter_renderer->builder_handles( $sysmda_claimed_post ) );

check( 'renderer: builder_handles is false for a post no adapter claims', false, $sysmda_adapter_renderer->builder_handles( $sysmda_unclaimed_post ) );
check( 'renderer: builder_source_text is empty for a post no adapter claims', '', $sysmda_adapter_renderer->builder_source_text( $sysmda_unclaimed_post ) );
check( 'renderer: builder_dependency_parts is empty for a post no adapter claims', array(), $sysmda_adapter_renderer->builder_dependency_parts( $sysmda_unclaimed_post ) );

// sysmda_markdown_builder_adapters lets a site replace the adapter list
// entirely; an empty override means no post is ever claimed.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_builder_adapters'] = array();
check( 'renderer: the adapter list filter can clear it entirely', false, $sysmda_adapter_renderer->builder_handles( $sysmda_claimed_post ) );
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_builder_adapters'] );

// builder_dependency_parts(): scalars only, prefixed so they cannot collide
// with the other "kind:value" parts MetadataBuilder::dependencies_fingerprint()
// already assembles from synced patterns, the featured image and ACF fields.
$sysmda_fake_adapter->fingerprint = array(
	'mode' => 'bricks',
	'blob' => 'abc123',
	'skip' => array( 'not a scalar' ), // Must be dropped, not fatal.
);
check(
	'renderer: builder_dependency_parts prefixes scalars and drops the rest',
	array( 'builder:mode:bricks', 'builder:blob:abc123' ),
	$sysmda_adapter_renderer->builder_dependency_parts( $sysmda_claimed_post )
);

$sysmda_fake_adapter->text = 'adapter text';
check( 'renderer: builder_source_text delegates to the adapter', 'adapter text', $sysmda_adapter_renderer->builder_source_text( $sysmda_claimed_post ) );

// ─── ContentRenderer: excluded builder elements ────────────────────────────
//
// Additive to the ordinary excluded-classes list (the 0.40.0 rule), merged
// into the SAME DOM removal pass process_dom() already runs — reusing the
// reflection harness already established for it above.

$sysmda_fake_adapter->selectors = array( 'brxe-form' );
$sysmda_builder_dom_method      = sysmda_reflection_method( ContentRenderer::class, 'process_dom' );
$sysmda_builder_dom             = static function ( $html ) use ( $sysmda_adapter_renderer, $sysmda_builder_dom_method ) {
	return $sysmda_builder_dom_method->invoke( $sysmda_adapter_renderer, $html, 'https://example.com/claimed/' );
};

check(
	'renderer: a default builder-element selector is removed, sibling kept',
	'<p>keep</p>',
	$sysmda_builder_dom( '<p>keep</p><div class="brxe-form">drop</div>' )
);
check(
	'renderer: md-exclude keeps working alongside builder-element exclusion',
	'<p>keep</p>',
	$sysmda_builder_dom( '<p>keep</p><div class="md-exclude">drop</div>' )
);

// The panel's textarea adds to what the adapters suggest, exactly like the
// other three exclusion lists — never replaces it.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_builder_elements'] = array( 'brxe-form', 'brxe-nav-menu' );
check(
	'renderer: the excluded-builder-elements filter can add another selector',
	'<p>keep</p>',
	$sysmda_builder_dom( '<p>keep</p><div class="brxe-nav-menu">drop</div>' )
);
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_builder_elements'] );
$sysmda_fake_adapter->selectors = array();

// excluded_builder_elements() must read the SAME filtered adapter list
// matching_builder_adapter() renders through, not the constructor's raw list
// — otherwise an adapter added via sysmda_markdown_builder_adapters never
// contributes its default selectors (its chrome leaks into every Markdown
// document), and one removed through the same filter keeps contributing
// selectors for content that can no longer even reach this pipeline (caught
// by Codex on PR #103).
$sysmda_extra_adapter            = new SysmdaFakeBuilderAdapter();
$sysmda_extra_adapter->selectors = array( 'fake-extra-chrome' );
$GLOBALS['sysmda_test_filters']['sysmda_markdown_builder_adapters'] = array( $sysmda_fake_adapter, $sysmda_extra_adapter );

check(
	'renderer: a builder adapter ADDED only through the filter still contributes its default selectors',
	'<p>keep</p>',
	$sysmda_builder_dom( '<p>keep</p><div class="fake-extra-chrome">drop</div>' )
);

// The inverse: an adapter present in the constructor's list but dropped by
// the filter must stop contributing its defaults too.
$sysmda_fake_adapter->selectors = array( 'brxe-form' );
$GLOBALS['sysmda_test_filters']['sysmda_markdown_builder_adapters'] = array();
check(
	'renderer: a builder adapter REMOVED by the filter stops contributing its default selectors',
	'<p>keep</p><div class="brxe-form">no longer excluded by default</div>',
	$sysmda_builder_dom( '<p>keep</p><div class="brxe-form">no longer excluded by default</div>' )
);

unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_builder_adapters'] );
$sysmda_fake_adapter->selectors = array();

// ─── MetaFields: generic post-meta content (0.47.0) ───────────────────────

// The two skip rules, now shared with AcfIntegration so they cannot drift.
check( 'meta: values are separated by a blank line, in order', "first\n\nsecond", MetaFields::emit( array( 'first', 'second' ) ) );
check( 'meta: an empty value is skipped', 'kept', MetaFields::emit( array( '', 'kept' ) ) );
check( 'meta: a whitespace-only value is skipped', 'kept', MetaFields::emit( array( "  \n ", 'kept' ) ) );
// The rule most likely to be rewritten from memory as empty(): "0" is a real
// value, and a falsy test drops it.
check( 'meta: the string 0 survives', '0', MetaFields::emit( array( '0' ) ) );
// Structured data has a shape this plugin has no brief to invent a rendering
// for, so it is skipped rather than guessed at.
check( 'meta: a non-string value is skipped', 'kept', MetaFields::emit( array( array( 'a', 'b' ), 'kept' ) ) );
check( 'meta: an integer value is skipped', '', MetaFields::emit( array( 42 ) ) );

// append() is where the separator lives, because there are two producers — this
// class and AcfIntegration — and with the wrapper gone nothing else keeps one
// producer's last value from being glued to the next producer's first.
check( 'meta: append separates from what is already there', "ACF value\n\nmeta value", MetaFields::append( 'ACF value', array( 'meta value' ) ) );
check( 'meta: append with nothing already there adds no separator', 'meta value', MetaFields::append( '', array( 'meta value' ) ) );
check( 'meta: append with nothing to add leaves the input alone', 'ACF value', MetaFields::append( 'ACF value', array() ) );
check( 'meta: append skips its way to nothing without adding a separator', 'ACF value', MetaFields::append( 'ACF value', array( '', array( 'x' ) ) ) );

$sysmda_meta_fields = new MetaFields();
$sysmda_meta_post   = new WP_Post( array( 'ID' => 90, 'post_content' => '<p>Body.</p>' ) );

// The two sources are given DIFFERENT values for the same key, so the assertion
// says which branch actually ran rather than merely that something was read.
$GLOBALS['sysmda_test_meta'][90]['spec']   = 'RAW from post meta';
$GLOBALS['sysmda_test_fields'][90]['spec'] = 'FORMATTED by ACF';
$GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] = array( 'spec' );

check(
	'meta: ACF formatting wins while ACF is active',
	'FORMATTED by ACF',
	$sysmda_meta_fields->appended_html( '', $sysmda_meta_post )
);

// The fallback branch needs a seam: a defined function cannot be undefined, so
// the harness's get_field() stub can never be made to disappear. Without this
// the get_post_meta() path — the one every non-ACF site takes — would ship
// untested, which in a two-way fork is where the wrong value silently comes from.
$sysmda_meta_no_acf = new class() extends MetaFields {
	protected function acf_available(): bool {
		return false;
	}
};

check(
	'meta: without ACF the stored value is used',
	'RAW from post meta',
	$sysmda_meta_no_acf->appended_html( '', $sysmda_meta_post )
);

// get_field() returning null is what ACF answers for an absent key, and what it
// would answer for an unregistered one if a future version started refusing
// those. Measured on 6.8.8 it does NOT, so this fallback is insulation rather
// than a fix — but it costs one comparison and removes the dependency.
$GLOBALS['sysmda_test_fields'][90]['nullish'] = null;
$GLOBALS['sysmda_test_meta'][90]['nullish']   = 'STORED value';
$GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] = array( 'nullish' );
check(
	'meta: a null from the ACF reader falls back to the stored value',
	'STORED value',
	$sysmda_meta_fields->appended_html( '', $sysmda_meta_post )
);

// …and false does NOT fall back: a registered true/false field returns false on
// purpose, and reading the row instead would publish the raw "0" ACF suppressed.
$GLOBALS['sysmda_test_fields'][90]['nullish'] = false;
$GLOBALS['sysmda_test_meta'][90]['nullish']   = '0';
check(
	'meta: a false from the ACF reader is not overridden',
	'',
	$sysmda_meta_fields->appended_html( '', $sysmda_meta_post )
);
unset( $GLOBALS['sysmda_test_fields'][90]['nullish'], $GLOBALS['sysmda_test_meta'][90]['nullish'] );
$GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] = array( 'spec' );

check(
	'meta: no configured key appends nothing',
	'',
	( function () use ( $sysmda_meta_fields, $sysmda_meta_post ) {
		unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] );
		$out = $sysmda_meta_fields->appended_html( '', $sysmda_meta_post );
		$GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] = array( 'spec' );
		return $out;
	} )()
);

// Keys are emitted in the order they are listed, which is the only ordering
// promise the panel field makes.
$GLOBALS['sysmda_test_meta'][90]['intro']   = 'INTRO';
$GLOBALS['sysmda_test_fields'][90]['intro'] = 'INTRO';
$GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] = array( 'intro', 'spec' );
check(
	'meta: values follow the listed order',
	"INTRO\n\nFORMATTED by ACF",
	$sysmda_meta_fields->appended_html( '', $sysmda_meta_post )
);

// ─── MetaFields: the cache validator property (0.47.0) ────────────────────
//
// The whole design decision in one pair of assertions. A part is added only for
// a post that ACTUALLY HAS the key, so a site that configures one key does not
// make every post's fingerprint non-empty — which would switch
// If-Modified-Since off site-wide, because date_is_strong_validator() refuses
// the date on a merely non-empty fingerprint without comparing values.

$sysmda_meta_metadata = new MetadataBuilder( new ShortcodeCleaner(), $sysmda_renderer );
$sysmda_meta_absent   = new WP_Post( array( 'ID' => 91, 'post_content' => '<p>No extra fields here.</p>' ) );

$GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] = array( 'spec' );

check(
	'meta: a post carrying the key gets a fingerprint part',
	true,
	'' !== $sysmda_meta_metadata->dependencies_fingerprint( $sysmda_meta_post )
);
check(
	'meta: a post WITHOUT the key keeps an empty fingerprint',
	'',
	$sysmda_meta_metadata->dependencies_fingerprint( $sysmda_meta_absent )
);

// Presence is the row, not the value: an empty string is stored data, so it
// still contributes — and the part changes when the value does.
$sysmda_meta_before = $sysmda_meta_metadata->dependencies_fingerprint( $sysmda_meta_post );
$GLOBALS['sysmda_test_fields'][90]['spec'] = 'FORMATTED by ACF, revised';
check(
	'meta: changing the value moves the fingerprint',
	true,
	$sysmda_meta_before !== $sysmda_meta_metadata->dependencies_fingerprint( $sysmda_meta_post )
);

$GLOBALS['sysmda_test_meta'][92]['spec']   = '';
$GLOBALS['sysmda_test_fields'][92]['spec'] = '';
$sysmda_meta_empty = new WP_Post( array( 'ID' => 92, 'post_content' => '<p>Empty value.</p>' ) );
check(
	'meta: an empty stored value still contributes a part',
	true,
	'' !== $sysmda_meta_metadata->dependencies_fingerprint( $sysmda_meta_empty )
);

unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_extra_meta_keys'] );
unset( $GLOBALS['sysmda_test_meta'][90], $GLOBALS['sysmda_test_meta'][92] );
unset( $GLOBALS['sysmda_test_fields'][90], $GLOBALS['sysmda_test_fields'][92] );

// ─── The appended-content seam (0.47.0) ───────────────────────────────────
//
// The defect this exists for: content appended through
// sysmda_markdown_source_content is DISCARDED for a post a page-builder adapter
// claims, because that branch renders from the builder's own tree and never
// looks at the filtered source. Every configured meta value silently vanished
// from a Bricks page while still moving the cache validator — and a Bricks page
// is precisely the "the template holds the content" case the feature is for.
// Appending is not the same operation as replacing the source, so it has its
// own seam, honoured on all three branches.

$GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] = '<p>APPENDED</p>';

check(
	'appended: an adapter-rendered post still receives it',
	'<p>FAKE BUILDER OUTPUT</p><p>APPENDED</p>',
	$sysmda_adapter_renderer->render( $sysmda_claimed_post )
);

// The two ordinary branches must be unchanged by the move, which is the other
// half of the regression: a fix that only worked for builders would be a
// different bug.
$GLOBALS['sysmda_test_parsed']['<!-- wp:paragraph -->BLOCK BODY'] = array(
	array( 'blockName' => 'core/paragraph', 'attrs' => array(), 'innerBlocks' => array(), 'innerContent' => array(), 'innerHTML' => '<p>Body.</p>' ),
);
$sysmda_appended_block_post = new WP_Post(
	array(
		'ID'           => 962,
		'permalink'    => 'https://example.com/blocky/',
		'post_content' => '<!-- wp:paragraph -->BLOCK BODY',
	)
);
check(
	'appended: a block post still receives it',
	'<p>Body.</p><p>APPENDED</p>',
	$sysmda_adapter_renderer->render( $sysmda_appended_block_post )
);

$sysmda_appended_classic_post = new WP_Post(
	array(
		'ID'           => 963,
		'permalink'    => 'https://example.com/classic/',
		'post_content' => '<p>Classic body.</p>',
	)
);
check(
	'appended: a classic post still receives it',
	'<p>Classic body.</p><p>APPENDED</p>',
	$sysmda_adapter_renderer->render( $sysmda_appended_classic_post )
);

// render_appended() mirrors the main path's two branches, and this is what makes
// moving the ACF integration onto the seam free: block markup in an appended
// value is still cleaned by BlockCleaner — the behaviour
// collect_acf_dependencies() assumes when it walks pattern references. A helper
// that only ever ran wpautop() would drop the cleaning silently.
$GLOBALS['sysmda_test_parsed']['<!-- wp:paragraph -->APPENDED BLOCKS'] = array(
	array( 'blockName' => 'core/paragraph', 'attrs' => array(), 'innerBlocks' => array(), 'innerContent' => array(), 'innerHTML' => '<p>Kept.</p>' ),
	array( 'blockName' => 'wpforms/form-selector', 'attrs' => array(), 'innerBlocks' => array(), 'innerContent' => array(), 'innerHTML' => '<p>A FORM</p>' ),
);
$GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] = '<!-- wp:paragraph -->APPENDED BLOCKS';
check(
	'appended: block markup is cleaned, not pasted through',
	'<p>Classic body.</p><p>Kept.</p>',
	$sysmda_adapter_renderer->render( $sysmda_appended_classic_post )
);

// Running before the single outer process_dom() is what keeps class exclusion
// and URL absolutization applying to appended content, with no second DOM pass.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] =
	'<p><a href="/relative">link</a></p><div class="md-exclude">secret</div>';
$sysmda_appended_dom = $sysmda_adapter_renderer->render( $sysmda_appended_classic_post );
check( 'appended: URLs are absolutized', true, false !== strpos( $sysmda_appended_dom, 'https://example.com/relative' ) );
check( 'appended: excluded classes are removed', false, strpos( $sysmda_appended_dom, 'secret' ) );

// And an excluded shortcode in appended content is stripped, like anywhere else.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] = '<p>Before [lwptoc] after.</p>';
check(
	'appended: excluded shortcodes are stripped',
	'<p>Classic body.</p><p>Before  after.</p>',
	$sysmda_adapter_renderer->render( $sysmda_appended_classic_post )
);

// Mixed content (0.47.1): has_blocks() is a substring test over the WHOLE
// fragment, so one value carrying block markup sends every plain-text sibling
// down the block branch too. parse_blocks() wraps those in a freeform block
// (blockName === null) that render_block() returns verbatim — confirmed against
// real WordPress — so without paragraph-wrapping them the converter collapses
// the blank line and publishes two fields as one run-on line.
$GLOBALS['sysmda_test_parsed']['<!-- wp:paragraph -->MIXED'] = array(
	array( 'blockName' => null, 'attrs' => array(), 'innerBlocks' => array(), 'innerContent' => array(), 'innerHTML' => "First value\n\nSecond value\n\n" ),
	array( 'blockName' => 'core/paragraph', 'attrs' => array(), 'innerBlocks' => array(), 'innerContent' => array(), 'innerHTML' => '<p>Block content.</p>' ),
);
$GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] = '<!-- wp:paragraph -->MIXED';
$sysmda_mixed = $sysmda_adapter_renderer->render( $sysmda_appended_classic_post );

check( 'appended mixed: text siblings become their own paragraphs', true, false !== strpos( $sysmda_mixed, '<p>First value</p>' ) && false !== strpos( $sysmda_mixed, '<p>Second value</p>' ) );
check( 'appended mixed: the block sibling still renders', true, false !== strpos( $sysmda_mixed, '<p>Block content.</p>' ) );

unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] );

check(
	'appended: nothing appended leaves the document alone',
	'<p>Classic body.</p>',
	$sysmda_adapter_renderer->render( $sysmda_appended_classic_post )
);

// ─── MetadataBuilder: builder fingerprint + description fallback ──────────

$sysmda_builder_metadata = new MetadataBuilder( new ShortcodeCleaner(), $sysmda_adapter_renderer );

check(
	'metadata: dependencies_fingerprint folds in the builder adapter parts',
	true,
	'' !== $sysmda_builder_metadata->dependencies_fingerprint( $sysmda_claimed_post )
);
check(
	'metadata: dependencies_fingerprint is empty for a post no adapter claims',
	'',
	$sysmda_builder_metadata->dependencies_fingerprint( $sysmda_unclaimed_post )
);

// description(): the last-resort fallback must NEVER read post_content for a
// builder-handled post, even though it normally would — a builder post can
// hold stale prose left over from before it was rebuilt (AGENTS.md, "Product
// decisions": the exact "confidently wrong" failure the page-builder veto
// exists to prevent, reproduced here in the description field rather than
// the body if this were skipped).
check( 'metadata: description prefers the adapter text over stale post_content', 'adapter text', $sysmda_builder_metadata->description( $sysmda_claimed_post ) );

$sysmda_fake_adapter->text = '';
check( 'metadata: description is empty rather than falling back to stale post_content', '', $sysmda_builder_metadata->description( $sysmda_claimed_post ) );

// ─── Shortcodes::render_download ──────────────────────────────────────────────

$GLOBALS['sysmda_test_options']['permalink_structure'] = '/%postname%/';

$sysmda_dl_post = $sysmda_mk_post(
	array(
		'post_name' => 'my-post',
		'permalink' => 'https://example.com/my-post/',
	)
);

$GLOBALS['sysmda_test_posts'][ $sysmda_dl_post->ID ] = $sysmda_dl_post;

$sysmda_shortcodes = new Shortcodes();

check(
	'download shortcode: default markup',
	'<a class="sysmda-md-download" href="https://example.com/my-post.md" download="my-post.md">Download MD</a>',
	$sysmda_shortcodes->render_download( array( 'id' => $sysmda_dl_post->ID ) )
);

check(
	'download shortcode: custom text',
	'<a class="sysmda-md-download" href="https://example.com/my-post.md" download="my-post.md">Save it</a>',
	$sysmda_shortcodes->render_download(
		array(
			'id'   => $sysmda_dl_post->ID,
			'text' => 'Save it',
		)
	)
);

// A blank text= falls back to the default rather than producing an empty link.
check(
	'download shortcode: blank text falls back to the default',
	'<a class="sysmda-md-download" href="https://example.com/my-post.md" download="my-post.md">Download MD</a>',
	$sysmda_shortcodes->render_download(
		array(
			'id'   => $sysmda_dl_post->ID,
			'text' => '   ',
		)
	)
);

// The label is user input: it must not be able to inject markup.
check(
	'download shortcode: text is escaped',
	true,
	false !== strpos(
		$sysmda_shortcodes->render_download(
			array(
				'id'   => $sysmda_dl_post->ID,
				'text' => '<script>alert(1)</script>',
			)
		),
		'&lt;script&gt;'
	)
);

// Same contract as [sysmda_md_url]: never link to something that would 404.
$GLOBALS['sysmda_test_posts'][901] = $sysmda_mk_post(
	array(
		'ID'          => 901,
		'post_status' => 'draft',
		'post_name'   => 'hidden',
		'permalink'   => 'https://example.com/hidden/',
	)
);
check( 'download shortcode: not servable → empty', '', $sysmda_shortcodes->render_download( array( 'id' => 901 ) ) );
check( 'download shortcode: unknown ID → empty', '', $sysmda_shortcodes->render_download( array( 'id' => 999999 ) ) );

// The markup stays a bare anchor: one class, no inline style, no data-* hooks,
// nothing a stylesheet or a script would need. The front-end button removed in
// 0.34.0 began at exactly this size, so the shape is asserted, not assumed.
$sysmda_dl_markup = $sysmda_shortcodes->render_download( array( 'id' => $sysmda_dl_post->ID ) );
check( 'download shortcode: no inline style', false, strpos( $sysmda_dl_markup, 'style=' ) );
check( 'download shortcode: no data attributes', false, strpos( $sysmda_dl_markup, 'data-' ) );
check( 'download shortcode: exactly one class attribute', 1, substr_count( $sysmda_dl_markup, 'class=' ) );
check( 'download shortcode: single class value', 1, preg_match( '/class="sysmda-md-download"/', $sysmda_dl_markup ) );

unset( $GLOBALS['sysmda_test_posts'][901], $GLOBALS['sysmda_test_posts'][ $sysmda_dl_post->ID ] );
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_supported_post_types'] );
unset( $GLOBALS['sysmda_test_options']['sysmda_supported_post_types'] );

// ─── MarkdownActions ────────────────────────────────────────────────────────

$sysmda_actions_html = MarkdownActions::build_html(
	'https://example.com/my-post.md',
	'my-post.md',
	'sysmda-md-actions-menu-test'
);

check( 'actions: valid primitives produce markup', true, '' !== $sysmda_actions_html );
check( 'actions: root starts hidden until JavaScript setup', true, false !== strpos( $sysmda_actions_html, 'class="sysmda-md-actions" data-sysmda-md-url="https://example.com/my-post.md" hidden' ) );
check( 'actions: copy is available as primary and menu action', 2, substr_count( $sysmda_actions_html, 'data-sysmda-action="copy"' ) );
check( 'actions: menu id is connected to the toggle', true, false !== strpos( $sysmda_actions_html, 'aria-controls="sysmda-md-actions-menu-test"' ) );
check( 'actions: menu carries the same unique id', true, false !== strpos( $sysmda_actions_html, 'id="sysmda-md-actions-menu-test"' ) );
check( 'actions: view opens in a new tab safely', true, false !== strpos( $sysmda_actions_html, 'target="_blank" rel="noopener noreferrer"' ) );
check( 'actions: view announces the new tab', true, false !== strpos( $sysmda_actions_html, '(opens in new tab)' ) );
check( 'actions: download is a native same-origin download', true, false !== strpos( $sysmda_actions_html, 'download="my-post.md"' ) );
check( 'actions: exactly three menu rows', 3, substr_count( $sysmda_actions_html, 'class="sysmda-md-actions__row"' ) );
check( 'actions: markup has no inline style', false, strpos( $sysmda_actions_html, 'style=' ) );
check( 'actions: invalid URL suppresses the component', '', MarkdownActions::build_html( 'javascript:alert(1)', 'x.md', 'menu' ) );
check( 'actions: missing filename suppresses the component', '', MarkdownActions::build_html( 'https://example.com/x.md', '', 'menu' ) );

// Query-string Markdown fallbacks must be escaped once, not once per attribute.
$sysmda_actions_plain = MarkdownActions::build_html(
	'https://example.com/?p=123&format=markdown',
	'post-123.md',
	'menu-plain'
);
check( 'actions: query URL is escaped', true, false !== strpos( $sysmda_actions_plain, '?p=123&amp;format=markdown' ) );
check( 'actions: query URL is not double-escaped', false, strpos( $sysmda_actions_plain, '&amp;amp;' ) );

$GLOBALS['sysmda_test_options']['permalink_structure'] = '/%postname%/';
$GLOBALS['sysmda_test_filters']['sysmda_markdown_supported_post_types'] = array( 'post' );

$sysmda_actions_post = $sysmda_mk_post(
	array(
		'ID'        => 777,
		'post_name' => 'actions-post',
		'permalink' => 'https://example.com/actions-post/',
	)
);
$GLOBALS['sysmda_test_posts'][777] = $sysmda_actions_post;

$sysmda_actions = new MarkdownActions();
$GLOBALS['sysmda_test_did_actions']['wp_print_styles'] = 1;

// Model core's normal wp_footer priority-20 script pass in both scenarios.
$sysmda_register_footer_printer = static function () {
	add_action(
		'wp_footer',
		static function () {
			do_action( 'wp_print_footer_scripts' );
		},
		20
	);
	add_action(
		'wp_print_footer_scripts',
		static function () {
			if ( wp_script_is( MarkdownActions::HANDLE, 'enqueued' ) && ! wp_script_is( MarkdownActions::HANDLE, 'done' ) ) {
				wp_print_scripts( MarkdownActions::HANDLE );
			}
		},
		20
	);
};
$sysmda_register_footer_printer();

$sysmda_rendered_actions = $sysmda_actions->render_shortcode( array( 'id' => 777 ) );
check( 'actions shortcode: explicit servable post renders', true, false !== strpos( $sysmda_rendered_actions, 'https://example.com/actions-post.md' ) );
check( 'actions shortcode: download uses the shared filename builder', true, false !== strpos( $sysmda_rendered_actions, 'download="actions-post.md"' ) );
check( 'actions shortcode: late render registers its stylesheet', true, wp_style_is( MarkdownActions::HANDLE, 'registered' ) );
check( 'actions shortcode: late render registers its script', true, wp_script_is( MarkdownActions::HANDLE, 'registered' ) );
check( 'actions shortcode: late render enqueues its stylesheet', true, wp_style_is( MarkdownActions::HANDLE, 'enqueued' ) );
check( 'actions shortcode: late render enqueues its script', true, wp_script_is( MarkdownActions::HANDLE, 'enqueued' ) );
check( 'actions shortcode: script stays queued before the footer pass', false, wp_script_is( MarkdownActions::HANDLE, 'done' ) );
check( 'actions shortcode: late render schedules a footer style printer', 1, count( $GLOBALS['sysmda_test_actions']['wp_footer'][0] ) );

do_action( 'wp_footer' );
check( 'actions shortcode: late stylesheet is marked done', true, wp_style_is( MarkdownActions::HANDLE, 'done' ) );
check( 'actions shortcode: late stylesheet prints once', 1, $GLOBALS['sysmda_test_assets']['styles'][ MarkdownActions::HANDLE ]['print_count'] );
check( 'actions shortcode: pre-footer script uses the normal printer', 1, $GLOBALS['sysmda_test_assets']['scripts'][ MarkdownActions::HANDLE ]['print_count'] );

// Reset the observable request state, then render the first actions shortcode
// from a wp_footer callback after core's normal printer at priority 20.
unset(
	$GLOBALS['sysmda_test_assets']['styles'][ MarkdownActions::HANDLE ],
	$GLOBALS['sysmda_test_assets']['scripts'][ MarkdownActions::HANDLE ],
	$GLOBALS['sysmda_test_actions']['wp_footer'],
	$GLOBALS['sysmda_test_actions']['wp_print_footer_scripts'],
	$GLOBALS['sysmda_test_did_actions']['wp_footer'],
	$GLOBALS['sysmda_test_did_actions']['wp_print_footer_scripts']
);

$sysmda_register_footer_printer();
add_action(
	'wp_footer',
	static function () use ( $sysmda_actions ) {
		$sysmda_actions->render_shortcode( array( 'id' => 777 ) );
	},
	25
);

do_action( 'wp_footer' );
check( 'actions shortcode: post-footer script is marked done', true, wp_script_is( MarkdownActions::HANDLE, 'done' ) );
check( 'actions shortcode: post-footer script prints immediately', 1, $GLOBALS['sysmda_test_assets']['scripts'][ MarkdownActions::HANDLE ]['print_count'] );

MarkdownActions::enqueue_assets();
check( 'actions shortcode: post-footer script still prints once', 1, $GLOBALS['sysmda_test_assets']['scripts'][ MarkdownActions::HANDLE ]['print_count'] );

$GLOBALS['sysmda_test_posts'][778] = $sysmda_mk_post(
	array(
		'ID'          => 778,
		'post_status' => 'draft',
		'post_name'   => 'draft-actions',
		'permalink'   => 'https://example.com/draft-actions/',
	)
);
check( 'actions shortcode: draft produces no control', '', $sysmda_actions->render_shortcode( array( 'id' => 778 ) ) );
check( 'actions shortcode: unknown ID produces no control', '', $sysmda_actions->render_shortcode( array( 'id' => 999999 ) ) );

unset( $GLOBALS['sysmda_test_posts'][777], $GLOBALS['sysmda_test_posts'][778] );
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_supported_post_types'] );
unset( $GLOBALS['sysmda_test_did_actions']['wp_print_styles'], $GLOBALS['sysmda_test_did_actions']['wp_print_footer_scripts'], $GLOBALS['sysmda_test_did_actions']['wp_footer'] );
unset( $GLOBALS['sysmda_test_actions']['wp_footer'], $GLOBALS['sysmda_test_actions']['wp_print_footer_scripts'] );
unset( $GLOBALS['sysmda_test_doing_action'] );
unset( $sysmda_register_footer_printer );

// ─── CodeFence (pure logic, no library needed) ───────────────────────────────

check( 'fence: plain code gets the minimum', '```', CodeFence::block_delimiter( "a\nb" ) );
check( 'fence: widens past an inner fence', '````', CodeFence::block_delimiter( "a\n```\nb" ) );
check( 'fence: widens past the longest run', '`````', CodeFence::block_delimiter( "a\n````\nb" ) );
check( 'fence: a mid-line run counts too', '````', CodeFence::block_delimiter( 'x ``` y' ) );
check( 'fence: inline delimiter is one by default', '`', CodeFence::inline_delimiter( 'x' ) );
check( 'fence: inline delimiter clears a backtick', '``', CodeFence::inline_delimiter( 'a ` b' ) );
check( 'fence: padding only when it touches a backtick', true, CodeFence::needs_padding( '`x' ) );
check( 'fence: symmetric boundary spaces need compensation', true, CodeFence::needs_padding( ' x ' ) );
check( 'fence: all-space content needs no compensation', false, CodeFence::needs_padding( '   ' ) );
check( 'fence: no padding otherwise', false, CodeFence::needs_padding( 'x`y' ) );
check( 'fence: info string strips a backtick', 'php', CodeFence::info_string( 'p`hp' ) );

// is_safely_fenced() decides whether an already-converted block may be passed
// through untouched. Getting it wrong in either direction is a real defect:
// too strict double-fences ordinary code, too loose lets an interior fence
// escape and swallow the rest of the document.
check( 'safely fenced: a well-formed block', true, CodeFence::is_safely_fenced( "```\na\n```" ) );
check( 'safely fenced: with an info string', true, CodeFence::is_safely_fenced( "```php\na\n```" ) );
check( 'safely fenced: empty block', true, CodeFence::is_safely_fenced( "```\n```" ) );
check( 'safely fenced: wide fence over an inner one', true, CodeFence::is_safely_fenced( "````\na\n```\nb\n````" ) );
check( 'safely fenced: closing run may be longer', true, CodeFence::is_safely_fenced( "```\na\n````" ) );
// The case the library's heuristic accepted and should not have: text that
// merely begins and ends with a backtick, with a bare fence in the middle.
check( 'safely fenced: NOT bare text bounded by backticks', false, CodeFence::is_safely_fenced( "`a\n```\nb`" ) );
check( 'safely fenced: NOT an interior line that closes it', false, CodeFence::is_safely_fenced( "```\na\n```\nb\n```" ) );
// A backtick run with text after it is content, not a delimiter: a closing
// fence carries nothing but whitespace. So this really is one safe block, and
// treating it as unsafe would double-fence ordinary code.
check( 'safely fenced: a run followed by text is content', true, CodeFence::is_safely_fenced( "```\na\n``` and ```\nb\n```" ) );
// Two genuine blocks in a row, though: the third line closes the first.
check( 'safely fenced: NOT two separate blocks', false, CodeFence::is_safely_fenced( "```\na\n```\n```\nb\n```" ) );
// …and a closing run shorter than the opening one never closes it. This is the
// shape a <pre> with two <code> children actually produces.
check( 'safely fenced: NOT a short closing run', false, CodeFence::is_safely_fenced( "````\na\n```\nb\n```` and ```\nc\n```" ) );
check( 'safely fenced: NOT an unclosed block', false, CodeFence::is_safely_fenced( "```\na\nb" ) );
check( 'safely fenced: NOT a single line', false, CodeFence::is_safely_fenced( '```' ) );
check( 'safely fenced: NOT plain text', false, CodeFence::is_safely_fenced( "hello\nworld" ) );
// An info string may not contain a backtick, so this never opened a fence.
check( 'safely fenced: NOT a first line with a later backtick', false, CodeFence::is_safely_fenced( "```a`b\nx\n```" ) );

// ─── MarkdownConverter (needs league/html-to-markdown) ───────────────────────

if ( ! $GLOBALS['sysmda_has_vendor'] ) {
	echo "NOTE: skipping the Markdown conversion tests (vendor/ absent — run `composer install`).\n";
} else {
	$sysmda_conv = new MarkdownConverter();

	// Public-interface characterization for the independently rewritten code
	// converter. This deliberately observes only ElementInterface::getValue()
	// through the real HtmlConverter traversal: it is the API contract the new
	// implementation relies on, and it prevents a library upgrade from silently
	// restoring wrapper-markup extraction.
	$sysmda_characterization = new class() implements ConverterInterface, PreConverterInterface {
		/** @var array<int,array{tag:string,value:string}> */
		public $seen = array();
		/** @var array<int,array{tag:string,children:string[]}> */
		public $before = array();

		public function preConvert( ElementInterface $element ): void {
			if ( 'pre' !== strtolower( $element->getTagName() ) ) {
				return;
			}

			$children = array();
			foreach ( $element->getChildren() as $child ) {
				$children[] = $child->getTagName();
			}

			$this->before[] = array(
				'tag'      => 'pre',
				'children' => $children,
			);
		}

		public function convert( ElementInterface $element ): string {
			$tag          = strtolower( $element->getTagName() );
			$this->seen[] = array(
				'tag'   => $tag,
				'value' => $element->getValue(),
			);

			return 'code' === $tag ? 'CHILD{' . $element->getValue() . '}' : 'PARENT{' . $element->getValue() . '}';
		}

		public function getSupportedTags(): array {
			return array( 'code', 'pre' );
		}
	};
	$sysmda_characterization_html = new HtmlConverter( array( 'strip_tags' => true ) );
	$sysmda_characterization_html->getEnvironment()->addConverter( $sysmda_characterization );

	$sysmda_characterization->seen = array();
	$sysmda_characterization_html->convert( '<code>&lt;x&gt; &amp; "quoted"</code>' );
	check(
		'convert API: code value is decoded text without its wrapper',
		array( array( 'tag' => 'code', 'value' => '<x> & "quoted"' ) ),
		$sysmda_characterization->seen
	);

	$sysmda_characterization->seen = array();
	$sysmda_characterization_html->convert( '<pre>&lt;x&gt; &amp; "quoted"</pre>' );
	check(
		'convert API: bare pre value is decoded text',
		array( array( 'tag' => 'pre', 'value' => '<x> & "quoted"' ) ),
		$sysmda_characterization->seen
	);

	$sysmda_characterization->seen = array();
	$sysmda_characterization->before = array();
	$sysmda_characterization_html->convert( '<pre><code>&lt;x&gt;</code></pre>' );
	check(
		'convert API: one converter sees code before pre and pre receives child Markdown',
		array(
			array( 'tag' => 'code', 'value' => '<x>' ),
			array( 'tag' => 'pre', 'value' => 'CHILD{<x>}' ),
		),
		$sysmda_characterization->seen
	);
	check(
		'convert API: pre-conversion sees the original code child before replacement',
		array( array( 'tag' => 'pre', 'children' => array( 'code' ) ) ),
		$sysmda_characterization->before
	);

	$sysmda_characterization->seen = array();
	$sysmda_characterization_html->convert( '<kbd>x</kbd>' );
	check( 'convert API: registration cannot route an unsupported tag', array(), $sysmda_characterization->seen );

	$sysmda_code_converter = new CodeElementConverter();
	check( 'convert API: one production converter owns code and pre', array( 'code', 'pre' ), $sysmda_code_converter->getSupportedTags() );

	$sysmda_unexpected_element = new class() implements ElementInterface {
		public function isBlock(): bool {
			return false;
		}
		public function isText(): bool {
			return false;
		}
		public function isWhitespace(): bool {
			return false;
		}
		public function getTagName(): string {
			return 'kbd';
		}
		public function getValue(): string {
			return '<literal>';
		}
		public function hasParent(): bool {
			return false;
		}
		public function getParent(): ?ElementInterface {
			return null;
		}
		public function getNextSibling(): ?ElementInterface {
			return null;
		}
		public function getPreviousSibling(): ?ElementInterface {
			return null;
		}
		public function isDescendantOf( $tagNames ): bool {
			return false;
		}
		public function hasChildren(): bool {
			return false;
		}
		public function getChildren(): array {
			return array();
		}
		public function getNext(): ?ElementInterface {
			return null;
		}
		public function getSiblingPosition(): int {
			return 0;
		}
		public function getChildrenAsString(): string {
			return '';
		}
		public function setFinalMarkdown( string $markdown ): void {
		}
		public function getListItemLevel(): int {
			return 0;
		}
		public function getAttribute( string $name ): string {
			return '';
		}
	};
	check( 'convert API: defensive unexpected-tag dispatch preserves the value', '<literal>', $sysmda_code_converter->convert( $sysmda_unexpected_element ) );

	// Tables. Without the library's TableConverter registered, strip_tags glued
	// every cell together ("NamePriceCoffee2") — worse than useless to an LLM.
	check(
		'convert: table becomes a GFM pipe table',
		"| Name | Price |\n|---|---|\n| Coffee | 2 |\n| Tea | 3 |\n",
		$sysmda_conv->convert( '<table><thead><tr><th>Name</th><th>Price</th></tr></thead><tbody><tr><td>Coffee</td><td>2</td></tr><tr><td>Tea</td><td>3</td></tr></tbody></table>' )
	);
	// The library alone still promotes the first row it sees, which is what
	// ContentRenderer::normalize_tables() exists to prevent BEFORE the converter
	// ever runs — see the end-to-end block below. This asserts the converter's
	// own unchanged behaviour, not the output a post gets.
	check(
		'convert: headerless table still tabular',
		"| a | b |\n|---|---|\n| c | d |\n",
		$sysmda_conv->convert( '<table><tr><td>a</td><td>b</td></tr><tr><td>c</td><td>d</td></tr></table>' )
	);

	// ─── Tables end to end: the DOM pass plus the converter ──────────
	//
	// The library converts bottom-up, so a `table` converter sees rows and cells
	// that are already strings: colspan, rowspan and the existence of a header
	// are gone before it is called. Both defects are therefore fixed in the DOM,
	// and both are only visible in the finished Markdown — which is what these
	// assert. Each was reproduced against this exact library version first.
	$sysmda_table_md = static function ( $html ) use ( $sysmda_dom, $sysmda_conv ) {
		return $sysmda_conv->convert( $sysmda_dom( $html ) );
	};

	// WordPress's core/table block writes <thead> only when the header section
	// is populated, and that toggle is off by default — so an ordinary table
	// arrives as <tbody> alone and its first row of DATA was published as the
	// column headings. Rome/3 are values, not headers.
	check(
		'tables: a headerless table keeps its first row as data',
		"|  |  |\n|---|---|\n| Rome | 3 |\n| Milan | 5 |\n",
		$sysmda_table_md( '<table><tbody><tr><td>Rome</td><td>3</td></tr><tr><td>Milan</td><td>5</td></tr></tbody></table>' )
	);

	// The two shapes that already state their header correctly must come out
	// byte-identical to before the pass existed. These are the regression half.
	check(
		'tables: a real thead is untouched',
		"| City | N |\n|---|---|\n| Rome | 3 |\n",
		$sysmda_table_md( '<table><thead><tr><th>City</th><th>N</th></tr></thead><tbody><tr><td>Rome</td><td>3</td></tr></tbody></table>' )
	);
	check(
		'tables: an all-th first row without thead is a header',
		"| City | N |\n|---|---|\n| Rome | 3 |\n",
		$sysmda_table_md( '<table><tbody><tr><th>City</th><th>N</th></tr><tr><td>Rome</td><td>3</td></tr></tbody></table>' )
	);

	// The case a naive "is there a <th> anywhere" test gets wrong, and the
	// reason has_header_row() reads the table's own first row instead: a <th>
	// used as a ROW LABEL is not a header, and such a table has none at all.
	// This fixture is owed by anyone who touches that predicate.
	check(
		'tables: a th used as a row label is not a header row',
		"|  |  |\n|---|---|\n| Rome | 3 |\n| Milan | 5 |\n",
		$sysmda_table_md( '<table><tbody><tr><th>Rome</th><td>3</td></tr><tr><th>Milan</th><td>5</td></tr></tbody></table>' )
	);

	// A colspan produced a row one column short: every later value slid left,
	// under the wrong heading.
	check(
		'tables: a colspan is filled out to the full width',
		"| A | B | C |\n|---|---|---|\n| wide |  | c |\n| a | b | c |\n",
		$sysmda_table_md( '<table><thead><tr><th>A</th><th>B</th><th>C</th></tr></thead><tbody><tr><td colspan="2">wide</td><td>c</td></tr><tr><td>a</td><td>b</td><td>c</td></tr></tbody></table>' )
	);

	// The fixture that matters most, and the one an earlier prototype got wrong
	// by APPENDING the blank cell instead of inserting it at the covered index:
	// the row came out the right width with b2 in column A. Assert the column,
	// never just the width.
	check(
		'tables: a rowspan leaves the next row value in its own column',
		"| A | B |\n|---|---|\n| tall | b1 |\n|  | b2 |\n",
		$sysmda_table_md( '<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td rowspan="2">tall</td><td>b1</td></tr><tr><td>b2</td></tr></tbody></table>' )
	);

	// Caught by Codex on PR #140, and a defect the pass introduced itself: the
	// header check has to run BEFORE the grid is filled. expand_spans() inserts
	// placeholder cells, so a header row carrying a colspan stopped being an
	// all-<th> row the moment it ran — the check then saw a mixed row, decided
	// there was no header, and emitted the real header as a data row under an
	// empty one. Reproduced before fixing.
	check(
		'tables: a header row that carries a colspan is still a header',
		"| Location |  | N |\n|---|---|---|\n| Rome | IT | 3 |\n",
		$sysmda_table_md( '<table><tbody><tr><th colspan="2">Location</th><th>N</th></tr><tr><td>Rome</td><td>IT</td><td>3</td></tr></tbody></table>' )
	);

	// Also Codex on #140: rowspan="0" is VALID HTML meaning "every remaining
	// row of this row group", not a broken value. Coercing it to 1 left the
	// later rows without a placeholder at the covered column — the exact
	// column-shift this pass exists to prevent. colspan="0" is deliberately NOT
	// treated the same way: the standard requires colspan to be above zero, so
	// there it really is broken and reads as 1.
	check(
		'tables: rowspan="0" covers the rest of its row group',
		"| A | B |\n|---|---|\n| tall | b1 |\n|  | b2 |\n|  | b3 |\n",
		$sysmda_table_md( '<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td rowspan="0">tall</td><td>b1</td></tr><tr><td>b2</td></tr><tr><td>b3</td></tr></tbody></table>' )
	);
	check(
		'tables: colspan="0" is a broken value and reads as one column',
		"|  |  |\n|---|---|\n| a | b |\n",
		$sysmda_table_md( '<table><tbody><tr><td colspan="0">a</td><td>b</td></tr></tbody></table>' )
	);

	// A guard is not done until it has been seen to fire: the span attribute is
	// author-supplied and this pass turns it into real DOM nodes.
	$sysmda_absurd = $sysmda_table_md( '<table><tbody><tr><td colspan="99999">x</td></tr><tr><td>a</td></tr></tbody></table>' );
	check(
		'tables: an absurd colspan is clamped',
		ContentRenderer::MAX_TABLE_SPAN,
		substr_count( explode( "\n", trim( $sysmda_absurd ) )[0], '|' ) - 1
	);
	check( 'tables: the clamped row still carries its value', true, false !== strpos( $sysmda_absurd, '| x |' ) );

	// A .//tr query would pull a nested table's rows into its parent's grid.
	// GFM cannot express a nested table at all, so the inner one is flattened
	// into the cell either way — what must hold is that the OUTER table's own
	// first row is still recognised as data.
	check(
		'tables: a nested table does not join its parent grid',
		"|  |  |\n|---|---|\n| outer\\| inner1 \\| inner2 \\| | right |\n|---|---|\n",
		$sysmda_table_md( '<table><tbody><tr><td>outer<table><tbody><tr><td>inner1</td><td>inner2</td></tr></tbody></table></td><td>right</td></tr></tbody></table>' )
	);
	check(
		'convert: pipe inside a cell escaped',
		"| H |\n|---|\n| a\\|b |\n",
		$sysmda_conv->convert( '<table><thead><tr><th>H</th></tr></thead><tbody><tr><td>a|b</td></tr></tbody></table>' )
	);

	// Fenced code must survive byte-for-byte: trailing spaces are meaningful in a
	// Markdown sample and blank-line runs matter in transcripts, diffs and patches.
	check(
		'convert: blank lines inside a fence preserved',
		"```python\na = 1\n\n\n\nb = 2\n```\n",
		$sysmda_conv->convert( "<pre><code class=\"language-python\">a = 1\n\n\n\nb = 2</code></pre>" )
	);
	check(
		'convert: trailing spaces inside a fence preserved',
		"```\na   \nb\n```\n",
		$sysmda_conv->convert( "<pre>a   \nb</pre>" )
	);
	// Outside a fence both rules still apply.
	check(
		'convert: blank lines collapsed outside a fence',
		"a\n\nb\n",
		$sysmda_conv->convert( '<p>a</p><p></p><p></p><p>b</p>' )
	);

	// …and a fence is not always at the left margin. The converter emits
	// `<blockquote><pre>` as "> ```", `<li><pre>` as "- ```" with a four-space
	// body, and the two nest. Matching only `^ {0,3}` missed all of them, so
	// exactly the code that had to survive byte-for-byte was normalized as
	// prose: hard-break spaces trimmed, blank-line runs collapsed.
	$sysmda_nested_code = "x = 1  \n\n\ny = 2  ";

	check(
		'convert: code inside a blockquote preserved',
		"> ```php\n> x = 1  \n> \n> \n> y = 2  \n> ```\n",
		$sysmda_conv->convert( "<blockquote><pre><code class=\"language-php\">{$sysmda_nested_code}</code></pre></blockquote>" )
	);
	check(
		'convert: code inside a list item preserved',
		"- ```php\n    x = 1  \n    \n    \n    y = 2  \n    ```\n",
		$sysmda_conv->convert( "<ul><li><pre><code class=\"language-php\">{$sysmda_nested_code}</code></pre></li></ul>" )
	);
	// Nesting positions the delimiter without indenting it: a second-level list
	// emits "    - ```php", where the four spaces belong to the nested list, not
	// to the fence. Counting them as indentation pushed it past the three-space
	// cap and the whole block fell through to the prose rules.
	check(
		'convert: code inside a nested list preserved',
		"- Outer\n    - ```php\n        x = 1  \n        \n        \n        y = 2  \n        ```\n",
		$sysmda_conv->convert( "<ul><li>Outer<ul><li><pre><code class=\"language-php\">{$sysmda_nested_code}</code></pre></li></ul></li></ul>" )
	);

	check(
		'convert: code inside a nested blockquote preserved',
		"> > ```\n> > x = 1  \n> > \n> > \n> > y = 2  \n> > ```\n",
		$sysmda_conv->convert( "<blockquote><blockquote><pre><code>{$sysmda_nested_code}</code></pre></blockquote></blockquote>" )
	);

	// Accepting a container prefix must not turn ARBITRARY indentation into a
	// delimiter. A sample that itself shows fenced code puts ``` four spaces in,
	// and CommonMark caps a delimiter at three: reading that line as the close
	// ends the fence early and hands the rest of the block to the prose rules.
	//
	// Since 0.38.0 the opening delimiter is also sized to the content, so this
	// block opens with FOUR backticks: the indentation is no longer the only
	// thing keeping the inner ``` from closing it.
	check(
		'convert: indented backticks inside a fence are content',
		"````\nExample:  \n    ```\n    x  \n\n\n    ```\ndone  \n````\n",
		$sysmda_conv->convert( "<pre><code>Example:  \n    ```\n    x  \n\n\n    ```\ndone  </code></pre>" )
	);

	// The fence must still CLOSE, or everything after it would be preserved
	// verbatim and the rest of the document would stop being normalized.
	check(
		'convert: prose after a quoted fence is normalized again',
		"> ```\n> x = 1  \n> ```\n\na\n\nb\n",
		$sysmda_conv->convert( "<blockquote><pre><code>x = 1  </code></pre></blockquote><p>a</p><p></p><p></p><p>b</p>" )
	);

	// Ordinary conversions, pinned so the converter config cannot drift silently.
	check( 'convert: atx heading', "## Title\n", $sysmda_conv->convert( '<h2>Title</h2>' ) );
	check( 'convert: dash list items', "- a\n- b\n", $sysmda_conv->convert( '<ul><li>a</li><li>b</li></ul>' ) );
	check( 'convert: script node removed', "text\n", $sysmda_conv->convert( '<p>text</p><script>evil()</script>' ) );
	check( 'convert: empty input', '', $sysmda_conv->convert( '   ' ) );

	// ── Delimiter safety (0.38.0) ───────────────────────────────────────────
	//
	// The library picks a delimiter without looking at what it wraps, so content
	// carrying that delimiter escaped its own construct. These pin the fix at
	// the point where it matters: the text AFTER the construct must still be
	// prose, which is what a breakout destroys.

	// A code block whose body contains a bare fence. Before the fix the fence
	// closed on the inner ``` and everything from "still code" to the end of
	// the document — the following paragraph and heading included — was
	// re-read as prose and then swallowed by a stray reopening fence.
	check(
		'convert: code containing a bare fence gets a longer delimiter',
		"````\na\n```\nb\n````\n\nAfter.\n\n## Heading\n",
		$sysmda_conv->convert( "<pre><code>a\n```\nb</code></pre><p>After.</p><h2>Heading</h2>" )
	);

	// Escalates: four backticks inside means five outside.
	check(
		'convert: fence grows past the longest run inside',
		"`````\na\n````\nb\n`````\n",
		$sysmda_conv->convert( "<pre><code>a\n````\nb</code></pre>" )
	);

	// The language info string survives the longer fence.
	check(
		'convert: language preserved on a widened fence',
		"````php\n```\n````\n",
		$sysmda_conv->convert( '<pre><code class="language-php">```</code></pre>' )
	);

	// Inline code containing a backtick: one delimiter backtick used to end the
	// span in the middle of the content.
	check(
		'convert: inline code containing a backtick',
		"Run `` git log --format=`%h` `` then stop.\n",
		$sysmda_conv->convert( '<p>Run <code>git log --format=`%h`</code> then stop.</p>' )
	);

	// Content that starts and ends with a backtick needs padding, or the
	// delimiters merge with it.
	check(
		'convert: inline code starting and ending with a backtick',
		"a `` `x` `` b\n",
		$sysmda_conv->convert( '<p>a <code>`x`</code> b</p>' )
	);

	check(
		'convert: ordinary inline code keeps a single backtick',
		"a `x` b\n",
		$sysmda_conv->convert( '<p>a <code>x</code> b</p>' )
	);

	// CommonMark §6.1 turns line endings inside code spans into spaces. It also
	// removes one symmetric boundary space unless the value is all spaces. The
	// renderer must compensate so parsing the Markdown reproduces the intended
	// text instead of concatenating or trimming it.
	check(
		'convert: inline LF becomes one space',
		"a `x y` b\n",
		$sysmda_conv->convert( "<p>a <code>x\ny</code> b</p>" )
	);
	check(
		'convert: inline CRLF becomes one space',
		"a `x y` b\n",
		$sysmda_conv->convert( "<p>a <code>x\r\ny</code> b</p>" )
	);
	check(
		'convert: inline CR becomes one space',
		"a `x y` b\n",
		$sysmda_conv->convert( "<p>a <code>x\ry</code> b</p>" )
	);
	check(
		'convert: symmetric inline spaces survive CommonMark normalization',
		"a `  x  ` b\n",
		$sysmda_conv->convert( '<p>a <code> x </code> b</p>' )
	);
	check(
		'convert: leading-only inline space stays byte-identical',
		"a ` x` b\n",
		$sysmda_conv->convert( '<p>a <code> x</code> b</p>' )
	);
	check(
		'convert: trailing-only inline space stays byte-identical',
		"a `x ` b\n",
		$sysmda_conv->convert( '<p>a <code>x </code> b</p>' )
	);
	check(
		'convert: all-space inline content needs no compensation',
		"a `   ` b\n",
		$sysmda_conv->convert( '<p>a <code>   </code> b</p>' )
	);
	check(
		'convert: empty inline code emits no invalid delimiter pair',
		"a b\n",
		$sysmda_conv->convert( '<p>a <code></code>b</p>' )
	);
	check(
		'convert: inline structure is not changed by the old content trigger',
		"a ``x` y`` b\n",
		$sysmda_conv->convert( '<p>a <code>x` y</code> b</p>' )
	);
	check(
		'convert: nested highlighting contributes decoded text, not markup',
		"`x<y & z`\n",
		$sysmda_conv->convert( '<p><code><span>x</span>&lt;y &amp; z</code></p>' )
	);
	check(
		'convert: inline entities, quotes and non-ASCII decode exactly once',
		"`<>&\"' café`\n",
		$sysmda_conv->convert( '<p><code>&lt;&gt;&amp;&quot;&#039; café</code></p>' )
	);

	// Property-style delimiter corpus: every run length and position gets a
	// delimiter that is strictly longer, without introducing block newlines.
	foreach ( range( 0, 12 ) as $sysmda_run_length ) {
		$sysmda_run = str_repeat( '`', $sysmda_run_length );
		$sysmda_inline_values = 0 === $sysmda_run_length
			? array( 'plain' => 'plain' )
			: array(
				'start'  => $sysmda_run . 'a',
				'middle' => 'a' . $sysmda_run . 'b',
				'end'    => 'a' . $sysmda_run,
			);

		foreach ( $sysmda_inline_values as $sysmda_position => $sysmda_value ) {
			$sysmda_delimiter = str_repeat( '`', $sysmda_run_length + 1 );
			$sysmda_padding   = '`' === $sysmda_value[0] || '`' === substr( $sysmda_value, -1 ) ? ' ' : '';
			$sysmda_expected  = $sysmda_delimiter . $sysmda_padding . $sysmda_value . $sysmda_padding . $sysmda_delimiter . " sentinel\n";

			check(
				"convert property: inline run {$sysmda_run_length} at {$sysmda_position}",
				$sysmda_expected,
				$sysmda_conv->convert( '<p><code>' . $sysmda_value . '</code> sentinel</p>' )
			);
		}
	}

	// A fence typed as prose. Nothing here is code at all, and the paragraph
	// used to open a fence that ran to the end of the document.
	check(
		'convert: a bare fence written as prose is escaped',
		"\\```\n\nRegular paragraph.\n",
		$sysmda_conv->convert( '<p>```</p><p>Regular paragraph.</p>' )
	);

	check(
		'convert: a fence with an info string written as prose is escaped',
		"\\```php\n\nRegular paragraph.\n",
		$sysmda_conv->convert( '<p>```php</p><p>Regular paragraph.</p>' )
	);

	// …but an inline code span whose delimiter happens to be three backticks
	// must NOT be escaped: its closing run puts a backtick later on the line,
	// which is exactly what tells the two cases apart.
	check(
		'convert: an inline span with a long delimiter is left alone',
		"```a``b```\n",
		$sysmda_conv->convert( '<p><code>a``b</code></p>' )
	);

	// ── DOM pass + converter, end to end ────────────────────────────────────
	//
	// The separation fixes live in the DOM pass and only pay off once the
	// converter has run, so the two are pinned together: asserting the HTML
	// alone would not have caught a converter that glues the pieces back.
	// ─── escape_inline(): a text value stays text (0.46.1) ──────────────────
	//
	// The ACF subtitle was emitted raw between `*` delimiters, so a value
	// carrying Markdown punctuation was parsed rather than read: the single
	// emphasized line `A *literal* marker` came out as `*A *literal* marker*`,
	// which is three runs of emphasis and not the subtitle at all.
	$sysmda_inline = static function ( $text ) use ( $sysmda_conv ) {
		return '*' . $sysmda_conv->escape_inline( $text ) . '*';
	};

	check( 'inline: asterisks stay literal', '*A \*literal\* marker*', $sysmda_inline( 'A *literal* marker' ) );
	check( 'inline: underscores stay literal', '*Snake\_case\_name*', $sysmda_inline( 'Snake_case_name' ) );
	check( 'inline: backslash is doubled', '*Back\\\\slash*', $sysmda_inline( 'Back\\slash' ) );
	check( 'inline: brackets stay literal', '*Ends with \[brackets\]*', $sysmda_inline( 'Ends with [brackets]' ) );
	check( 'inline: a leading hash is not a heading', '*\# not a heading*', $sysmda_inline( '# not a heading' ) );
	// Unicode is not punctuation and must survive untouched.
	check( 'inline: unicode passes through', '*Perché è così — davvero*', $sysmda_inline( 'Perché è così — davvero' ) );
	// The library's emphasis converter tests its value with `! trim( $value )`,
	// so a subtitle of exactly "0" is falsy and comes back with the delimiters
	// dropped. That is why the caller adds them and this method does not.
	check( 'inline: the string 0 keeps its delimiters', '*0*', $sysmda_inline( '0' ) );
	check( 'inline: an empty value stays empty', '', $sysmda_conv->escape_inline( '' ) );
	// A newline in a text field would otherwise put the second line at the start
	// of a line, where Markdown reads block punctuation.
	check( 'inline: newlines collapse to a space', '*Line one Line two*', $sysmda_inline( "Line one\nLine two" ) );
	// Characterization, not an endorsement: `&` and a backtick pair behave here
	// exactly as they do in the body, because the rule applied is the library's
	// own. A second, stricter copy of it for subtitles alone is the drift this
	// method exists to avoid.
	check( 'inline: entities match body behaviour', '*Tom &amp; Jerry*', $sysmda_inline( 'Tom & Jerry' ) );
	check( 'inline: backticks match body behaviour', '*A `span` sample*', $sysmda_inline( 'A `span` sample' ) );
	// An invalid UTF-8 byte costs that byte and nothing else. htmlspecialchars()
	// returns an empty string for such a value, so without ENT_SUBSTITUTE the
	// whole subtitle would disappear over one bad character.
	check( 'inline: an invalid byte does not empty the value', true, false !== strpos( $sysmda_conv->escape_inline( "Caf\xe9 latte" ), 'latte' ) );

	// And the same through the ACF integration, which is where it reaches a
	// document. build_preamble() reads its keys from filters and its values from
	// get_field(), so both are driven from the fixtures.
	$sysmda_acf = new AcfIntegration( $sysmda_conv, $sysmda_renderer );
	$GLOBALS['sysmda_test_filters']['sysmda_acf_subtitle_key'] = 'subtitle';
	$GLOBALS['sysmda_test_fields'][77]['subtitle']             = 'A *literal* marker';
	$sysmda_acf_post     = new WP_Post( array( 'ID' => 77 ) );
	$sysmda_acf_preamble = $sysmda_acf->build_preamble( '', $sysmda_acf_post );

	check( 'acf: subtitle punctuation is escaped in the preamble', "*A \*literal\* marker*\n\n", $sysmda_acf_preamble );

	$GLOBALS['sysmda_test_fields'][77]['subtitle'] = '0';
	check( 'acf: a subtitle of "0" is still emitted', "*0*\n\n", $sysmda_acf->build_preamble( '', $sysmda_acf_post ) );

	$GLOBALS['sysmda_test_fields'][77]['subtitle'] = '   ';
	check( 'acf: a blank subtitle emits nothing', '', $sysmda_acf->build_preamble( '', $sysmda_acf_post ) );

	unset( $GLOBALS['sysmda_test_filters']['sysmda_acf_subtitle_key'] );
	unset( $GLOBALS['sysmda_test_fields'][77] );

	$sysmda_e2e = static function ( $html ) use ( $sysmda_dom, $sysmda_conv ) {
		return $sysmda_conv->convert( $sysmda_dom( $html ) );
	};

	check(
		'e2e: captioned image separates from its caption',
		"![Alt](https://example.com/a.png)\n\nMy caption\n",
		$sysmda_e2e( '<figure class="wp-block-image"><img src="/a.png" alt="Alt"/><figcaption>My caption</figcaption></figure>' )
	);

	check(
		'e2e: details renders as a bold lead-in plus its body',
		"**More**\n\nHidden body\n",
		$sysmda_e2e( '<details class="wp-block-details"><summary>More</summary><p>Hidden body</p></details>' )
	);

	// The whole point of the embed pass: the address survives the conversion.
	// Text equal to the target makes the library emit an autolink, which is
	// unambiguous in every Markdown dialect (a bare URL is not).
	check(
		'e2e: embedded video converts to an autolink',
		"<https://player.vimeo.com/video/123>\n",
		$sysmda_e2e( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper"><iframe src="https://player.vimeo.com/video/123"></iframe></div></figure>' )
	);


	check(
		'e2e: embed caption follows the link as prose',
		"<https://example.com/v/1>\n\nMy caption\n",
		$sysmda_e2e( '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/v/1</div><figcaption>My caption</figcaption></figure>' )
	);

	// ─── A text custom field stays text (0.47.1) ──────────────────────────
	//
	// Values used to be wrapped in a `<div>`, and the conversion library escapes
	// a text node only when its parent is NOT a div — so a field containing
	// Markdown punctuation was published with that punctuation live, and a
	// reader saw `A *literal* marker` as one italic word. Caught on staging, and
	// the same defect the ACF subtitle had one release earlier.
	$sysmda_appended_e2e = static function ( $appended ) use ( $sysmda_adapter_renderer, $sysmda_appended_classic_post, $sysmda_conv ) {
		$GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] = $appended;
		$out = $sysmda_conv->convert( $sysmda_adapter_renderer->render( $sysmda_appended_classic_post ) );
		unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_appended_html'] );
		return $out;
	};

	check(
		'appended text: Markdown punctuation is escaped',
		"Classic body.\n\nA \\*literal\\* marker\n",
		$sysmda_appended_e2e( MetaFields::emit( array( 'A *literal* marker' ) ) )
	);
	check(
		'appended text: underscores and brackets too',
		"Classic body.\n\nSnake\\_case and \\[brackets\\]\n",
		$sysmda_appended_e2e( MetaFields::emit( array( 'Snake_case and [brackets]' ) ) )
	);
	// Two text values are two paragraphs, not one run-on line.
	check(
		'appended text: separate values stay separate',
		"Classic body.\n\nFirst value\n\nSecond value\n",
		$sysmda_appended_e2e( MetaFields::emit( array( 'First value', 'Second value' ) ) )
	);
	// A WYSIWYG value is markup and must not be re-wrapped or escaped away.
	// Codex read the mixed case as an escaping regression on PR #108. It is not:
	// escaping depends on the text node's parent not being a `div`, and at root
	// level there is no div — with or without wpautop. Pinned so the claim is not
	// re-derived from the code by the next reader.
	check(
		'appended mixed: text is still escaped beside a block sibling',
		"Classic body.\n\nA \\*literal\\* marker\n\nBlock content.\n",
		$sysmda_appended_e2e( "A *literal* marker\n\n<p>Block content.</p>" )
	);

	check(
		'appended markup: a WYSIWYG value converts normally',
		"Classic body.\n\nText with a [link](https://example.com/x).\n\n- One\n",
		$sysmda_appended_e2e( MetaFields::emit( array( '<p>Text with a <a href="https://example.com/x">link</a>.</p><ul><li>One</li></ul>' ) ) )
	);

	// The point of naming empty anchors: the link arrives with a name instead of
	// `[](url "Name")`, which is what a stretched-link card used to convert to.
	check(
		'e2e: overlay anchor converts to a named link',
		"[The Name](https://example.com/x)\n",
		$sysmda_e2e( '<a href="https://example.com/x" title="The Name"></a>' )
	);
	check(
		'e2e: nameless overlay anchor is not invented a name',
		"[](https://example.com/x)\n",
		$sysmda_e2e( '<a href="https://example.com/x"></a>' )
	);
	// The whole defect end to end (0.46.1): the anchor is filled with a
	// non-breaking space, the naming pass did not select it, and the converter
	// trimmed the character away — leaving exactly the unnamed link the pass
	// exists to prevent, with the name sitting in the link title.
	check(
		'e2e: nbsp-filled overlay anchor converts to a named link',
		"[The Name](https://example.com/x)\n",
		$sysmda_e2e( '<a href="https://example.com/x" title="The Name">&nbsp;</a>' )
	);
	// The real shape, as a link-preview plugin renders it on a live site: the
	// card's heading and summary stay where they are, and the address arrives
	// carrying the name instead of `[](url "Target Post Title")`.
	check(
		'e2e: a link-preview card links its title',
		"[Target Post Title](https://example.com/target/)![](https://example.com/img.jpg)\n\nTarget Post Title\n\nA short summary of the target post.\n",
		$sysmda_e2e( '<div class="vlp-link-container vlp-layout-basic"><a href="https://example.com/target/" class="vlp-link" title="Target Post Title"></a><div class="vlp-layout-zone-side"><div class="vlp-link-image"><img src="/img.jpg" class="attachment-150x999" alt="" /></div></div><div class="vlp-layout-zone-main"><div class="vlp-link-title">Target Post Title</div><div class="vlp-link-summary">A short summary of the target post.</div></div></div>' )
	);

	// The link replacing a frame is a paragraph, not a bare anchor: emitted
	// flush against its inline siblings it came out as
	// "<https://…>Watch the video" on one line.
	check(
		'e2e: framed embed beside text keeps both, separated',
		"<https://player.example.com/v/1>\n\nWatch the video\n",
		$sysmda_e2e( '<figure class="wp-block-embed"><div><iframe src="https://player.example.com/v/1"></iframe><span>Watch the video</span></div></figure>' )
	);

	// The whole point of the fence fix, stated as the property that matters:
	// text that followed the code block is still text.
	check(
		'e2e: a code sample showing a fence does not swallow the article',
		"````\nSee:\n```\nx\n```\n````\n\nThe article continues here.\n",
		$sysmda_e2e( "<pre><code>See:\n```\nx\n```</code></pre><p>The article continues here.</p>" )
	);

	// ── Unnormalized <pre> reaching the converter ───────────────────────────
	//
	// process_dom() gives every <pre> a <code> child, so CodeElementConverter
	// normally builds the child fence and the parent passes it through. A bare
	// <pre> still gets here two ways: the documented
	// `sysmda_markdown_rendered_html` filter runs after process_dom(), and
	// process_dom() returns its input unchanged on a parse failure. These use
	// convert() directly, which is exactly that situation.

	// Reported on PR #65. Text that merely begins and ends with a backtick is
	// not an already-converted block, and passing it through unfenced let its
	// interior ``` swallow the rest of the document.
	check(
		'convert: bare <pre> bounded by backticks is fenced, not passed through',
		"````\n`a\n```\nb`\n````\n\nAfter.\n",
		$sysmda_conv->convert( "<pre>`a\n```\nb`</pre><p>After.</p>" )
	);
	check(
		'convert: bare pre text that is a valid fence remains literal content',
		"````\n```\nx\n```\n````\n\nAfter.\n",
		$sysmda_conv->convert( "<pre>```\nx\n```</pre><p>After.</p>" )
	);
	check(
		'convert: pre-conversion provenance is consumed per element',
		"```\na\n```\n\n\n````\n```\nb\n```\n````\n",
		$sysmda_conv->convert( "<pre><code>a</code></pre><pre>```\nb\n```</pre>" )
	);

	// A <pre> holding two <code> children has a code child but is still not one
	// self-contained block, so the child-presence test would not have caught it.
	check(
		'convert: <pre> with two code children is fenced as a whole',
		"`````\n````\na\n```\nb\n```` and ```\nc\n```\n`````\n\nAfter.\n",
		$sysmda_conv->convert( "<pre><code>a\n```\nb</code> and <code>c</code></pre><p>After.</p>" )
	);

	// …and the ordinary shape must NOT pick up a second fence.
	check(
		'convert: an already-fenced block is not double-fenced',
		"```php\necho 1;\n```\n",
		$sysmda_conv->convert( '<pre><code class="language-php">echo 1;</code></pre>' )
	);
	check(
		'convert: a widened fence passes through untouched',
		"````\na\n```\nb\n````\n",
		$sysmda_conv->convert( "<pre><code>a\n```\nb</code></pre>" )
	);

	check(
		'convert: unclosed fenced text is wrapped by a wider fence',
		"````\n```\na\n````\n\nAfter.\n",
		$sysmda_conv->convert( "<pre>```\na</pre><p>After.</p>" )
	);
	check(
		'convert: an invalid backtick info string is wrapped, not passed through',
		"````\n```a`b\nx\n```\n````\n\nAfter.\n",
		$sysmda_conv->convert( "<pre>```a`b\nx\n```</pre><p>After.</p>" )
	);
	check(
		'convert: a short closing run is wrapped as literal preformatted text',
		"`````\n````\na\n```\n`````\n\nAfter.\n",
		$sysmda_conv->convert( "<pre>````\na\n```</pre><p>After.</p>" )
	);
	check( 'convert: bare empty pre is structurally empty', "```\n```\n", $sysmda_conv->convert( '<pre></pre>' ) );
	check(
		'convert: block highlighting contributes decoded text, not markup',
		"```\nx<y & z\n```\n",
		$sysmda_conv->convert( '<pre><span>x</span>&lt;y &amp; z</pre>' )
	);

	// Block boundaries preserve meaningful newlines but do not manufacture a
	// blank line before the closing fence when the source already ends in LF.
	check( 'convert: empty code block is structurally empty', "```\n```\n", $sysmda_conv->convert( '<pre><code></code></pre>' ) );
	check( 'convert: block without final LF gets one separator', "```\nx\n```\n", $sysmda_conv->convert( '<pre><code>x</code></pre>' ) );
	check( 'convert: one final LF gets no extra blank line', "```\nx\n```\n", $sysmda_conv->convert( "<pre><code>x\n</code></pre>" ) );
	check( 'convert: two final LFs preserve one intentional blank line', "```\nx\n\n```\n", $sysmda_conv->convert( "<pre><code>x\n\n</code></pre>" ) );
	check( 'convert: block CRLF normalizes to LF', "```\nx\ny\n```\n", $sysmda_conv->convert( "<pre><code>x\r\ny</code></pre>" ) );

	// Fallback language detection is deliberately conservative and ordered:
	// anchored language-* tokens, then code data attributes, then the parent pre.
	check(
		'convert: anchored language token wins among multiple classes',
		"```php\nx\n```\n",
		$sysmda_conv->convert( '<pre><code class="foo language-php language-js">x</code></pre>' )
	);
	check(
		'convert: code language class precedes its data attributes',
		"```php\nx\n```\n",
		$sysmda_conv->convert( '<pre><code class="language-php" data-language="js">x</code></pre>' )
	);
	check(
		'convert: misleading class is not a language token',
		"```\nx\n```\n",
		$sysmda_conv->convert( '<pre><code class="notlanguage-php">x</code></pre>' )
	);
	check(
		'convert: empty language token emits no info string',
		"```\nx\n```\n",
		$sysmda_conv->convert( '<pre><code class="language-">x</code></pre>' )
	);
	check(
		'convert: code data-language precedes code data-lang',
		"```php\nx\n```\n",
		$sysmda_conv->convert( '<pre><code data-language="php" data-lang="js">x</code></pre>' )
	);
	check(
		'convert: code data-lang is accepted when data-language is absent',
		"```js\nx\n```\n",
		$sysmda_conv->convert( '<pre><code data-lang="js">x</code></pre>' )
	);
	check(
		'convert: code data language precedes the parent pre language',
		"```php\nx\n```\n",
		$sysmda_conv->convert( '<pre class="language-ruby"><code data-language="php">x</code></pre>' )
	);
	check(
		'convert: parent pre language is used on the fallback path',
		"```ruby\nx\n```\n",
		$sysmda_conv->convert( '<pre class="foo language-ruby"><code>x</code></pre>' )
	);
	check(
		'convert: bare pre data language is sanitized',
		"```cpp\nx\n```\n",
		$sysmda_conv->convert( '<pre data-language="c`pp"><span>x</span></pre>' )
	);

	// Property-style block corpus: the outer delimiter always clears the longest
	// internal run and a sentinel paragraph remains outside the construct.
	foreach ( range( 0, 12 ) as $sysmda_run_length ) {
		$sysmda_run = str_repeat( '`', $sysmda_run_length );
		$sysmda_block_values = 0 === $sysmda_run_length
			? array( 'plain' => 'plain' )
			: array(
				'start'    => $sysmda_run . 'a',
				'middle'   => 'a' . $sysmda_run . 'b',
				'end'      => 'a' . $sysmda_run,
				'own-line' => "a\n" . $sysmda_run . "\nb",
			);

		foreach ( $sysmda_block_values as $sysmda_position => $sysmda_value ) {
			$sysmda_delimiter = str_repeat( '`', max( 3, $sysmda_run_length + 1 ) );
			$sysmda_expected  = $sysmda_delimiter . "\n" . $sysmda_value . "\n" . $sysmda_delimiter . "\n\nSentinel.\n";

			check(
				"convert property: block run {$sysmda_run_length} at {$sysmda_position}",
				$sysmda_expected,
				$sysmda_conv->convert( '<pre><code>' . $sysmda_value . '</code></pre><p>Sentinel.</p>' )
			);
		}
	}

	// ─── SafeImageConverter / SafeLinkConverter (markdown-fidelity-plan.md,
	// Phase 1 -- private companion repository) ─────────────────────────────
	//
	// The library interpolates `alt`, `src`, `title` and `href` into Markdown
	// syntax with no escaping at all, so a value carrying the delimiter it
	// sits inside corrupted the rest of the document -- the same defect
	// family 0.46.1 and 0.47.1 each fixed once already for a hand-placed
	// value (an ACF subtitle, a custom-field value).
	//
	// $sysmda_bs is one literal backslash, used below to build every escaped
	// expectation by concatenation rather than by hand-counting backslashes
	// inside a string literal -- the classic place to get a test itself wrong.

	check( 'convert API: image converter owns img', array( 'img' ), ( new SafeImageConverter( $sysmda_conv ) )->getSupportedTags() );
	check( 'convert API: link converter owns a', array( 'a' ), ( new SafeLinkConverter() )->getSupportedTags() );

	$sysmda_bs = '\\';

	// escape_link_title(): a quoted Markdown link title is not inline document
	// text -- only `\` and `"` are escaped, and `\` first, so the backslash
	// this method itself adds in front of a quote is never re-escaped by the
	// second pass.
	$sysmda_title_escaped = 'He said ' . $sysmda_bs . '"hi' . $sysmda_bs . '"';
	check( 'escape_link_title: quote and backslash escaped', $sysmda_title_escaped, MarkdownConverter::escape_link_title( 'He said "hi"' ) );
	check( 'escape_link_title: a lone backslash is doubled', $sysmda_bs . $sysmda_bs . 'slash', MarkdownConverter::escape_link_title( $sysmda_bs . 'slash' ) );
	check(
		'escape_link_title: order matters -- a backslash immediately before a quote is not re-escaped',
		$sysmda_bs . $sysmda_bs . $sysmda_bs . '"',
		MarkdownConverter::escape_link_title( $sysmda_bs . '"' )
	);
	check( 'escape_link_title: an empty title stays empty', '', MarkdownConverter::escape_link_title( '' ) );

	// wrap_destination(): whitespace or a parenthesis triggers the <...>
	// wrapper; a lone angle bracket does not (CommonMark's unbracketed
	// destination form already allows one), but is percent-encoded once a
	// wrapper is needed anyway, so it cannot close the wrapper from within.
	check( 'wrap_destination: an ordinary destination is unchanged', 'https://example.com/my-post/', MarkdownConverter::wrap_destination( 'https://example.com/my-post/' ) );
	check( 'wrap_destination: whitespace triggers the wrapper', '<https://example.com/my file.png>', MarkdownConverter::wrap_destination( 'https://example.com/my file.png' ) );
	check( 'wrap_destination: a parenthesis triggers the wrapper', '<https://example.com/a)b>', MarkdownConverter::wrap_destination( 'https://example.com/a)b' ) );
	check( 'wrap_destination: a lone angle bracket does not trigger wrapping', 'https://example.com/<a>', MarkdownConverter::wrap_destination( 'https://example.com/<a>' ) );
	check(
		'wrap_destination: angle brackets are percent-encoded once a wrapper is needed',
		'<https://example.com/%3Ca%3E b>',
		MarkdownConverter::wrap_destination( 'https://example.com/<a> b' )
	);

	// End to end, through the real HtmlConverter: the same fixes, exercised
	// via convert() rather than the static helpers directly.
	check(
		'convert: image alt is escaped like any other text node',
		'![Note' . $sysmda_bs . '] end](https://example.com/a.png)' . "\n",
		$sysmda_conv->convert( '<img src="https://example.com/a.png" alt="Note] end">' )
	);
	check(
		'convert: an alt of exactly "0" is not falsy and survives',
		"![0](https://example.com/a.png)\n",
		$sysmda_conv->convert( '<img src="https://example.com/a.png" alt="0">' )
	);
	check(
		'convert: an image title is escaped instead of interpolated raw',
		'![x](https://example.com/a.png "' . $sysmda_title_escaped . '")' . "\n",
		$sysmda_conv->convert( '<img src="https://example.com/a.png" alt="x" title="He said &quot;hi&quot;">' )
	);
	check(
		'convert: a link title is escaped instead of interpolated raw',
		'[text](https://example.com/x "' . $sysmda_title_escaped . '")' . "\n",
		$sysmda_conv->convert( '<a href="https://example.com/x" title="He said &quot;hi&quot;">text</a>' )
	);
	check(
		'convert: image destination with a space is wrapped',
		"![x](<https://example.com/my file.png>)\n",
		$sysmda_conv->convert( '<img src="https://example.com/my file.png" alt="x">' )
	);
	check(
		'convert: link destination with a space is wrapped',
		"[text](<https://example.com/my file.png>)\n",
		$sysmda_conv->convert( '<a href="https://example.com/my file.png">text</a>' )
	);
	check(
		'convert: link destination with a parenthesis is wrapped',
		"[text](<https://example.com/a)b>)\n",
		$sysmda_conv->convert( '<a href="https://example.com/a)b">text</a>' )
	);
	check(
		'convert: ordinary destinations stay byte-identical to the library\'s own output',
		"![x](https://example.com/a.png)\n",
		$sysmda_conv->convert( '<img src="https://example.com/a.png" alt="x">' )
	);

	// The autolink and mailto-autolink branches never reach the destination
	// wrapper or the title escaper -- checked here as a regression, not
	// because either fix was expected to touch them.
	check(
		'convert: an autolink is unaffected',
		"<https://example.com/x>\n",
		$sysmda_conv->convert( '<a href="https://example.com/x">https://example.com/x</a>' )
	);
	check(
		'convert: a mailto autolink is unaffected',
		"<a@example.com>\n",
		$sysmda_conv->convert( '<a href="mailto:a@example.com">a@example.com</a>' )
	);

	// Composition with the table pipe escaping: the alt's "]" is escaped
	// first (SafeImageConverter, bottom-up), the cell's "|" is escaped second
	// (TableConverter, over the whole already-converted cell value).
	check(
		'convert: escaped image alt composes with the table\'s pipe escaping',
		'| ![A ' . $sysmda_bs . '| B' . $sysmda_bs . ']]' . "(https://example.com/a.png) |\n|---|\n",
		$sysmda_conv->convert( '<table><tr><td><img src="https://example.com/a.png" alt="A | B]"></td></tr></table>' )
	);

	// name_empty_links() consumes the title as TEXT and removes the attribute
	// before this converter ever sees it, so the quote never reaches the raw
	// title-interpolation path the fix above exists for.
	check(
		'e2e: an empty anchor named from a quoted title is not corrupted',
		'[Say "hi"](https://example.com/x)' . "\n",
		$sysmda_e2e( '<a href="https://example.com/x" title="Say &quot;hi&quot;"></a>' )
	);

	// ─── Two findings from Codex's review of PR #133, both fixed before merge ──

	// wrap_destination(): CommonMark's bracketed destination form forbids a
	// line ending just as strictly as an unescaped `<`/`>` -- the `\s` trigger
	// this method already tests matches a CR/LF too, but the encoding step
	// used to leave one sitting literally inside the wrapper.
	check(
		'wrap_destination: an internal LF is percent-encoded, not left literal',
		'<https://example.com/a%0Ab>',
		MarkdownConverter::wrap_destination( "https://example.com/a\nb" )
	);
	check(
		'wrap_destination: an internal CRLF is percent-encoded as one unit',
		'<https://example.com/a%0D%0Ab>',
		MarkdownConverter::wrap_destination( "https://example.com/a\r\nb" )
	);
	check(
		'wrap_destination: a line ending composes with angle-bracket encoding',
		'<https://example.com/%3Ca%3E%0Ab>',
		MarkdownConverter::wrap_destination( "https://example.com/<a>\nb" )
	);

	// is_valid_autolink() (SafeLinkConverter, private): the library's own
	// isValidAutolink() regex has no end anchor, so an href/text pair equal
	// to "https://example.com/my file" was reported valid on the strength of
	// its "https://example.com/my" prefix alone, and emitted as a bare
	// `<https://example.com/my file>` autolink -- a construct CommonMark
	// forbids from containing whitespace at all, unlike the bracketed
	// destination form wrap_destination() produces. Fixed by requiring the
	// match to consume the whole string; the pair now takes the wrapped-
	// destination branch instead, which is what this fixture proves.
	check(
		'convert: an href/text pair with a space is wrapped, not emitted as a broken autolink',
		'[https://example.com/my file](<https://example.com/my file>)' . "\n",
		$sysmda_conv->convert( '<a href="https://example.com/my file">https://example.com/my file</a>' )
	);
	// A genuine autolink candidate (no space, no disallowed character) is
	// completely unaffected by the stricter gate.
	check(
		'convert: a genuine autolink is unaffected by the stricter gate',
		"<https://example.com/x>\n",
		$sysmda_conv->convert( '<a href="https://example.com/x">https://example.com/x</a>' )
	);
}

// ─── LiteSpeedCompat::update (read-modify-write on a real file) ──────────────

// The pure string helpers above are the interesting logic, but the file path has
// its own failure modes (wrong fopen mode truncating before the read, a lock that
// is never released, a backup that clobbers itself). Exercised on a temp file:
// no WordPress needed, and it catches the kind of typo that only shows up on a
// live site's .htaccess — the one file whose breakage takes a site down.
$sysmda_update = sysmda_reflection_method( LiteSpeedCompat::class, 'update' );

$sysmda_tmp_dir  = sys_get_temp_dir() . '/sysmda-tests-' . getmypid();
@mkdir( $sysmda_tmp_dir, 0777, true );
$sysmda_htaccess = $sysmda_tmp_dir . '/.htaccess';
$sysmda_bak      = $sysmda_htaccess . '.sysmda-bak';

$sysmda_reset_htaccess = static function ( $contents ) use ( $sysmda_htaccess, $sysmda_bak ) {
	file_put_contents( $sysmda_htaccess, $contents );
	if ( file_exists( $sysmda_bak ) ) {
		unlink( $sysmda_bak );
	}
};

// Existing content must survive the open: 'w' modes would truncate before the
// transform ever sees it, silently wiping every other plugin's rules.
$sysmda_wp_rules = "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n";
$sysmda_reset_htaccess( $sysmda_wp_rules );
$sysmda_update->invoke( null, $sysmda_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) );
$sysmda_after_add = (string) file_get_contents( $sysmda_htaccess );

check( 'update: existing content preserved', true, false !== strpos( $sysmda_after_add, '# BEGIN WordPress' ) );
check( 'update: block written', true, LiteSpeedCompat::block_is_before_wordpress( $sysmda_after_add ) );
check( 'update: matches prepend_rules exactly', LiteSpeedCompat::prepend_rules( $sysmda_wp_rules ), $sysmda_after_add );
check( 'update: backup taken', $sysmda_wp_rules, (string) file_get_contents( $sysmda_bak ) );

// Idempotent: a second run changes nothing and still reports success.
check( 'update: second run is a no-op', true, (bool) $sysmda_update->invoke( null, $sysmda_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) ) );
check( 'update: contents unchanged by the no-op', $sysmda_after_add, (string) file_get_contents( $sysmda_htaccess ) );

// Removal leaves the rest of the file intact.
$sysmda_update->invoke( null, $sysmda_htaccess, array( LiteSpeedCompat::class, 'strip_rules' ) );
check( 'update: removal restores the original', $sysmda_wp_rules, (string) file_get_contents( $sysmda_htaccess ) );

// The backup is a one-time snapshot of the pre-plugin state, never overwritten
// by a later write (which would replace it with our own block).
check( 'update: backup not overwritten', $sysmda_wp_rules, (string) file_get_contents( $sysmda_bak ) );

// A missing file is created rather than failing.
unlink( $sysmda_htaccess );
unlink( $sysmda_bak );
check( 'update: creates a missing file', true, (bool) $sysmda_update->invoke( null, $sysmda_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) ) );
check( 'update: created file holds the block', true, LiteSpeedCompat::block_is_before_wordpress( (string) file_get_contents( $sysmda_htaccess ) ) );
check( 'update: no backup for a file that did not exist', false, file_exists( $sysmda_bak ) );

// Cleanup, doubling as a weak check that nothing holds the file open. Weak on
// purpose: PHP frees the handle when it goes out of scope, so a missing
// release() would still pass here — the reason release() is called explicitly is
// to unlock deterministically rather than at the mercy of refcounting. The two
// consecutive update() calls above are the real guard: a lock left held would
// make the second one block on flock and hang the suite.
check( 'update: file removable after the write', true, unlink( $sysmda_htaccess ) );
@rmdir( $sysmda_tmp_dir );

// ─── LiteSpeedCompat::update (rollback when the write fails) ─────────────────

// The write is truncate-then-rewrite, so the file is empty for an instant. If
// the write then fails (a full disk, an I/O error) or falls short, the site is
// left with a broken .htaccess: dead permalinks or a 500 from a rule cut in
// half. Simulated with a stream wrapper whose writes can be made to fail, since
// a real ENOSPC is not reproducible in a test suite.
class Sysmda_Test_Stream {
	/** @var array<string,string> Contents of every path opened through the wrapper. */
	public static $data = array();
	/** @var int How many of the next write calls must fail. */
	public static $fail_writes = 0;
	/** @var bool Whether the first failing call writes half the payload first. */
	public static $partial = false;
	/** @var int Reads to serve before failing; negative never fails. */
	public static $fail_read_after = -1;

	/** @var resource|null Set by PHP on the wrapper instance. */
	public $context;
	private $path = '';
	private $pos  = 0;

	public function stream_open( $path, $mode, $options, &$opened_path ) {
		$this->path = $path;
		if ( ! isset( self::$data[ $path ] ) || false !== strpos( $mode, 'w' ) ) {
			self::$data[ $path ] = '';
		}
		$this->pos = 0;
		return true;
	}

	public function stream_read( $count ) {
		if ( self::$fail_read_after >= 0 && false === strpos( $this->path, '.sysmda-bak' ) ) {
			if ( 0 === self::$fail_read_after ) {
				return false;
			}
			--self::$fail_read_after;
		}

		$chunk      = substr( self::$data[ $this->path ], $this->pos, $count );
		$this->pos += strlen( $chunk );
		return $chunk;
	}

	public function stream_write( $data ) {
		// Only the file under test fails: the .sysmda-bak snapshot is written
		// through the same wrapper and would otherwise absorb the failure.
		if ( self::$fail_writes > 0 && false === strpos( $this->path, '.sysmda-bak' ) ) {
			--self::$fail_writes;
			if ( ! self::$partial ) {
				return 0; // Nothing could be written at all.
			}
			self::$partial = false;
			$data          = substr( $data, 0, (int) ( strlen( $data ) / 2 ) );
		}

		self::$data[ $this->path ] = substr_replace( self::$data[ $this->path ], $data, $this->pos, strlen( $data ) );
		$this->pos                += strlen( $data );
		return strlen( $data );
	}

	public function stream_truncate( $size ) {
		self::$data[ $this->path ] = substr( str_pad( self::$data[ $this->path ], $size, "\0" ), 0, $size );
		return true;
	}

	public function stream_seek( $offset, $whence = SEEK_SET ) {
		$base = SEEK_CUR === $whence ? $this->pos : ( SEEK_END === $whence ? strlen( self::$data[ $this->path ] ) : 0 );
		if ( $base + $offset < 0 ) {
			return false;
		}
		$this->pos = $base + $offset;
		return true;
	}

	public function stream_tell() {
		return $this->pos;
	}

	public function stream_eof() {
		return $this->pos >= strlen( self::$data[ $this->path ] );
	}

	public function stream_lock( $operation ) {
		return true;
	}

	public function stream_flush() {
		return true;
	}

	public function stream_stat() {
		return array( 'size' => strlen( self::$data[ $this->path ] ) );
	}

	public function url_stat( $path, $flags ) {
		return isset( self::$data[ $path ] ) ? array( 'size' => strlen( self::$data[ $path ] ) ) : false;
	}

	public function stream_close() {
		return true;
	}
}

stream_wrapper_register( 'sysmdatest', 'Sysmda_Test_Stream' );

$sysmda_fake_htaccess = 'sysmdatest://htaccess';

// Total write failure: the transform is lost, but the previous rules come back.
Sysmda_Test_Stream::$data        = array( $sysmda_fake_htaccess => $sysmda_wp_rules );
Sysmda_Test_Stream::$fail_writes = 1;
Sysmda_Test_Stream::$partial     = false;

check( 'update: failed write reports failure', false, (bool) $sysmda_update->invoke( null, $sysmda_fake_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) ) );
check( 'update: failed write restores the file', $sysmda_wp_rules, Sysmda_Test_Stream::$data[ $sysmda_fake_htaccess ] );

// Short write: fwrite returns a byte count instead of false, so the count has to
// be compared with the payload or half a rule stays on disk reported as success.
Sysmda_Test_Stream::$data        = array( $sysmda_fake_htaccess => $sysmda_wp_rules );
Sysmda_Test_Stream::$fail_writes = 2;
Sysmda_Test_Stream::$partial     = true;

check( 'update: short write reports failure', false, (bool) $sysmda_update->invoke( null, $sysmda_fake_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) ) );
check( 'update: short write restores the file', $sysmda_wp_rules, Sysmda_Test_Stream::$data[ $sysmda_fake_htaccess ] );

// Short write on a file that was empty (or had just been created): the rollback
// must still fire. "Empty is already the prior state" only holds when nothing
// was written — half a directive on disk is a broken .htaccess like any other,
// and truncating back to zero bytes is what undoes it.
Sysmda_Test_Stream::$data        = array( $sysmda_fake_htaccess => '' );
Sysmda_Test_Stream::$fail_writes = 2;
Sysmda_Test_Stream::$partial     = true;

check( 'update: short write on an empty file reports failure', false, (bool) $sysmda_update->invoke( null, $sysmda_fake_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) ) );
check( 'update: short write on an empty file leaves nothing behind', '', Sysmda_Test_Stream::$data[ $sysmda_fake_htaccess ] );

// A read that fails PART WAY THROUGH must abort the whole update. Breaking out
// of the read loop and continuing treats the bytes gathered so far as the whole
// file: the transform runs on a truncation, the backup snapshots it, and the
// overwrite discards everything that was never read. The write-side rollback
// cannot help — the lost remainder never reached the buffer. The payload is
// deliberately larger than one 8 KiB fread() chunk, so the first read succeeds
// and the file is genuinely half-consumed when the second one fails.
$sysmda_big_htaccess              = $sysmda_wp_rules . str_repeat( "# padding\n", 1200 );
Sysmda_Test_Stream::$data         = array( $sysmda_fake_htaccess => $sysmda_big_htaccess );
Sysmda_Test_Stream::$fail_writes  = 0;
Sysmda_Test_Stream::$fail_read_after = 1;

check(
	'update: a read failure reports failure',
	false,
	(bool) $sysmda_update->invoke( null, $sysmda_fake_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) )
);
check(
	'update: a read failure leaves the file untouched',
	$sysmda_big_htaccess,
	Sysmda_Test_Stream::$data[ $sysmda_fake_htaccess ]
);
check(
	'update: a read failure writes no backup',
	false,
	isset( Sysmda_Test_Stream::$data[ $sysmda_fake_htaccess . '.sysmda-bak' ] )
);

Sysmda_Test_Stream::$fail_read_after = -1;

// The successful path must still work through the same wrapper: the rollback
// must not fire when the write went through.
Sysmda_Test_Stream::$data        = array( $sysmda_fake_htaccess => $sysmda_wp_rules );
Sysmda_Test_Stream::$fail_writes = 0;

check( 'update: healthy write reports success', true, (bool) $sysmda_update->invoke( null, $sysmda_fake_htaccess, array( LiteSpeedCompat::class, 'prepend_rules' ) ) );
check( 'update: healthy write applies the transform', LiteSpeedCompat::prepend_rules( $sysmda_wp_rules ), Sysmda_Test_Stream::$data[ $sysmda_fake_htaccess ] );

stream_wrapper_unregister( 'sysmdatest' );

// ─── ShortcodeCleaner: front-end controls never reach the Markdown ─────────

$sysmda_btn_cleaner = new ShortcodeCleaner();
$sysmda_btn_source  = "Intro\n\n[sysmda_md_button]\n\nBody";

check(
	'button exclusion: stripped with the default list',
	"Intro\n\n\n\nBody",
	$sysmda_btn_cleaner->strip( $sysmda_btn_source )
);

// The regression that matters: AdminSettings bridges a saved option that
// REPLACES the defaults, so a site owner who edited the "Excluded shortcodes"
// textarea would otherwise publish the button's HTML inside their .md.
$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_shortcodes'] = array( 'lwptoc' );
check(
	'button exclusion: stripped even when the filter drops it',
	"Intro\n\n\n\nBody",
	$sysmda_btn_cleaner->strip( $sysmda_btn_source )
);
check(
	'button exclusion: the filtered list still applies',
	'a  b',
	$sysmda_btn_cleaner->strip( 'a [lwptoc] b' )
);
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_shortcodes'] );

$sysmda_actions_source = "Intro\n\n[sysmda_md_actions]\n\nBody";
check(
	'actions exclusion: stripped with the default list',
	"Intro\n\n\n\nBody",
	$sysmda_btn_cleaner->strip( $sysmda_actions_source )
);

$GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_shortcodes'] = array( 'lwptoc' );
check(
	'actions exclusion: stripped even when the filter drops it',
	"Intro\n\n\n\nBody",
	$sysmda_btn_cleaner->strip( $sysmda_actions_source )
);
unset( $GLOBALS['sysmda_test_filters']['sysmda_markdown_excluded_shortcodes'] );

// ─── CodeRegions: a code sample is shown, not executed ─────────────────────

/*
 * A transform shaped like the real ones: it rewrites `[tag]` syntax and leaves
 * everything else — HTML comments included — alone. That last part is what
 * makes the masking work, and the fallback test below is what happens when a
 * transform does not honour it.
 */
$sysmda_detag = static function ( string $s ): string {
	return (string) preg_replace( '/\[[a-z0-9_-]+\]/i', 'GONE', $s );
};

check(
	'code regions: the transform runs on ordinary text',
	'before GONE after',
	CodeRegions::protect( 'before [tag] after', $sysmda_detag )
);
check(
	'code regions: a <pre> body is hidden from the transform',
	'GONE <pre>[tag]</pre>',
	CodeRegions::protect( '[tag] <pre>[tag]</pre>', $sysmda_detag )
);
check(
	'code regions: an inline <code> body is hidden too',
	'A <code>[tag]</code> GONE',
	CodeRegions::protect( 'A <code>[tag]</code> [tag]', $sysmda_detag )
);
check(
	'code regions: every region is restored, not just the first',
	'<pre>[one]</pre> GONE <code>[two]</code>',
	CodeRegions::protect( '<pre>[one]</pre> [x] <code>[two]</code>', $sysmda_detag )
);
check(
	'code regions: attributes on the opening tag stay with the hidden region',
	'<pre class="wp-block-code">[tag]</pre>',
	CodeRegions::protect( '<pre class="wp-block-code">[tag]</pre>', $sysmda_detag )
);
check(
	'code regions: content with no code region is transformed normally',
	'GONE and GONE',
	CodeRegions::protect( '[a] and [b]', $sysmda_detag )
);

/*
 * An enclosing shortcode may rewrite, escape or discard the body it is handed,
 * so a placeholder can legitimately fail to come back. The rule is that the
 * transform still runs exactly once: re-running it on the unmasked string to
 * "recover" would expand shortcodes inside the very code sample this class
 * protects, and would repeat every wrapper side effect. Raised by Codex on
 * PR #72 against the first version, which did exactly that.
 */
$sysmda_cr_calls = 0;
$sysmda_eater    = static function ( string $s ) use ( &$sysmda_cr_calls ): string {
	++$sysmda_cr_calls;

	// Stands in for a wrapper that consumed its body.
	return (string) preg_replace( '/sysmda_code_[0-9a-f]+_\d+/', 'EATEN', $s );
};

check(
	'code regions: a consumed placeholder is not recovered by re-running',
	'EATEN',
	CodeRegions::protect( '<pre>[gallery]</pre>', $sysmda_eater )
);
check(
	'code regions: the transform ran exactly once',
	1,
	$sysmda_cr_calls
);

// The realistic way a placeholder gets mangled is a wrapper escaping its body.
// A word-character token survives that, so the region is restored normally
// instead of being lost — which is why the token is not comment-shaped.
check(
	'code regions: an escaping transform still restores the region',
	'&lt;b&gt;x&lt;/b&gt; <pre>[gallery]</pre>',
	CodeRegions::protect(
		'<b>x</b> <pre>[gallery]</pre>',
		static function ( string $s ): string {
			return htmlspecialchars( $s, ENT_NOQUOTES );
		}
	)
);

// ─── ShortcodeCleaner: excluded tags survive inside code samples ───────────

/*
 * The regression this pair exists for. `strip()` runs on the raw source, before
 * anything is rendered, and had no notion of code: an article documenting an
 * excluded shortcode had it deleted from its own example, leaving
 * `echo do_shortcode('');`. Expansion had been protected since 0.38.1; removal
 * had not, so the same rule was applied to one half of the pipeline only.
 * Reproduced on staging before the fix.
 */
$sysmda_code_cleaner = new ShortcodeCleaner();

check(
	'strip: an excluded tag inside <pre><code> is preserved',
	"<pre><code>echo do_shortcode('[contact-form-7 id=\"42\"]');</code></pre>",
	$sysmda_code_cleaner->strip( "<pre><code>echo do_shortcode('[contact-form-7 id=\"42\"]');</code></pre>" )
);
check(
	'strip: an excluded tag inside inline <code> is preserved',
	'Write <code>[lwptoc]</code> to add an index.',
	$sysmda_code_cleaner->strip( 'Write <code>[lwptoc]</code> to add an index.' )
);
check(
	'strip: the same tag outside code is still removed',
	'Before  after',
	$sysmda_code_cleaner->strip( 'Before [contact-form-7 id="42"] after' )
);
check(
	'strip: documented and live occurrences are treated differently in one pass',
	'<code>[lwptoc]</code> shows the index; this one  is real.',
	$sysmda_code_cleaner->strip( '<code>[lwptoc]</code> shows the index; this one [lwptoc] is real.' )
);
check(
	'strip: ez-toc is excluded by default',
	'Index:  end',
	$sysmda_code_cleaner->strip( 'Index: [ez-toc] end' )
);
check(
	'strip: ninja_form is excluded by default',
	'x  y',
	$sysmda_code_cleaner->strip( 'x [ninja_form id=1] y' )
);
check(
	'strip: formidable (the form itself) is excluded by default',
	'x  y',
	$sysmda_code_cleaner->strip( 'x [formidable id=3] y' )
);
// Formidable's other tags display submitted entry data — real content, not
// interface chrome — and are deliberately not on the default list.
check(
	'strip: formidable entry-display tags are NOT excluded by default',
	'x [frm-show-entry id=3] y [formresults id=3] z',
	$sysmda_code_cleaner->strip( 'x [frm-show-entry id=3] y [formresults id=3] z' )
);

/*
 * Code protection reaches ALWAYS_EXCLUDED too, and that is a deliberate
 * narrowing of the 0.34.0 rule rather than a hole in it. That rule exists so a
 * bare `[sysmda_md_button]` left in old content after the feature was removed
 * does not surface as literal text — which still holds, first assertion below.
 * A tag written *inside a code span* is not a leftover, it is an author
 * documenting the shortcode, and this plugin's own settings page presents both
 * tags exactly that way. Stripping it would gut an article about this plugin
 * for the same reason it used to gut one about Contact Form 7.
 *
 * What the rule actually protects is unchanged either way: the shortcode never
 * *renders* into the Markdown, because a masked region is never expanded.
 */
check(
	'strip: a bare interface tag is still removed, wherever it was left',
	'old post x  y',
	$sysmda_code_cleaner->strip( 'old post x [sysmda_md_button] y' )
);
check(
	'strip: an interface tag shown as documentation inside code survives',
	'Add <code>[sysmda_md_actions]</code> to your template.',
	$sysmda_code_cleaner->strip( 'Add <code>[sysmda_md_actions]</code> to your template.' )
);

// ─── AdminSettings: the exclusion textarea adds to the defaults ────────────

/*
 * Replacing them was a trap with no visible symptom: typing one tag into
 * "Excluded shortcodes" silently dropped all five built-in ones, and the only
 * hint was a help text about the empty case. The defaults are a safety list, so
 * they accumulate.
 */
$sysmda_merge = sysmda_reflection_method( AdminSettings::class, 'option_to_merged_list' );
$sysmda_admin = new AdminSettings();

$GLOBALS['sysmda_test_options']['sysmda_excluded_shortcodes'] = "acme_form\nacme_optin";
check(
	'exclusion option: saved lines are added to the defaults, in order',
	array_merge( ShortcodeCleaner::DEFAULT_EXCLUDED, array( 'acme_form', 'acme_optin' ) ),
	$sysmda_merge->invoke( $sysmda_admin, 'sysmda_excluded_shortcodes', ShortcodeCleaner::DEFAULT_EXCLUDED )
);

$GLOBALS['sysmda_test_options']['sysmda_excluded_shortcodes'] = "  \n\nacme_form\n  \n";
check(
	'exclusion option: blank lines and padding are ignored',
	array_merge( ShortcodeCleaner::DEFAULT_EXCLUDED, array( 'acme_form' ) ),
	$sysmda_merge->invoke( $sysmda_admin, 'sysmda_excluded_shortcodes', ShortcodeCleaner::DEFAULT_EXCLUDED )
);

// Re-typing a default is harmless rather than a duplicate entry, which matters
// because the panel shows the defaults right under the box.
$GLOBALS['sysmda_test_options']['sysmda_excluded_shortcodes'] = "lwptoc\nacme_form";
check(
	'exclusion option: a default re-typed by hand is not duplicated',
	array_merge( ShortcodeCleaner::DEFAULT_EXCLUDED, array( 'acme_form' ) ),
	$sysmda_merge->invoke( $sysmda_admin, 'sysmda_excluded_shortcodes', ShortcodeCleaner::DEFAULT_EXCLUDED )
);

$GLOBALS['sysmda_test_options']['sysmda_excluded_shortcodes'] = '';
check(
	'exclusion option: an empty box leaves the defaults exactly as they are',
	ShortcodeCleaner::DEFAULT_EXCLUDED,
	$sysmda_merge->invoke( $sysmda_admin, 'sysmda_excluded_shortcodes', ShortcodeCleaner::DEFAULT_EXCLUDED )
);

// Site code hooking at priority 10 still decides what reaches the closure at
// 20, so a narrowed list stays narrowed: only the textarea is additive.
unset( $GLOBALS['sysmda_test_options']['sysmda_excluded_shortcodes'] );
check(
	'exclusion option: a filter-narrowed list is respected, the box adds to it',
	array( 'lwptoc' ),
	$sysmda_merge->invoke( $sysmda_admin, 'sysmda_excluded_shortcodes', array( 'lwptoc' ) )
);

// The panel must display the very lists that are applied, not a second copy.
check(
	'panel defaults: shortcodes come from the class that applies them',
	true,
	in_array( 'ez-toc', ShortcodeCleaner::DEFAULT_EXCLUDED, true )
);
check(
	'panel defaults: block names come from the class that applies them',
	true,
	in_array( 'luckywp/toc', BlockCleaner::DEFAULT_EXCLUDED, true )
);

// ─── Filter API: stability contract ──────────────────────────────────

/*
 * These do not exercise behaviour: they guard the *promises* docs/filters.md
 * makes, which nothing else in this suite can catch. The apply_filters() stub
 * above returns the default for any tag, so a hook that was renamed or deleted
 * changes no assertion anywhere — the suite stays green while the documented
 * API breaks. Two properties, checked against the source itself:
 *
 * 1. every Stable hook is still applied, with at least its documented arity;
 * 2. every hook applied in src/ is listed with a level in docs/filters.md.
 *
 * (2) is the AGENTS.md rule "update docs/filters.md in the same commit", made
 * mechanical: a new filter that nobody classified fails here rather than
 * silently joining the public surface at an undeclared level.
 */

/**
 * Hook => documented minimum `accepted_args`, i.e. how many arguments reach a
 * callback: the filtered value plus any context after it, NOT counting the tag.
 */
$sysmda_stable_hooks = array(
	'sysmda_markdown_supported_post_types'  => 1,
	'sysmda_markdown_excluded_post_formats' => 2,
	'sysmda_post_is_servable'               => 2,
	'sysmda_markdown_unsupported_builders'  => 2,
	'sysmda_markdown_excluded_woocommerce_pages' => 1,
	'sysmda_markdown_robots_header'         => 2,
	'sysmda_markdown_strict_406'            => 1,
	'sysmda_markdown_canonical_url'         => 2,
	'sysmda_cache_control'                  => 1,
	'sysmda_markdown_cache_ttl'             => 2,
	'sysmda_markdown_cache_dependencies'    => 2,
	'sysmda_markdown_output'                => 2,
	'sysmda_markdown_excluded_shortcodes'   => 1,
	'sysmda_markdown_excluded_block_names'  => 1,
	'sysmda_markdown_excluded_classes'      => 1,
	'sysmda_markdown_excluded_builder_elements' => 1,
	'sysmda_markdown_extra_meta_keys'       => 2,
	'sysmda_front_matter_enabled'           => 2,
	'sysmda_front_matter_taxonomy_slugs'    => 2,
	'sysmda_acf_subtitle_key'               => 2,
	'sysmda_acf_tldr_key'                   => 2,
);

/**
 * Every apply_filters() call in src/, as hook => list of per-call-site
 * `accepted_args`.
 *
 * Every call site is kept, not the highest: five hooks are applied from two
 * places, and a callback registered once fires at all of them. Collapsing them
 * to the maximum would let a complete call site mask one that dropped `$post`,
 * which is precisely the regression these checks exist to catch.
 *
 * Counted as the depth-0 commas following the tag, so each number is what a
 * callback receives — the tag itself is not one of them. Nested calls and array
 * literals in an argument do not inflate it. Good enough for a source guard,
 * and it never has to parse PHP it did not write.
 *
 * @return array<string,int[]>
 */
function sysmda_applied_filters(): array {
	$found = array();

	foreach ( glob( __DIR__ . '/../src/*.php' ) as $file ) {
		$source = (string) file_get_contents( $file );

		if ( ! preg_match_all( "/apply_filters(?:_deprecated)?\s*\(\s*'([a-z0-9_]+)'/", $source, $matches, PREG_OFFSET_CAPTURE ) ) {
			continue;
		}

		foreach ( $matches[1] as $i => $match ) {
			$hook = $match[0];
			// Walk from the hook name to the closing parenthesis, counting the
			// commas that sit at depth 0 of this call.
			$pos   = $matches[0][ $i ][1] + strlen( $matches[0][ $i ][0] );
			$depth = 0;
			$args  = 0;
			$len   = strlen( $source );

			for ( ; $pos < $len; $pos++ ) {
				$char = $source[ $pos ];

				if ( '(' === $char || '[' === $char ) {
					++$depth;
				} elseif ( ')' === $char || ']' === $char ) {
					if ( ')' === $char && 0 === $depth ) {
						break;
					}
					--$depth;
				} elseif ( ',' === $char && 0 === $depth ) {
					++$args;
				}
			}

			$found[ $hook ][] = $args;
		}
	}

	return $found;
}

$sysmda_applied = sysmda_applied_filters();

check( 'filter contract: the source scan finds the filters at all', true, count( $sysmda_applied ) > 25 );

foreach ( $sysmda_stable_hooks as $sysmda_hook => $sysmda_arity ) {
	// Renaming or removing a Stable hook is a breaking change (AGENTS.md):
	// it has to go through apply_filters_deprecated(), not just disappear.
	check( "filter contract: Stable hook {$sysmda_hook} is still applied", true, isset( $sysmda_applied[ $sysmda_hook ] ) );

	if ( isset( $sysmda_applied[ $sysmda_hook ] ) ) {
		// Dropping a documented parameter is breaking too: callbacks registered
		// with the documented accepted_args would start receiving null. Checked
		// against the WEAKEST call site, since one callback serves them all —
		// the documented arity has to hold everywhere, not on average.
		check(
			"filter contract: every call site of {$sysmda_hook} passes {$sysmda_arity} argument(s)",
			true,
			min( $sysmda_applied[ $sysmda_hook ] ) >= $sysmda_arity
		);
	}
}

/*
 * The docs live at the repository root, outside the plugin folder, and are
 * excluded from the distributed package. Skipped with a notice when absent, so
 * the suite still runs from a bare package; CI checks out the whole repo.
 */
$sysmda_filters_doc = __DIR__ . '/../../docs/filters.md';

if ( ! is_readable( $sysmda_filters_doc ) ) {
	echo "NOTICE: docs/filters.md not readable, skipping the documentation-sync checks.\n";
} else {
	$sysmda_doc = (string) file_get_contents( $sysmda_filters_doc );

	// The stability table is the canonical index: `| `hook` | Level |`.
	preg_match_all( '/^\|\s*`(sysmda_[a-z0-9_]+)`\s*\|\s*(Stable|Advanced)\s*\|/m', $sysmda_doc, $sysmda_rows );
	$sysmda_classified = array_combine( $sysmda_rows[1], $sysmda_rows[2] );

	check( 'filter contract: the stability table parses', true, count( $sysmda_classified ) > 25 );

	foreach ( array_keys( $sysmda_applied ) as $sysmda_hook ) {
		check( "filter contract: {$sysmda_hook} has a documented stability level", true, isset( $sysmda_classified[ $sysmda_hook ] ) );
	}

	// The other direction: a hook removed from the code but left in the table
	// would keep promising something that no longer exists.
	foreach ( array_keys( $sysmda_classified ) as $sysmda_hook ) {
		check( "filter contract: documented hook {$sysmda_hook} still exists in src/", true, isset( $sysmda_applied[ $sysmda_hook ] ) );
	}

	// And the two views of "Stable" must agree **in both directions**, or this
	// file and the docs drift apart while each stays internally consistent.
	foreach ( $sysmda_stable_hooks as $sysmda_hook => $sysmda_unused ) {
		check(
			"filter contract: {$sysmda_hook} is documented as Stable",
			'Stable',
			isset( $sysmda_classified[ $sysmda_hook ] ) ? $sysmda_classified[ $sysmda_hook ] : 'MISSING'
		);
	}

	// The reverse leg is the one that bites in practice: promoting a hook to
	// Stable in the canonical table alone would leave it with none of the arity
	// checks above, while the suite reported agreement it had never tested.
	foreach ( $sysmda_classified as $sysmda_hook => $sysmda_level ) {
		if ( 'Stable' !== $sysmda_level ) {
			continue;
		}

		check(
			"filter contract: documented-Stable {$sysmda_hook} is covered by the arity checks",
			true,
			isset( $sysmda_stable_hooks[ $sysmda_hook ] )
		);
	}
}

// ─── Cache Check: response inspector (0.55.0) ──────────────────────────────

/**
 * An inspected row for the verdict tests: HTML from a cache that reports the
 * given state, unless overridden.
 */
function sysmda_cc_row( $kind, array $extra = array() ) {
	return array_merge(
		array(
			'status'     => 200,
			'kind'       => $kind,
			'reuse'      => 'miss',
			'layers'     => array(),
			'vary'       => true,
			'no_store'   => 'markdown' === $kind,
			'wrong_page' => false,
			'login'      => false,
		),
		$extra
	);
}

/** Layers for a single page cache reporting $state. */
function sysmda_cc_layers( $state ) {
	return CacheResponseInspector::layers( array( 'x-cache-status' => $state ) );
}

check( 'cache check: a directive inside quotes is not a directive', false, CacheResponseInspector::has_token( 'private="no-store", max-age=0', 'no-store' ) );
check( 'cache check: a real directive is found case-insensitively', true, CacheResponseInspector::has_token( 'No-Store, private', 'no-store' ) );
check( 'cache check: an unterminated quote makes the value unreadable', '', CacheResponseInspector::outside_quotes( 'a, "b' ) );
check( 'cache check: Vary: Accept covers negotiation', true, CacheResponseInspector::varies_on_accept( 'Accept-Encoding, Accept' ) );
check( 'cache check: Vary: * covers negotiation', true, CacheResponseInspector::varies_on_accept( '*' ) );
check( 'cache check: Vary: Accept-Encoding alone does not', false, CacheResponseInspector::varies_on_accept( 'Accept-Encoding,Cookie' ) );

check( 'cache check: a status word is read from the start of each part', array( 'MISS' ), CacheResponseInspector::status_tokens( 'miss from origin-hit-1' ) );
check( 'cache check: a TCP_ prefix is understood', array( 'HIT' ), CacheResponseInspector::status_tokens( 'TCP_HIT' ) );
check( 'cache check: one header can report two layers', array( 'HIT', 'MISS' ), CacheResponseInspector::status_tokens( 'HIT, MISS' ) );

$sysmda_cc_cf = CacheResponseInspector::layers( array( 'x-cache' => 'Hit from cloudfront' ) );
check( 'cache check: CloudFront speaks through X-Cache as a CDN', array( 'CloudFront', 'cdn', array( 'HIT' ) ), array( $sysmda_cc_cf[0]['provider'], $sysmda_cc_cf[0]['group'], $sysmda_cc_cf[0]['states'] ) );

$sysmda_cc_reuse = array(
	'a page cache HIT'                    => array( array( 'x-cache-status' => 'HIT' ), 'hit' ),
	'a page cache MISS'                   => array( array( 'x-cache-status' => 'MISS' ), 'miss' ),
	'Cloudflare DYNAMIC, RunCloud HIT'    => array( array( 'cf-cache-status' => 'DYNAMIC', 'x-runcache-status' => 'HIT' ), 'hit' ),
	'a CDN HIT wins over inner headers'   => array( array( 'cf-cache-status' => 'HIT', 'x-cache-status' => 'MISS' ), 'hit' ),
	'Age alone is only a hint'            => array( array( 'age' => '12' ), 'possible' ),
	'two Varnish IDs are only a hint'     => array( array( 'x-varnish' => '32770 3' ), 'possible' ),
	'HIT next to an inner MISS'           => array( array( 'x-cache' => 'HIT', 'x-cache-status' => 'MISS' ), 'mixed' ),
	'Cache-Status hit'                    => array( array( 'cache-status' => 'nginx; hit' ), 'hit' ),
	'Cache-Status forwarded'              => array( array( 'cache-status' => 'nginx; fwd=uri-miss' ), 'miss' ),
	'no cache headers at all'             => array( array(), 'unknown' ),
);
foreach ( $sysmda_cc_reuse as $sysmda_label => $sysmda_case ) {
	check( "cache check: reuse — {$sysmda_label}", $sysmda_case[1], CacheResponseInspector::reuse_state( CacheResponseInspector::layers( $sysmda_case[0] ) ) );
}

// The HIT guard: the decision the standard check takes before R4. Each case is
// a separate assertion on purpose — the refusals are the half that matters, and
// a guard that only ever says yes passes every "allows" case.
$sysmda_cc_guard = array(
	'a page cache HIT'                             => array( array( 'x-cache-status' => 'HIT' ), true ),
	'a CDN HIT'                                    => array( array( 'cf-cache-status' => 'HIT' ), true ),
	'Cloudflare DYNAMIC in front of a RunCloud HIT' => array( array( 'cf-cache-status' => 'DYNAMIC', 'x-runcache-status' => 'HIT' ), true ),
	'Cloudflare BYPASS in front of an NGINX HIT'   => array( array( 'cf-cache-status' => 'BYPASS', 'x-nginx-cache' => 'HIT' ), true ),
	'a page cache MISS'                            => array( array( 'x-cache-status' => 'MISS' ), false ),
	'a CDN HIT next to an inner MISS'              => array( array( 'cf-cache-status' => 'HIT', 'x-cache-status' => 'MISS' ), false ),
	'a HIT next to an EXPIRED layer'               => array( array( 'x-nginx-cache' => 'HIT', 'x-proxy-cache' => 'EXPIRED' ), false ),
	'Age alone'                                    => array( array( 'age' => '30' ), false ),
	'two Varnish IDs alone'                        => array( array( 'x-varnish' => '32770 3' ), false ),
	'Age next to a MISS'                           => array( array( 'age' => '30', 'x-cache-status' => 'MISS' ), false ),
	'one header reporting HIT and MISS'            => array( array( 'x-cache' => 'HIT, MISS' ), false ),
	'a STALE response'                             => array( array( 'x-cache-status' => 'STALE' ), false ),
	'only a pass-through layer'                    => array( array( 'cf-cache-status' => 'DYNAMIC' ), false ),
	'a forwarded Cache-Status member'              => array( array( 'cache-status' => 'cdn; hit, origin; fwd=miss' ), false ),
	// RFC 9211 names may be quoted strings: hiding the quoted text dropped the
	// forwarded member and let the guard pass (Codex, PR #170).
	'a quoted forwarded Cache-Status member'       => array( array( 'cache-status' => '"origin"; fwd=uri-miss, edge; hit' ), false ),
	'a quoted name with an escaped quote, forwarded' => array( array( 'cache-status' => '"a\\"b"; fwd=miss, edge; hit' ), false ),
	'a quoted Cache-Status HIT'                    => array( array( 'cache-status' => '"edge"; hit' ), true ),
	'separators inside a quoted detail'            => array( array( 'cache-status' => 'edge; hit; detail="a, b; fwd=x"' ), true ),
	'an unterminated quote in Cache-Status'        => array( array( 'cache-status' => '"origin; fwd=miss, edge; hit' ), false ),
	// `hit` is a Structured Fields boolean: `hit=?0` is an explicit miss, not
	// a layer with nothing to say (DeepSeek review, PR #170).
	'hit=?0 alone'                                 => array( array( 'cache-status' => 'origin; hit=?0' ), false ),
	'a HIT next to another layer\'s hit=?0'        => array( array( 'cache-status' => 'edge; hit, origin; hit=?0' ), false ),
	'hit=?0 together with fwd'                     => array( array( 'cache-status' => 'edge; hit, origin; hit=?0; fwd=miss' ), false ),
	'hit=?1 is a HIT'                              => array( array( 'cache-status' => 'edge; hit=?1' ), true ),
	'no cache headers at all'                      => array( array(), false ),
);
foreach ( $sysmda_cc_guard as $sysmda_label => $sysmda_case ) {
	$sysmda_row = CacheResponseInspector::inspect( 200, $sysmda_case[0] + array( 'content-type' => 'text/html' ), '<!DOCTYPE html><html><body class="postid-5"></body></html>', 5, 1048576 );
	check( "cache check: HIT guard — {$sysmda_label}", $sysmda_case[1], CacheResponseInspector::guard_allows( $sysmda_row ) );
}

$sysmda_row = CacheResponseInspector::inspect( 200, array( 'x-cache-status' => 'HIT', 'content-type' => 'text/markdown' ), "---\ntitle: x\n---\n", 5, 1048576 );
check( 'cache check: HIT guard — a HIT on a Markdown response never qualifies', false, CacheResponseInspector::guard_allows( $sysmda_row ) );
$sysmda_row = CacheResponseInspector::inspect( 301, array( 'x-cache-status' => 'HIT' ), '', 5, 1048576 );
check( 'cache check: HIT guard — a cached redirect never qualifies', false, CacheResponseInspector::guard_allows( $sysmda_row ) );

$sysmda_cc_kinds = array(
	'Markdown declared and carried'  => array( 'text/markdown; charset=utf-8', "---\ntitle: \"A\"\n---\n\n# A\n", 'markdown' ),
	'Markdown without front matter'  => array( 'text/markdown', "# A\n\nText.", 'markdown' ),
	'HTML declared and carried'      => array( 'text/html; charset=UTF-8', "<!DOCTYPE html>\n<html lang=\"en\">", 'html' ),
	'HTML after a comment and a BOM' => array( 'text/html', "\xEF\xBB\xBF<!-- cached -->\n<html>", 'html' ),
	'Markdown label on an HTML body' => array( 'text/markdown', '<!doctype html><html>', 'mismatch' ),
	'HTML label on a Markdown body'  => array( 'text/html', "---\ntitle: x\n---\n", 'mismatch' ),
	'a compressed body'              => array( 'text/html', "\x1f\x8b\x08\x00abc", 'unknown' ),
	'an empty body'                  => array( 'text/html', '', 'unknown' ),
	'JSON'                           => array( 'application/json', '{"a":1}', 'unknown' ),
	// No sampling cutoff: a long banner comment in front of the doctype used to
	// hide the HTML past 16 KB (DeepSeek review, PR #170).
	'HTML after a 20 KB comment'     => array( 'text/html', '<!--' . str_repeat( 'a', 20000 ) . "-->\n<!DOCTYPE html><html>", 'html' ),
	'Markdown label on HTML after a 20 KB comment' => array( 'text/markdown', '<!--' . str_repeat( 'a', 20000 ) . "-->\n<!DOCTYPE html><html>", 'mismatch' ),
	'HTML after a thousand comments' => array( 'text/html', str_repeat( "<!-- c -->\n", 1000 ) . '<html>', 'html' ),
	'an unterminated comment'        => array( 'text/html', '<!-- open <html>', 'unknown' ),
);
foreach ( $sysmda_cc_kinds as $sysmda_label => $sysmda_case ) {
	check( "cache check: classify — {$sysmda_label}", $sysmda_case[2], CacheResponseInspector::classify( $sysmda_case[0], $sysmda_case[1] ) );
}

// About a megabyte of comments, the last one unterminated: no PCRE limit may
// turn the answer into a silent "not HTML" for the wrong reason.
$sysmda_body = str_repeat( '<!--' . str_repeat( 'x', 60 ) . "-->\n", 15000 ) . '<!-- open';
check( 'cache check: classify — a megabyte of comments, the last unterminated', 'unknown', CacheResponseInspector::classify( 'text/html', $sysmda_body ) );
check( 'cache check: classify — …without a PCRE error', PREG_NO_ERROR, preg_last_error() );
$sysmda_body = str_repeat( '<!--' . str_repeat( 'x', 60 ) . "-->\n", 15000 ) . '<!DOCTYPE html><html>';
check( 'cache check: classify — a megabyte of comments, then the doctype', 'html', CacheResponseInspector::classify( 'text/html', $sysmda_body ) );

$sysmda_cc_pages = array(
	'its own post'                      => array( '<html><body class="single postid-5 logged-out">', array( 'wrong_page' => false, 'login' => false ) ),
	'another post'                      => array( '<html><body class="page page-id-7">', array( 'wrong_page' => true, 'login' => false ) ),
	'a login screen'                    => array( '<html><body class="login"><form name="loginform" id="loginform" action="x">', array( 'wrong_page' => false, 'login' => true ) ),
	'a login widget on its own page'    => array( '<html><body class="postid-5"><form id="loginform" method="post">', array( 'wrong_page' => false, 'login' => false ) ),
	'no marker at all'                  => array( '<html><body class="home">', array( 'wrong_page' => false, 'login' => false ) ),
	'postid-50 is not postid-5'         => array( '<html><body class="postid-50">', array( 'wrong_page' => true, 'login' => false ) ),
	// `\bclass` and `\bid` also matched the end of `data-class` and `data-id`
	// (DeepSeek review, PR #170).
	'data-class is not class'           => array( '<html><body data-class="postid-7" class="postid-5">', array( 'wrong_page' => false, 'login' => false ) ),
	'data-id is not id'                 => array( '<html><body class="home"><form data-id="loginform" id="search">', array( 'wrong_page' => false, 'login' => false ) ),
	'class on its own line'             => array( "<html><body\nclass=\"page page-id-7\">", array( 'wrong_page' => true, 'login' => false ) ),
);
foreach ( $sysmda_cc_pages as $sysmda_label => $sysmda_case ) {
	check( "cache check: page signals — {$sysmda_label}", $sysmda_case[1], CacheResponseInspector::page_signals( $sysmda_case[0], 5 ) );
}

$sysmda_row = CacheResponseInspector::inspect( 403, array( 'content-type' => 'text/html' ), '<html>', 5, 1048576 );
check( 'cache check: a non-200 response is never classified', 'unknown', $sysmda_row['kind'] );
// The transport is asked for one byte more than the limit, so only a longer
// body was cut; one of exactly the limit is complete (DeepSeek review, PR #170).
$sysmda_row = CacheResponseInspector::inspect( 200, array( 'content-type' => 'text/html' ), '<html>' . str_repeat( 'a', 94 ), 5, 100 );
check( 'cache check: a body of exactly the size limit is complete', array( false, false ), array( $sysmda_row['truncated'], $sysmda_row['incomplete'] ) );
$sysmda_row = CacheResponseInspector::inspect( 200, array( 'content-type' => 'text/html' ), '<html>' . str_repeat( 'a', 95 ), 5, 100 );
check( 'cache check: a body past the size limit is truncated, and with no post marker incomplete', array( true, true ), array( $sysmda_row['truncated'], $sysmda_row['incomplete'] ) );
$sysmda_row = CacheResponseInspector::inspect( 200, array( 'content-type' => 'text/html' ), '<html><body class="postid-5">' . str_repeat( 'a', 95 ), 5, 100 );
check( 'cache check: …but a truncated page naming its post is not incomplete', array( true, false ), array( $sysmda_row['truncated'], $sysmda_row['incomplete'] ) );
$sysmda_row = CacheResponseInspector::inspect( 200, array( 'content-type' => "text/html\r\nX-Injected: 1", 'set-cookie' => 'secret=1' ), '<html>', 5, 1048576 );
check( 'cache check: only allowlisted headers are kept, control characters flattened', array( 'Content-Type' => 'text/html X-Injected: 1' ), $sysmda_row['headers'] );

// ─── Cache Check: verdict (0.55.0) ─────────────────────────────────────────

$sysmda_hit  = array( 'reuse' => 'hit', 'layers' => sysmda_cc_layers( 'HIT' ) );
$sysmda_miss = array( 'reuse' => 'miss', 'layers' => sysmda_cc_layers( 'MISS' ) );

$sysmda_cc_clean = array(
	'R1' => sysmda_cc_row( 'html', $sysmda_miss ),
	'R2' => sysmda_cc_row( 'markdown' ),
	'R3' => sysmda_cc_row( 'html', $sysmda_hit ),
	'R4' => sysmda_cc_row( 'markdown', $sysmda_miss ),
	'R5' => sysmda_cc_row( 'html', $sysmda_hit ),
	'R6' => sysmda_cc_row( 'html', $sysmda_hit ),
	'R7' => sysmda_cc_row( 'html', $sysmda_miss ),
	'R8' => sysmda_cc_row( 'html', $sysmda_hit ),
);

$sysmda_v = CacheCheckVerdict::explain( $sysmda_cc_clean, true );
check( 'cache check verdict: a clean run with confirmed reuse is green', 'pass', $sysmda_v['level'] );
check( 'cache check verdict: every check passes on a clean run', array( 'pass', 'pass', 'pass', 'pass', 'pass' ), array_column( $sysmda_v['checks'], 'state' ) );
check( 'cache check verdict: the browser-visit comparison is shown', array( 'X-Cache-Status · MISS → HIT' ), $sysmda_v['comparison'] );

$sysmda_v = CacheCheckVerdict::explain( $sysmda_cc_clean, false );
check( 'cache check verdict: an unfinished run is never green', 'info', $sysmda_v['level'] );

$sysmda_rows       = $sysmda_cc_clean;
$sysmda_rows['R7'] = sysmda_cc_row( 'markdown', $sysmda_hit );
$sysmda_v          = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: a visitor receiving Markdown is red', 'fail', $sysmda_v['level'] );
check( 'cache check verdict: …and fails both the visitor and the protection check', array( 'fail', 'fail' ), array( $sysmda_v['checks']['visitors']['state'], $sysmda_v['checks']['protection']['state'] ) );
check( 'cache check verdict: …with the contamination finding first', 'visitor_markdown', $sysmda_v['issues'][0]['code'] );

// The standard check skipped phase B: no green, and the two checks that depend
// on the Markdown request are unknown — never passed.
$sysmda_rows = $sysmda_cc_clean;
$sysmda_rows['R3'] = sysmda_cc_row( 'html', $sysmda_miss );
foreach ( array( 'R4', 'R5', 'R6' ) as $sysmda_step ) {
	$sysmda_rows[ $sysmda_step ] = array( 'kind' => 'skipped', 'reason' => 'guard' );
}
$sysmda_v = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: a guard-skipped phase B is never green', 'info', $sysmda_v['level'] );
check( 'cache check verdict: …visitors, negotiation and protection are unknown', array( 'unknown', 'unknown', 'unknown' ), array( $sysmda_v['checks']['visitors']['state'], $sysmda_v['checks']['negotiation']['state'], $sysmda_v['checks']['protection']['state'] ) );
check( 'cache check verdict: …reuse at R8 still counts for its own check', 'pass', $sysmda_v['checks']['reuse']['state'] );
check( 'cache check verdict: …and Markdown is reported as not requested', false, $sysmda_v['markdown_requested'] );
check( 'cache check verdict: …the guard is named as the reason', true, in_array( 'guard_skipped', array_column( $sysmda_v['issues'], 'code' ), true ) );

$sysmda_rows       = $sysmda_cc_clean;
$sysmda_rows['R4'] = sysmda_cc_row( 'html', $sysmda_hit );
$sysmda_v          = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: HTML at R4 is a negotiation warning, not a failure', array( 'warn', 'warn' ), array( $sysmda_v['level'], $sysmda_v['checks']['negotiation']['state'] ) );

$sysmda_rows       = $sysmda_cc_clean;
$sysmda_rows['R4'] = sysmda_cc_row( 'markdown', array( 'no_store' => false ) );
$sysmda_v          = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: Markdown without no-store is a protection warning', array( 'warn', 'warn' ), array( $sysmda_v['level'], $sysmda_v['checks']['protection']['state'] ) );

$sysmda_rows = $sysmda_cc_clean;
foreach ( array( 'R1', 'R3', 'R5' ) as $sysmda_step ) {
	$sysmda_rows[ $sysmda_step ]['vary'] = false;
}
$sysmda_v = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: one finding per code, counting its steps', array( 'missing_vary', 3 ), array( $sysmda_v['issues'][0]['code'], $sysmda_v['issues'][0]['count'] ) );

$sysmda_rows       = $sysmda_cc_clean;
$sysmda_rows['R2'] = array( 'kind' => 'skipped', 'reason' => 'plain' );
$sysmda_v          = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: plain permalinks make the .md check neutral, still green', array( 'neutral', 'pass' ), array( $sysmda_v['checks']['md_link']['state'], $sysmda_v['level'] ) );

$sysmda_rows       = $sysmda_cc_clean;
$sysmda_rows['R6'] = sysmda_cc_row( 'html', array( 'login' => true ) );
$sysmda_v          = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: a login screen after R4 is a warning on visitors', array( 'warn', 'warn' ), array( $sysmda_v['level'], $sysmda_v['checks']['visitors']['state'] ) );

$sysmda_rows = $sysmda_cc_clean;
foreach ( $sysmda_rows as $sysmda_step => $sysmda_row ) {
	$sysmda_rows[ $sysmda_step ]['reuse']  = 'unknown';
	$sysmda_rows[ $sysmda_step ]['layers'] = array();
}
$sysmda_v = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: no observable cache is informational, not green', array( 'info', 'unknown' ), array( $sysmda_v['level'], $sysmda_v['checks']['reuse']['state'] ) );

$sysmda_v = CacheCheckVerdict::explain( array( 'R1' => array( 'status' => 0, 'kind' => 'unknown' ) ), false );
check( 'cache check verdict: no first response means the check could not complete', array( 'info', 'no_response' ), array( $sysmda_v['level'], $sysmda_v['issues'][0]['code'] ) );

// A truncated page whose post cannot be confirmed keeps the visitor check
// open: a login form past the cut would otherwise go unseen behind a green.
$sysmda_rows       = $sysmda_cc_clean;
$sysmda_rows['R6'] = sysmda_cc_row( 'html', $sysmda_hit + array( 'incomplete' => true ) );
$sysmda_v          = CacheCheckVerdict::explain( $sysmda_rows, true );
check( 'cache check verdict: an incomplete visitor page is never green', array( 'info', 'unknown' ), array( $sysmda_v['level'], $sysmda_v['checks']['visitors']['state'] ) );
check( 'cache check verdict: …and says so', true, in_array( 'incomplete', array_column( $sysmda_v['issues'], 'code' ), true ) );
$sysmda_rows['R7'] = sysmda_cc_row( 'markdown', $sysmda_hit );
check( 'cache check verdict: …without hiding a confirmed failure', 'fail', CacheCheckVerdict::explain( $sysmda_rows, true )['level'] );

// The informational headline follows the five checks, never contradicts them
// (DeepSeek review, PR #170). Only a run where everything worked and no cache
// showed reuse keeps "cache use is unclear".
$sysmda_guard_skip = array(
	'kind'   => 'skipped',
	'reason' => 'guard',
);
$sysmda_cc_heads   = array(
	'R4 answered 500'                  => array( array( 'R4' => array( 'status' => 500, 'kind' => 'unknown', 'layers' => array() ) ), 'Some visits could not be confirmed' ),
	'R2 answered 404'                  => array( array( 'R2' => array( 'status' => 404, 'kind' => 'unknown', 'layers' => array() ) ), 'Some visits could not be confirmed' ),
	'R7 timed out'                     => array( array( 'R7' => array( 'status' => 0, 'kind' => 'unknown', 'layers' => array() ) ), 'Some visits could not be confirmed' ),
	'guard skip over a CDN HIT and an inner MISS' => array(
		array(
			'R3' => CacheResponseInspector::inspect( 200, array( 'content-type' => 'text/html', 'vary' => 'Accept', 'cf-cache-status' => 'HIT', 'x-cache-status' => 'MISS' ), '<!DOCTYPE html><html><body class="postid-5">', 5, 1048576 ),
			'R4' => $sysmda_guard_skip,
			'R5' => $sysmda_guard_skip,
			'R6' => $sysmda_guard_skip,
		),
		'Negotiation through the cache could not be determined',
	),
	'no cache at all'                  => array( 'none', 'Both formats worked; cache use is unclear' ),
);
foreach ( $sysmda_cc_heads as $sysmda_label => $sysmda_case ) {
	if ( 'none' === $sysmda_case[0] ) {
		$sysmda_rows = $sysmda_cc_clean;
		foreach ( $sysmda_rows as $sysmda_step => $sysmda_row ) {
			$sysmda_rows[ $sysmda_step ]['reuse']  = 'unknown';
			$sysmda_rows[ $sysmda_step ]['layers'] = array();
		}
	} else {
		$sysmda_rows = array_merge( $sysmda_cc_clean, $sysmda_case[0] );
	}
	$sysmda_v = CacheCheckVerdict::explain( $sysmda_rows, true );
	check( "cache check verdict: headline — {$sysmda_label}", array( 'info', $sysmda_case[1] ), array( $sysmda_v['level'], $sysmda_v['title'] ) );
	check( "cache check verdict: headline — {$sysmda_label} — the next step does not claim no cache reused the page unless none did", 'unknown' === $sysmda_v['checks']['reuse']['state'], false !== stripos( $sysmda_v['next'], 'no cache' ) );
	foreach ( $sysmda_v['issues'] as $sysmda_issue ) {
		if ( 'pass' === $sysmda_v['checks']['reuse']['state'] ) {
			check( "cache check verdict: headline — {$sysmda_label} — finding '{$sysmda_issue['code']}' does not deny reuse", false, false !== stripos( $sysmda_issue['text'], 'no cache' ) );
		}
	}
}

// ─── Cache Check: runner (0.55.0) ──────────────────────────────────────────

// Signature inputs: the state is bound to the site, the user and the session.
$GLOBALS['sysmda_test_session'] = 'session-a';
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return 1;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 1;
	}
}
if ( ! function_exists( 'wp_get_session_token' ) ) {
	function wp_get_session_token() {
		return $GLOBALS['sysmda_test_session'];
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'test-salt-' . $scheme;
	}
}

$sysmda_cc_origin = array(
	'the site itself'                 => array( 'https://example.com/a-post/', true ),
	'an explicit default port'        => array( 'https://example.com:443/a-post/', true ),
	'host case is irrelevant'         => array( 'https://EXAMPLE.com/a-post/', true ),
	'another host'                    => array( 'https://example.org/a-post/', false ),
	'a subdomain'                     => array( 'https://www.example.com/a-post/', false ),
	'another scheme'                  => array( 'http://example.com/a-post/', false ),
	'another port'                    => array( 'https://example.com:8443/a-post/', false ),
	'credentials'                     => array( 'https://user:pass@example.com/a-post/', false ),
	'a fragment'                      => array( 'https://example.com/a-post/#top', false ),
	'whitespace'                      => array( 'https://example.com/a post/', false ),
	'a backslash'                     => array( 'https://example.com\\@evil.test/', false ),
	'another protocol'                => array( 'ftp://example.com/a-post/', false ),
	'a relative path'                 => array( '/a-post/', false ),
);
foreach ( $sysmda_cc_origin as $sysmda_label => $sysmda_case ) {
	check( "cache check: same origin — {$sysmda_label}", $sysmda_case[1], CacheCheckRunner::same_origin( $sysmda_case[0], 'https://example.com/' ) );
}

/**
 * Runs every phase of a check against scripted responses and records what was
 * requested, in order. $responses maps "R<n>" to an inspected row; anything
 * not scripted answers as a cached HTML page.
 */
function sysmda_cc_drive( $type, array $responses, $md = 'https://example.com/a-post.md' ) {
	$state = CacheCheckRunner::start(
		array(
			'id'  => 5,
			'url' => 'https://example.com/a-post/',
			'md'  => $md,
		),
		$type
	);
	$log   = array();
	$order = array( 'R1', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8' );
	$sent  = 0;
	$fetch = static function ( $url, $accept ) use ( &$log, &$sent, $responses, $md, $order ) {
		// Steps are numbered by position, skipping R2 when there is no .md address.
		$seen = $sent++;
		if ( '' === $md && $seen >= 1 ) {
			++$seen;
		}
		$step  = $order[ $seen ];
		$log[] = $step . ' ' . ( false !== strpos( $url, '.md' ) ? 'md' : 'page' ) . ' ' . $accept;
		if ( isset( $responses[ $step ] ) ) {
			return $responses[ $step ];
		}
		return sysmda_cc_row( CacheCheckRunner::ACCEPT_MARKDOWN === $accept ? 'markdown' : 'html', array( 'reuse' => 'hit', 'layers' => sysmda_cc_layers( 'HIT' ) ) );
	};
	$sleep  = static function ( $seconds ) use ( &$log ) {
		$log[] = "wait {$seconds}";
	};
	$phases = 0;
	$rows   = array();
	while ( $state && $phases < 5 ) {
		++$phases;
		$result = CacheCheckRunner::run_phase( $state, $fetch, $sleep );
		$rows   = $result['rows'];
		$state  = $result['next'];
	}
	return array(
		'log'    => $log,
		'rows'   => $rows,
		'phases' => $phases,
	);
}

$sysmda_v = CacheCheckRunner::ACCEPT_VISIT;
$sysmda_b = CacheCheckRunner::ACCEPT_BROWSER;
$sysmda_m = CacheCheckRunner::ACCEPT_MARKDOWN;

$sysmda_run = sysmda_cc_drive( 'standard', array() );
check(
	'cache check runner: a standard run with reuse at R3 sends every step, in order',
	array( "R1 page {$sysmda_v}", "R2 md {$sysmda_m}", 'wait 2', "R3 page {$sysmda_v}", "R4 page {$sysmda_m}", "R5 page {$sysmda_v}", 'wait 2', "R6 page {$sysmda_v}", "R7 page {$sysmda_b}", 'wait 1', "R8 page {$sysmda_b}" ),
	$sysmda_run['log']
);
check( 'cache check runner: …in three phases', 3, $sysmda_run['phases'] );

// The guard, at the runner: no reuse at R3 means R4 is never requested, and
// phase C still runs.
$sysmda_no_hit = array( 'R3' => sysmda_cc_row( 'html', array( 'reuse' => 'miss', 'layers' => sysmda_cc_layers( 'MISS' ) ) ) );
$sysmda_run    = sysmda_cc_drive( 'standard', $sysmda_no_hit );
check( 'cache check runner: standard, no reuse — Markdown is never requested at the page', array(), array_values( preg_grep( "~page {$sysmda_m}$~", $sysmda_run['log'] ) ) );
// The scripted fetcher names steps by position, so a skipped phase shifts the
// labels: compare what was requested, not the label.
check( 'cache check runner: standard, no reuse — phase C still runs', array( "page {$sysmda_b}", 'wait 1', "page {$sysmda_b}" ), preg_replace( '~^R\d ~', '', array_slice( $sysmda_run['log'], -3 ) ) );
check( 'cache check runner: standard, no reuse — R4 to R6 are skipped by the guard', array( 'guard', 'guard', 'guard' ), array( $sysmda_run['rows']['R4']['reason'], $sysmda_run['rows']['R5']['reason'], $sysmda_run['rows']['R6']['reason'] ) );

$sysmda_run = sysmda_cc_drive( 'standard', array( 'R3' => sysmda_cc_row( 'html', array( 'reuse' => 'possible', 'layers' => CacheResponseInspector::layers( array( 'age' => '40' ) ) ) ) ) );
check( 'cache check runner: standard, Age only — no Markdown request at the page', 0, count( preg_grep( "~page {$sysmda_m}$~", $sysmda_run['log'] ) ) );

$sysmda_run = sysmda_cc_drive( 'deep', $sysmda_no_hit );
check( 'cache check runner: in-depth, no reuse — Markdown is requested once at the page', 1, count( preg_grep( "~page {$sysmda_m}$~", $sysmda_run['log'] ) ) );

// Unusable R1 or R3 prevents R4 in both checks.
foreach ( array( 'standard', 'deep' ) as $sysmda_type ) {
	$sysmda_run = sysmda_cc_drive( $sysmda_type, array( 'R1' => array( 'status' => 403, 'kind' => 'unknown', 'layers' => array() ) ) );
	check( "cache check runner: {$sysmda_type}, R1 refused — the check ends after R1", array( "R1 page {$sysmda_v}" ), $sysmda_run['log'] );

	$sysmda_run = sysmda_cc_drive( $sysmda_type, array( 'R3' => array( 'status' => 0, 'kind' => 'unknown', 'layers' => array() ) ) );
	check( "cache check runner: {$sysmda_type}, R3 failed — no Markdown request at the page", 0, count( preg_grep( "~page {$sysmda_m}$~", $sysmda_run['log'] ) ) );
	check( "cache check runner: {$sysmda_type}, R3 failed — R4 skipped as unusable", 'unusable', $sysmda_run['rows']['R4']['reason'] );
}

$sysmda_run = sysmda_cc_drive( 'standard', array(), '' );
check( 'cache check runner: plain permalinks — no .md request, R2 skipped', array( 'plain', 0 ), array( $sysmda_run['rows']['R2']['reason'], count( preg_grep( '~ md ~', $sysmda_run['log'] ) ) ) );

// A visitor receiving Markdown stops the visits; errors do not.
$sysmda_run = sysmda_cc_drive( 'deep', array( 'R5' => sysmda_cc_row( 'markdown' ) ) );
check( 'cache check runner: Markdown at R5 — nothing is sent after it', "R5 page {$sysmda_v}", end( $sysmda_run['log'] ) );
check( 'cache check runner: …R6 to R8 are marked as not sent', array( 'stopped', 'stopped', 'stopped' ), array( $sysmda_run['rows']['R6']['reason'], $sysmda_run['rows']['R7']['reason'], $sysmda_run['rows']['R8']['reason'] ) );
check( 'cache check runner: …and the verdict is red', 'fail', CacheCheckVerdict::explain( $sysmda_run['rows'], true )['level'] );

$sysmda_run = sysmda_cc_drive( 'deep', array( 'R5' => array( 'status' => 503, 'kind' => 'unknown', 'layers' => array() ), 'R7' => array( 'status' => 0, 'kind' => 'unknown', 'layers' => array() ), 'R8' => sysmda_cc_row( 'markdown' ) ) );
check( 'cache check runner: a 503 and a timeout after R4 leave the later visits enabled', "R8 page {$sysmda_b}", end( $sysmda_run['log'] ) );
check( 'cache check runner: …so Markdown at R8 is still caught', 'fail', CacheCheckVerdict::explain( $sysmda_run['rows'], true )['level'] );

// Markdown already at R3, before the check asked for it at the page: red, and
// nothing more is sent (DeepSeek review, PR #170).
foreach ( array( 'standard', 'deep' ) as $sysmda_type ) {
	$sysmda_run = sysmda_cc_drive( $sysmda_type, array( 'R3' => sysmda_cc_row( 'markdown' ) ) );
	check( "cache check runner: {$sysmda_type}, Markdown at R3 — nothing is sent after it", "R3 page {$sysmda_v}", end( $sysmda_run['log'] ) );
	check( "cache check runner: {$sysmda_type}, Markdown at R3 — R4 to R8 are marked as not sent", array_fill( 0, 5, 'stopped' ), array_column( array_intersect_key( $sysmda_run['rows'], array_flip( array( 'R4', 'R5', 'R6', 'R7', 'R8' ) ) ), 'reason' ) );
	check( "cache check runner: {$sysmda_type}, Markdown at R3 — the verdict is red", 'fail', CacheCheckVerdict::explain( $sysmda_run['rows'], true )['level'] );
}

// Examples: eligibility is decided in PHP, after the query, so one batch of
// excluded posts must not hide an eligible one behind it (DeepSeek review).
$sysmda_reads = 0;
$sysmda_found = CacheCheckRunner::first_accepted(
	static function ( $page ) use ( &$sysmda_reads ) {
		++$sysmda_reads;
		return array_slice( range( 1, 21 ), ( $page - 1 ) * 20, 20 );
	},
	static function ( $id ) {
		return 21 === $id;
	},
	25
);
check( 'cache check examples: the 21st post is found when the first 20 are excluded', array( 21, 2 ), array( $sysmda_found, $sysmda_reads ) );
$sysmda_reads = 0;
$sysmda_found = CacheCheckRunner::first_accepted(
	static function ( $page ) use ( &$sysmda_reads ) {
		++$sysmda_reads;
		return array_slice( range( 1, 30 ), ( $page - 1 ) * 20, 20 );
	},
	static function ( $id ) {
		return false;
	},
	25
);
check( 'cache check examples: nothing eligible — reading stops when the posts run out', array( null, 3 ), array( $sysmda_found, $sysmda_reads ) );
$sysmda_reads = 0;
CacheCheckRunner::first_accepted(
	static function ( $page ) use ( &$sysmda_reads ) {
		++$sysmda_reads;
		return array( $page );
	},
	static function ( $id ) {
		return false;
	},
	25
);
check( 'cache check examples: …and never past the batch cap', 25, $sysmda_reads );

// Signed state.
$sysmda_state = CacheCheckRunner::start(
	array(
		'id'  => 5,
		'url' => 'https://example.com/a-post/',
		'md'  => '',
	),
	'standard'
);
$sysmda_state['phase'] = 2;
$sysmda_token          = CacheCheckRunner::seal( $sysmda_state );
check( 'cache check state: a sealed state opens for its own check type', 'https://example.com/a-post/', CacheCheckRunner::open( $sysmda_token, 'standard' )['url'] );

$sysmda_rejects = array(
	'continued as the other check type' => array( $sysmda_token, 'deep' ),
	'a tampered payload'                => array( 'x' . $sysmda_token, 'standard' ),
	'a forged signature'                => array( explode( '.', $sysmda_token )[0] . '.' . str_repeat( '0', 64 ), 'standard' ),
	'no signature'                      => array( explode( '.', $sysmda_token )[0], 'standard' ),
	'an oversized token'                => array( str_repeat( 'a', CacheCheckRunner::MAX_TOKEN_LENGTH + 1 ), 'standard' ),
);
$sysmda_expired            = $sysmda_state;
$sysmda_expired['expires'] = time() - 1;
$sysmda_rejects['an expired state'] = array( CacheCheckRunner::seal( $sysmda_expired ), 'standard' );
$sysmda_first              = $sysmda_state;
$sysmda_first['phase']     = 1;
$sysmda_rejects['a state pointing at phase A'] = array( CacheCheckRunner::seal( $sysmda_first ), 'standard' );
$GLOBALS['sysmda_test_session'] = 'session-b';
$sysmda_rejects['another login session'] = array( $sysmda_token, 'standard' );

foreach ( $sysmda_rejects as $sysmda_label => $sysmda_case ) {
	$sysmda_threw = false;
	try {
		CacheCheckRunner::open( $sysmda_case[0], $sysmda_case[1] );
	} catch ( \RuntimeException $e ) {
		$sysmda_threw = true;
	}
	check( "cache check state: rejected — {$sysmda_label}", true, $sysmda_threw );
}
$GLOBALS['sysmda_test_session'] = 'session-a';

// Phase B re-derives its permission from the signed rows: a standard state
// whose R3 shows no reuse cannot be pointed at phase B.
$sysmda_forced          = $sysmda_state;
$sysmda_forced['rows']  = array(
	'R1' => sysmda_cc_row( 'html' ),
	'R3' => sysmda_cc_row( 'html', array( 'reuse' => 'miss', 'layers' => sysmda_cc_layers( 'MISS' ) ) ),
);
$sysmda_sent  = 0;
$sysmda_threw = false;
try {
	CacheCheckRunner::run_phase(
		$sysmda_forced,
		static function () use ( &$sysmda_sent ) {
			++$sysmda_sent;
			return sysmda_cc_row( 'html' );
		},
		static function () {}
	);
} catch ( \RuntimeException $e ) {
	$sysmda_threw = true;
}
check( 'cache check runner: phase B refused by the guard sends nothing', array( true, 0 ), array( $sysmda_threw, $sysmda_sent ) );

// The retry guard throws the exception class WP_Http catches in the running
// WordPress: Requests 2 from 6.2 (the minimum since 0.55.0), Requests 1 on 6.1.
// Throwing the one the running version lacks is a fatal error, not a handled failure.
check( 'cache check retry guard: Requests 1 exception without Requests 2', 'Requests_Exception', \Diecieventi\SystemMarkdownAlternate\CacheCheckRetryGuard::exception_class() );
if ( ! class_exists( 'WpOrg\\Requests\\Exception' ) ) {
	eval( 'namespace WpOrg\\Requests; class Exception extends \\Exception {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stand-in for the Requests 2 class.
}
check( 'cache check retry guard: Requests 2 exception when it exists', 'WpOrg\\Requests\\Exception', \Diecieventi\SystemMarkdownAlternate\CacheCheckRetryGuard::exception_class() );

// ─── Result ───────────────────────────────────────────────────────────────────

echo "\n{$GLOBALS['sysmda_asserts']} assertions, {$GLOBALS['sysmda_failures']} failed.\n";
exit( $GLOBALS['sysmda_failures'] > 0 ? 1 : 0 );
