<?php
/**
 * Plugin Name:       Picked by Agents
 * Description:       Connects your site to Picked by Agents. Counts visits from AI assistants and people, and makes the fixes you approve to what search engines and AI assistants read.
 * Version:           0.5.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Picked by Agents
 * Author URI:        https://pickedbyagents.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * This file connects: the key, the check-in with Picked by
 * Agents, the visits it reports, and the page script that counts people.
 * fixes.php keeps and applies approved fixes. admin.php is the settings page.
 *
 * Nothing here ever waits on our server while a visitor waits. The check-in
 * runs from WP-Cron and the settings page; pages render from what is stored
 * in this WordPress.
 *
 * Known ceiling: a full-page cache in front of PHP (a caching plugin's static
 * files, Varnish, a CDN or host cache) answers cached pages without running
 * WordPress, so crawler visits to those pages never reach this plugin. The
 * crawler count is partial and says so.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The last line of defence. If a fatal error ever starts in this plugin's own
// files, it switches itself off, so the next page loads as if it had never
// been installed. Nobody needs the dashboard or the host to get the site back.
// ponytail: single sites only; a network-activated copy stays on.
register_shutdown_function(
	function () {
		$error = error_get_last();
		if ( ! $error || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true )
			|| ! function_exists( 'get_option' )
			|| 0 !== strpos( wp_normalize_path( $error['file'] ), wp_normalize_path( __DIR__ ) . '/' ) ) {
			return;
		}
		$active = (array) get_option( 'active_plugins', array() );
		$left   = array_values( array_diff( $active, array( plugin_basename( __FILE__ ) ) ) );
		if ( count( $left ) !== count( $active ) ) {
			update_option( 'active_plugins', $left );
		}
	}
);

define( 'PICKBYAG_VERSION', '0.5.0' );
define( 'PICKBYAG_CONNECTOR', 'wordpress/0.5.0' );
define( 'PICKBYAG_DEFAULT_BOTS', 'GPTBot|OAI-SearchBot|ChatGPT-User|ClaudeBot|Claude-SearchBot|Claude-User|anthropic-ai|PerplexityBot|Perplexity-User|meta-externalagent|meta-externalfetcher|Amazonbot|Bytespider|CCBot|DuckAssistBot|MistralAI-User|cohere-ai|YouBot|Google-CloudVertexBot' );
define( 'PICKBYAG_DEFAULT_REFERRERS', 'chatgpt\.com|chat\.openai\.com|perplexity\.ai|claude\.ai|gemini\.google\.com|copilot\.microsoft\.com|meta\.ai|grok\.com' );
// Assets nobody asks an assistant about. robots.txt, sitemaps and llms.txt
// stay in: they are what the crawlers read first.
define( 'PICKBYAG_STATIC', '~\.(css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3|wav|pdf|zip|gz)$~i' );

// Existing wp-config.php overrides still work after the directory prefix change.
foreach ( array( 'KEY', 'HOME' ) as $pickbyag_setting ) {
	if ( ! defined( 'PICKBYAG_' . $pickbyag_setting ) && defined( 'PBA_' . $pickbyag_setting ) ) {
		define( 'PICKBYAG_' . $pickbyag_setting, constant( 'PBA_' . $pickbyag_setting ) );
	}
}
unset( $pickbyag_setting );

function pickbyag_upgrade_options() {
	if ( get_option( 'pickbyag_options_migrated' ) ) {
		return;
	}
	foreach ( array( 'paused', 'fixes', 'key', 'config', 'config_status' ) as $suffix ) {
		$old = get_option( 'pba_' . $suffix, null );
		if ( null === $old ) {
			continue;
		}
		$new = 'pickbyag_' . $suffix;
		if ( null === get_option( $new, null ) && ! add_option( $new, $old ) && null === get_option( $new, null ) ) {
			return;
		}
		delete_option( 'pba_' . $suffix );
	}
	update_option( 'pickbyag_options_migrated', true );
}
pickbyag_upgrade_options();

require_once __DIR__ . '/fixes.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/editorial.php';

// The key, from wherever it was set: wp-config, the file that comes inside a
// download made for one business (nothing to paste), or the settings page.
function pickbyag_bundled_key() {
	static $key = null;
	if ( null === $key ) {
		$file = __DIR__ . '/pba-key.php';
		$key  = is_readable( $file ) ? (string) include $file : '';
	}
	return $key;
}

function pickbyag_key() {
	if ( defined( 'PICKBYAG_KEY' ) && PICKBYAG_KEY ) {
		return (string) PICKBYAG_KEY;
	}
	if ( '' !== pickbyag_bundled_key() ) {
		return pickbyag_bundled_key();
	}
	return (string) get_option( 'pickbyag_key', '' );
}

function pickbyag_home() {
	return rtrim( defined( 'PICKBYAG_HOME' ) ? (string) PICKBYAG_HOME : 'https://pickedbyagents.com', '/' );
}

function pickbyag_id( $key ) {
	return substr( hash( 'sha256', $key ), 0, 16 );
}

function pickbyag_headers( $key ) {
	return array(
		'Authorization'   => 'Bearer ' . $key,
		'X-PBA-Connector' => PICKBYAG_CONNECTOR,
		'Content-Type'    => 'application/json',
	);
}

// The home base sends a bare alternation; wrap it as a case-insensitive PHP regex.
function pickbyag_regex( $source ) {
	return '~(?:' . str_replace( '~', '\~', $source ) . ')~i';
}

function pickbyag_matches( $source, $subject ) {
	return '' !== $subject && 1 === @preg_match( pickbyag_regex( $source ), $subject ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
}

// The check-in. It tells Picked by Agents what this site can apply and the
// state of every fix here (pauses and undos included), and takes back the
// lists of visitors to watch for and the approved fixes. Blocking, so it only
// runs from WP-Cron and the settings page, never while a visitor waits.
function pickbyag_checkin( $need_editorial = false ) {
	if ( '' === pickbyag_key() ) {
		return false;
	}
	global $wpdb;
	// A response from an earlier check-in must not replace a newer review list.
	$lock = 'pba-checkin-' . md5( DB_NAME . ':' . $wpdb->options );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
		return false;
	}
	try {
		return pickbyag_checkin_once( $need_editorial );
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
}

function pickbyag_checkin_once( $need_editorial ) {
	$key = pickbyag_key();
	$error = '';
	$editorial_ok = false;
	$res   = wp_remote_post(
		pickbyag_home() . '/connect-api/config',
		array(
			'timeout' => 10,
			'headers' => pickbyag_headers( $key ),
			'body'    => wp_json_encode( pickbyag_report() ),
		)
	);
	if ( is_wp_error( $res ) ) {
		$error = $res->get_error_message();
	} elseif ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
		$error = 'HTTP ' . wp_remote_retrieve_response_code( $res );
	} else {
		$config = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $config ) || ! is_string( $config['bots'] ?? null ) || ! is_string( $config['referrers'] ?? null )
			|| false === @preg_match( pickbyag_regex( $config['bots'] ), '' ) || false === @preg_match( pickbyag_regex( $config['referrers'] ), '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$error = 'unreadable config';
		} else {
			// Kept for good, not only until it goes stale: a page built while
			// the config was missing would be cached without the script.
			update_option(
				'pickbyag_config',
				array(
					'bots'      => $config['bots'],
					'referrers' => $config['referrers'],
					// Only whether to count people; the script itself ships in
					// this plugin.
					'script'    => ! empty( $config['script'] ),
					'until'     => time() + max( 60, (int) ( $config['ttl'] ?? 3600 ) ),
				)
			);
			// A service that sends no list says nothing about fixes; an
			// empty list means none are approved.
			if ( isset( $config['fixes'] ) && is_array( $config['fixes'] ) ) {
				pickbyag_sync( $config['fixes'] );
			}
			if ( isset( $config['editorial'] ) ) {
				$editorial_ok = $key === pickbyag_key() && pickbyag_editorial_sync( $config['editorial'], $config['editorialAck'] ?? null );
			}
		}
	}
	// A home base that is down is asked again in five minutes, not on every
	// page. The fixes stay as they are.
	$kept = get_option( 'pickbyag_config' );
	if ( '' !== $error && is_array( $kept ) ) {
		$kept['until'] = time() + 300;
		update_option( 'pickbyag_config', $kept );
	}
	update_option(
		'pickbyag_config_status',
		array(
			'ok'    => '' === $error,
			'at'    => time(),
			'error' => $error,
		),
		false
	);
	return '' === $error && ( ! $need_editorial || $editorial_ok );
}
add_action( 'pickbyag_checkin', 'pickbyag_checkin' );
// Call home the moment the plugin is switched on, so a download that carries
// its key shows as connected without anyone opening a settings page.
register_activation_hook( __FILE__, 'pickbyag_checkin' );

// Check in soon, in the background: after an owner's undo or pause, or when
// the last check-in is due.
function pickbyag_checkin_soon() {
	if ( ! wp_next_scheduled( 'pickbyag_checkin' ) ) {
		wp_schedule_single_event( time(), 'pickbyag_checkin' );
	}
}

// The last config we fetched, else the built-in lists. A stale one is still
// used while WP-Cron checks in again in the background.
function pickbyag_config() {
	$config = get_option( 'pickbyag_config' );
	if ( '' !== pickbyag_key() && ( ! is_array( $config ) || time() >= (int) ( $config['until'] ?? 0 ) ) ) {
		pickbyag_checkin_soon();
	}
	return is_array( $config ) ? $config : array(
		'bots'      => PICKBYAG_DEFAULT_BOTS,
		'referrers' => PICKBYAG_DEFAULT_REFERRERS,
	);
}

function pickbyag_request_uri() {
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ), array( 'http', 'https' ) ) : '/';
	return '/' === substr( $uri, 0, 1 ) && '//' !== substr( $uri, 0, 2 ) ? $uri : '/';
}

function pickbyag_path() {
	return (string) wp_parse_url( pickbyag_request_uri(), PHP_URL_PATH );
}

function pickbyag_start() {
	try {
		$key = pickbyag_key();
		if ( '' === $key || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		// An update replaces this folder, and the key file with it, so the
		// key that came in the download is also kept in the database.
		if ( '' !== pickbyag_bundled_key() && get_option( 'pickbyag_key' ) !== pickbyag_bundled_key() ) {
			update_option( 'pickbyag_key', pickbyag_bundled_key() );
		}
		if ( '/.well-known/pba-connect' === pickbyag_path() || isset( $_GET['pba-connect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			header( 'Content-Type: application/json' );
			header( 'Cache-Control: no-store' );
			status_header( 200 );
			echo wp_json_encode(
				array(
					'id'        => pickbyag_id( $key ),
					'connector' => PICKBYAG_CONNECTOR,
				)
			);
			exit;
		}
		add_action( 'shutdown', 'pickbyag_report_hit' );
		pickbyag_config();
	} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		// Fail open: the site serves as if the plugin were not here.
	}
}
add_action( 'plugins_loaded', 'pickbyag_start' );

// An AI crawler or assistant visit, or a person arriving from an assistant,
// reported after the page has been generated. Only requests that reach PHP
// are seen, so this count is partial. The POST does not wait for a reply.
function pickbyag_report_hit() {
	try {
		if ( is_admin() || wp_doing_cron() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$uri      = pickbyag_request_uri();
		$ua       = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ), array( 'http', 'https' ) ) : '';
		$probe    = isset( $_GET['pba-probe'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$ip       = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		if ( ! $probe && preg_match( PICKBYAG_STATIC, (string) wp_parse_url( $uri, PHP_URL_PATH ) ) ) {
			return;
		}
		$config = pickbyag_config();
		$bot    = pickbyag_matches( $config['bots'], $ua );
		$host   = (string) wp_parse_url( $referrer, PHP_URL_HOST );
		if ( ! $bot && ! $probe && ! pickbyag_matches( $config['referrers'], $host ) ) {
			return;
		}
		$status = http_response_code();
		$hit    = array(
			'path'     => $uri,
			'ua'       => $ua,
			'status'   => $status ? $status : 200,
			'ip'       => $bot && filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null,
			'referrer' => '' === $referrer ? null : $referrer,
			'at'       => gmdate( 'Y-m-d\TH:i:s.v\Z' ),
		);
		// Hand the finished page to the visitor first where PHP allows it, so
		// reaching our server never adds to the time anyone waits.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		wp_remote_post(
			pickbyag_home() . '/connect-api/hits',
			array(
				'blocking' => false,
				'timeout'  => 1,
				'headers'  => pickbyag_headers( pickbyag_key() ),
				'body'     => wp_json_encode( array( 'hits' => array( $hit ) ) ),
			)
		);
	} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		// Fail open.
	}
}

// The page half: the script that counts people, shipped inside this plugin
// and loaded after everything else. Not for the people who run the site, so
// their own visits are not counted. It reports to Picked by Agents.
function pickbyag_people() {
	$key = pickbyag_key();
	if ( '' === $key || empty( pickbyag_config()['script'] ) || current_user_can( 'edit_posts' ) ) {
		return;
	}
	wp_enqueue_script(
		'pickbyag-people',
		plugins_url( 'p.js', __FILE__ ),
		array(),
		PICKBYAG_VERSION,
		array(
			'in_footer' => true,
			'strategy'  => 'async',
		)
	);
}
add_action( 'wp_enqueue_scripts', 'pickbyag_people' );

// Which business the counts are for (the public id, never the key) and where
// they go.
add_filter(
	'script_loader_tag',
	function ( $tag, $handle ) {
		if ( 'pickbyag-people' !== $handle ) {
			return $tag;
		}
		return str_replace( ' src=', sprintf( ' data-pba="%s" data-home="%s" src=', esc_attr( pickbyag_id( pickbyag_key() ) ), esc_url( pickbyag_home() ) ), $tag );
	},
	10,
	2
);
