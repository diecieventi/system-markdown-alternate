<?php
/**
 * Cache Check: the Diagnostics tab, its assets and its admin-AJAX endpoints.
 *
 * The tab sits to the right of Advanced on the settings page, but OUTSIDE the
 * options.php form (AdminSettings::render_page() prints it after `</form>`):
 * inside it, pressing Enter in the address field would submit the settings.
 * Nothing here reads or writes an option; both checks use the saved settings.
 *
 * @package Diecieventi\SystemMarkdownAlternate
 */

namespace Diecieventi\SystemMarkdownAlternate;

defined( 'ABSPATH' ) || exit;

final class CacheCheckAdmin {

	/** Tab id, used for the panel id and the URL hash. */
	const TAB = 'sysmda_diagnostics';

	/** AJAX action running one phase. */
	const ACTION_RUN = 'sysmda_cache_check';

	/** AJAX action listing example pages. */
	const ACTION_EXAMPLES = 'sysmda_cache_check_examples';

	/** Nonce action shared by both endpoints. */
	const NONCE = 'sysmda_cache_check';

	/** Script and style handle. */
	const HANDLE = 'sysmda-cache-check';

	/** Posts read per query when looking for an example. */
	const EXAMPLES_BATCH = 20;

	/** Most queries per content type: up to 500 posts, then the type offers no example. */
	const EXAMPLES_MAX_BATCHES = 25;

	public function boot(): void {
		add_action( 'wp_ajax_' . self::ACTION_RUN, array( $this, 'ajax_run' ) );
		add_action( 'wp_ajax_' . self::ACTION_EXAMPLES, array( $this, 'ajax_examples' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * The fifth tab link, printed at the end of the settings tab bar.
	 */
	public static function render_tab_link(): void {
		printf(
			'<a href="#sysmda-panel-%1$s" id="sysmda-tab-%1$s" class="nav-tab" data-tab="%1$s" aria-controls="sysmda-panel-%1$s">%2$s</a>',
			esc_attr( self::TAB ),
			esc_html__( 'Diagnostics', 'system-markdown-alternate' )
		);
	}

	/**
	 * The panel, printed after the settings form closes.
	 */
	public static function render_panel(): void {
		$tab = self::TAB;
		// The same layout wrapper as the settings panels, so this card has their width.
		?>
		<div class="sysmda-settings-page__layout">
		<div class="sysmda-tab-panel" id="sysmda-panel-<?php echo esc_attr( $tab ); ?>" data-tab="<?php echo esc_attr( $tab ); ?>" role="tabpanel" aria-labelledby="sysmda-tab-<?php echo esc_attr( $tab ); ?>">
			<section class="sysmda-card">
				<header class="sysmda-card__header"><h2><?php esc_html_e( 'Cache check', 'system-markdown-alternate' ); ?></h2></header>
				<div class="sysmda-card__body">
					<p><?php esc_html_e( 'Checks what anonymous visitors receive from one page after Markdown has been requested at its normal address. Your server makes the requests to its own site, so the result describes that route only.', 'system-markdown-alternate' ); ?></p>
					<noscript><p><strong><?php esc_html_e( 'The cache check needs JavaScript. Every other tab works without it.', 'system-markdown-alternate' ); ?></strong></p></noscript>

					<div class="sysmda-cc" hidden>
						<p class="sysmda-cc__field">
							<label for="sysmda-cc-url"><?php esc_html_e( 'Page address', 'system-markdown-alternate' ); ?></label>
							<input type="url" id="sysmda-cc-url" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( home_url( '/example/' ) ); ?>">
							<label for="sysmda-cc-example" class="screen-reader-text"><?php esc_html_e( 'Choose an example', 'system-markdown-alternate' ); ?></label>
							<select id="sysmda-cc-example" disabled>
								<option value=""><?php esc_html_e( 'Loading examples…', 'system-markdown-alternate' ); ?></option>
							</select>
						</p>

						<div class="sysmda-cc__option">
							<h3><?php esc_html_e( 'Standard check (recommended)', 'system-markdown-alternate' ); ?></h3>
							<p><?php esc_html_e( 'Visits the page, its .md address and the page again. It asks for Markdown at the normal address only if a cache showed it served the saved page, and then visits the page a few more times.', 'system-markdown-alternate' ); ?></p>
							<p><button type="button" class="button button-primary" id="sysmda-cc-standard"><?php esc_html_e( 'Run standard check', 'system-markdown-alternate' ); ?></button></p>
						</div>

						<div class="sysmda-cc__option sysmda-cc__option--deep">
							<h3><?php esc_html_e( 'In-depth check', 'system-markdown-alternate' ); ?></h3>
							<p><?php esc_html_e( 'Always asks for Markdown at the normal address, even when no cache says it is in use. On a cache that ignores the instructions this plugin sends, the check itself can put Markdown in place of the page, and visitors would receive it until every page cache is cleared: WordPress plugin, host and CDN. Use a page with little traffic.', 'system-markdown-alternate' ); ?></p>
							<p><label><input type="checkbox" id="sysmda-cc-consent"> <?php esc_html_e( 'I understand, and I can clear every page cache of this site myself.', 'system-markdown-alternate' ); ?></label></p>
							<p><button type="button" class="button" id="sysmda-cc-deep" disabled><?php esc_html_e( 'Run in-depth check', 'system-markdown-alternate' ); ?></button></p>
						</div>

						<div class="sysmda-cc__reminder" id="sysmda-cc-reminder" hidden></div>
						<p class="sysmda-cc__status" id="sysmda-cc-status" role="status" aria-live="polite"></p>
						<div class="sysmda-cc__report" id="sysmda-cc-report" tabindex="-1" hidden></div>
					</div>
				</div>
			</section>
		</div>
		</div>
		<?php
	}

	/**
	 * Loads the check's script and style on the settings screen only.
	 *
	 * @param string $hook Hook suffix of the current admin page.
	 */
	public function enqueue_assets( $hook ): void {
		if ( 'settings_page_' . AdminSettings::PAGE !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, SYSMDA_PLUGIN_URL . 'assets/cache-check.css', array( 'sysmda-admin-settings' ), SYSMDA_VERSION );

		// Depends on the tab script so it runs after it: the first tab
		// activation has then already happened, and the panel's state is final.
		wp_enqueue_script( self::HANDLE, SYSMDA_PLUGIN_URL . 'assets/cache-check.js', array( 'sysmda-admin-settings' ), SYSMDA_VERSION, true );

		wp_localize_script(
			self::HANDLE,
			'sysmdaCacheCheck',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE ),
				'tab'      => self::TAB,
				'run'      => self::ACTION_RUN,
				'examples' => self::ACTION_EXAMPLES,
				'versions' => array(
					'plugin'    => SYSMDA_VERSION,
					'wordpress' => get_bloginfo( 'version' ),
					'php'       => PHP_VERSION,
				),
				'i18n'     => self::strings(),
			)
		);
	}

	/**
	 * Runs one phase of a check.
	 *
	 * Every phase is checked from scratch: method, capability, nonce, the check
	 * type, consent for the in-depth check, the signed state, and the post's
	 * eligibility. A rejected phase makes no outbound request.
	 */
	public function ajax_run(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by check_ajax_referer() in the same condition, before any other read.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'POST' !== $method || ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Reload this page and sign in as an administrator before trying again.', 'system-markdown-alternate' ) ), 403 );
		}

		$type    = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$url     = isset( $_POST['url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['url'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by esc_url_raw(), then validated by CacheCheckRunner::resolve().
		$token   = isset( $_POST['token'] ) ? (string) wp_unslash( $_POST['token'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- An opaque signed token, verified by CacheCheckRunner::open() and never output.
		$consent = isset( $_POST['consent'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['consent'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! in_array( $type, array( CacheCheckRunner::TYPE_STANDARD, CacheCheckRunner::TYPE_DEEP ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown check.', 'system-markdown-alternate' ) ), 400 );
		}

		if ( CacheCheckRunner::TYPE_DEEP === $type && ! $consent ) {
			wp_send_json_error( array( 'message' => __( 'Tick the confirmation box before running the in-depth check.', 'system-markdown-alternate' ) ), 400 );
		}

		if ( ! PostSupport::supported_post_types() ) {
			wp_send_json_error( array( 'message' => __( 'Enable at least one content type in General first.', 'system-markdown-alternate' ) ), 400 );
		}

		try {
			$target = CacheCheckRunner::resolve( $url );

			if ( '' === $token ) {
				$state = CacheCheckRunner::start( $target, $type );
			} else {
				$state = CacheCheckRunner::open( $token, $type );

				// The page must still be the same eligible page it was.
				if ( (int) $state['id'] !== $target['id'] || $state['url'] !== $target['url'] || $state['md'] !== $target['md'] ) {
					throw new \RuntimeException( esc_html__( 'The check expired or the page changed. Start again.', 'system-markdown-alternate' ) );
				}
			}

			$phase  = (int) $state['phase'];
			$id     = (int) $state['id'];
			$result = CacheCheckRunner::run_phase(
				$state,
				static function ( $request_url, $accept ) use ( $id ) {
					return CacheCheckRunner::fetch( $request_url, $accept, $id );
				}
			);
		} catch ( \RuntimeException $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 400 );
		}

		$finished = null === $result['next'];

		wp_send_json_success(
			array(
				'type'         => $type,
				'url'          => $state['url'],
				'md'           => $state['md'],
				'phase'        => $phase,
				'finished'     => $finished,
				'continuation' => $finished ? '' : CacheCheckRunner::seal( $result['next'] ),
				'next_phase'   => $finished ? 0 : (int) $result['next']['phase'],
				'rows'         => $result['rows'],
				'verdict'      => CacheCheckVerdict::explain( $result['rows'], $finished ),
			)
		);
	}

	/**
	 * One example per enabled content type. The oldest eligible entry is
	 * offered, not the newest: an older page usually has less traffic, which is
	 * what the in-depth check asks for. The front page and the posts page are
	 * never offered.
	 */
	public function ajax_examples(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Reload this page and sign in as an administrator before trying again.', 'system-markdown-alternate' ) ), 403 );
		}

		$exclude = array_filter( array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) );
		$items   = array();

		foreach ( PostSupport::supported_post_types() as $type ) {
			$object = get_post_type_object( $type );
			$found  = CacheCheckRunner::first_accepted(
				static function ( int $page ) use ( $type, $exclude ) {
					return get_posts(
						array(
							'post_type'              => $type,
							'post_status'            => 'publish',
							'has_password'           => false,
							'numberposts'            => self::EXAMPLES_BATCH,
							'paged'                  => $page,
							'orderby'                => 'date',
							'order'                  => 'ASC',
							'post__not_in'           => $exclude, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- At most two IDs, on an admin-only request.
							'suppress_filters'       => false,
							// is_servable() reads the post format (terms) and the
							// page-builder veto (meta): prime both, or each check is a query.
							'update_post_term_cache' => true,
							'update_post_meta_cache' => true,
						)
					);
				},
				static function ( $post ) {
					return CacheCheckRunner::eligible( $post ) && CacheCheckRunner::same_origin( (string) get_permalink( $post ), home_url( '/' ) );
				},
				self::EXAMPLES_MAX_BATCHES
			);

			if ( $found ) {
				$items[] = array(
					'type'  => $object ? (string) $object->labels->singular_name : $type,
					'title' => wp_strip_all_tags( get_the_title( $found ) ),
					'url'   => (string) get_permalink( $found ),
				);
			}
		}

		wp_send_json_success( array( 'examples' => $items ) );
	}

	/**
	 * Interface strings for the script. The findings and the five checks are
	 * worded server-side (CacheCheckVerdict); these are the labels around them.
	 *
	 * @return array<string,mixed>
	 */
	private static function strings(): array {
		return array(
			'chooseExample'   => __( 'Choose an example…', 'system-markdown-alternate' ),
			'noExamples'      => __( 'No example available', 'system-markdown-alternate' ),
			'enterUrl'        => __( 'Paste a page address or choose an example first.', 'system-markdown-alternate' ),
			'phase1'          => __( 'Visiting the page, its .md address and the page again…', 'system-markdown-alternate' ),
			'phase2'          => __( 'Requesting Markdown at the normal address, then visiting the page…', 'system-markdown-alternate' ),
			'phase3'          => __( 'Visiting the page as a browser…', 'system-markdown-alternate' ),
			'done'            => __( 'Check complete.', 'system-markdown-alternate' ),
			'interrupted'     => __( 'The check did not finish: the connection to WordPress was lost or timed out. Results below cover only the visits that returned.', 'system-markdown-alternate' ),
			'mayHaveBeenSent' => __( 'Markdown may have been requested at the normal address before the connection was lost.', 'system-markdown-alternate' ),
			'reminder'        => __( 'Markdown was requested at the normal address of this page. Clear every page cache now (WordPress plugin, host and CDN), then open the page in a private window to confirm visitors see it normally.', 'system-markdown-alternate' ),
			'reminderDeep'    => __( 'This check requests Markdown at the normal address of this page. When it ends, whatever the result, clear every page cache (WordPress plugin, host and CDN).', 'system-markdown-alternate' ),
			'standard'        => __( 'Standard check', 'system-markdown-alternate' ),
			'deep'            => __( 'In-depth check', 'system-markdown-alternate' ),
			'checks'          => __( 'Checks', 'system-markdown-alternate' ),
			'findings'        => __( 'Findings', 'system-markdown-alternate' ),
			'details'         => __( 'Technical details', 'system-markdown-alternate' ),
			'copy'            => __( 'Copy report', 'system-markdown-alternate' ),
			'copied'          => __( 'Report copied.', 'system-markdown-alternate' ),
			'copyManual'      => __( 'Copy the report below.', 'system-markdown-alternate' ),
			'tested'          => __( 'Tested address', 'system-markdown-alternate' ),
			'checkType'       => __( 'Check', 'system-markdown-alternate' ),
			'time'            => __( 'Time', 'system-markdown-alternate' ),
			'result'          => __( 'Result', 'system-markdown-alternate' ),
			'next'            => __( 'Next step', 'system-markdown-alternate' ),
			'cachesSeen'      => __( 'Caches seen', 'system-markdown-alternate' ),
			'noneSeen'        => __( 'none reported in the headers', 'system-markdown-alternate' ),
			'repeatVisit'     => __( 'Repeat browser visit', 'system-markdown-alternate' ),
			'limits'          => __( 'Limits: one address, these visits, and the route your server takes to its own site. A cache that reports nothing in its headers cannot be seen. The .md and Markdown requests of this check are counted as bot traffic when the hit counter is on.', 'system-markdown-alternate' ),
			'steps'           => __( 'Steps', 'system-markdown-alternate' ),
			'notReached'      => __( 'not reached', 'system-markdown-alternate' ),
			'stateLabels'     => array(
				'pass'    => __( 'OK', 'system-markdown-alternate' ),
				'warn'    => __( 'Attention', 'system-markdown-alternate' ),
				'fail'    => __( 'Problem', 'system-markdown-alternate' ),
				'unknown' => __( 'Not determined', 'system-markdown-alternate' ),
				'neutral' => __( 'Not applicable', 'system-markdown-alternate' ),
			),
			'checkLabels'     => array(
				'visitors'    => __( 'Visits after a Markdown request', 'system-markdown-alternate' ),
				'md_link'     => __( 'Separate .md address', 'system-markdown-alternate' ),
				'negotiation' => __( 'Markdown at the normal address', 'system-markdown-alternate' ),
				'reuse'       => __( 'Cache reuse on a repeat visit', 'system-markdown-alternate' ),
				'protection'  => __( 'Cache protection', 'system-markdown-alternate' ),
			),
			'stepLabels'      => array(
				'R1' => __( 'Visit', 'system-markdown-alternate' ),
				'R2' => __( '.md address', 'system-markdown-alternate' ),
				'R3' => __( 'Repeat visit', 'system-markdown-alternate' ),
				'R4' => __( 'Markdown at the normal address', 'system-markdown-alternate' ),
				'R5' => __( 'Visit right after', 'system-markdown-alternate' ),
				'R6' => __( 'Visit 2 seconds later', 'system-markdown-alternate' ),
				'R7' => __( 'Browser visit', 'system-markdown-alternate' ),
				'R8' => __( 'Repeat browser visit', 'system-markdown-alternate' ),
			),
			'reasonLabels'    => array(
				'plain'    => __( 'skipped: plain permalinks, no separate .md address', 'system-markdown-alternate' ),
				'guard'    => __( 'skipped: no cache showed reuse first', 'system-markdown-alternate' ),
				'unusable' => __( 'skipped: the page could not be read first', 'system-markdown-alternate' ),
				'stopped'  => __( 'not sent: a visitor already received Markdown', 'system-markdown-alternate' ),
			),
		);
	}
}
