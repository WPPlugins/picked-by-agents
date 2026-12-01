<?php
/**
 * Fixes: changes Picked by Agents has approved for this site, kept and
 * applied here. Each one is typed data with a stable id and a revision,
 * never markup or code from our server:
 *
 *   title        a page's title          target page, data {title}
 *   description  a page's description    target page, data {description}
 *   schema       business details as     target page or null for every page,
 *                structured data         data {@type, name, ...}
 *   file         a plain text file       target path, data {body}
 *   redirect     a redirect              target path, data {to, status}
 *   draft        a new draft page        data {title, content}
 *
 * Kept in the option pickbyag_fixes, id => record. A record's state is "on",
 * "undone" (by the owner, here) or "failed" (data this plugin will not use),
 * with a note. Pages render from that option alone. The owner's undo and
 * pause are stored here too and win over the service.
 *
 * @package picked-by-agents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// What this version can apply, by type and format version.
define(
	'PICKBYAG_TYPES',
	array(
		'title'       => 1,
		'description' => 1,
		'schema'      => 1,
		'file'        => 1,
		'redirect'    => 1,
		'draft'       => 1,
	)
);

function pickbyag_fixes() {
	$fixes = get_option( 'pickbyag_fixes', array() );
	return is_array( $fixes ) ? $fixes : array();
}

function pickbyag_paused() {
	return (bool) get_option( 'pickbyag_paused', false );
}

// "/about/" and "/about" are one page.
function pickbyag_norm( $path ) {
	return '/' . trim( (string) $path, '/' );
}

// Which plugin owns titles, descriptions and structured data here: "none",
// "yoast", "aioseo", or "other" (any other SEO plugin, or more than one).
// Read from the list of active plugins, so it is right the moment one is
// switched on or off.
function pickbyag_seo() {
	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	$known = array(
		'wordpress-seo'             => 'yoast',
		'wordpress-seo-premium'     => 'yoast',
		'all-in-one-seo-pack'       => 'aioseo',
		'all-in-one-seo-pack-pro'   => 'aioseo',
		'seo-by-rank-math'          => 'other',
		'seo-by-rank-math-pro'      => 'other',
		'wp-seopress'               => 'other',
		'wp-seopress-pro'           => 'other',
		'autodescription'           => 'other',
		'slim-seo'                  => 'other',
		'squirrly-seo'              => 'other',
		'seo-simple-pack'           => 'other',
		'smartcrawl-seo'            => 'other',
		'wp-meta-seo'               => 'other',
		'premium-seo-pack'          => 'other',
		'all-in-one-seo-pack-wpml'  => 'other',
	);
	$found = array();
	foreach ( $active as $plugin ) {
		$dir = dirname( (string) $plugin );
		if ( isset( $known[ $dir ] ) ) {
			$found[ $known[ $dir ] ] = true;
		}
	}
	if ( ! $found ) {
		return 'none';
	}
	return 1 === count( $found ) ? array_key_first( $found ) : 'other';
}

// Whether a type can be applied here right now. Titles, descriptions and
// structured data belong to one component only: ours when there is no SEO
// plugin, Yoast's or All in One SEO's through their own filters, and nobody's
// we can reach when another SEO plugin is in charge.
function pickbyag_supported( $type ) {
	if ( in_array( $type, array( 'title', 'description', 'schema' ), true ) ) {
		return 'other' !== pickbyag_seo();
	}
	return isset( PICKBYAG_TYPES[ $type ] );
}

// What this plugin tells the service on each check-in.
function pickbyag_report() {
	$supports = array();
	foreach ( PICKBYAG_TYPES as $type => $version ) {
		if ( pickbyag_supported( $type ) ) {
			$supports[ $type ] = $version;
		}
	}
	$states = array();
	foreach ( pickbyag_fixes() as $id => $f ) {
		$states[ $id ] = array_filter(
			array(
				'rev'   => $f['rev'],
				'state' => pickbyag_state( $f ),
				'note'  => $f['note'] ?? '',
				'post'  => $f['post'] ?? null,
			)
		);
	}
	return array(
		'supports' => $supports,
		'editorial' => pickbyag_editorial_report(),
		'seo'      => pickbyag_seo(),
		'paused'   => pickbyag_paused(),
		// Crawler visits are seen only when a request reaches PHP.
		'crawlers' => 'partial',
		'fixes'    => (object) $states,
	);
}

// A record's state as the service and the owner see it: applied, failed,
// undone, unsupported (an SEO plugin we cannot work with owns that output),
// or held (a draft waiting while fixes are paused).
function pickbyag_state( $f ) {
	if ( 'on' !== $f['state'] ) {
		return $f['state'];
	}
	if ( ! pickbyag_supported( $f['type'] ) ) {
		return 'unsupported';
	}
	if ( 'draft' === $f['type'] && empty( $f['post'] ) ) {
		return 'held';
	}
	return 'applied';
}

// Text that came from our service, made plain.
function pickbyag_text( $value, $max ) {
	return is_string( $value ) ? trim( mb_substr( sanitize_text_field( $value ), 0, $max ) ) : '';
}

// Structured data rebuilt from plain values: names of properties and text,
// numbers and lists of them, a few levels deep. Never markup.
function pickbyag_schema( $data, $depth = 0 ) {
	if ( ! is_array( $data ) || $depth > 4 ) {
		return null;
	}
	$out = array();
	foreach ( $data as $k => $v ) {
		if ( ! is_int( $k ) && ! preg_match( '/^@?[A-Za-z][A-Za-z0-9]{0,40}$/', (string) $k ) ) {
			continue;
		}
		if ( is_array( $v ) ) {
			$v = pickbyag_schema( $v, $depth + 1 );
		} elseif ( is_string( $v ) ) {
			$v = pickbyag_text( $v, 1000 );
		} elseif ( ! is_int( $v ) && ! is_float( $v ) && ! is_bool( $v ) ) {
			$v = null;
		}
		if ( null !== $v && '' !== $v ) {
			$out[ $k ] = $v;
		}
	}
	return $out;
}

// A new draft's words, made safe: WordPress's own sanitizer for posts (no
// scripts, no event handlers), no block or HTML comments (a block can run
// code when it renders), and shortcode brackets shown as brackets so no
// shortcode runs.
function pickbyag_draft_html( $html ) {
	$html = preg_replace( '/<!--.*?-->/s', '', (string) $html );
	$html = wp_kses_post( $html );
	$html = preg_replace( '/<!--.*?-->/s', '', $html );
	return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $html );
}

// Checks one incoming fix and returns the record to keep, with what it needs
// and nothing else. Data we will not use fails here and the site is left alone.
function pickbyag_check( $f ) {
	$type   = (string) ( $f['type'] ?? '' );
	$data   = is_array( $f['data'] ?? null ) ? $f['data'] : array();
	$target = is_string( $f['target'] ?? null ) && '' !== $f['target'] ? pickbyag_norm( $f['target'] ) : null;
	$keep   = array(
		'id'     => (string) $f['id'],
		'rev'    => (string) $f['rev'],
		'type'   => $type,
		'target' => $target,
		'data'   => array(),
		'state'  => 'failed',
		'note'   => '',
		'at'     => time(),
	);
	if ( ! isset( PICKBYAG_TYPES[ $type ] ) ) {
		$keep['note'] = 'not supported here';
		return $keep;
	}
	switch ( $type ) {
		case 'title':
		case 'description':
			$text = pickbyag_text( $data[ $type ] ?? null, 'title' === $type ? 200 : 320 );
			if ( '' === $text || null === $target ) {
				$keep['note'] = 'no text or page';
				return $keep;
			}
			$keep['data'] = array( $type => $text );
			break;
		case 'schema':
			$schema = pickbyag_schema( $data );
			if ( ! $schema || ! preg_match( '/^[A-Za-z]{2,60}$/', (string) ( $schema['@type'] ?? '' ) ) || '' === ( $schema['name'] ?? '' ) ) {
				$keep['note'] = 'no business type or name';
				return $keep;
			}
			unset( $schema['@context'], $schema['@id'] );
			$keep['data'] = $schema;
			break;
		case 'file':
			$body = is_string( $data['body'] ?? null ) ? $data['body'] : '';
			// A search engine's ownership file or a text file at the top of the
			// site, as plain text. Never markup.
			if ( null === $target || ! preg_match( '~^/[A-Za-z0-9][A-Za-z0-9._-]{0,100}\.(html|txt)$~', $target )
				|| '' === $body || strlen( $body ) > 20000 || false !== strpos( $body, '<' ) ) {
				$keep['note'] = 'not a plain file at the top of the site';
				return $keep;
			}
			$keep['data'] = array( 'body' => $body );
			break;
		case 'redirect':
			$to     = is_string( $data['to'] ?? null ) ? $data['to'] : '';
			$status = 301 === (int) ( $data['status'] ?? 302 ) ? 301 : 302;
			// Within this site, and never away from the sign-in or the dashboard.
			$local = '' !== $to && '/' === $to[0] && ( ! isset( $to[1] ) || '/' !== $to[1] );
			$same  = wp_parse_url( $to, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
			if ( null === $target || '/' === $target || preg_match( '~^/wp-(admin|login)~', $target ) || ! ( $local || $same )
				|| pickbyag_norm( wp_parse_url( $to, PHP_URL_PATH ) ) === $target ) {
				$keep['note'] = 'not a redirect within this site';
				return $keep;
			}
			$keep['data'] = array(
				'to'     => esc_url_raw( $to ),
				'status' => $status,
			);
			break;
		case 'draft':
			$title = pickbyag_text( $data['title'] ?? null, 200 );
			if ( '' === $title ) {
				$keep['note'] = 'no title';
				return $keep;
			}
			$keep['data']   = array(
				'title'   => $title,
				'content' => pickbyag_draft_html( $data['content'] ?? '' ),
			);
			$keep['target'] = null;
			break;
	}
	$keep['state'] = 'on';
	return $keep;
}

// A draft we made is still ours to change or remove only while nobody has
// touched it: still a draft, with the words we wrote.
function pickbyag_draft_sum( $post ) {
	return md5( $post->post_title . "\n" . $post->post_content );
}

function pickbyag_draft_untouched( $f ) {
	$post = empty( $f['post'] ) ? null : get_post( (int) $f['post'] );
	return $post && 'draft' === $post->post_status && pickbyag_draft_sum( $post ) === ( $f['sum'] ?? '' );
}

// Make or update the draft for a record that is on. Returns the record.
function pickbyag_put_draft( $f ) {
	if ( 'draft' !== $f['type'] || 'on' !== $f['state'] || pickbyag_paused() ) {
		return $f;
	}
	$post = array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => $f['data']['title'],
		'post_content' => $f['data']['content'],
	);
	if ( ! empty( $f['post'] ) ) {
		if ( ! pickbyag_draft_untouched( $f ) ) {
			// Someone changed or published it here: theirs now, left alone.
			$f['note'] = 'changed on this site, left as it is';
			return $f;
		}
		$post['ID'] = (int) $f['post'];
	}
	$id = wp_insert_post( wp_slash( $post ), true );
	if ( is_wp_error( $id ) ) {
		$f['state'] = 'failed';
		$f['note']  = $id->get_error_message();
		return $f;
	}
	update_post_meta( $id, '_pickbyag_fix', $f['id'] );
	$f['post']     = $id;
	$f['sum']  = pickbyag_draft_sum( get_post( $id ) );
	return $f;
}

// Take a record off the site. A draft goes to the trash only while untouched.
function pickbyag_take_off( $f ) {
	if ( 'draft' === $f['type'] && ! empty( $f['post'] ) ) {
		if ( pickbyag_draft_untouched( $f ) ) {
			wp_trash_post( (int) $f['post'] );
			$f['post'] = null;
		} else {
			$f['note'] = 'changed on this site, left as it is';
		}
	}
	return $f;
}

// Serialize local decisions and syncs, including draft creation, across PHP requests.
function pickbyag_locked( $callback, $wait = 10 ) {
	global $wpdb;
	$name = 'pickbyag_' . md5( $wpdb->prefix . DB_NAME );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory locks require a live database call, never a cached result.
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) ) ) {
		return;
	}
	try {
		wp_cache_delete( 'pickbyag_fixes', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$callback();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the same connection's advisory lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}

// The service's list of approved fixes, taken in. The same id and revision
// again changes nothing. A fix the owner undid stays undone, whatever the
// service sends, until the owner puts it back. A fix the service no longer
// sends comes off.
function pickbyag_sync( $incoming ) {
	pickbyag_locked( function () use ( $incoming ) { pickbyag_sync_locked( $incoming ); } );
}

function pickbyag_sync_locked( $incoming ) {
	// Reject the entire snapshot before absence can mean removal.
	$ids = array();
	foreach ( $incoming as $f ) {
		if ( ! is_array( $f ) || ! is_string( $f['id'] ?? null ) || '' === $f['id'] || ! is_string( $f['rev'] ?? null ) || '' === $f['rev'] || isset( $ids[ $f['id'] ] ) ) {
			return;
		}
		$ids[ $f['id'] ] = true;
	}
	$fixes   = pickbyag_fixes();
	$seen    = array();
	$changed = false;
	foreach ( $incoming as $f ) {
		if ( ! is_array( $f ) || ! is_string( $f['id'] ?? null ) || ! is_string( $f['rev'] ?? null ) || '' === $f['id'] ) {
			continue;
		}
		$id          = $f['id'];
		$seen[ $id ] = true;
		$old         = $fixes[ $id ] ?? null;
		if ( $old && ( $old['rev'] === $f['rev'] || 'undone' === $old['state'] ) ) {
			continue;
		}
		$new = pickbyag_check( $f );
		if ( $old && 'draft' === $old['type'] && ! empty( $old['post'] ) ) {
			$new['post']     = $old['post'];
			$new['sum']  = $old['sum'] ?? '';
		}
		$fixes[ $id ] = pickbyag_put_draft( $new );
		$changed      = true;
	}
	foreach ( $fixes as $id => $f ) {
		if ( ! isset( $seen[ $id ] ) && 'undone' !== $f['state'] ) {
			pickbyag_take_off( $f );
			unset( $fixes[ $id ] );
			$changed = true;
		}
	}
	if ( $changed ) {
		update_option( 'pickbyag_fixes', $fixes );
		pickbyag_purge();
	}
}

// The owner's undo, from the settings page. Stored here, so it holds with our
// service offline, and reported on the next check-in.
function pickbyag_undo( $id ) {
	pickbyag_locked( function () use ( $id ) { pickbyag_undo_locked( $id ); } );
}

function pickbyag_undo_locked( $id ) {
	$fixes = pickbyag_fixes();
	if ( ! isset( $fixes[ $id ] ) ) {
		return;
	}
	$f                = pickbyag_take_off( $fixes[ $id ] );
	$f['state']       = 'undone';
	$fixes[ $id ]     = $f;
	update_option( 'pickbyag_fixes', $fixes );
	pickbyag_purge();
	pickbyag_checkin_soon();
}

// The owner puts back a fix they undid.
function pickbyag_restore( $id ) {
	pickbyag_locked( function () use ( $id ) { pickbyag_restore_locked( $id ); } );
}

function pickbyag_restore_locked( $id ) {
	$fixes = pickbyag_fixes();
	if ( ! isset( $fixes[ $id ] ) || 'undone' !== $fixes[ $id ]['state'] ) {
		return;
	}
	$f            = $fixes[ $id ];
	$f['state']   = 'on';
	$f['note']    = '';
	$fixes[ $id ] = pickbyag_put_draft( $f );
	update_option( 'pickbyag_fixes', $fixes );
	pickbyag_purge();
	pickbyag_checkin_soon();
}

// The owner's pause: every fix comes off the pages at once, and none goes on,
// until it is switched back.
function pickbyag_set_paused( $paused ) {
	pickbyag_locked( function () use ( $paused ) { pickbyag_set_paused_locked( $paused ); } );
}

function pickbyag_set_paused_locked( $paused ) {
	update_option( 'pickbyag_paused', (bool) $paused );
	if ( ! $paused ) {
		$fixes = pickbyag_fixes();
		foreach ( $fixes as $id => $f ) {
			$fixes[ $id ] = pickbyag_put_draft( $f );
		}
		update_option( 'pickbyag_fixes', $fixes );
	}
	pickbyag_purge();
	pickbyag_checkin_soon();
}

// The fixes of one type that show on this request.
function pickbyag_here( $type ) {
	if ( pickbyag_paused() || ! pickbyag_supported( $type ) ) {
		return array();
	}
	$path = pickbyag_norm( pickbyag_path() );
	$out  = array();
	foreach ( pickbyag_fixes() as $f ) {
		if ( $type === $f['type'] && 'on' === $f['state'] && ( null === $f['target'] || $f['target'] === $path ) ) {
			$out[] = $f;
		}
	}
	return $out;
}

// The value a title or description fix gives this page, or null. The first
// time it shows, the value it replaced is kept beside it.
function pickbyag_value( $type, $current ) {
	$f = pickbyag_here( $type )[0] ?? null;
	if ( ! $f ) {
		return null;
	}
	if ( ! array_key_exists( 'was', $f ) ) {
		pickbyag_locked( function () use ( $f, $current ) {
			$fixes = pickbyag_fixes();
			if ( isset( $fixes[ $f['id'] ] ) && $fixes[ $f['id'] ]['rev'] === $f['rev'] ) {
				$fixes[ $f['id'] ]['was'] = wp_strip_all_tags( html_entity_decode( (string) $current, ENT_QUOTES ) );
				update_option( 'pickbyag_fixes', $fixes );
			}
		}, 0 );
	}
	return $f['data'][ $type ];
}

// The structured data nodes for this page.
function pickbyag_nodes() {
	$nodes = array();
	foreach ( pickbyag_here( 'schema' ) as $f ) {
		$nodes[] = array( '@id' => home_url( '/#pba-' . sanitize_key( $f['id'] ) ) ) + $f['data'];
	}
	return $nodes;
}

// Reuse the SEO plugin's business entity and identifier instead of adding a rival.
function pickbyag_graph( $graph ) {
	foreach ( pickbyag_nodes() as $ours ) {
		$matches = array();
		foreach ( $graph as $i => $node ) {
			if ( is_array( $node ) && array_intersect( (array) ( $node['@type'] ?? array() ), array( 'Organization', 'LocalBusiness', $ours['@type'] ) ) && isset( $node['name'] ) && html_entity_decode( $node['name'], ENT_QUOTES ) === $ours['name'] ) {
				$matches[] = $i;
			}
		}
		if ( 1 === count( $matches ) ) {
			$i = $matches[0];
			$id = $graph[ $i ]['@id'] ?? $ours['@id'];
			$graph[ $i ] = array_replace( $graph[ $i ], $ours, array( '@id' => $id ) );
		} elseif ( ! $matches ) {
			$graph[] = $ours;
		}
	}
	return $graph;
}

// One component owns each output. With no SEO plugin, ours.
add_filter(
	'document_title',
	function ( $title ) {
		$ours = 'none' === pickbyag_seo() ? pickbyag_value( 'title', $title ) : null;
		return null === $ours ? $title : esc_html( $ours );
	},
	99
);
add_action(
	'wp_head',
	function () {
		if ( 'none' !== pickbyag_seo() ) {
			return;
		}
		$description = pickbyag_value( 'description', '' );
		if ( null !== $description ) {
			printf( '<meta name="description" content="%s">' . "\n", esc_attr( $description ) );
		}
		$nodes = pickbyag_nodes();
		if ( $nodes ) {
			$graph = array(
				'@context' => 'https://schema.org',
				'@graph'   => $nodes,
			);
			// Hex escapes keep every < and > out of the script element.
			echo '<script type="application/ld+json">' . wp_json_encode( $graph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON built here from plain values.
		}
	},
	1
);

// Yoast SEO's documented filters.
add_filter(
	'wpseo_title',
	function ( $title ) {
		$ours = 'yoast' === pickbyag_seo() ? pickbyag_value( 'title', $title ) : null;
		return null === $ours ? $title : $ours;
	},
	99
);
add_filter(
	'wpseo_metadesc',
	function ( $description ) {
		$ours = 'yoast' === pickbyag_seo() ? pickbyag_value( 'description', $description ) : null;
		return null === $ours ? $description : $ours;
	},
	99
);
add_filter(
	'wpseo_schema_graph',
	function ( $graph ) {
		return 'yoast' === pickbyag_seo() && is_array( $graph ) ? pickbyag_graph( $graph ) : $graph;
	},
	99
);

// All in One SEO's documented filters.
add_filter(
	'aioseo_title',
	function ( $title ) {
		$ours = 'aioseo' === pickbyag_seo() ? pickbyag_value( 'title', $title ) : null;
		return null === $ours ? $title : $ours;
	},
	99
);
add_filter(
	'aioseo_description',
	function ( $description ) {
		$ours = 'aioseo' === pickbyag_seo() ? pickbyag_value( 'description', $description ) : null;
		return null === $ours ? $description : $ours;
	},
	99
);
add_filter(
	'aioseo_schema_output',
	function ( $graphs ) {
		return 'aioseo' === pickbyag_seo() && is_array( $graphs ) ? pickbyag_graph( $graphs ) : $graphs;
	},
	99
);

// Files and redirects, answered before WordPress builds a page.
function pickbyag_answer() {
	try {
		if ( is_admin() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return;
		}
		$file = pickbyag_here( 'file' )[0] ?? null;
		if ( $file ) {
			status_header( 200 );
			header( 'Content-Type: ' . ( preg_match( '/\.html$/', $file['target'] ) ? 'text/html' : 'text/plain' ) . '; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Cache-Control: public, max-age=300' );
			echo $file['data']['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text, checked to hold no markup.
			exit;
		}
		$moved = pickbyag_here( 'redirect' )[0] ?? null;
		if ( $moved && wp_safe_redirect( $moved['data']['to'], $moved['data']['status'], 'Picked by Agents' ) ) {
			exit;
		}
	} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		// Fail open: WordPress answers as if the plugin were not here.
	}
}
add_action( 'init', 'pickbyag_answer', 1 );

// An SEO plugin switched on or off changes who owns titles, descriptions and
// structured data. Pages follow at once (pickbyag_seo reads the active list), so
// what is left is clearing cached pages and telling the service. Done once
// the switch is saved.
function pickbyag_seo_switched() {
	static $once = false;
	if ( ! $once ) {
		$once = true;
		add_action(
			'shutdown',
			function () {
				pickbyag_purge();
				pickbyag_checkin_soon();
			}
		);
	}
}
add_action( 'activated_plugin', 'pickbyag_seo_switched' );
add_action( 'deactivated_plugin', 'pickbyag_seo_switched' );

// Clear what caches we can reach through their public functions, so a change
// shows without waiting. Best effort; a cache we do not know expires by itself.
function pickbyag_purge() {
	try {
		wp_cache_flush();
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache owns this hook.
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( class_exists( 'WpeCommon' ) ) {
			if ( method_exists( 'WpeCommon', 'purge_memcached' ) ) {
				WpeCommon::purge_memcached();
			}
			if ( method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
				WpeCommon::purge_varnish_cache();
			}
		}
	} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		// A cache that fails to clear expires on its own.
	}
}
