<?php
/**
 * Cache Check: reads one HTTP response and reports what it observed.
 *
 * Pure logic — no HTTP, no WordPress state — so every rule below is covered by
 * the plain test suite. The runner hands it a status, the response headers
 * (lower-case names, repeated fields joined with ", ") and the decoded body.
 *
 * @package Diecieventi\SystemMarkdownAlternate
 */

namespace Diecieventi\SystemMarkdownAlternate;

defined( 'ABSPATH' ) || exit;

final class CacheResponseInspector {

	/**
	 * Outer layers (CDNs). A HIT here means the response never reached the
	 * layers behind it, whose headers may be a replay of an older response.
	 */
	const CDN_HEADERS = array(
		'cf-cache-status'    => 'Cloudflare',
		'ki-cf-cache-status' => 'Kinsta CDN',
		'x-qc-cache'         => 'QUIC.cloud',
		'x-vercel-cache'     => 'Vercel',
	);

	/** Page caches at or near the origin. */
	const PAGE_HEADERS = array(
		'x-litespeed-cache' => 'LiteSpeed',
		'x-lsadc-cache'     => 'LiteSpeed Web ADC',
		'x-runcache-status' => 'RunCloud',
		'x-runcloud-cache'  => 'RunCloud',
		'x-vc-cache'        => 'Varnish',
		'x-kinsta-cache'    => 'Kinsta',
		'x-fastcgi-cache'   => 'FastCGI',
		'x-nginx-cache'     => 'NGINX',
		'x-cache'           => 'X-Cache',
		'x-cache-status'    => 'X-Cache-Status',
		'x-proxy-cache'     => 'X-Proxy-Cache',
	);

	/** Other headers worth showing in the technical details. */
	const DETAIL_HEADERS = array(
		'content-type'     => 'Content-Type',
		'content-encoding' => 'Content-Encoding',
		'cache-control'    => 'Cache-Control',
		'vary'             => 'Vary',
		'age'              => 'Age',
		'cache-status'     => 'Cache-Status',
		'x-runcache-type'  => 'X-RunCache-Type',
		'x-varnish'        => 'X-Varnish',
		'x-robots-tag'     => 'X-Robots-Tag',
		'location'         => 'Location',
	);

	/** States meaning "this layer did not store this response at all". */
	const PASS_THROUGH = array( 'DYNAMIC', 'BYPASS', 'PASS', 'NONE', 'UNCACHEABLE' );

	/** States meaning "a cache could have stored the response but did not serve it". */
	const NOT_SERVED = array( 'MISS', 'EXPIRED', 'FORWARDED', 'ERROR' );

	/** States suggesting reuse without saying it plainly. */
	const REUSE_HINTS = array( 'STALE', 'UPDATING', 'REVALIDATED', 'REFRESH_HIT', 'REFRESHHIT' );

	/** Longest header value kept for display. */
	const MAX_HEADER_LENGTH = 400;

	/**
	 * Every header name the check keeps, with its display spelling.
	 *
	 * @return array<string,string> lower-case name => display name.
	 */
	public static function display_names(): array {
		$names = array();

		foreach ( self::DETAIL_HEADERS + self::CDN_HEADERS + self::PAGE_HEADERS as $key => $unused ) {
			$names[ $key ] = isset( self::DETAIL_HEADERS[ $key ] ) ? self::DETAIL_HEADERS[ $key ] : self::canonical_name( $key );
		}

		return $names;
	}

	/**
	 * The allowlisted headers, trimmed and length-capped, for the report.
	 *
	 * Values are plain text here; the browser inserts them with textContent.
	 *
	 * @param array<string,string> $headers Lower-case name => value.
	 * @return array<string,string> Display name => value.
	 */
	public static function display_headers( array $headers ): array {
		$out = array();

		foreach ( self::display_names() as $key => $label ) {
			if ( ! isset( $headers[ $key ] ) ) {
				continue;
			}

			$value = trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $headers[ $key ] ) );

			if ( '' !== $value ) {
				$out[ $label ] = substr( $value, 0, self::MAX_HEADER_LENGTH );
			}
		}

		return $out;
	}

	/**
	 * Hides quoted strings (escapes included) so a directive inside a quoted
	 * parameter is never mistaken for a real one. An unterminated quote makes
	 * the whole value unusable rather than half-read.
	 */
	public static function outside_quotes( string $raw ): string {
		$out    = '';
		$quoted = false;
		$escape = false;

		for ( $i = 0, $n = strlen( $raw ); $i < $n; ++$i ) {
			$c = $raw[ $i ];

			if ( $escape ) {
				$escape = false;
			} elseif ( $quoted && '\\' === $c ) {
				$escape = true;
			} elseif ( '"' === $c ) {
				$quoted = ! $quoted;
				$out   .= '"';
			} elseif ( ! $quoted ) {
				$out .= $c;
			}
		}

		return $quoted ? '' : $out;
	}

	/**
	 * Splits on a separator that stands outside quoted strings, keeping the
	 * quoted text. An unterminated quote makes the whole value unusable, as in
	 * outside_quotes().
	 *
	 * @return string[]
	 */
	public static function split_outside_quotes( string $raw, string $separator ): array {
		$parts   = array();
		$current = '';
		$quoted  = false;
		$escape  = false;

		for ( $i = 0, $n = strlen( $raw ); $i < $n; ++$i ) {
			$c = $raw[ $i ];

			if ( $escape ) {
				$escape = false;
			} elseif ( $quoted && '\\' === $c ) {
				$escape = true;
			} elseif ( '"' === $c ) {
				$quoted = ! $quoted;
			} elseif ( ! $quoted && $separator === $c ) {
				$parts[] = $current;
				$current = '';
				continue;
			}

			$current .= $c;
		}

		if ( $quoted ) {
			return array();
		}

		$parts[] = $current;

		return $parts;
	}

	/**
	 * A token or an RFC 8941 quoted string, as plain text.
	 */
	private static function unquote( string $value ): string {
		$value = trim( $value, " \t" );

		if ( strlen( $value ) >= 2 && '"' === $value[0] && '"' === substr( $value, -1 ) ) {
			return trim( stripslashes( substr( $value, 1, -1 ) ) );
		}

		return $value;
	}

	/**
	 * Whether a list header (Vary, Cache-Control) carries a token, case
	 * insensitively, outside quoted strings.
	 */
	public static function has_token( string $value, string $token ): bool {
		foreach ( explode( ',', self::outside_quotes( $value ) ) as $part ) {
			$name = strtolower( trim( explode( '=', $part, 2 )[0] ) );

			if ( strtolower( $token ) === $name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether Vary covers Accept: the token itself, or `*`.
	 */
	public static function varies_on_accept( string $vary ): bool {
		return self::has_token( $vary, 'accept' ) || self::has_token( $vary, '*' );
	}

	/**
	 * The leading status word of each comma-separated part. Matching the start
	 * keeps host names and explanations ("miss from origin-hit-1") out of it.
	 *
	 * @return string[] Upper-case states, unique.
	 */
	public static function status_tokens( string $value ): array {
		$tokens = array();

		foreach ( explode( ',', self::outside_quotes( $value ) ) as $part ) {
			if ( preg_match( '/^\s*(?:TCP_)?(HIT|MISS|PASS|BYPASS|DYNAMIC|EXPIRED|STALE|UPDATING|REVALIDATED|REFRESH_HIT|REFRESHHIT|UNCACHEABLE|NONE|ERROR)(?=$|[\s;:])/i', $part, $m ) ) {
				$tokens[] = strtoupper( $m[1] );
			}
		}

		return array_values( array_unique( $tokens ) );
	}

	/**
	 * Every cache layer the headers describe, in the order a response passes
	 * through them (outermost first). Nothing is short-circuited here: the
	 * HIT guard and the reuse classification read the same list differently.
	 *
	 * @param array<string,string> $headers Lower-case name => value.
	 * @return array<int,array{provider:string,states:string[],group:string}>
	 */
	public static function layers( array $headers ): array {
		$layers = array();
		$cdn    = self::CDN_HEADERS;
		$page   = self::PAGE_HEADERS;

		// "Hit from cloudfront" is CloudFront speaking through the generic header.
		if ( isset( $headers['x-cache'] ) && preg_match( '/^(?:Hit|Miss|RefreshHit|Error) from cloudfront$/iD', trim( $headers['x-cache'] ) ) ) {
			$cdn['x-cache'] = 'CloudFront';
			unset( $page['x-cache'] );
		}

		foreach ( $cdn as $key => $name ) {
			if ( isset( $headers[ $key ] ) ) {
				$layers[] = array(
					'provider' => $name,
					'states'   => self::status_tokens( $headers[ $key ] ),
					'group'    => 'cdn',
				);
			}
		}

		$by_name = array();
		foreach ( $page as $key => $name ) {
			if ( isset( $headers[ $key ] ) ) {
				$by_name[ $name ] = array_values( array_unique( array_merge( isset( $by_name[ $name ] ) ? $by_name[ $name ] : array(), self::status_tokens( $headers[ $key ] ) ) ) );
			}
		}
		if ( isset( $headers['x-runcache-type'] ) && ! isset( $by_name['RunCloud'] ) ) {
			$by_name['RunCloud'] = array();
		}
		foreach ( $by_name as $name => $states ) {
			$layers[] = array(
				'provider' => $name,
				'states'   => $states,
				'group'    => 'page',
			);
		}

		// RFC 9211: one member per cache, `name; hit` or `name; fwd=reason`. The
		// name may be a quoted string, so the separators are found outside
		// quotes while the quoted text is kept: hiding it, as outside_quotes()
		// does, dropped a quoted forwarding member and let the guard pass.
		if ( isset( $headers['cache-status'] ) ) {
			foreach ( self::split_outside_quotes( $headers['cache-status'], ',' ) as $member ) {
				$params = array_map( 'trim', self::split_outside_quotes( $member, ';' ) );
				$name   = self::unquote( (string) array_shift( $params ) );

				if ( '' === $name ) {
					continue;
				}

				// `hit` is a Structured Fields boolean: `hit=?0` says, explicitly,
				// that this cache did not serve the response, which is a miss for
				// the guard and not an absence of state it may step over.
				$states = array();
				foreach ( $params as $param ) {
					if ( preg_match( '/^hit(?:=\?1)?$/i', $param ) ) {
						$states[] = 'HIT';
					} elseif ( preg_match( '/^hit=\?0$/i', $param ) ) {
						$states[] = 'MISS';
					} elseif ( preg_match( '/^fwd=/i', $param ) ) {
						$states[] = 'FORWARDED';
					}
				}

				$layers[] = array(
					'provider' => 'Cache-Status: ' . substr( $name, 0, 60 ),
					'states'   => array_values( array_unique( $states ) ),
					'group'    => 'page',
				);
			}
		}

		$age = isset( $headers['age'] ) ? trim( $headers['age'] ) : '';
		if ( preg_match( '/^[0-9]+$/D', $age ) && (int) $age > 0 ) {
			$layers[] = array(
				'provider' => 'Age',
				'states'   => array( $age . ' s' ),
				'group'    => 'signal',
			);
		}

		if ( isset( $headers['x-varnish'] ) && preg_match( '/^\d+\s+\d+$/D', trim( $headers['x-varnish'] ) ) ) {
			$layers[] = array(
				'provider' => 'Varnish',
				'states'   => array( 'two IDs' ),
				'group'    => 'signal',
			);
		}

		return $layers;
	}

	/**
	 * How credibly this response was reused from a cache.
	 *
	 * - `hit`: a layer said HIT plainly, and nothing contradicts it. A CDN HIT
	 *   wins outright: the layers behind it were not asked, and their headers
	 *   may be a replay.
	 * - `possible`: only indirect evidence (Age, two Varnish IDs, a stale or
	 *   revalidated state).
	 * - `mixed`: reuse and non-reuse reported together.
	 * - `miss`: layers answered and none reused.
	 * - `unknown`: nothing recognisable at all.
	 *
	 * @param array<int,array{provider:string,states:string[],group:string}> $layers From layers().
	 */
	public static function reuse_state( array $layers ): string {
		foreach ( $layers as $layer ) {
			if ( 'cdn' !== $layer['group'] ) {
				continue;
			}
			if ( in_array( 'HIT', $layer['states'], true ) ) {
				return count( $layer['states'] ) > 1 ? 'mixed' : 'hit';
			}
			if ( array_intersect( self::REUSE_HINTS, $layer['states'] ) ) {
				return 'possible';
			}
		}

		$hit  = false;
		$miss = false;
		$hint = false;

		foreach ( $layers as $layer ) {
			if ( 'signal' === $layer['group'] ) {
				$hint = true;
				continue;
			}

			$states = $layer['states'];
			$hit    = $hit || in_array( 'HIT', $states, true );
			$miss   = $miss || (bool) array_intersect( $states, array_merge( self::NOT_SERVED, self::PASS_THROUGH ) );
			$hint   = $hint || (bool) array_intersect( $states, self::REUSE_HINTS );
		}

		// Indirect signals only count when nothing said HIT plainly.
		if ( $hit ) {
			$contradicted = false;
			foreach ( $layers as $layer ) {
				if ( 'signal' !== $layer['group'] && array_intersect( $layer['states'], self::NOT_SERVED ) ) {
					$contradicted = true;
				}
			}

			return $contradicted ? 'mixed' : 'hit';
		}

		if ( $hint ) {
			return $miss ? 'mixed' : 'possible';
		}

		return $miss ? 'miss' : 'unknown';
	}

	/**
	 * The HIT guard of the standard check: may a negotiated Markdown request be
	 * sent after this repeat HTML visit?
	 *
	 * Only when a layer reported HIT plainly and no layer reported a state in
	 * which it could have stored a response without serving it from memory
	 * (MISS, EXPIRED, a forwarded Cache-Status member, an ERROR) or one that
	 * only hints at reuse (STALE, REVALIDATED…). Layers that do not store this
	 * response at all — Cloudflare's DYNAMIC, BYPASS, PASS — are not caches on
	 * this path and do not block it; that is the Cloudflare-in-front-of-a-page-
	 * cache shape, and refusing it would refuse the commonest setup there is.
	 * Indirect signals (Age, two Varnish IDs) never qualify on their own.
	 *
	 * Deliberately conservative where headers may be a replay: a CDN HIT next
	 * to an inner MISS does not qualify, although the inner value may be stale.
	 * A layer that exposes no state at all cannot be checked by anyone and is a
	 * stated limit of the check, not a reason to refuse.
	 *
	 * @param array $row An inspected row (see inspect()).
	 */
	public static function guard_allows( array $row ): bool {
		if ( 200 !== ( isset( $row['status'] ) ? (int) $row['status'] : 0 ) || 'html' !== ( isset( $row['kind'] ) ? $row['kind'] : '' ) ) {
			return false;
		}

		$hit = false;

		foreach ( isset( $row['layers'] ) ? (array) $row['layers'] : array() as $layer ) {
			if ( 'signal' === $layer['group'] || ! $layer['states'] ) {
				continue;
			}

			$states = $layer['states'];

			if ( array_intersect( $states, self::NOT_SERVED ) || array_intersect( $states, self::REUSE_HINTS ) ) {
				return false;
			}

			if ( in_array( 'HIT', $states, true ) ) {
				$hit = true;
			} elseif ( array_diff( $states, self::PASS_THROUGH ) ) {
				return false;
			}
		}

		return $hit;
	}

	/**
	 * What the body is, given what the response says it is.
	 *
	 * - `markdown`: declared text/markdown and the body does not read as HTML.
	 * - `html`: declared HTML and the body opens like an HTML document.
	 * - `mismatch`: declared one format, carries the other.
	 * - `unknown`: empty, unreadable (still compressed, binary) or neither.
	 *
	 * Nothing here compares content: whether it is *the right* Markdown is not
	 * this check's question.
	 */
	public static function classify( string $content_type, string $body ): string {
		$mime = strtolower( trim( explode( ';', $content_type )[0] ) );
		$text = ltrim( (string) preg_replace( '/^\xEF\xBB\xBF/', '', $body ) );

		if ( '' === $text || self::unreadable( $text ) ) {
			return 'unknown';
		}

		$html     = self::opens_as_html( $text );
		$markdown = (bool) preg_match( '/^(?:---\r?\n|#{1,6}[ \t]+\S)/', $text );

		if ( 'text/markdown' === $mime ) {
			return $html ? 'mismatch' : 'markdown';
		}

		if ( 'text/html' === $mime || 'application/xhtml+xml' === $mime ) {
			if ( $html ) {
				return 'html';
			}

			return $markdown ? 'mismatch' : 'unknown';
		}

		return $markdown ? 'mismatch' : 'unknown';
	}

	/**
	 * Whether the text opens like an HTML document once any leading comments
	 * are skipped. The whole body is read, with no sampling cutoff: a long
	 * comment in front of the doctype (a cache or optimiser banner) must not
	 * turn an HTML page into "unknown", or an HTML body labelled as Markdown
	 * into "markdown". The comments are skipped with strpos(), not with a
	 * lazy pattern, so a body of a megabyte cannot exhaust the PCRE
	 * backtracking limit and quietly read as "not HTML".
	 */
	public static function opens_as_html( string $text ): bool {
		$offset = 0;
		$length = strlen( $text );

		while ( $offset < $length && 0 === substr_compare( $text, '<!--', $offset, 4 ) ) {
			$end = strpos( $text, '-->', $offset + 4 );

			if ( false === $end ) {
				return false;
			}

			$offset  = $end + 3;
			$offset += strspn( $text, " \t\r\n\f", $offset );
		}

		return 1 === preg_match( '~(?:<!doctype\s+html\b|<html\b|<head\b|<body\b)~iA', substr( $text, $offset, 64 ) );
	}

	/**
	 * Bytes that were not decoded: a gzip or zstd frame, or binary data.
	 */
	public static function unreadable( string $body ): bool {
		$head = substr( $body, 0, 512 );

		return 0 === strpos( $head, "\x1f\x8b" )
			|| 0 === strpos( $head, "\x28\xb5\x2f\xfd" )
			|| false !== strpos( $head, "\0" );
	}

	/**
	 * The two unambiguous wrong-page signals, and nothing weaker.
	 *
	 * - a body `postid-N` / `page-id-N` class naming another post;
	 * - a login form (`#loginform`) on a page carrying no post marker at all —
	 *   a login screen in place of the content. The same form in a sidebar
	 *   widget sits on a page that still carries its own marker, so it is not
	 *   a finding.
	 *
	 * An absent marker, a dynamic title or a body cut off before `<body>` says
	 * nothing either way.
	 *
	 * @return array{wrong_page:bool,login:bool}
	 */
	public static function page_signals( string $body, int $post_id ): array {
		$marker = self::page_marker( $body );

		// The attribute name must stand on its own: `\bid` also matched the
		// end of `data-id`, and `\bclass` the end of `data-class`.
		$form = (bool) preg_match( '~<form(?=[\s>/])[^>]*\sid\s*=\s*(["\']?)loginform\1[\s>/]~i', $body );

		return array(
			'wrong_page' => null !== $marker && $marker !== $post_id,
			'login'      => $form && null === $marker,
		);
	}

	/**
	 * The post a body `postid-N` / `page-id-N` class names, or null.
	 */
	public static function page_marker( string $body ): ?int {
		if ( preg_match( '~<body(?=[\s>/])[^>]*?\sclass\s*=\s*(["\'])(.*?)\1~is', $body, $m )
			&& preg_match( '/(?:^|\s)(?:postid|page-id)-(\d+)(?:\s|$)/', $m[2], $n ) ) {
			return (int) $n[1];
		}

		return null;
	}

	/**
	 * Builds the observation for one response.
	 *
	 * @param int                  $status  HTTP status (0 = no response).
	 * @param array<string,string> $headers Lower-case name => value.
	 * @param string               $body    Decoded body. The transport is asked for one byte more than $limit, so a body longer than $limit was cut, and one of exactly $limit is complete.
	 * @param int                  $post_id The post being checked.
	 * @param int                  $limit   The largest body read in full.
	 * @return array
	 */
	public static function inspect( int $status, array $headers, string $body, int $post_id, int $limit ): array {
		$layers = self::layers( $headers );
		$row    = array(
			'status'     => $status,
			'kind'       => 'unknown',
			'reuse'      => self::reuse_state( $layers ),
			'layers'     => $layers,
			'vary'       => self::varies_on_accept( isset( $headers['vary'] ) ? $headers['vary'] : '' ),
			'no_store'   => self::has_token( isset( $headers['cache-control'] ) ? $headers['cache-control'] : '', 'no-store' ),
			'wrong_page' => false,
			'login'      => false,
			'truncated'  => $limit > 0 && strlen( $body ) > $limit,
			'incomplete' => false,
			'unreadable' => false,
			'headers'    => self::display_headers( $headers ),
		);

		if ( 200 !== $status ) {
			return $row;
		}

		$row['unreadable'] = '' !== $body && self::unreadable( ltrim( $body ) );
		$row['kind']       = self::classify( isset( $headers['content-type'] ) ? $headers['content-type'] : '', $body );

		if ( 'html' === $row['kind'] ) {
			$row = array_merge( $row, self::page_signals( $body, $post_id ) );

			// A page cut before the end with no post marker could still hold a
			// login form past the cut: what the visitor got cannot be confirmed.
			$row['incomplete'] = $row['truncated'] && null === self::page_marker( $body );
		}

		return $row;
	}

	/**
	 * `x-nginx-cache` => `X-Nginx-Cache`.
	 */
	private static function canonical_name( string $key ): string {
		return implode( '-', array_map( 'ucfirst', explode( '-', $key ) ) );
	}
}
