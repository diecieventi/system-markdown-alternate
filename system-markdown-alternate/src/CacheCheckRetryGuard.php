<?php
/**
 * Cache Check: stops the curl transport from silently sending a request twice.
 *
 * WordPress's bundled Requests library (Transport/Curl.php) re-runs a request
 * with `CURLOPT_ENCODING 'none'` when curl reports CURLE_BAD_CONTENT_ENCODING or
 * CURLE_WRITE_ERROR. For an ordinary GET that is harmless. For the Cache Check
 * it is not: a second R4 is a second Markdown request at the normal address,
 * which the check promises to send at most once, and nothing in the response
 * reveals that it happened.
 *
 * The retry sits between the `curl.after_send` hook and the retry itself, so
 * the guard reads the curl error there and throws a Requests exception, which
 * WP_Http turns into an ordinary WP_Error before anything is sent again. The
 * handle comes from `http_api_curl`, which WordPress fires just before the
 * request with the very handle the retry would reuse.
 *
 * Attached around one request and detached right after, so nothing else on the
 * site is affected. On the streams transport there is no retry and neither hook
 * fires.
 *
 * @package Diecieventi\SystemMarkdownAlternate
 */

namespace Diecieventi\SystemMarkdownAlternate;

defined( 'ABSPATH' ) || exit;

final class CacheCheckRetryGuard {

	/** curl error numbers that trigger the retry (CURLE_WRITE_ERROR, CURLE_BAD_CONTENT_ENCODING). */
	const RETRY_ERRORS = array( 23, 61 );

	/** @var resource|\CurlHandle|null */
	private $handle = null;

	/** @var bool */
	private $blocked = false;

	public function attach(): void {
		add_action( 'http_api_curl', array( $this, 'capture' ), 10, 1 );
		add_action( 'requests-curl.after_send', array( $this, 'after_send' ), 10, 0 );
	}

	public function detach(): void {
		remove_action( 'http_api_curl', array( $this, 'capture' ), 10 );
		remove_action( 'requests-curl.after_send', array( $this, 'after_send' ), 10 );
		$this->handle = null;
	}

	/**
	 * @param resource|\CurlHandle $handle The handle about to be executed.
	 */
	public function capture( $handle ): void {
		$this->handle = $handle;
	}

	/**
	 * @throws \WpOrg\Requests\Exception|\Requests_Exception When curl is about to retry.
	 */
	public function after_send(): void {
		if ( null === $this->handle || ! function_exists( 'curl_errno' ) ) {
			return;
		}

		if ( in_array( curl_errno( $this->handle ), self::RETRY_ERRORS, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Reads the handle WordPress itself created; no request is made here.
			$this->blocked = true;

			$class = self::exception_class();
			throw new $class( 'The response could not be decoded; it was not requested again.', 'sysmda_cache_check_encoding' );
		}
	}

	/**
	 * The exception class WP_Http catches in the running WordPress.
	 *
	 * Requests 2 (`WpOrg\Requests\Exception`) ships from WordPress 6.2, the
	 * minimum this plugin declares since 0.55.0. 6.1 bundles Requests 1 and
	 * catches `Requests_Exception`, and throwing the class the running version
	 * does not know is a fatal error, not a handled transport failure: the
	 * fallback keeps a copy placed by hand on an older site from turning one
	 * undecodable response into a fatal. On 6.2 and later the old name survives
	 * only as a deprecated alias, so the new one is asked for first.
	 */
	public static function exception_class(): string {
		return class_exists( 'WpOrg\Requests\Exception' ) ? 'WpOrg\Requests\Exception' : 'Requests_Exception';
	}

	public function blocked(): bool {
		return $this->blocked;
	}
}
