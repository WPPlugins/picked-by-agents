<?php
/**
 * Private copy reviews for one existing, page-owned Elementor widget.
 *
 * @package picked-by-agents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PICKBYAG_REVIEWS = 'pickbyag_editorial_reviews';

function pickbyag_editorial_capable() {
	return did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Core\Base\Document' );
}

function pickbyag_editorial_report() {
	$key     = pickbyag_id( pickbyag_key() );
	$reviews = array();
	foreach ( (array) get_option( PICKBYAG_REVIEWS, array() ) as $rev => $review ) {
		if ( $key !== $review['key'] || $review['seq'] === ( $review['ack'] ?? 0 ) ) {
			continue;
		}
		$reviews[] = array( 'rev' => $rev, 'state' => $review['state'], 'seq' => $review['seq'] )
			+ ( isset( $review['binding'] ) ? array( 'binding' => $review['binding'] ) : array() );
		if ( count( $reviews ) >= 100 ) {
			break;
		}
	}
	return array( 'capable' => pickbyag_editorial_capable(), 'reviews' => $reviews );
}

function pickbyag_editorial_line( $text ) {
	return trim( preg_replace( '/[ \p{Z}]+/u', ' ', $text ) ?? '' );
}

function pickbyag_editorial_url( $url ) {
	if ( ! is_string( $url ) || strlen( $url ) > 1000 ) {
		return null;
	}
	$parts = wp_parse_url( $url );
	if ( empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true )
		|| isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return null;
	}
	return $parts;
}

function pickbyag_editorial_post( $url ) {
	$parts = pickbyag_editorial_url( $url );
	$home  = wp_parse_url( home_url() );
	if ( ! $parts || isset( $parts['query'] ) || isset( $parts['fragment'] )
		|| strtolower( $parts['host'] ) !== strtolower( $home['host'] ?? '' )
		|| $parts['scheme'] !== ( $home['scheme'] ?? '' )
		|| ( $parts['port'] ?? null ) !== ( $home['port'] ?? null ) ) {
		return 0;
	}
	$id   = url_to_postid( $url );
	$post = $id ? get_post( $id ) : null;
	if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
		return 0;
	}
	return $url === get_permalink( $post ) ? $id : 0;
}

function pickbyag_editorial_doc( $post ) {
	if ( ! pickbyag_editorial_capable() ) {
		return null;
	}
	$doc = \Elementor\Plugin::$instance->documents->get( $post, false );
	return $doc && $doc->get_id() === $post && $doc->is_built_with_elementor() ? $doc : null;
}

function pickbyag_editorial_widget_count( $elements, $id ) {
	$count = 0;
	foreach ( $elements as $el ) {
		$count += (int) ( ( $el['id'] ?? '' ) === $id );
		$count += pickbyag_editorial_widget_count( $el['elements'] ?? array(), $id );
	}
	return $count;
}

// Keep the original setting and a locally discovered widget ID for the later guard.
function pickbyag_editorial_targets( $elements, $kind, $path = array() ) {
	$targets = array();
	foreach ( $elements as $index => $el ) {
		$here     = array_merge( $path, array( $index ) );
		$settings = $el['settings'] ?? array();
		if ( ! is_array( $settings ) || array_key_exists( '__dynamic__', $settings ) || ! empty( $settings['_elementor_conditions'] )
			|| ! empty( $el['templateID'] ) || ! empty( $el['isLocked'] ) ) {
			continue;
		}
		if ( in_array( $el['elType'] ?? '', array( 'container', 'section', 'column' ), true ) ) {
			$targets = array_merge( $targets, pickbyag_editorial_targets( $el['elements'] ?? array(), $kind, $here ) );
			continue;
		}
		if ( 'widget' !== ( $el['elType'] ?? '' ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $el['id'] ?? '' )
			|| ! empty( $el['elements'] ) ) {
			continue;
		}
		$paragraph = 'paragraph' === $kind;
		$widget    = $paragraph ? 'text-editor' : 'heading';
		$field     = $paragraph ? 'editor' : 'title';
		$stored    = $settings[ $field ] ?? null;
		if ( $widget !== ( $el['widgetType'] ?? '' ) || ! is_string( $stored )
			|| ( ! $paragraph && ( ! empty( $settings['link']['url'] )
				|| ! preg_match( '/^h[1-6]$/D', $settings['header_size'] ?? 'h2' ) ) ) ) {
			continue;
		}
		$format = $paragraph && preg_match( '/^<p>([^<>]*)<\/p>$/D', trim( $stored ), $m );
		$plain  = html_entity_decode( $format ? $m[1] : $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '/[<>\[\]\p{Cc}]/u', $plain ) !== 0 ) {
			continue;
		}
		$targets[] = array(
			'widget' => $el['id'],
			'path'   => $here,
			'field'  => $field,
			'stored' => $stored,
			'text'   => pickbyag_editorial_line( $plain ),
			'p'      => $format,
		);
	}
	return $targets;
}

function pickbyag_editorial_packet( $p ) {
	if ( ! is_array( $p ) || 'replace_text' !== ( $p['type'] ?? '' )
		|| ! is_string( $p['rev'] ?? null ) || ! preg_match( '/^[a-f0-9]{32}$/D', $p['rev'] )
		|| ! pickbyag_editorial_url( $p['target'] ?? null ) ) {
		return false;
	}
	$d = $p['data'] ?? array();
	if ( ! in_array( $d['kind'] ?? '', array( 'heading', 'paragraph' ), true )
		|| ! is_string( $d['reason'] ?? null ) || '' === trim( $d['reason'] ) || strlen( $d['reason'] ) > 3200
		|| ! is_array( $d['evidence'] ?? null ) || ! count( $d['evidence'] ) || count( $d['evidence'] ) > 5 ) {
		return false;
	}
	foreach ( array( 'before', 'after' ) as $part ) {
		$text = $d[ $part ] ?? null;
		if ( ! is_string( $text ) || strlen( $text ) > 2400 || '' === pickbyag_editorial_line( $text )
			|| preg_match( '/[<>\[\]\p{Cc}]/u', $text ) !== 0 ) {
			return false;
		}
	}
	foreach ( $d['evidence'] as $e ) {
		if ( ! pickbyag_editorial_url( $e['source'] ?? null ) || ! is_string( $e['observation'] ?? null )
			|| '' === trim( $e['observation'] ) || strlen( $e['observation'] ) > 3200 ) {
			return false;
		}
	}
	return pickbyag_editorial_line( $d['before'] ) !== pickbyag_editorial_line( $d['after'] );
}

// The option row serializes config and decisions. The post and its Elementor
// meta are locked for the duration of a native editor save and the undo record.
function pickbyag_editorial_transaction( $run ) {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$engines = $wpdb->get_col( $wpdb->prepare(
		'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s)',
		$wpdb->options, $wpdb->posts, $wpdb->postmeta
	) );
	if ( count( $engines ) !== 3 || array_unique( $engines ) !== array( 'InnoDB' ) ) {
		return 'retry';
	}
	add_option( PICKBYAG_REVIEWS, array(), '', false );
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return 'retry';
	}
	try {
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE", PICKBYAG_REVIEWS ) );
		if ( null === $value ) {
			throw new RuntimeException( 'Could not lock copy reviews.' );
		}
		$reviews = (array) maybe_unserialize( $value );
		$result  = $run( $reviews );
		$next    = maybe_serialize( $reviews );
		if ( ( $value !== $next && false === $wpdb->update( $wpdb->options, array( 'option_value' => $next ), array( 'option_name' => PICKBYAG_REVIEWS ) ) )
			|| false === $wpdb->query( 'COMMIT' ) ) {
			throw new RuntimeException( 'Could not save copy reviews.' );
		}
		return $result;
	} catch ( \Throwable $e ) {
		$wpdb->query( 'ROLLBACK' );
		return 'retry';
	} finally {
		wp_cache_delete( PICKBYAG_REVIEWS, 'options' );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
}

function pickbyag_editorial_sync( $packets, $ack ) {
	if ( ! is_array( $packets ) || count( $packets ) > 20 || array_filter( $packets, 'pickbyag_editorial_packet' ) !== $packets ) {
		return false;
	}
	if ( ! is_array( $ack ) || count( $ack ) > 100 ) {
		return false;
	}
	$key = pickbyag_id( pickbyag_key() );
	return true === pickbyag_editorial_transaction( static function ( &$reviews ) use ( $packets, $ack, $key ) {
		foreach ( $ack as $a ) {
			$rev = $a['rev'] ?? null;
			if ( is_string( $rev ) && $key === ( $reviews[ $rev ]['key'] ?? null )
				&& $reviews[ $rev ]['seq'] === ( $a['seq'] ?? null ) ) {
				$reviews[ $rev ]['ack'] = $a['seq'];
			}
		}
		$active = array_column( $packets, 'rev' );
		foreach ( $reviews as $rev => &$review ) {
			$review['active'] = $key === $review['key'] && in_array( $rev, $active, true );
		}
		unset( $review );
		foreach ( $packets as $p ) {
			$rev = $p['rev'];
			if ( isset( $reviews[ $rev ] ) ) {
				// Repeated delivery can refresh availability, never the reviewed words or state.
				$reviews[ $rev ]['active'] = $key === $reviews[ $rev ]['key'] && $reviews[ $rev ]['packet'] === $p;
				continue;
			}
			$post    = pickbyag_editorial_post( $p['target'] );
			$doc     = $post ? pickbyag_editorial_doc( $post ) : null;
			$elements = $doc ? $doc->get_elements_data() : array();
			$targets = pickbyag_editorial_targets( $elements, $p['data']['kind'] );
			$matches = array_values( array_filter( $targets, static function ( $t ) use ( $p ) {
				return $t['text'] === pickbyag_editorial_line( $p['data']['before'] );
			} ) );
			$review  = array( 'packet' => $p, 'key' => $key, 'active' => true, 'state' => 'unsupported', 'seq' => 1 );
			if ( count( $matches ) === 1 && pickbyag_editorial_widget_count( $elements, $matches[0]['widget'] ) === 1 ) {
				$t = $matches[0];
				$review['state']   = 'staged';
				$review['binding'] = array( 'post' => $post, 'widget' => $t['widget'] );
				$review['old']     = $t['stored'];
				$review['new']     = htmlspecialchars( $p['data']['after'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
				if ( $t['p'] ) {
					$review['new'] = '<p>' . $review['new'] . '</p>';
				}
			}
			$reviews = array( $rev => $review ) + $reviews;
		}
		return true;
	} );
}

function pickbyag_editorial_can_edit( $post ) {
	return current_user_can( 'edit_post', $post ) && current_user_can( 'publish_pages' );
}

function pickbyag_editorial_save( $review, $undo ) {
	global $wpdb;

	$post = $review['binding']['post'];
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_type, post_status, post_password FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $post ) );
	$read = static function () use ( $wpdb, $post ) {
		$values = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_elementor_data' FOR UPDATE", $post ) );
		return count( $values ) === 1 ? json_decode( $values[0], true ) : null;
	};
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
	$elements = $read();
	clean_post_cache( $post );
	if ( ! pickbyag_editorial_can_edit( $post ) ) {
		return 'forbidden';
	}
	$packet = $review['packet'];
	if ( ! $row || 'page' !== $row->post_type || 'publish' !== $row->post_status || '' !== $row->post_password
		|| ! is_array( $elements ) || $post !== pickbyag_editorial_post( $packet['target'] ) ) {
		return 'stale';
	}
	$doc = pickbyag_editorial_doc( $post );
	if ( ! $doc || ! $doc->is_editable_by_current_user() ) {
		return 'stale';
	}
	$edit_lock = get_post_meta( $post, '_edit_lock', true );
	$window = (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core owns this lock.
	if ( $edit_lock && (int) $edit_lock > time() - $window ) {
		return 'busy';
	}
	$targets = pickbyag_editorial_targets( $elements, $packet['data']['kind'] );
	$hits    = array_values( array_filter( $targets, static function ( $t ) use ( $review ) {
		return $t['widget'] === $review['binding']['widget'];
	} ) );
	if ( count( $hits ) !== 1 || $hits[0]['stored'] !== $review[ $undo ? 'new' : 'old' ]
		|| pickbyag_editorial_widget_count( $elements, $review['binding']['widget'] ) !== 1
		|| ( ! $undo && count( array_keys( array_column( $targets, 'text' ), $hits[0]['text'], true ) ) !== 1 ) ) {
		return 'stale';
	}
	$parent = &$elements;
	foreach ( $hits[0]['path'] as $index ) {
		$el     = &$parent[ $index ];
		$parent = &$el['elements'];
	}
	$el['settings'][ $hits[0]['field'] ] = $review[ $undo ? 'old' : 'new' ];
	if ( ! $doc->save( array( 'elements' => $elements ) ) || $read() !== $elements ) {
		throw new RuntimeException( 'Elementor did not save the exact edit.' );
	}
	return $undo ? 'undone' : 'applied';
}

function pickbyag_editorial_decide( $rev, $do ) {
	$review = get_option( PICKBYAG_REVIEWS, array() )[ $rev ] ?? null;
	$post   = $review['binding']['post'] ?? 0;
	if ( ! $post || ! pickbyag_editorial_can_edit( $post ) ) {
		return 'forbidden';
	}
	if ( 'undo' === $do ? 'applied' !== $review['state'] : 'staged' !== $review['state'] ) {
		return 'already';
	}
	if ( 'apply' === $do && ! pickbyag_checkin( true ) ) {
		return 'retry';
	}
	$result = pickbyag_editorial_transaction( static function ( &$reviews ) use ( $rev, $do, $post ) {
		$r = $reviews[ $rev ] ?? null;
		if ( $post !== ( $r['binding']['post'] ?? 0 ) ) {
			return 'forbidden';
		}
		$undo = 'undo' === $do;
		if ( $undo ? 'applied' !== $r['state'] : 'staged' !== $r['state'] ) {
			return 'already';
		}
		if ( ! $undo && ( $r['key'] !== pickbyag_id( pickbyag_key() ) || ( 'apply' === $do && ( ! $r['active'] || pickbyag_paused() ) ) ) ) {
			return 'withdrawn';
		}
		$state = 'dismiss' === $do ? 'dismissed' : pickbyag_editorial_save( $r, $undo );
		if ( in_array( $state, array( 'busy', 'forbidden' ), true ) || ( $undo && 'stale' === $state ) ) {
			return $state;
		}
		$r['state'] = $state;
		++$r['seq'];
		if ( in_array( $state, array( 'applied', 'dismissed', 'undone' ), true ) ) {
			$r[ $state ] = array( 'user' => get_current_user_id(), 'at' => gmdate( 'c' ) );
		}
		unset( $reviews[ $rev ] );
		$reviews = array( $rev => $r ) + $reviews;
		return $state;
	} );
	clean_post_cache( $post );
	pickbyag_checkin_soon();
	return $result;
}

function pickbyag_editorial_admin_url() {
	return admin_url( 'edit.php?post_type=page&page=pickbyag-copy-reviews' );
}

add_action( 'admin_menu', static function () {
	add_submenu_page( 'edit.php?post_type=page', 'Picked by Agents Copy Reviews', 'Picked by Agents Copy Reviews', 'edit_pages', 'pickbyag-copy-reviews', 'pickbyag_editorial_page' );
} );

add_action( 'admin_post_pickbyag_editorial', static function () {
	$do  = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
	$rev = isset( $_POST['rev'] ) && is_string( $_POST['rev'] ) ? sanitize_key( wp_unslash( $_POST['rev'] ) ) : '';
	if ( ! in_array( $do, array( 'apply', 'dismiss', 'undo' ), true ) || ! preg_match( '/^[a-f0-9]{32}$/D', $rev ) ) {
		wp_die( 'Invalid copy review action.', '', array( 'response' => 400 ) );
	}
	check_admin_referer( 'pickbyag_editorial_' . $do . '_' . $rev );
	$status = pickbyag_editorial_decide( $rev, $do );
	if ( 'forbidden' === $status ) {
		wp_die( 'You need permission to edit and publish this page.', '', array( 'response' => 403 ) );
	}
	wp_safe_redirect( add_query_arg( 'review', $status, pickbyag_editorial_admin_url() ), 303 );
	exit;
} );

function pickbyag_editorial_page() {
	if ( ! current_user_can( 'edit_pages' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Displays feedback only.
	$notice = isset( $_GET['review'] ) && is_string( $_GET['review'] ) ? sanitize_key( wp_unslash( $_GET['review'] ) ) : '';
	$labels = array(
		'staged' => 'Ready for review',
		'unsupported' => 'No unique, supported text block found',
		'stale' => 'The page text changed. No edit was made.',
		'withdrawn' => 'This review is no longer available to publish.',
		'dismissed' => 'Dismissed',
		'applied' => 'Published',
		'undone' => 'Undone',
		'already' => 'This review has already been handled.',
		'retry' => 'The edit could not be confirmed. Try again.',
		'busy' => 'The page is open in an editor. Close it and try again.',
	);
	?>
	<div class="wrap">
		<h1>Picked by Agents Copy Reviews</h1>
		<p>Review suggested website wording and publish the changes you choose.</p>
		<?php if ( isset( $labels[ $notice ] ) ) : ?>
			<div class="notice notice-info"><p><?php echo esc_html( $labels[ $notice ] ); ?></p></div>
		<?php endif; ?>
		<?php
		$shown = false;
		foreach ( (array) get_option( PICKBYAG_REVIEWS, array() ) as $rev => $r ) :
			$post = $r['binding']['post'] ?? pickbyag_editorial_post( $r['packet']['target'] );
			if ( $post ? ! current_user_can( 'edit_post', $post ) : ! current_user_can( 'manage_options' ) ) {
				continue;
			}
			$shown  = true;
			$packet = $r['packet'];
			$data   = $packet['data'];
			$state  = 'staged' === $r['state'] && ! $r['active'] ? 'withdrawn' : $r['state'];
			$buttons = array();
			if ( $post && pickbyag_editorial_can_edit( $post ) ) {
				if ( 'staged' === $state ) {
					$buttons = array( 'apply' => 'Publish edit', 'dismiss' => 'Dismiss' );
				} elseif ( 'applied' === $state ) {
					$buttons = array( 'undo' => 'Undo edit' );
				}
			}
			?>
			<div class="card">
				<h2><a href="<?php echo esc_url( $packet['target'] ); ?>"><?php echo esc_html( $packet['target'] ); ?></a></h2>
				<p><?php echo esc_html( $labels[ $state ] ); ?></p>
				<dl>
					<dt><strong>Before</strong></dt>
					<dd><?php echo esc_html( $data['before'] ); ?></dd>
					<dt><strong>After</strong></dt>
					<dd><?php echo esc_html( $data['after'] ); ?></dd>
					<dt><strong>Reason</strong></dt>
					<dd><?php echo esc_html( $data['reason'] ); ?></dd>
					<dt><strong>Evidence</strong></dt>
					<?php foreach ( $data['evidence'] as $e ) : ?>
						<dd><a href="<?php echo esc_url( $e['source'] ); ?>"><?php echo esc_html( $e['observation'] ); ?></a></dd>
					<?php endforeach; ?>
				</dl>
				<?php foreach ( $buttons as $do => $label ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="pickbyag_editorial">
						<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
						<input type="hidden" name="rev" value="<?php echo esc_attr( $rev ); ?>">
						<?php wp_nonce_field( 'pickbyag_editorial_' . $do . '_' . $rev ); ?>
						<?php submit_button( $label, 'apply' === $do ? 'primary' : 'secondary', 'submit', false ); ?>
					</form>
				<?php endforeach; ?>
			</div>
		<?php endforeach; ?>
		<?php if ( ! $shown ) : ?>
			<p>No copy reviews for your pages yet.</p>
		<?php endif; ?>
	</div>
	<?php
}
