<?php
/**
 * Cache Check: the request sequence, its signed state and its transport.
 *
 * The check runs in three phases, one admin-AJAX call each:
 *
 * - A: R1 ordinary visit, R2 the separate .md address, wait 2 s, R3 repeat visit;
 * - B: R4 Markdown requested at the normal address, R5 visit, wait 2 s, R6 visit;
 * - C: R7 and R8 with a browser's full Accept value, 1 s apart.
 *
 * Phase B is the only one that asks for Markdown at the normal address, so it is
 * the only one that could leave a Markdown copy in a cache that ignores Vary and
 * no-store. The standard check runs it only after R3 showed cache reuse (the HIT
 * guard, CacheResponseInspector::guard_allows()); the in-depth check runs it
 * after explicit consent. Phase C always runs.
 *
 * The phase logic takes its fetcher and its sleeper as arguments, so the order
 * of requests and every skip decision are covered by the plain test suite. Only
 * fetch() and the state signature touch WordPress.
 *
 * @package Diecieventi\SystemMarkdownAlternate
 */

namespace Diecieventi\SystemMarkdownAlternate;

defined( 'ABSPATH' ) || exit;

final class CacheCheckRunner {

	const TYPE_STANDARD = 'standard';
	const TYPE_DEEP     = 'deep';

	/** Seconds a signed phase state stays valid. */
	const TTL = 120;

	/** Per-request timeout, in seconds. */
	const TIMEOUT = 3;

	/** Bytes kept per response (provisional; see docs/cache-check-plan.md). */
	const SIZE_LIMIT = 1048576;

	/** Longest signed state accepted back from the browser. */
	const MAX_TOKEN_LENGTH = 131072;

	/** An ordinary visit. */
	const ACCEPT_VISIT = 'text/html,application/xhtml+xml';

	/** What a desktop browser actually sends. */
	const ACCEPT_BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

	/** A Markdown request. */
	const ACCEPT_MARKDOWN = 'text/markdown';

	/** The last phase. */
	const LAST_PHASE = 3;

	/**
	 * Whether a URL has exactly the site's scheme, host and effective port, and
	 * carries no credentials or fragment.
	 */
	public static function same_origin( string $url, string $home ): bool {
		if ( '' === $url || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return false;
		}

		$site = wp_parse_url( $home );
		$u    = wp_parse_url( $url );

		if ( ! is_array( $site ) || ! is_array( $u ) || empty( $u['host'] ) || empty( $u['scheme'] ) || empty( $site['host'] ) || empty( $site['scheme'] )
			|| isset( $u['user'] ) || isset( $u['pass'] ) || isset( $u['fragment'] ) ) {
			return false;
		}

		$scheme = strtolower( $u['scheme'] );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || strtolower( $site['scheme'] ) !== $scheme || 0 !== strcasecmp( $site['host'], $u['host'] ) ) {
			return false;
		}

		$default = 'https' === $scheme ? 443 : 80;

		return ( isset( $site['port'] ) ? (int) $site['port'] : $default ) === ( isset( $u['port'] ) ? (int) $u['port'] : $default );
	}

	/**
	 * Resolves a pasted address to the post it belongs to, and rebuilds both
	 * addresses from WordPress rather than trusting the input.
	 *
	 * @throws \RuntimeException With a user-facing message when it is not usable.
	 * @return array{id:int,url:string,md:string}
	 */
	public static function resolve( string $raw ): array {
		$raw = trim( $raw );

		if ( strlen( $raw ) > 2048 || ! self::same_origin( $raw, home_url( '/' ) ) ) {
			throw new \RuntimeException( esc_html__( 'Paste the full address of a page on this site, without the # sign and anything after it, or choose an example.', 'system-markdown-alternate' ) );
		}

		$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
		if ( '.md' === strtolower( substr( untrailingslashit( $path ), -3 ) ) ) {
			throw new \RuntimeException( esc_html__( 'Paste the normal page address, not its .md address.', 'system-markdown-alternate' ) );
		}

		$id   = (int) url_to_postid( $raw );
		$post = $id ? get_post( $id ) : null;

		if ( ! $post instanceof \WP_Post || ! self::eligible( $post ) ) {
			throw new \RuntimeException( esc_html__( 'Choose a published page or post that has a Markdown version: no password, and a content type enabled in General.', 'system-markdown-alternate' ) );
		}

		$url = (string) get_permalink( $post );

		// The input has to BE the permalink (a trailing slash aside): an extra
		// query or a different spelling is a different URL, and possibly a
		// different cache entry from the one visitors use.
		if ( ! self::same_origin( $url, home_url( '/' ) ) || untrailingslashit( $url ) !== untrailingslashit( $raw ) ) {
			throw new \RuntimeException( esc_html__( 'Paste the address exactly as WordPress shows it, without tracking parameters.', 'system-markdown-alternate' ) );
		}

		$md = MetadataBuilder::markdown_url( $post );

		// Plain permalinks have no separate .md address: markdown_url() falls
		// back to ?format=markdown, which is negotiation, not a second address.
		if ( ! self::same_origin( $md, home_url( '/' ) ) || null !== wp_parse_url( $md, PHP_URL_QUERY ) ) {
			$md = '';
		}

		return array(
			'id'  => $id,
			'url' => $url,
			'md'  => $md,
		);
	}

	/**
	 * The first item a paged source offers that passes $accept, or null.
	 *
	 * Eligibility is decided in PHP (post format, page-builder veto,
	 * WooCommerce pages…), so it cannot be part of the query: a single batch
	 * of the oldest posts, all of them excluded, used to hide an eligible one
	 * further on. Batches are read until one is accepted, the source runs dry
	 * or $max_batches is reached — the cap keeps an admin request bounded on
	 * a site where thousands of posts of one type are all excluded.
	 *
	 * @param callable $batch       fn( int $page ): array — page numbers start at 1.
	 * @param callable $accept      fn( mixed $item ): bool.
	 * @param int      $max_batches Most batches read.
	 * @return mixed|null
	 */
	public static function first_accepted( callable $batch, callable $accept, int $max_batches ) {
		for ( $page = 1; $page <= $max_batches; ++$page ) {
			$items = (array) $batch( $page );

			foreach ( $items as $item ) {
				if ( $accept( $item ) ) {
					return $item;
				}
			}

			if ( ! $items ) {
				break;
			}
		}

		return null;
	}

	/**
	 * The serving rules plus public visibility, and never the posts page: its
	 * permalink is the blog index, not this post.
	 */
	public static function eligible( \WP_Post $post ): bool {
		if ( ! PostSupport::is_servable( $post ) || ! is_post_publicly_viewable( $post ) ) {
			return false;
		}

		return ! ( 'page' === $post->post_type && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === (int) $post->ID );
	}

	/**
	 * The state before phase A.
	 *
	 * @param array{id:int,url:string,md:string} $target From resolve().
	 */
	public static function start( array $target, string $type ): array {
		return array(
			'v'       => 1,
			'type'    => $type,
			'id'      => (int) $target['id'],
			'url'     => (string) $target['url'],
			'md'      => (string) $target['md'],
			'phase'   => 1,
			'expires' => time() + self::TTL,
			'rows'    => array(),
		);
	}

	/**
	 * Runs the phase the state points at.
	 *
	 * @param array         $state From start() or open().
	 * @param callable      $fetch fn( string $url, string $accept ): array — an inspected row.
	 * @param callable|null $sleep fn( int $seconds ): void.
	 * @return array{rows:array,next:array|null} `next` is the state for the following phase, null when the check is over.
	 */
	public static function run_phase( array $state, callable $fetch, ?callable $sleep = null ): array {
		$sleep = $sleep ? $sleep : static function ( $seconds ) {
			sleep( $seconds );
		};
		$rows  = (array) $state['rows'];
		$phase = (int) $state['phase'];
		$url   = (string) $state['url'];
		$next  = 0;

		if ( 1 === $phase ) {
			$rows['R1'] = $fetch( $url, self::ACCEPT_VISIT );

			// Nothing usable as an anonymous visitor: a definitive block ends the check.
			if ( 'html' !== $rows['R1']['kind'] ) {
				return self::finish( $state, $rows, 0 );
			}

			$rows['R2'] = '' !== $state['md']
				? $fetch( (string) $state['md'], self::ACCEPT_MARKDOWN )
				: self::skipped( 'plain' );

			$sleep( 2 );
			$rows['R3'] = $fetch( $url, self::ACCEPT_VISIT );

			// A visitor already received Markdown, before this check asked for
			// it at the page: the result is red and nothing more is sent.
			if ( 'markdown' === $rows['R3']['kind'] ) {
				return self::finish( $state, self::stop_after( $rows, 'R3' ), 0 );
			}

			$decision = self::phase_b_decision( $rows, (string) $state['type'] );
			if ( 'run' === $decision ) {
				$next = 2;
			} else {
				foreach ( array( 'R4', 'R5', 'R6' ) as $step ) {
					$rows[ $step ] = self::skipped( $decision );
				}
				$next = 3;
			}
		} elseif ( 2 === $phase ) {
			// Re-derived from the signed observations: a state cannot be bent
			// into running phase B the guard refused.
			if ( 'run' !== self::phase_b_decision( $rows, (string) $state['type'] ) ) {
				throw new \RuntimeException( esc_html__( 'The check expired or the page changed. Start again.', 'system-markdown-alternate' ) );
			}

			$rows['R4'] = $fetch( $url, self::ACCEPT_MARKDOWN );
			$rows['R5'] = $fetch( $url, self::ACCEPT_VISIT );

			if ( 'markdown' === $rows['R5']['kind'] ) {
				return self::finish( $state, self::stop_after( $rows, 'R5' ), 0 );
			}

			$sleep( 2 );
			$rows['R6'] = $fetch( $url, self::ACCEPT_VISIT );

			if ( 'markdown' === $rows['R6']['kind'] ) {
				return self::finish( $state, self::stop_after( $rows, 'R6' ), 0 );
			}

			$next = 3;
		} elseif ( 3 === $phase ) {
			$rows['R7'] = $fetch( $url, self::ACCEPT_BROWSER );

			if ( 'markdown' === $rows['R7']['kind'] ) {
				return self::finish( $state, self::stop_after( $rows, 'R7' ), 0 );
			}

			$sleep( 1 );
			$rows['R8'] = $fetch( $url, self::ACCEPT_BROWSER );
		} else {
			throw new \RuntimeException( esc_html__( 'The check expired or the page changed. Start again.', 'system-markdown-alternate' ) );
		}

		return self::finish( $state, $rows, $next );
	}

	/**
	 * Whether phase B may run: `run`, or the reason it is skipped.
	 *
	 * - `unusable`: R1 or R3 was not a usable HTML page. Both checks need them
	 *   before asking for Markdown at the normal address.
	 * - `guard`: the standard check saw no qualifying reuse at R3.
	 */
	public static function phase_b_decision( array $rows, string $type ): string {
		foreach ( array( 'R1', 'R3' ) as $step ) {
			if ( ! isset( $rows[ $step ]['kind'] ) || 'html' !== $rows[ $step ]['kind'] || 200 !== (int) $rows[ $step ]['status'] ) {
				return 'unusable';
			}
		}

		if ( self::TYPE_DEEP === $type ) {
			return 'run';
		}

		return CacheResponseInspector::guard_allows( $rows['R3'] ) ? 'run' : 'guard';
	}

	/**
	 * Serializes and signs a state for the browser to hand back.
	 */
	public static function seal( array $state ): string {
		$payload = base64_encode( (string) wp_json_encode( $state ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transport of signed JSON as one form field.

		return $payload . '.' . self::signature( $payload );
	}

	/**
	 * Verifies a token and returns its state, or throws.
	 *
	 * Bound to the site, the user and the login session by the signature, and to
	 * the check type here: a standard run cannot be continued as an in-depth one.
	 * A token can be replayed until it expires (no server-side record); the
	 * disabled buttons are what enforce one run per click.
	 *
	 * @throws \RuntimeException When it is forged, expired or for another check.
	 */
	public static function open( string $token, string $type ): array {
		$parts = strlen( $token ) <= self::MAX_TOKEN_LENGTH ? explode( '.', $token, 2 ) : array();

		if ( 2 === count( $parts ) && hash_equals( self::signature( $parts[0] ), $parts[1] ) ) {
			$state = json_decode( (string) base64_decode( $parts[0], true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoded only after the signature matched.

			if ( is_array( $state ) && isset( $state['v'], $state['type'], $state['expires'], $state['phase'], $state['rows'], $state['id'], $state['url'], $state['md'] )
				&& 1 === $state['v'] && $type === $state['type'] && (int) $state['expires'] >= time()
				&& (int) $state['phase'] >= 2 && (int) $state['phase'] <= self::LAST_PHASE && is_array( $state['rows'] ) ) {
				return $state;
			}
		}

		throw new \RuntimeException( esc_html__( 'The check expired or the page changed. Start again.', 'system-markdown-alternate' ) );
	}

	/**
	 * One anonymous request, inspected.
	 *
	 * No cookies, no credentials, no cache busters, no forced revalidation, no
	 * redirects followed. Accept-Encoding is deliberately NOT set: WordPress's
	 * curl transport advertises what it can decode, and a hand-written value
	 * listing an encoding it cannot decode is what makes it re-send a request.
	 * The guard below covers the remaining case, a server that sends a broken
	 * or unadvertised encoding anyway.
	 *
	 * @return array An inspected row, plus `accept`, `ms` and `error`.
	 */
	public static function fetch( string $url, string $accept, int $post_id ): array {
		$guard = new CacheCheckRetryGuard();
		$guard->attach();

		$start  = microtime( true );
		$result = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				// One byte past the limit: Requests cuts the body to exactly
				// the size it is given, so only the extra byte tells a body
				// that was cut from one that is exactly SIZE_LIMIT long.
				'limit_response_size' => self::SIZE_LIMIT + 1,
				'sslverify'           => true,
				'cookies'             => array(),
				'headers'             => array( 'Accept' => $accept ),
			)
		);
		$ms     = (int) round( ( microtime( true ) - $start ) * 1000 );

		$guard->detach();

		if ( is_wp_error( $result ) ) {
			$row          = CacheResponseInspector::inspect( 0, array(), '', $post_id, self::SIZE_LIMIT );
			$row['error'] = $guard->blocked() ? 'encoding' : sanitize_key( (string) $result->get_error_code() );
		} else {
			$headers = array();
			foreach ( CacheResponseInspector::display_names() as $key => $unused ) {
				$value = wp_remote_retrieve_header( $result, $key );
				$value = trim( implode( ', ', (array) $value ) );

				if ( '' !== $value ) {
					$headers[ $key ] = $value;
				}
			}

			$row          = CacheResponseInspector::inspect( (int) wp_remote_retrieve_response_code( $result ), $headers, (string) wp_remote_retrieve_body( $result ), $post_id, self::SIZE_LIMIT );
			$row['error'] = '';
		}

		$row['accept'] = $accept;
		$row['ms']     = $ms;

		return $row;
	}

	/**
	 * @param string $reason `plain`, `guard`, `unusable` or `stopped`.
	 */
	public static function skipped( string $reason ): array {
		return array(
			'kind'   => 'skipped',
			'reason' => $reason,
		);
	}

	/**
	 * After a visitor received Markdown, the remaining visits are not sent: the
	 * result is already red, and the cache must be cleared first anyway.
	 */
	private static function stop_after( array $rows, string $step ): array {
		$steps = array( 'R1', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8' );

		foreach ( array_slice( $steps, (int) array_search( $step, $steps, true ) + 1 ) as $later ) {
			if ( ! isset( $rows[ $later ] ) ) {
				$rows[ $later ] = self::skipped( 'stopped' );
			}
		}

		return $rows;
	}

	private static function finish( array $state, array $rows, int $next ): array {
		if ( $next < 1 ) {
			return array(
				'rows' => $rows,
				'next' => null,
			);
		}

		$state['rows']    = $rows;
		$state['phase']   = $next;
		$state['expires'] = time() + self::TTL;

		return array(
			'rows' => $rows,
			'next' => $state,
		);
	}

	private static function signature( string $payload ): string {
		return hash_hmac(
			'sha256',
			'sysmda_cache_check|' . get_current_blog_id() . '|' . get_current_user_id() . '|' . wp_get_session_token() . '|' . $payload,
			wp_salt( 'nonce' )
		);
	}
}
