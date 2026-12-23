/**
 * WPMediaVerse — unified REST fetch client.
 *
 * Exposes window.mvsRest.restFetch(path, opts) as the single fetch surface
 * for every front-end REST call. Centralising fetch removes the ~100
 * hand-rolled fetch() sites scattered across the plugin's JS.
 *
 * Behaviour:
 *   - Resolves base URL + nonce from window.mvsRestConfig (localized in PHP).
 *     Falls back to '/wp-json/mvs/v1' when config is absent.
 *   - Always sends `credentials: 'same-origin'` so the auth cookie travels.
 *   - Always sends `X-WP-Nonce` header for cookie-auth mutation requests.
 *   - Accepts path as either (a) an already-absolute URL (http/https or
 *     /wp-json prefix) used as-is, or (b) a path relative to restBase.
 *     This lets Task 5 swap `fetch(` → `mvsRest.restFetch(` without touching
 *     the existing URL argument.
 *   - FormData bodies are sent as-is — browser sets the multipart boundary.
 *     Plain-object bodies are JSON-encoded with Content-Type: application/json.
 *     String bodies pass through untouched.
 *   - Parses JSON response when content-type matches; otherwise data is null.
 *   - On `403 rest_cookie_invalid_nonce`, fetches /auth/nonce once to refresh
 *     and retries. If the refresh endpoint returns 404 (not yet reachable),
 *     returns the original 403 verbatim.
 *   - Never throws on HTTP errors — always resolves to
 *     `{ ok, status, data }` or `{ ok: false, status: 0, error }` on failure.
 *
 * @package WPMediaVerse
 * @since   1.7.1
 */
( function () {
	'use strict';

	/**
	 * Hard ceilings on how long a request may hang.
	 *
	 * These are NOT latency targets — they are the point past which a request
	 * is certainly dead rather than slow. fetch() has no timeout of its own, so
	 * without them a stalled connection never settles and the calling UI waits
	 * for a callback that will never run. Generous on purpose: a bounded wait
	 * only has to beat "forever".
	 *
	 * Override per call with `mvsTimeoutMs` in the init object.
	 *
	 * @since 2.4.1
	 */
	var DEFAULT_TIMEOUT_MS = 60000;
	var UPLOAD_TIMEOUT_MS  = 300000;

	/**
	 * Return the configured REST base URL, without trailing slash.
	 *
	 * @return {string}
	 */
	function resolveBase() {
		if ( window.mvsRestConfig && window.mvsRestConfig.restBase ) {
			return String( window.mvsRestConfig.restBase ).replace( /\/+$/, '' );
		}
		return '/wp-json/mvs/v1';
	}

	/**
	 * Return the nonce from the localized config object.
	 *
	 * @return {string}
	 */
	function resolveNonce() {
		if ( window.mvsRestConfig && window.mvsRestConfig.nonce ) {
			return window.mvsRestConfig.nonce;
		}
		return '';
	}

	// In-memory nonce; set when /auth/nonce refresh succeeds. Falls back to
	// the freshly-localized value on every call so a hard page reload always
	// wins over a stale in-memory copy.
	var currentNonce = null;

	/**
	 * Return the best available nonce for the current request.
	 *
	 * @return {string}
	 */
	function activeNonce() {
		return currentNonce || resolveNonce();
	}

	/**
	 * Resolve `path` to an absolute URL.
	 *
	 * Accepts either:
	 *   (a) an already-absolute URL (http/https or /wp-json prefix) → used as-is.
	 *   (b) a path relative to restBase ('me/profile' or '/me/profile').
	 *
	 * @param {string} path
	 * @return {string}
	 */
	function buildUrl( path ) {
		var base = resolveBase();
		if ( ! path ) {
			return base;
		}
		// Already-absolute: pass through so callers can pass full REST URLs unchanged.
		if ( /^https?:\/\//.test( path ) || path.indexOf( '/wp-json' ) === 0 ) {
			return path;
		}
		// Relative path — ensure single slash separator.
		if ( path.charAt( 0 ) !== '/' ) {
			path = '/' + path;
		}
		return base + path;
	}

	/**
	 * Collapse a malformed second query separator.
	 *
	 * A URL may carry only one `?`. When the REST base is query-style
	 * (`/index.php?rest_route=/mvs/v1/`, the shape rest_url() returns without
	 * pretty permalinks) and a caller concatenates a path that has its own query
	 * (`me/media?per_page=20&page=1`), the result has TWO `?` and WordPress
	 * cannot match the route → 404. This turns every `?`
	 * after the first into `&`, which is correct for both URL shapes and a no-op
	 * on a well-formed single-`?` URL. Fixes the class at one layer rather than
	 * at each of the ~dozen concatenation sites across the blocks.
	 *
	 * @param {string} url
	 * @return {string}
	 */
	function normalizeQuery( url ) {
		var i = url.indexOf( '?' );
		if ( i === -1 ) {
			return url;
		}
		return url.slice( 0, i + 1 ) + url.slice( i + 1 ).replace( /\?/g, '&' );
	}

	/**
	 * Return true when val is a plain object (not Array/FormData/null/etc.).
	 *
	 * @param {*} val
	 * @return {boolean}
	 */
	function isPlainObject( val ) {
		return val !== null
			&& typeof val === 'object'
			&& Object.prototype.toString.call( val ) === '[object Object]';
	}

	/**
	 * Parse a JSON response body when the content-type indicates JSON;
	 * otherwise resolve to null.
	 *
	 * @param {Response} response
	 * @return {Promise<*>}
	 */
	function parseBody( response ) {
		var ct = response.headers && response.headers.get
			? ( response.headers.get( 'content-type' ) || '' )
			: '';
		if ( ct.indexOf( 'application/json' ) !== -1 ) {
			return response.json().catch( function () { return null; } );
		}
		return Promise.resolve( null );
	}

	/**
	 * Thin fetch wrapper that drops `signal: undefined` so jsdom and some
	 * older browsers don't choke on it.
	 *
	 * @param {string}  url
	 * @param {Object}  init
	 * @return {Promise<Response>}
	 */
	function doFetch( url, init ) {
		if ( typeof init.signal === 'undefined' ) {
			delete init.signal;
		}

		// A caller-supplied timeout wins; otherwise pick by body type below.
		var timeoutMs = init.mvsTimeoutMs;
		delete init.mvsTimeoutMs;

		// Upload progress ( loaded, total ) switches the transport to XHR.
		var onProgress = init.mvsOnUploadProgress;
		delete init.mvsOnUploadProgress;
		// Set once the timeout is armed: progress restarts it (see below).
		var rearm = null;
		var send = ( 'function' === typeof onProgress && 'function' === typeof XMLHttpRequest )
			? function ( u, i ) {
				return xhrFetch( u, i, function ( loaded, total ) {
					if ( rearm ) {
						rearm();
					}
					onProgress( loaded, total );
				} );
			}
			: function ( u, i ) { return fetch( u, i ); };

		// A caller managing its own signal owns the cancellation story too, and
		// very old browsers have no AbortController — both fall through to a
		// plain fetch rather than being broken by this.
		if ( init.signal || typeof AbortController === 'undefined' ) {
			return send( url, init );
		}

		if ( ! timeoutMs ) {
			// A multipart body is an upload: minutes are legitimate on a slow
			// connection, so it gets a far longer leash than an ordinary call.
			var isUpload = typeof FormData !== 'undefined' && init.body instanceof FormData;
			timeoutMs    = isUpload ? UPLOAD_TIMEOUT_MS : DEFAULT_TIMEOUT_MS;
		}

		// fetch() has NO timeout of its own: a request the server accepts and
		// then never answers hangs forever, and the caller's .then() simply
		// never runs. That is what left the activity composer sitting on
		// "Uploading 5 files..." with no error and no way out but a reload -
		// there was no AbortController anywhere in this file. A bounded wait
		// turns a silent hang into a normal rejection the caller already
		// handles.
		var controller = new AbortController();
		var timer      = setTimeout( function () {
			controller.abort();
		}, timeoutMs );
		// With progress, the limit is on silence, not on the whole transfer: every
		// chunk sent restarts it, so a large video on a slow line is never cut off
		// mid-upload while a stalled one still fails. Without progress events
		// (plain fetch) it stays a total limit.
		rearm = function () {
			clearTimeout( timer );
			timer = setTimeout( function () {
				controller.abort();
			}, timeoutMs );
		};

		init.signal = controller.signal;

		return send( url, init ).then(
			function ( response ) {
				clearTimeout( timer );
				return response;
			},
			function ( err ) {
				clearTimeout( timer );
				throw err;
			}
		);
	}

	/**
	 * fetch() with upload progress, for file uploads.
	 *
	 * fetch() cannot report how much of a request body has been sent, so a
	 * large video showed no progress and members thought nothing was
	 * happening. XHR can; its reply is wrapped in a standard Response so
	 * parseBody, the nonce retry and the timeout all work unchanged.
	 *
	 * @param {string}   url        Request URL.
	 * @param {Object}   init       fetch-style init (method, headers, body, signal).
	 * @param {Function} onProgress Called with ( loadedBytes, totalBytes ).
	 * @return {Promise<Response>} Rejects like fetch(): TypeError on network failure, AbortError on abort.
	 */
	function xhrFetch( url, init, onProgress ) {
		return new Promise( function ( resolve, reject ) {
			var xhr = new XMLHttpRequest();
			xhr.open( init.method || 'GET', url, true );
			xhr.withCredentials = true;
			Object.keys( init.headers || {} ).forEach( function ( h ) {
				xhr.setRequestHeader( h, init.headers[ h ] );
			} );
			xhr.upload.onprogress = function ( e ) {
				if ( e.lengthComputable ) {
					onProgress( e.loaded, e.total );
				}
			};
			xhr.onload = function () {
				var headers = new Headers();
				xhr.getAllResponseHeaders().trim().split( /[\r\n]+/ ).forEach( function ( line ) {
					var at = line.indexOf( ':' );
					if ( at > 0 ) {
						headers.append( line.slice( 0, at ).trim(), line.slice( at + 1 ).trim() );
					}
				} );
				// 204/205/304 must not carry a body, or the Response constructor throws.
				var body = [ 204, 205, 304 ].indexOf( xhr.status ) !== -1 ? null : xhr.responseText;
				resolve( new Response( body, { status: xhr.status, statusText: xhr.statusText, headers: headers } ) );
			};
			xhr.onerror = function () {
				reject( new TypeError( 'network_error' ) );
			};
			xhr.onabort = function () {
				reject( new DOMException( 'Aborted', 'AbortError' ) );
			};
			if ( init.signal ) {
				init.signal.addEventListener( 'abort', function () {
					xhr.abort();
				} );
			}
			xhr.send( typeof init.body === 'undefined' ? null : init.body );
		} );
	}

	/**
	 * GET /auth/nonce to obtain a fresh nonce after a 403 stale-nonce response.
	 *
	 * Best-effort: a 404 here means the endpoint hasn't shipped yet (non-fatal).
	 *
	 * @return {Promise<{refreshed: boolean, missing: boolean}>}
	 */
	function refreshNonce() {
		var url = resolveBase() + '/auth/nonce';
		return doFetch( url, {
			method: 'GET',
			credentials: 'same-origin',
			headers: { 'Accept': 'application/json' }
		} ).then( function ( response ) {
			if ( response.status === 404 ) {
				return { refreshed: false, missing: true };
			}
			if ( ! response.ok ) {
				return { refreshed: false, missing: false };
			}
			return parseBody( response ).then( function ( data ) {
				if ( data && typeof data.nonce === 'string' && data.nonce ) {
					currentNonce = data.nonce;
					// Mirror onto the config object so other consumers see the refresh.
					if ( window.mvsRestConfig ) {
						window.mvsRestConfig.nonce = data.nonce;
					}
					return { refreshed: true, missing: false };
				}
				return { refreshed: false, missing: false };
			} );
		} ).catch( function () {
			return { refreshed: false, missing: false };
		} );
	}

	/**
	 * Core request logic — builds the fetch init, fires the request, handles
	 * the optional nonce-refresh retry on 403.
	 *
	 * @param {string}  path
	 * @param {Object}  opts      - method, headers, body, signal passthrough.
	 * @param {boolean} isRetry   - true when called from the refresh path.
	 * @return {Promise<{ok: boolean, status: number, data: *, headers?: Headers, error?: string}>}
	 */
	function performRequest( path, opts, isRetry ) {
		opts = opts || {};
		var method  = ( opts.method || 'GET' ).toUpperCase();
		var headers = {};
		var k;

		// Copy caller headers first so they can override defaults.
		if ( opts.headers ) {
			for ( k in opts.headers ) {
				if ( Object.prototype.hasOwnProperty.call( opts.headers, k ) ) {
					headers[ k ] = opts.headers[ k ];
				}
			}
		}

		// Inject nonce unless the caller already set it.
		var nonce = activeNonce();
		if ( nonce && ! headers[ 'X-WP-Nonce' ] ) {
			headers[ 'X-WP-Nonce' ] = nonce;
		}

		var body = opts.body;
		if ( body instanceof FormData ) {
			// FormData: do NOT set Content-Type — let the browser set the
			// multipart boundary. Do NOT JSON-encode.
		} else if ( isPlainObject( body ) ) {
			if ( ! headers[ 'Content-Type' ] ) {
				headers[ 'Content-Type' ] = 'application/json';
			}
			body = JSON.stringify( body );
		}
		// String bodies pass through unchanged.

		var init = {
			method: method,
			credentials: 'same-origin',
			headers: headers,
			signal: opts.signal,
			mvsOnUploadProgress: opts.onUploadProgress
		};
		if ( typeof body !== 'undefined' && method !== 'GET' && method !== 'HEAD' ) {
			init.body = body;
		}

		var url = normalizeQuery( buildUrl( path ) );

		return doFetch( url, init ).then( function ( response ) {
			return parseBody( response ).then( function ( data ) {
				var result = {
					ok: response.ok,
					status: response.status,
					data: data,
					// Expose the response Headers object so callers can read
					// pagination / state headers the REST API sets but does not
					// duplicate in the JSON body (e.g. X-WP-Total,
					// X-WP-TotalPages, X-MVS-Voted-Entries). Use
					// result.headers.get('X-WP-Total'). On a network failure the
					// catch branch below omits headers, so guard with
					// `result.headers && result.headers.get(...)`.
					headers: response.headers
				};

				// 403 + stale nonce → refresh once and retry.
				if (
					! isRetry
					&& response.status === 403
					&& data
					&& data.code === 'rest_cookie_invalid_nonce'
				) {
					return refreshNonce().then( function ( state ) {
						if ( state.refreshed ) {
							return performRequest( path, opts, true );
						}
						// Endpoint missing or refresh failed — return original 403.
						return result;
					} );
				}

				return result;
			} );
		} ).catch( function ( err ) {
			// Network failure or abort. Uniform shape so callers don't need
			// separate try/catch blocks.
			return {
				ok: false,
				status: 0,
				data: null,
				error: err && err.message ? err.message : 'network_error'
			};
		} );
	}

	/**
	 * Public API: perform a REST request against the mvs/v1 namespace.
	 *
	 * @param {string} path  Relative path ('me/profile') or absolute URL.
	 * @param {Object} [opts] fetch-compatible options: method, headers, body, signal.
	 * @return {Promise<{ok: boolean, status: number, data: *, headers?: Headers, error?: string}>}
	 */
	function restFetch( path, opts ) {
		return performRequest( path, opts || {}, false );
	}

	/**
	 * Resolve the gettext `__` at call time. mvs-rest loads in the header
	 * before wp-i18n may be present, so we look it up when the message is
	 * actually needed and fall back to the English string otherwise. Mirrors
	 * the guarded bridge in assets/js/bp-activity-media.js.
	 *
	 * @return {function(string, string=): string}
	 */
	function gettext() {
		return ( window.wp && window.wp.i18n && window.wp.i18n.__ )
			? window.wp.i18n.__
			: function ( s ) { return s; };
	}

	/**
	 * Create an album via `POST mvs/v1/albums`. This is the SINGLE
	 * validate-name + create path shared by every album-create surface
	 * (the upload-modal album mode in the shared-ui block and the BuddyPress
	 * profile/group albums tab). Keeping the validation message and the create
	 * request in one place removes the duplicate implementations that drifted
	 * apart.
	 *
	 * Album names are intentionally NOT unique — they are per-member labels
	 * (AlbumService::create runs no name-uniqueness check), so validation only
	 * rejects an empty name.
	 *
	 * @param {string} name              Album title (trimmed internally).
	 * @param {Object} [opts]
	 * @param {string} [opts.description] Album description.
	 * @param {string} [opts.privacy]     Privacy value ('public'|'members'|'friends'|'private').
	 * @param {number} [opts.groupId]     BuddyPress group id when created in a group.
	 * @return {Promise<{ok: boolean, data: *, code: string, message: string}>}
	 *   ok:false, code:'empty_name'    — blank name, no request sent.
	 *   ok:true,  data:<album>         — created (data.id present).
	 *   ok:false, code:'network_error' — request never reached the server.
	 *   ok:false, code:'create_failed' — server declined; message carries why.
	 */
	function createAlbum( name, opts ) {
		opts = opts || {};
		var __ = gettext();
		var title = ( name == null ? '' : String( name ) ).trim();

		if ( ! title ) {
			return Promise.resolve( {
				ok: false,
				data: null,
				code: 'empty_name',
				message: __( 'Please enter an album name.', 'wpmediaverse' )
			} );
		}

		var body = { title: title };
		if ( opts.description ) {
			body.description = String( opts.description ).trim();
		}
		if ( opts.privacy ) {
			body.privacy = opts.privacy;
		}
		if ( opts.groupId ) {
			var groupId = parseInt( opts.groupId, 10 );
			if ( groupId ) {
				body.group_id = groupId;
			}
		}

		return restFetch( 'albums', { method: 'POST', body: body } ).then( function ( r ) {
			var data = ( r && r.data ) ? r.data : null;
			if ( data && data.id ) {
				return { ok: true, data: data, code: '', message: '' };
			}
			if ( r && r.status === 0 ) {
				return {
					ok: false,
					data: null,
					code: 'network_error',
					message: __( 'Network error. Please try again.', 'wpmediaverse' )
				};
			}
			return {
				ok: false,
				data: data,
				code: 'create_failed',
				message: ( data && data.message )
					? data.message
					: __( 'Failed to create album.', 'wpmediaverse' )
			};
		} );
	}

	/**
	 * Full URL of a MediaVerse Pro REST route (`mvs-pro/v1`).
	 *
	 * The one place a client builds a Pro URL, so no surface rewrites
	 * `/mvs/v1` by hand.
	 *
	 * @param {string} path Route path, e.g. 'documents/upload'.
	 * @return {string} URL.
	 */
	function proUrl( path ) {
		return resolveBase().replace( /\/mvs\/v1$/, '/mvs-pro/v1' ) + '/' + String( path || '' ).replace( /^\/+/, '' );
	}

	/**
	 * Flag a freshly uploaded media item as a 24h story (Pro).
	 *
	 * Every upload surface that offers the "Also share as a story" checkbox
	 * calls this after the media POST succeeds. It lives here because the four
	 * uploaders are four separate bundles with no other shared module, and the
	 * failure mode must be identical everywhere: the media IS uploaded, so a
	 * story that could not be created is reported, never fatal.
	 *
	 * @param {number} mediaId Newly created media id.
	 * @return {Promise<boolean>} True when the story was created.
	 */
	async function markAsStory( mediaId ) {
		const id = parseInt( mediaId, 10 );

		if ( ! id ) {
			return false;
		}

		const url = proUrl( 'media/' + id + '/story' );

		try {
			const resp = await restFetch( url, { method: 'POST', body: {} } );
			return !! ( resp && resp.ok );
		} catch ( e ) {
			// Non-fatal: the media uploaded even if the story flag did not stick.
			return false;
		}
	}

	/**
	 * A poster frame from a video File: 1s in (frame 0 under 1s), JPEG.
	 *
	 * The one capture every uploader uses; appendVideoPoster() sends it, and a
	 * caller that also shows a preview tile reuses the same Blob. Resolves null
	 * for a non-video, a codec the browser cannot decode, or after 5s.
	 *
	 * @param {File} file File being uploaded.
	 * @return {Promise<Blob|null>} The frame, or null.
	 */
	async function captureVideoFrame( file ) {
		if ( ! file || ! file.type || ! file.type.startsWith( 'video/' ) ) {
			return null;
		}
		return new Promise( ( resolve ) => {
			const video = document.createElement( 'video' );
			const url = URL.createObjectURL( file );
			let settled = false;
			const finish = ( result ) => {
				if ( settled ) return;
				settled = true;
				URL.revokeObjectURL( url );
				resolve( result );
			};
			// A file that never fires `seeked` (bad codec) must not hang the upload.
			const timer = setTimeout( () => finish( null ), 5000 );
			video.preload = 'metadata';
			video.muted = true;
			video.playsInline = true;
			video.addEventListener( 'loadeddata', () => {
				video.currentTime = video.duration && video.duration < 1 ? 0 : 1;
			} );
			video.addEventListener( 'seeked', () => {
				clearTimeout( timer );
				try {
					const canvas = document.createElement( 'canvas' );
					canvas.width = video.videoWidth || 320;
					canvas.height = video.videoHeight || 180;
					canvas.getContext( '2d' ).drawImage( video, 0, 0, canvas.width, canvas.height );
					canvas.toBlob( ( b ) => finish( b ), 'image/jpeg', 0.7 );
				} catch {
					finish( null );
				}
			} );
			video.addEventListener( 'error', () => {
				clearTimeout( timer );
				finish( null );
			} );
			video.src = url;
		} );
	}

	/**
	 * Grab a poster frame from a video File and append it as `thumbnail`.
	 *
	 * Without one, a video whose file carries no cover image lands with no poster
	 * and the grid shows a blank tile with a play icon, which reads to a member
	 * as "my video is broken". MediaVerse does not run ffmpeg, so the frame is
	 * taken in the browser: seek to 1s (frame 0 under 1s), 5s timeout, never
	 * reject. `MediaController::create_item()` hands the `thumbnail` file to
	 * `PosterService::stage_client_frame()`.
	 *
	 * Every uploader calls this through uploadMedia(); the upload modal passes
	 * the frame it already decoded for its preview instead.
	 *
	 * @param {FormData} formData Upload payload, mutated in place.
	 * @param {File}     file     File being uploaded.
	 * @return {Promise<void>} Resolves whether or not a poster was attached.
	 */
	async function appendVideoPoster( formData, file ) {
		const blob = await captureVideoFrame( file );
		if ( blob ) {
			formData.append( 'thumbnail', blob, 'video-thumb.jpg' );
		}
	}

	/**
	 * Upload one file to the media route, the same way on every surface.
	 *
	 * The upload page, My Media and the upload modal each built this request by
	 * hand and had drifted (tags as a string on one, a poster capture missing on
	 * another). Each surface still decides WHICH fields it
	 * sends; this decides how they are sent.
	 *
	 * @param {string}   url        Media route URL.
	 * @param {File}     file       File to upload.
	 * @param {Object}   fields     title, description, privacy, tags (array or comma string),
	 *                              mediaGroup + groupPosition, poster (Blob, optional),
	 *                              extra (field => value, sent as given, e.g. a group id),
	 *                              signal (AbortSignal, to let the member cancel).
	 * @param {Function} onProgress Optional ( loaded, total ) callback.
	 * @return {Promise<Object>} restFetch result { ok, status, data }.
	 */
	/**
	 * The server's media rules, asked before a file is sent: an upload or replace on /mvs/v1/media that the server
	 * would refuse for its size or type is answered here, in the same shape as a refusal from the server.
	 *
	 * @param {string} url  Upload URL.
	 * @param {File}   file File.
	 * @return {Object|null} A restFetch-shaped refusal, or null to send.
	 */
	function mediaRuleRefusal( url, file ) {
		if ( ! /\/mvs\/v1\/media(\/\d+\/replace)?\/?(\?|$)/.test( String( url ) ) ) {
			return null;
		}
		return mediaFileRefusal( file );
	}

	/**
	 * The media rules for one file, whatever surface picked it.
	 *
	 * @param {File} file File.
	 * @return {Object|null} A restFetch-shaped refusal, or null when the file may go.
	 */
	function mediaFileRefusal( file ) {
		const rules = ( window.mvsRestConfig || {} ).upload;
		if ( ! rules ) {
			return null;
		}
		const refuse = ( status, code, message ) => ( { ok: false, status, data: { code, message, data: { status } } } );
		if ( rules.maxBytes && file.size > rules.maxBytes ) {
			return refuse( 413, 'mvs_file_too_large', rules.tooLarge );
		}
		const ext = '.' + String( file.name || '' ).split( '.' ).pop().toLowerCase();
		const known = ( rules.mimes || [] ).includes( file.type ) || String( rules.accept || '' ).split( ',' ).includes( ext );
		return known ? null : refuse( 400, 'mvs_invalid_type', rules.typeRefused );
	}

	/**
	 * Split a pick into the files the site takes and one note naming every file left out, grouped by reason, so a
	 * mixed pick never drops a file without saying why.
	 *
	 * @param {File[]} files Picked files.
	 * @return {{kept: File[], note: string}} Files to keep, and the note ('' when none were left out).
	 */
	function sortPicked( files ) {
		const rules = ( window.mvsRestConfig || {} ).upload || {};
		const kept = [];
		const refused = {};
		Array.from( files || [] ).forEach( ( file ) => {
			const r = mediaFileRefusal( file );
			if ( r ) {
				( refused[ r.data.message ] = refused[ r.data.message ] || [] ).push( file.name );
			} else {
				kept.push( file );
			}
		} );
		const note = Object.keys( refused ).map( ( reason ) =>
			( rules.notAdded || '%1$s Not added: %2$s.' ).replace( '%1$s', reason ).replace( '%2$s', refused[ reason ].join( ', ' ) )
		).join( ' ' );
		return { kept, note };
	}

	async function uploadMedia( url, file, fields, onProgress ) {
		const refused = mediaRuleRefusal( url, file );
		if ( refused ) {
			return refused;
		}
		const f  = fields || {};
		const fd = new FormData();
		fd.append( 'file', file );
		[ 'title', 'description', 'privacy' ].forEach( function ( key ) {
			if ( f[ key ] ) {
				fd.append( key, f[ key ] );
			}
		} );
		const tags = Array.isArray( f.tags ) ? f.tags : String( f.tags || '' ).split( ',' );
		tags.map( function ( t ) { return String( t ).trim(); } ).filter( Boolean ).forEach( function ( tag ) {
			fd.append( 'tags[]', tag );
		} );
		Object.keys( f.extra || {} ).forEach( function ( key ) {
			fd.append( key, f.extra[ key ] );
		} );
		if ( f.mediaGroup ) {
			fd.append( 'media_group', f.mediaGroup );
			fd.append( 'group_position', String( f.groupPosition || 0 ) );
		}
		if ( f.poster ) {
			fd.append( 'thumbnail', f.poster, 'video-thumb.jpg' );
		} else {
			await appendVideoPoster( fd, file );
		}
		const res = await restFetch( url, { method: 'POST', body: fd, onUploadProgress: onProgress, signal: f.signal } );
		if ( res.ok && res.data && res.data.id ) {
			mvsEmit( 'upload-complete', { id: res.data.id, item: res.data } );
		}
		return res;
	}

	/**
	 * The note every upload surface adds when files were already in the member's library: names them, and says the
	 * copy was kept (the owner's "warn" duplicate mode saves it).
	 *
	 * @param {string[]} names File names the server flagged as duplicates.
	 * @return {string} The note, or '' for none.
	 */
	function i18nFn( name ) {
		return ( window.wp && window.wp.i18n && window.wp.i18n[ name ] ) ? window.wp.i18n[ name ] : null;
	}

	/**
	 * One row per picked file, for every upload surface (the Upload block and My Media):
	 * a preview for a photo, its kind for anything else, its name and a remove label.
	 *
	 * @param {File[]} files Picked files.
	 * @return {Object[]} Rows: key, name, thumb (object URL or ''), kind, removeLabel.
	 */
	function pickedItems( files ) {
		var tr = i18nFn( '__' ) || function ( s ) { return s; };
		var kinds = {
			image: tr( 'Photo', 'wpmediaverse' ),
			video: tr( 'Video', 'wpmediaverse' ),
			audio: tr( 'Audio', 'wpmediaverse' ),
		};
		/* translators: %s: file name. */
		var remove = tr( 'Remove %s', 'wpmediaverse' );
		return Array.prototype.map.call( files, function ( f, i ) {
			var kind = String( f.type || '' ).split( '/' )[ 0 ];
			return {
				key: i + ':' + f.name + ':' + f.size,
				name: f.name,
				thumb: 'image' === kind ? URL.createObjectURL( f ) : '',
				kind: kinds[ kind ] || tr( 'File', 'wpmediaverse' ),
				removeLabel: remove.replace( '%s', f.name ),
			};
		} );
	}

	/**
	 * Free the photo previews of picked rows.
	 *
	 * @param {Object[]} items Rows from pickedItems().
	 */
	function releasePicked( items ) {
		( items || [] ).forEach( function ( it ) {
			if ( it.thumb ) {
				URL.revokeObjectURL( it.thumb );
			}
		} );
	}

	/**
	 * Drop one picked row and its file.
	 *
	 * @param {Object[]} items Rows.
	 * @param {File[]}   files Files, in the same order.
	 * @param {string}   key   Row key.
	 * @return {{items: Object[], files: File[]}|null} The remaining rows and files; null when the key is unknown.
	 */
	function removePicked( items, files, key ) {
		var at = ( items || [] ).findIndex( function ( it ) { return it.key === key; } );
		if ( at < 0 ) {
			return null;
		}
		releasePicked( [ items[ at ] ] );
		return {
			items: items.filter( function ( it, i ) { return i !== at; } ),
			files: Array.prototype.filter.call( files || [], function ( f, i ) { return i !== at; } ),
		};
	}

	/**
	 * "These details apply to all N files.", or '' for a single file.
	 *
	 * @param {number} n Files picked.
	 * @return {string}
	 */
	function appliesToAll( n ) {
		if ( n < 2 ) {
			return '';
		}
		var nx = i18nFn( '_n' ) || function ( one, many, c ) { return 1 === c ? one : many; };
		/* translators: %d: number of files picked. */
		return nx( 'These details apply to all %d files.', 'These details apply to all %d files.', n, 'wpmediaverse' ).replace( '%d', n );
	}

	function duplicateNote( names ) {
		if ( ! names || ! names.length ) {
			return '';
		}
		var nx = ( window.wp && window.wp.i18n && window.wp.i18n._n )
			? window.wp.i18n._n
			: function ( one, many, n ) { return 1 === n ? one : many; };
		return nx(
			'%s was already in your library. It was added again.',
			'%s were already in your library. They were added again.',
			names.length,
			'wpmediaverse'
		).replace( '%s', names.join( ', ' ) );
	}

	/**
	 * Names MediaVerse fired before 2.8.0, still fired beside the mvs: name.
	 * shortcut: kept for one release, delete in 2.9.0 together with the docs row.
	 */
	const LEGACY_EVENT_NAMES = {
		'favorite-click': 'mvs-favorite-click',
		'collections-click': 'mvs-collections-click',
		'collections-changed': 'mvs-collections-changed',
		'open-conversation': 'mvs-open-conversation',
	};

	/**
	 * Fire a MediaVerse browser event, `mvs:<name>`, the one way every script does.
	 *
	 * Listed in the developer guide (JavaScript events). Bubbles, so a listener
	 * on document hears an event fired on an element.
	 *
	 * @since 2.8.0
	 *
	 * @param {string}  name              Name without the prefix, e.g. 'upload-complete'.
	 * @param {Object}  detail            Event detail.
	 * @param {Object}  [opts]            Options.
	 * @param {Element} [opts.target]     Element to fire on (default document).
	 * @param {boolean} [opts.cancelable] Whether a listener may cancel it.
	 * @return {boolean} False when a listener called preventDefault().
	 */
	function mvsEmit( name, detail, opts ) {
		const o = opts || {};
		const target = o.target || document;
		let go = true;
		[ 'mvs:' + name ]
			.concat( LEGACY_EVENT_NAMES[ name ] || [] )
			.forEach( function ( type ) {
				const ev = new CustomEvent( type, {
					bubbles: true,
					cancelable: !! o.cancelable,
					detail,
				} );
				if ( ! target.dispatchEvent( ev ) ) {
					go = false;
				}
			} );
		return go;
	}

	window.mvsEmit = mvsEmit;

	/**
	 * A saved title or name as the member typed it ("a&lt;b" is "a<b"), read in an inert document: nothing in it runs.
	 *
	 * @param {string} saved Value as REST returns it.
	 * @return {string} Text for textContent or an attribute, never for innerHTML.
	 */
	function plainText( saved ) {
		return saved
			? new DOMParser().parseFromString( String( saved ), 'text/html' ).body.textContent
			: '';
	}

	window.mvsRest = {
		plainText: plainText,
		duplicateNote: duplicateNote,
		pickedItems: pickedItems,
		removePicked: removePicked,
		releasePicked: releasePicked,
		appliesToAll: appliesToAll,
		restFetch: restFetch,
		createAlbum: createAlbum,
		markAsStory: markAsStory,
		uploadMedia: uploadMedia,
		sortPicked: sortPicked,
		appendVideoPoster: appendVideoPoster,
		captureVideoFrame: captureVideoFrame,
		proUrl: proUrl
	};
} )();
