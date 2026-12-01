<?php
/**
 * The settings page: the key, the connection, every change Picked by Agents
 * has made here with undo and pause, and what is sent to pickedbyagents.com.
 *
 * @package picked-by-agents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pickbyag_sanitize_key( $value ) {
	return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $value );
}

add_action(
	'admin_init',
	function () {
		register_setting(
			'pickbyag',
			'pickbyag_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'pickbyag_sanitize_key',
				'default'           => '',
			)
		);
	}
);

// A new key means a new connection, so its config no longer applies.
add_action(
	'update_option_pickbyag_key',
	function () {
		delete_option( 'pickbyag_config' );
	}
);

add_action(
	'admin_menu',
	function () {
		add_options_page( 'Picked by Agents', 'Picked by Agents', 'manage_options', 'picked-by-agents', 'pickbyag_settings_page' );
	}
);

// A copy installed without its key asks for it, once, on the Plugins screen.
add_action(
	'admin_notices',
	function () {
		$screen = get_current_screen();
		if ( '' !== pickbyag_key() || ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( 'Picked by Agents needs the key from your Picked by Agents account before it does anything.' ),
			esc_url( admin_url( 'options-general.php?page=picked-by-agents' ) ),
			esc_html( 'Add your key' )
		);
	}
);

// Undo, put back, pause and resume. Stored here first, so they work with our
// service offline.
add_action(
	'admin_post_pickbyag_fix',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'pickbyag_fix' );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$id = isset( $_POST['fix'] ) ? sanitize_text_field( wp_unslash( $_POST['fix'] ) ) : '';
		if ( 'undo' === $do ) {
			pickbyag_undo( $id );
		} elseif ( 'restore' === $do ) {
			pickbyag_restore( $id );
		} elseif ( 'pause' === $do || 'resume' === $do ) {
			pickbyag_set_paused( 'pause' === $do );
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=picked-by-agents' ) );
		exit;
	}
);

function pickbyag_fix_button( $label, $do, $id = '' ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
		<input type="hidden" name="action" value="pickbyag_fix">
		<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
		<input type="hidden" name="fix" value="<?php echo esc_attr( $id ); ?>">
		<?php wp_nonce_field( 'pickbyag_fix' ); ?>
		<button type="submit" class="button"><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
}

// One change, as an owner would say it.
function pickbyag_describe( $f ) {
	$page = null === $f['target'] ? 'Every page' : ( '/' === $f['target'] ? 'Home page' : $f['target'] );
	$data = $f['data'];
	switch ( $f['type'] ) {
		case 'title':
			return array( 'Page title', $page, $data['title'] ?? '' );
		case 'description':
			return array( 'Page description', $page, $data['description'] ?? '' );
		case 'schema':
			return array( 'Business details for search engines', $page, trim( ( $data['name'] ?? '' ) . ' (' . ( $data['@type'] ?? '' ) . ')' ) );
		case 'file':
			return array( 'File for search engines', $f['target'], $data['body'] ?? '' );
		case 'redirect':
			return array( 'Redirect', $f['target'], 'Sends visitors to ' . ( $data['to'] ?? '' ) );
		case 'draft':
			return array( 'New draft page', 'Drafts', $data['title'] ?? '' );
	}
	return array( $f['type'], (string) $f['target'], '' );
}

function pickbyag_say( $state, $note ) {
	$say = array(
		'applied'     => 'On',
		'held'        => 'Waits until you resume',
		'unsupported' => 'Not made, your SEO plugin controls this',
		'undone'      => 'Undone by you',
		'failed'      => 'Not made',
	);
	return ( $say[ $state ] ?? $state ) . ( '' !== $note && 'unsupported' !== $state ? ' (' . $note . ')' : '' );
}

function pickbyag_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$key      = pickbyag_key();
	$constant = ( defined( 'PICKBYAG_KEY' ) && PICKBYAG_KEY ) || '' !== pickbyag_bundled_key();
	if ( '' !== $key ) {
		pickbyag_checkin();
	}
	$status = get_option( 'pickbyag_config_status' );
	$fixes  = pickbyag_fixes();
	?>
	<div class="wrap">
		<h1>Picked by Agents</h1>
		<form method="post" action="options.php">
			<?php settings_fields( 'pickbyag' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="pickbyag_key">Key</label></th>
					<td>
						<?php if ( $constant ) : ?>
							<p>Already set. There is nothing to paste.</p>
						<?php else : ?>
							<input name="pickbyag_key" id="pickbyag_key" type="text" class="regular-text code" autocomplete="off" value="<?php echo esc_attr( $key ); ?>">
							<p class="description">The key is in your Picked by Agents account, on the Connect page. Once connected, this plugin serves a Google verification file. Google grants Picked by Agents verified owner access to this website address in Search Console so it can report search performance, even with SEO fixes off.</p>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( '' !== $key ) : ?>
					<tr>
						<th scope="row">Connection</th>
						<td>
							<?php if ( is_array( $status ) && $status['ok'] ) : ?>
								Connected to Picked by Agents.
							<?php elseif ( is_array( $status ) ) : ?>
								We could not reach Picked by Agents just now (<?php echo esc_html( $status['error'] ); ?>). Your site carries on with the changes below as they are.
							<?php endif; ?>
							<br><code><?php echo esc_html( pickbyag_id( $key ) ); ?></code>
						</td>
					</tr>
				<?php endif; ?>
			</table>
			<?php
			if ( ! $constant ) {
				submit_button();
			}
			?>
		</form>

		<?php if ( '' !== $key ) : ?>
			<h2>Changes on your site</h2>
			<p>These are the changes Picked by Agents made for you, each one approved before it went on. They are kept in your WordPress, so they stay as they are if our service is down. Undo takes one off until you put it back, and pause takes them all off until you resume. We see your choice on the next check-in and do not put them back.</p>
			<p>
				<?php if ( pickbyag_paused() ) : ?>
					<strong>Paused. None of these changes show on your site.</strong>
					<?php pickbyag_fix_button( 'Resume', 'resume' ); ?>
				<?php else : ?>
					<?php pickbyag_fix_button( 'Pause all changes', 'pause' ); ?>
				<?php endif; ?>
			</p>
			<?php if ( ! $fixes ) : ?>
				<p>No changes yet.</p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th>Change</th><th>Where</th><th>What it says</th><th>Before</th><th>State</th><th></th></tr></thead>
					<tbody>
						<?php
						foreach ( $fixes as $id => $f ) :
							list( $what, $where, $says ) = pickbyag_describe( $f );
							$state                       = pickbyag_state( $f );
							?>
							<tr>
								<td><?php echo esc_html( $what ); ?></td>
								<td><?php echo esc_html( $where ); ?></td>
								<td>
									<?php echo esc_html( $says ); ?>
									<?php if ( 'draft' === $f['type'] && ! empty( $f['post'] ) && get_post( (int) $f['post'] ) ) : ?>
										<a href="<?php echo esc_url( (string) get_edit_post_link( (int) $f['post'] ) ); ?>">Open the draft</a>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $f['was'] ?? '' ); ?></td>
								<td><?php echo esc_html( pickbyag_say( $state, $f['note'] ?? '' ) ); ?></td>
								<td>
									<?php
									if ( 'undone' === $state ) {
										pickbyag_fix_button( 'Put back', 'restore', $id );
									} elseif ( 'failed' !== $state ) {
										pickbyag_fix_button( 'Undo', 'undo', $id );
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		<?php endif; ?>

		<h2>What this plugin sends to pickedbyagents.com</h2>
		<ul style="list-style:disc;padding-left:20px">
			<li>About once every 15 minutes it checks in. It sends which kinds of change it can make here, which SEO plugin you use, whether changes are paused, and the state of each change. It gets back the changes you approved.</li>
			<li>When an AI crawler or assistant fetches a page, or a person arrives from one, it sends the page address, the browser's name (user agent), the response status, the page they came from, the time, and the IP address of crawlers (never of people). Only visits that reach WordPress are seen, so a page cache in front of your site means this count is partial.</li>
			<li>A small script, part of this plugin, counts the people who visit and the steps they take toward becoming a customer (a call, a form, a booking). It sends the page address, the page they came from and the kind of step. It sets no cookies and never reads what anyone types. It is not added for signed-in users who can edit posts.</li>
		</ul>
		<p>Nothing else is sent. Our privacy policy is at <a href="https://pickedbyagents.com/privacy">pickedbyagents.com/privacy</a>.</p>
	</div>
	<?php
}
