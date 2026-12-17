<?php
/**
 * Cache Check: turns the observed steps into one consistent result.
 *
 * Pure logic. The UI and the copied report both read what this returns, so
 * they cannot disagree: findings are grouped by a stable code, never by their
 * translated text, and the overall level is derived from the five checks and
 * the findings rather than decided separately.
 *
 * @package Diecieventi\SystemMarkdownAlternate
 */

namespace Diecieventi\SystemMarkdownAlternate;

defined( 'ABSPATH' ) || exit;

final class CacheCheckVerdict {

	/** Steps where an ordinary visitor asks for HTML. */
	const VISITOR_STEPS = array( 'R1', 'R3', 'R5', 'R6', 'R7', 'R8' );

	/** The visits that follow the Markdown request at the normal address. */
	const AFTER_STEPS = array( 'R5', 'R6', 'R7', 'R8' );

	/** Severity ranking, highest first. */
	const SEVERITY = array(
		'fail' => 3,
		'warn' => 2,
		'info' => 1,
	);

	/**
	 * @param array<string,array> $rows     Observed steps keyed R1…R8 (absent = not reached).
	 * @param bool                $finished Whether every scheduled phase returned.
	 * @return array{level:string,title:string,next:string,checks:array,issues:array,comparison:string[],providers:string[],markdown_requested:bool}
	 */
	public static function explain( array $rows, bool $finished ): array {
		$found = array();
		$add   = static function ( string $code, string $severity, string $step ) use ( &$found ) {
			if ( ! isset( $found[ $code ] ) ) {
				$found[ $code ] = array(
					'code'     => $code,
					'severity' => $severity,
					'steps'    => array(),
				);
			}
			$found[ $code ]['steps'][] = $step;
		};

		foreach ( $rows as $step => $row ) {
			$kind = isset( $row['kind'] ) ? $row['kind'] : 'unknown';

			if ( 'skipped' === $kind ) {
				if ( 'guard' === ( isset( $row['reason'] ) ? $row['reason'] : '' ) && 'R4' === $step ) {
					$add( 'guard_skipped', 'info', $step );
				}
				continue;
			}

			$status = isset( $row['status'] ) ? (int) $row['status'] : 0;

			if ( in_array( $step, self::VISITOR_STEPS, true ) ) {
				if ( 'markdown' === $kind ) {
					$add( 'visitor_markdown', 'fail', $step );
				} elseif ( 'mismatch' === $kind ) {
					$add( 'visitor_mismatch', 'warn', $step );
				} elseif ( 'html' === $kind ) {
					if ( ! empty( $row['login'] ) ) {
						$add( 'login_page', 'warn', $step );
					} elseif ( ! empty( $row['wrong_page'] ) ) {
						$add( 'wrong_page', 'warn', $step );
					}
					if ( empty( $row['vary'] ) ) {
						$add( 'missing_vary', 'warn', $step );
					}
					if ( ! empty( $row['incomplete'] ) ) {
						$add( 'incomplete', 'info', $step );
					}
				} else {
					self::add_access( $add, $row, $step );
				}
			} elseif ( 'R2' === $step ) {
				if ( 'markdown' !== $kind ) {
					if ( 200 === $status || 406 === $status ) {
						$add( 'md_link_failed', 'warn', $step );
					} else {
						self::add_access( $add, $row, $step );
					}
				}
			} elseif ( 'R4' === $step ) {
				if ( 'markdown' === $kind ) {
					if ( empty( $row['no_store'] ) ) {
						$add( 'missing_no_store', 'warn', $step );
					}
					if ( empty( $row['vary'] ) ) {
						$add( 'missing_vary', 'warn', $step );
					}
					if ( in_array( isset( $row['reuse'] ) ? $row['reuse'] : '', array( 'hit', 'possible', 'mixed' ), true ) ) {
						$add( 'markdown_reused', 'warn', $step );
					}
				} elseif ( 'html' === $kind ) {
					$add( 'negotiation_html', 'warn', $step );
				} elseif ( 'mismatch' === $kind || 406 === $status ) {
					$add( 'negotiation_failed', 'warn', $step );
				} else {
					self::add_access( $add, $row, $step );
				}
			}
		}

		$checks = self::checks( $rows, $found );
		$level  = self::level( $checks, $found, $finished );
		$issues = array_values( $found );

		usort(
			$issues,
			static function ( $a, $b ) {
				return self::SEVERITY[ $b['severity'] ] <=> self::SEVERITY[ $a['severity'] ];
			}
		);

		foreach ( $issues as $i => $issue ) {
			$issues[ $i ]['count'] = count( $issue['steps'] );
			$issues[ $i ]['text']  = self::issue_text( $issue['code'] );
		}

		list( $title, $next ) = self::headline( $level, $checks, $found, $rows, $finished );

		return array(
			'level'              => $level,
			'title'              => $title,
			'next'               => $next,
			'checks'             => $checks,
			'issues'             => $issues,
			'comparison'         => self::comparison( $rows ),
			'providers'          => self::providers( $rows ),
			'markdown_requested' => isset( $rows['R4'] ) && 'skipped' !== ( isset( $rows['R4']['kind'] ) ? $rows['R4']['kind'] : '' ),
		);
	}

	/**
	 * A step that produced no usable answer: no response, a redirect, an
	 * access refusal, an error status, or bytes that could not be read.
	 */
	private static function add_access( callable $add, array $row, string $step ): void {
		$status = isset( $row['status'] ) ? (int) $row['status'] : 0;

		if ( 0 === $status ) {
			$add( 'no_response', 'info', $step );
		} elseif ( $status >= 300 && $status < 400 ) {
			$add( 'redirected', 'info', $step );
		} elseif ( in_array( $status, array( 401, 403, 407, 451 ), true ) ) {
			$add( 'access_denied', 'info', $step );
		} elseif ( 200 !== $status ) {
			$add( 'http_error', 'info', $step );
		} else {
			$add( 'unreadable', 'info', $step );
		}
	}

	/**
	 * The five checks, each pass / warn / fail / unknown / neutral.
	 *
	 * @param array<string,array> $rows  Observed steps.
	 * @param array<string,array> $found Findings by code.
	 */
	private static function checks( array $rows, array $found ): array {
		$kind = static function ( string $step ) use ( $rows ) {
			return isset( $rows[ $step ]['kind'] ) ? $rows[ $step ]['kind'] : '';
		};

		// 1. What visitors received after Markdown was requested at their address.
		if ( isset( $found['visitor_markdown'] ) ) {
			$visitors = 'fail';
		} elseif ( 'markdown' !== $kind( 'R4' ) && 'html' !== $kind( 'R4' ) ) {
			// Not requested (guard, not reached) or no usable answer: nothing to judge.
			$visitors = 'unknown';
		} elseif ( isset( $found['visitor_mismatch'] ) || isset( $found['login_page'] ) || isset( $found['wrong_page'] ) ) {
			$visitors = 'warn';
		} else {
			$all = true;
			foreach ( self::AFTER_STEPS as $step ) {
				$all = $all && 'html' === $kind( $step ) && empty( $rows[ $step ]['incomplete'] );
			}
			$visitors = $all ? 'pass' : 'unknown';
		}

		// 2. The separate .md address.
		$link = $kind( 'R2' );
		if ( 'skipped' === $link ) {
			$md_link = 'neutral';
		} elseif ( 'markdown' === $link ) {
			$md_link = 'pass';
		} else {
			$md_link = isset( $found['md_link_failed'] ) ? 'warn' : 'unknown';
		}

		// 3. Markdown at the normal address.
		$negotiated = $kind( 'R4' );
		if ( 'markdown' === $negotiated ) {
			$negotiation = 'pass';
		} elseif ( isset( $found['negotiation_html'] ) || isset( $found['negotiation_failed'] ) ) {
			$negotiation = 'warn';
		} else {
			$negotiation = 'unknown';
		}

		// 4. A cache visibly reused the HTML on a repeat visit.
		$reused = false;
		foreach ( array( 'R3', 'R8' ) as $step ) {
			$reused = $reused || ( 'html' === $kind( $step ) && 'hit' === ( isset( $rows[ $step ]['reuse'] ) ? $rows[ $step ]['reuse'] : '' ) );
		}
		$reuse = $reused ? 'pass' : 'unknown';

		// 5. Protection: what the responses told caches, and whether it held.
		if ( isset( $found['visitor_markdown'] ) ) {
			$protection = 'fail';
		} elseif ( 'markdown' !== $negotiated ) {
			$protection = 'unknown';
		} elseif ( isset( $found['missing_no_store'] ) || isset( $found['missing_vary'] ) || isset( $found['markdown_reused'] ) ) {
			$protection = 'warn';
		} else {
			$protection = 'pass';
		}

		$out = array();
		foreach ( array(
			'visitors'    => $visitors,
			'md_link'     => $md_link,
			'negotiation' => $negotiation,
			'reuse'       => $reuse,
			'protection'  => $protection,
		) as $key => $state ) {
			$out[ $key ] = array(
				'state' => $state,
				'text'  => self::check_text( $key, $state, $found ),
			);
		}

		return $out;
	}

	/**
	 * Red failure, amber warning, informational uncertainty, then green. Green
	 * needs every applicable check passed and every scheduled phase returned.
	 */
	private static function level( array $checks, array $found, bool $finished ): string {
		$states = array_column( $checks, 'state' );

		if ( in_array( 'fail', $states, true ) ) {
			return 'fail';
		}

		foreach ( $found as $issue ) {
			if ( 'warn' === $issue['severity'] ) {
				return 'warn';
			}
		}

		if ( in_array( 'warn', $states, true ) ) {
			return 'warn';
		}

		if ( ! $finished || in_array( 'unknown', $states, true ) || $found ) {
			return 'info';
		}

		return 'pass';
	}

	/**
	 * Title and next step. The informational cases are told apart by the state
	 * of the five checks, never by which finding codes happen to be present:
	 * a result line must not contradict the checks printed beneath it.
	 */
	private static function headline( string $level, array $checks, array $found, array $rows, bool $finished ): array {
		$state = static function ( string $key ) use ( $checks ) {
			return $checks[ $key ]['state'];
		};

		switch ( $level ) {
			case 'fail':
				return array(
					__( 'A normal visit received Markdown', 'system-markdown-alternate' ),
					__( 'Clear every page cache now (WordPress, host and CDN), then open the page in a private window. If a visit can still receive Markdown, ask your host to respect Vary: Accept or to bypass the cache when Accept contains text/markdown.', 'system-markdown-alternate' ),
				);
			case 'warn':
				return array(
					__( 'Visitors received HTML, but something needs attention', 'system-markdown-alternate' ),
					self::warn_next( $found ),
				);
			case 'pass':
				return array(
					__( 'No problem detected during this check', 'system-markdown-alternate' ),
					__( 'This covers only this address, these visits and the route your server took to reach its own site. Visitors may reach the site through a different route.', 'system-markdown-alternate' ),
				);
		}

		if ( ! $finished && isset( $rows['R1']['kind'] ) && 'html' === $rows['R1']['kind'] ) {
			return array(
				__( 'The check did not finish', 'system-markdown-alternate' ),
				__( 'Only part of the visits returned, so no result is given for the rest. Run the check again; if Markdown may have been requested at the normal address, clear the page caches first.', 'system-markdown-alternate' ),
			);
		}

		if ( isset( $found['guard_skipped'] ) ) {
			return array(
				__( 'Negotiation through the cache could not be determined', 'system-markdown-alternate' ),
				__( 'The repeat visit before the Markdown request did not show the reuse the standard check needs (a plain HIT, and no layer reporting a miss), so Markdown was not requested at the normal address. Run the in-depth check, or follow the manual check in the troubleshooting guide.', 'system-markdown-alternate' ),
			);
		}

		if ( 'html' !== ( isset( $rows['R1']['kind'] ) ? $rows['R1']['kind'] : '' ) ) {
			return array(
				__( 'The check could not complete', 'system-markdown-alternate' ),
				__( 'Your server could not read the page as an anonymous visitor. Open the address in a private window, check redirects, logins and firewall rules, then try again.', 'system-markdown-alternate' ),
			);
		}

		if ( 'pass' === $state( 'negotiation' ) && in_array( $state( 'md_link' ), array( 'pass', 'neutral' ), true ) && 'pass' === $state( 'visitors' ) && 'unknown' === $state( 'reuse' ) ) {
			return array(
				__( 'Both formats worked; cache use is unclear', 'system-markdown-alternate' ),
				__( 'No cache confirmed reusing the page during the check. Caching may be off for this route, or the cache does not say so in its headers. Ask your host if you expect a page cache.', 'system-markdown-alternate' ),
			);
		}

		return array(
			__( 'Some visits could not be confirmed', 'system-markdown-alternate' ),
			__( 'At least one visit gave no answer the check could use, so the checks that depend on it are left open (see Findings). Run the check again; if it repeats, open the address in a private window and look for errors, redirects or security rules.', 'system-markdown-alternate' ),
		);
	}

	private static function warn_next( array $found ): string {
		if ( isset( $found['markdown_reused'] ) || isset( $found['missing_no_store'] ) || isset( $found['missing_vary'] ) || isset( $found['negotiation_html'] ) ) {
			return __( 'Ask your host to respect Vary: Accept, or to bypass the page cache when Accept contains text/markdown. Share the copied report with them.', 'system-markdown-alternate' );
		}

		if ( isset( $found['md_link_failed'] ) ) {
			return __( 'Open the separate .md address in a private window and check for redirects or a security rule blocking it.', 'system-markdown-alternate' );
		}

		return __( 'Open the address in a private window and compare it with what the check saw. Share the copied report with your host if they differ.', 'system-markdown-alternate' );
	}

	private static function check_text( string $key, string $state, array $found ): string {
		$texts = array(
			'visitors'    => array(
				'pass'    => __( 'All four visits after the Markdown request received HTML.', 'system-markdown-alternate' ),
				'warn'    => __( 'Visits after the Markdown request received an unexpected page.', 'system-markdown-alternate' ),
				'fail'    => __( 'A normal visit received Markdown instead of the web page.', 'system-markdown-alternate' ),
				'unknown' => isset( $found['guard_skipped'] )
					? __( 'Visits after a Markdown request were not tested: Markdown was not requested at the normal address.', 'system-markdown-alternate' )
					: __( 'Not every visit after the Markdown request could be confirmed.', 'system-markdown-alternate' ),
			),
			'md_link'     => array(
				'pass'    => __( 'The separate .md address returned Markdown.', 'system-markdown-alternate' ),
				'warn'    => __( 'The separate .md address did not return Markdown.', 'system-markdown-alternate' ),
				'unknown' => __( 'The separate .md address could not be verified.', 'system-markdown-alternate' ),
				'neutral' => __( 'This site uses plain permalinks, so there is no separate .md address to test.', 'system-markdown-alternate' ),
			),
			'negotiation' => array(
				'pass'    => __( 'The normal address returned Markdown when asked for it.', 'system-markdown-alternate' ),
				'warn'    => __( 'The normal address did not return Markdown when asked for it.', 'system-markdown-alternate' ),
				'unknown' => isset( $found['guard_skipped'] )
					? __( 'Markdown at the normal address was not requested: the repeat visit did not show the reuse the standard check needs.', 'system-markdown-alternate' )
					: __( 'Markdown at the normal address could not be verified.', 'system-markdown-alternate' ),
			),
			'reuse'       => array(
				'pass'    => __( 'A cache reported serving the saved page on a repeat visit.', 'system-markdown-alternate' ),
				'unknown' => __( 'No cache confirmed serving a saved page on a repeat visit.', 'system-markdown-alternate' ),
			),
			'protection'  => array(
				'pass'    => __( 'The responses carried the expected cache instructions, and no visitor received Markdown.', 'system-markdown-alternate' ),
				'warn'    => __( 'Some cache instructions were missing, or a cache may have saved the Markdown response.', 'system-markdown-alternate' ),
				'fail'    => __( 'Cache protection did not hold: a visitor received Markdown.', 'system-markdown-alternate' ),
				'unknown' => __( 'Cache protection could not be checked: no Markdown response was observed at the normal address.', 'system-markdown-alternate' ),
			),
		);

		return isset( $texts[ $key ][ $state ] ) ? $texts[ $key ][ $state ] : '';
	}

	/**
	 * Human text for a finding code. The code is what groups and sorts; this is
	 * only what is shown.
	 */
	public static function issue_text( string $code ): string {
		switch ( $code ) {
			case 'visitor_markdown':
				return __( 'A normal visit received Markdown. Visitors could see plain text instead of the page.', 'system-markdown-alternate' );
			case 'visitor_mismatch':
				return __( 'A normal visit received content that does not match its declared format.', 'system-markdown-alternate' );
			case 'login_page':
				return __( 'A login screen was returned instead of the page.', 'system-markdown-alternate' );
			case 'wrong_page':
				return __( 'The returned page belongs to a different post.', 'system-markdown-alternate' );
			case 'missing_vary':
				return __( 'The response did not tell caches that this address returns different formats (Vary: Accept).', 'system-markdown-alternate' );
			case 'missing_no_store':
				return __( 'The Markdown response at the normal address did not ask caches not to store it (no-store).', 'system-markdown-alternate' );
			case 'markdown_reused':
				return __( 'A cache may have saved the Markdown response at the normal address.', 'system-markdown-alternate' );
			case 'negotiation_html':
				return __( 'Asking for Markdown at the normal address returned the web page. Agents get HTML there; the .md address is unaffected.', 'system-markdown-alternate' );
			case 'negotiation_failed':
				return __( 'Asking for Markdown at the normal address did not return usable Markdown.', 'system-markdown-alternate' );
			case 'md_link_failed':
				return __( 'The separate .md address did not return Markdown.', 'system-markdown-alternate' );
			case 'guard_skipped':
				return __( 'Markdown was not requested at the normal address, because the repeat visit did not show the reuse the standard check needs.', 'system-markdown-alternate' );
			case 'incomplete':
				return __( 'The page was larger than the check reads, and the part read does not show which post it is: what the visitor received could not be confirmed.', 'system-markdown-alternate' );
			case 'no_response':
				return __( 'No response: the request failed or timed out after three seconds.', 'system-markdown-alternate' );
			case 'redirected':
				return __( 'The address redirected. The check does not follow redirects.', 'system-markdown-alternate' );
			case 'access_denied':
				return __( 'Access was refused (authentication or a security rule).', 'system-markdown-alternate' );
			case 'http_error':
				return __( 'The server answered with an error status.', 'system-markdown-alternate' );
			case 'unreadable':
				return __( 'The response could not be read or identified.', 'system-markdown-alternate' );
		}

		return $code;
	}

	/**
	 * The same provider seen on both browser-preference visits, when each
	 * reported a single HIT or MISS: the plainest view of reuse there is.
	 *
	 * @return string[] e.g. "NGINX · MISS → HIT".
	 */
	private static function comparison( array $rows ): array {
		if ( 'html' !== ( isset( $rows['R7']['kind'] ) ? $rows['R7']['kind'] : '' ) || 'html' !== ( isset( $rows['R8']['kind'] ) ? $rows['R8']['kind'] : '' ) ) {
			return array();
		}

		$before = array();
		foreach ( (array) $rows['R7']['layers'] as $layer ) {
			$before[ $layer['provider'] ] = $layer['states'];
		}

		$out = array();
		foreach ( (array) $rows['R8']['layers'] as $layer ) {
			$a = isset( $before[ $layer['provider'] ] ) ? $before[ $layer['provider'] ] : array();
			$b = $layer['states'];

			if ( 1 === count( $a ) && 1 === count( $b ) && in_array( $a[0], array( 'HIT', 'MISS' ), true ) && in_array( $b[0], array( 'HIT', 'MISS' ), true ) ) {
				$out[] = $layer['provider'] . ' · ' . $a[0] . ' → ' . $b[0];
			}
		}

		return $out;
	}

	/**
	 * Every cache provider named during the check (indirect signals excluded).
	 *
	 * @return string[]
	 */
	private static function providers( array $rows ): array {
		$seen = array();

		foreach ( $rows as $row ) {
			foreach ( isset( $row['layers'] ) ? (array) $row['layers'] : array() as $layer ) {
				if ( 'signal' !== $layer['group'] ) {
					$seen[ $layer['provider'] ] = true;
				}
			}
		}

		return array_keys( $seen );
	}
}
