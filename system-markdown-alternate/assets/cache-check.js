/**
 * System Markdown Alternate — Cache Check (Diagnostics tab).
 *
 * Drives the three phases of a check through admin-ajax, one request at a
 * time, and renders what the server concluded. Every finding and check text
 * comes from the server; this script only lays it out, always through
 * textContent. Dependency-free vanilla JS.
 */
( function () {
	'use strict';

	var data = window.sysmdaCacheCheck;
	var root = document.querySelector( '.sysmda-settings-page' );
	var box = root && root.querySelector( '.sysmda-cc' );
	if ( ! data || ! box ) {
		return;
	}

	var t = data.i18n;
	var panel = document.getElementById( 'sysmda-panel-' + data.tab );
	var input = document.getElementById( 'sysmda-cc-url' );
	var select = document.getElementById( 'sysmda-cc-example' );
	var consent = document.getElementById( 'sysmda-cc-consent' );
	var buttons = {
		standard: document.getElementById( 'sysmda-cc-standard' ),
		deep: document.getElementById( 'sysmda-cc-deep' ),
	};
	var statusEl = document.getElementById( 'sysmda-cc-status' );
	var reminder = document.getElementById( 'sysmda-cc-reminder' );
	var report = document.getElementById( 'sysmda-cc-report' );
	var running = false;
	var examplesLoaded = false;
	var last = null;
	// Set once Markdown may have been requested at a normal address, and kept
	// until the page is reloaded: hiding a stale result does not undo the
	// request, so the reminder to clear the caches outlives the result.
	var purgePending = [];

	box.hidden = false;

	// ─── Helpers ────────────────────────────────────────────────────────────

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text && null !== text ) {
			node.textContent = String( text );
		}
		return node;
	}

	function post( params ) {
		var body = new window.URLSearchParams();
		Object.keys( params ).forEach( function ( key ) {
			body.append( key, params[ key ] );
		} );
		body.append( 'nonce', data.nonce );
		return window.fetch( data.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		} ).then( function ( response ) {
			return response.json().then(
				function ( json ) {
					return json;
				},
				function () {
					throw new Error( 'transport' );
				}
			);
		} );
	}

	function setStatus( text ) {
		statusEl.textContent = text || '';
	}

	function setButtons() {
		buttons.standard.disabled = running;
		buttons.deep.disabled = running || ! consent.checked;
		consent.disabled = running;
		select.disabled = running || ! examplesLoaded || select.options.length < 2;
		input.readOnly = running;
	}

	function showReminder( text ) {
		reminder.textContent = text;
		reminder.hidden = ! text;
	}

	// The reminder owed outside a running in-depth check.
	function restoreReminder() {
		showReminder( purgePending.length ? t.reminder + ' ' + t.tested + ': ' + purgePending.join( ', ' ) : '' );
	}

	// ─── Examples, loaded the first time the tab is shown ───────────────────

	function loadExamples() {
		if ( examplesLoaded ) {
			return;
		}
		examplesLoaded = true;
		post( { action: data.examples } ).then(
			function ( json ) {
				select.textContent = '';
				var items = json && json.success && json.data.examples ? json.data.examples : [];
				select.appendChild( el( 'option', '', items.length ? t.chooseExample : t.noExamples ) ).value = '';
				items.forEach( function ( item ) {
					var option = el( 'option', '', item.type + ': ' + item.title );
					option.value = item.url;
					select.appendChild( option );
				} );
				setButtons();
			},
			function () {
				select.textContent = '';
				select.appendChild( el( 'option', '', t.noExamples ) ).value = '';
				setButtons();
			}
		);
	}

	function panelShown() {
		// Without the tab script every panel is visible.
		return ! root.classList.contains( 'sysmda-js-tabs' ) || ( panel && panel.classList.contains( 'is-active' ) );
	}

	root.addEventListener( 'sysmda:tab', function ( e ) {
		if ( e.detail && e.detail.id === data.tab ) {
			loadExamples();
		}
	} );
	if ( panelShown() ) {
		loadExamples();
	}

	select.addEventListener( 'change', function () {
		if ( select.value ) {
			input.value = select.value;
			clearResults();
		}
	} );

	input.addEventListener( 'input', function () {
		if ( ! running ) {
			clearResults();
		}
	} );

	// Enter in the field starts nothing: a check is always an explicit click.
	input.addEventListener( 'keydown', function ( e ) {
		if ( 'Enter' === e.key ) {
			e.preventDefault();
		}
	} );

	consent.addEventListener( 'change', setButtons );

	function clearResults() {
		last = null;
		report.textContent = '';
		report.hidden = true;
		restoreReminder();
		setStatus( '' );
	}

	// ─── Running a check ────────────────────────────────────────────────────

	function start( type ) {
		if ( running ) {
			return;
		}
		var url = input.value.trim();
		if ( ! url ) {
			setStatus( t.enterUrl );
			input.focus();
			return;
		}
		if ( 'deep' === type && ! consent.checked ) {
			return;
		}

		clearResults();
		running = true;
		setButtons();
		if ( 'deep' === type ) {
			showReminder( t.reminderDeep );
		}

		var run = {
			type: type,
			url: url,
			consent: 'deep' === type ? 'yes' : '',
			phaseSent: 0,
			markdownMaySent: false,
		};

		phase( run, '', 1 );
	}

	function phase( run, token, number ) {
		run.phaseSent = number;
		if ( 2 === number ) {
			run.markdownMaySent = true;
		}
		setStatus( t[ 'phase' + number ] || '' );

		post( {
			action: data.run,
			type: run.type,
			url: run.url,
			consent: run.consent,
			token: token,
		} ).then(
			function ( json ) {
				if ( ! json || ! json.success ) {
					// A refused phase sent nothing; whatever came back before stays.
					end( run, json && json.data && json.data.message ? json.data.message : t.interrupted, false );
					return;
				}
				// Kept, not shown: the verdict of an unfinished run already says
				// it did not finish, which is only true if nothing follows.
				last = json.data;
				last.time = new Date().toISOString();
				if ( json.data.finished ) {
					end( run, t.done, true );
				} else {
					phase( run, json.data.continuation, json.data.next_phase );
				}
			},
			function () {
				// Lost or unreadable response: never retried, never guessed.
				end( run, t.interrupted + ( 2 === run.phaseSent ? ' ' + t.mayHaveBeenSent : '' ), false );
			}
		);
	}

	function end( run, message, complete ) {
		running = false;
		// Consent is per run.
		consent.checked = false;
		setButtons();
		setStatus( message );
		var markdownSent = run.markdownMaySent || ( last && last.verdict && last.verdict.markdown_requested );
		if ( markdownSent && -1 === purgePending.indexOf( run.url ) ) {
			purgePending.push( run.url );
		}
		if ( purgePending.length ) {
			restoreReminder();
		} else if ( 'deep' === run.type ) {
			showReminder( t.reminderDeep );
		}
		if ( last ) {
			render( last );
		}
		if ( complete ) {
			report.focus();
		}
	}

	buttons.standard.addEventListener( 'click', function () {
		start( 'standard' );
	} );
	buttons.deep.addEventListener( 'click', function () {
		start( 'deep' );
	} );

	// ─── Rendering ──────────────────────────────────────────────────────────

	function cacheSummary( row ) {
		var parts = [];
		( row.layers || [] ).forEach( function ( layer ) {
			parts.push( layer.provider + ( layer.states.length ? ' ' + layer.states.join( '/' ) : '' ) );
		} );
		return parts.join( ', ' );
	}

	function stepLine( step, row ) {
		var label = step + ' · ' + ( t.stepLabels[ step ] || step );
		if ( ! row ) {
			return label + ': ' + t.notReached;
		}
		if ( 'skipped' === row.kind ) {
			return label + ': ' + ( t.reasonLabels[ row.reason ] || row.reason );
		}
		var line = label + ': ' + ( row.status ? 'HTTP ' + row.status : 'no response' + ( row.error ? ' (' + row.error + ')' : '' ) ) + ', ' + row.kind;
		if ( row.ms ) {
			line += ', ' + row.ms + ' ms';
		}
		var cache = cacheSummary( row );
		if ( cache ) {
			line += ', ' + cache;
		}
		if ( row.truncated ) {
			line += ', truncated';
		}
		return line;
	}

	function render( result ) {
		var v = result.verdict;
		report.textContent = '';
		report.hidden = false;

		var summary = el( 'div', 'sysmda-cc__summary sysmda-cc__summary--' + v.level );
		summary.appendChild( el( 'h3', '', v.title ) );
		summary.appendChild( el( 'p', 'sysmda-cc__next', v.next ) );
		summary.appendChild( el( 'p', 'sysmda-cc__meta', ( 'deep' === result.type ? t.deep : t.standard ) + ' · ' + result.url ) );
		report.appendChild( summary );

		report.appendChild( el( 'h4', '', t.checks ) );
		var list = el( 'ul', 'sysmda-cc__checks' );
		Object.keys( v.checks ).forEach( function ( key ) {
			var check = v.checks[ key ];
			var item = el( 'li', 'sysmda-cc__check sysmda-cc__check--' + check.state );
			item.appendChild( el( 'span', 'sysmda-cc__state', t.stateLabels[ check.state ] || check.state ) );
			item.appendChild( el( 'strong', '', t.checkLabels[ key ] || key ) );
			item.appendChild( el( 'span', 'sysmda-cc__check-text', check.text ) );
			list.appendChild( item );
		} );
		report.appendChild( list );

		if ( v.issues.length ) {
			report.appendChild( el( 'h4', '', t.findings ) );
			var issues = el( 'ul', 'sysmda-cc__issues' );
			v.issues.forEach( function ( issue ) {
				issues.appendChild( el( 'li', 'sysmda-cc__issue sysmda-cc__issue--' + issue.severity, issue.text + ' (' + issue.steps.join( ', ' ) + ')' ) );
			} );
			report.appendChild( issues );
		}

		var details = el( 'details', 'sysmda-cc__details' );
		details.appendChild( el( 'summary', '', t.details ) );
		details.appendChild( el( 'p', '', t.cachesSeen + ': ' + ( v.providers.length ? v.providers.join( ', ' ) : t.noneSeen ) ) );
		if ( v.comparison.length ) {
			details.appendChild( el( 'p', '', t.repeatVisit + ': ' + v.comparison.join( '; ' ) ) );
		}
		var steps = el( 'ol', 'sysmda-cc__steps' );
		[ 'R1', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8' ].forEach( function ( step ) {
			var row = result.rows[ step ];
			var item = el( 'li', '', stepLine( step, row ) );
			if ( row && row.headers && Object.keys( row.headers ).length ) {
				var pre = el( 'pre', '' );
				pre.textContent = 'Accept: ' + row.accept + '\n' + Object.keys( row.headers ).map( function ( name ) {
					return name + ': ' + row.headers[ name ];
				} ).join( '\n' );
				item.appendChild( pre );
			}
			steps.appendChild( item );
		} );
		details.appendChild( steps );
		details.appendChild( el( 'p', 'description', t.limits ) );
		report.appendChild( details );

		var copy = el( 'button', 'button', t.copy );
		copy.type = 'button';
		var feedback = el( 'span', 'sysmda-cc__feedback' );
		feedback.setAttribute( 'role', 'status' );
		copy.addEventListener( 'click', function () {
			copyReport( result, feedback );
		} );
		var actions = el( 'p', 'sysmda-cc__actions' );
		actions.appendChild( copy );
		actions.appendChild( feedback );
		report.appendChild( actions );
	}

	// ─── Plain-text report: allowlisted fields only, no tokens or bodies ────

	function reportText( result ) {
		var v = result.verdict;
		var lines = [
			'System Markdown Alternate — Cache Check',
			'Plugin ' + data.versions.plugin + ' · WordPress ' + data.versions.wordpress + ' · PHP ' + data.versions.php,
			t.checkType + ': ' + ( 'deep' === result.type ? t.deep : t.standard ),
			t.tested + ': ' + result.url,
			t.time + ': ' + result.time,
			t.result + ': ' + v.title,
			t.next + ': ' + v.next,
			'',
			t.checks + ':',
		];
		Object.keys( v.checks ).forEach( function ( key ) {
			lines.push( '- ' + ( t.checkLabels[ key ] || key ) + ': ' + ( t.stateLabels[ v.checks[ key ].state ] || v.checks[ key ].state ) + ' — ' + v.checks[ key ].text );
		} );
		if ( v.issues.length ) {
			lines.push( '', t.findings + ':' );
			v.issues.forEach( function ( issue ) {
				lines.push( '- [' + issue.code + '] ' + issue.text + ' (' + issue.steps.join( ', ' ) + ')' );
			} );
		}
		lines.push( '', t.cachesSeen + ': ' + ( v.providers.length ? v.providers.join( ', ' ) : t.noneSeen ) );
		if ( v.comparison.length ) {
			lines.push( t.repeatVisit + ': ' + v.comparison.join( '; ' ) );
		}
		lines.push( '', t.steps + ':' );
		[ 'R1', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8' ].forEach( function ( step ) {
			var row = result.rows[ step ];
			lines.push( stepLine( step, row ) );
			if ( row && row.headers ) {
				lines.push( '    Accept: ' + row.accept );
				Object.keys( row.headers ).forEach( function ( name ) {
					lines.push( '    ' + name + ': ' + row.headers[ name ] );
				} );
			}
		} );
		lines.push( '', t.limits );
		return lines.join( '\n' );
	}

	function copyReport( result, feedback ) {
		var text = reportText( result );
		var fallback = function () {
			var area = report.querySelector( 'textarea' ) || report.appendChild( el( 'textarea', 'sysmda-cc__copy large-text code' ) );
			area.readOnly = true;
			area.rows = 12;
			area.value = text;
			area.focus();
			area.select();
			feedback.textContent = t.copyManual;
		};
		if ( window.navigator.clipboard && window.isSecureContext ) {
			window.navigator.clipboard.writeText( text ).then( function () {
				feedback.textContent = t.copied;
			}, fallback );
		} else {
			fallback();
		}
	}

	setButtons();
} )();
