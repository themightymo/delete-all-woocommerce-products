<?php
/**
 * Plugin Name: Bulk Post Type, Taxonomy, and Woo Products Eraser & Deleter
 * Description: Permanently delete all items from any registered post type or taxonomy in safe AJAX batches.
 * Version: 3.0.0
 * Author: You
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DAWP_BATCH_SIZE', 50 );

add_action( 'admin_menu', 'dawp_register_admin_page' );
function dawp_register_admin_page() {
	add_management_page( 'Delete Content by Type', 'Delete Content by Type', 'manage_options', 'dawp-delete-content', 'dawp_render_admin_page' );
}

function dawp_get_post_types() {
	return get_post_types( array(), 'objects' );
}

function dawp_count_posts( $post_type ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s", $post_type ) );
}

function dawp_count_terms( $taxonomy ) {
	$count = wp_count_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false ) );
	return is_wp_error( $count ) ? 0 : (int) $count;
}

function dawp_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.' ) );
	}

	$post_types = dawp_get_post_types();
	$taxonomies = get_taxonomies( array(), 'objects' );
	$nonce      = wp_create_nonce( 'dawp_batch_delete' );
	?>
	<div class="wrap">
		<h1>Delete Content by Type</h1>
		<p>Select a registered post type or taxonomy. Its content will be permanently deleted in batches.</p>
		<table class="form-table" role="presentation" style="max-width:760px;">
			<tr>
				<th scope="row"><label for="dawp-kind">Content kind</label></th>
				<td><select id="dawp-kind"><option value="post_type">Post type</option><option value="taxonomy">Taxonomy</option></select></td>
			</tr>
			<tr>
				<th scope="row"><label for="dawp-target">Type to empty</label></th>
				<td>
					<select id="dawp-target" style="min-width:320px;">
						<?php foreach ( $post_types as $name => $object ) : ?>
							<option value="<?php echo esc_attr( $name ); ?>" data-kind="post_type" data-count="<?php echo esc_attr( dawp_count_posts( $name ) ); ?>"><?php echo esc_html( $object->labels->name . ' (' . $name . ')' ); ?></option>
						<?php endforeach; ?>
						<?php foreach ( $taxonomies as $name => $object ) : ?>
							<option value="<?php echo esc_attr( $name ); ?>" data-kind="taxonomy" data-count="<?php echo esc_attr( dawp_count_terms( $name ) ); ?>"><?php echo esc_html( $object->labels->name . ' (' . $name . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">Current items: <strong id="dawp-total">0</strong></p>
				</td>
			</tr>
		</table>
		<div class="notice notice-error inline" style="max-width:720px;"><p><strong>Warning:</strong> This cannot be undone. Back up the database first. Deleting terms removes the terms, not posts assigned to them. WordPress may retain a required default term.</p></div>
		<p>
			<button id="dawp-start" class="button button-primary" style="background:#b32d2e;border-color:#b32d2e;">Delete Everything in This Type</button>
			<button id="dawp-stop" class="button" style="display:none;">Stop</button>
		</p>
		<div id="dawp-progress-wrap" style="display:none;max-width:600px;">
			<div style="background:#dcdcde;border-radius:4px;overflow:hidden;height:24px;"><div id="dawp-progress-bar" style="background:#b32d2e;height:100%;width:0%;transition:width .3s;"></div></div>
			<p id="dawp-status" aria-live="polite" style="margin-top:8px;"></p>
		</div>
	</div>
	<script>
	(function () {
		var kind = document.getElementById('dawp-kind');
		var target = document.getElementById('dawp-target');
		var allOptions = Array.prototype.slice.call(target.options);
		var start = document.getElementById('dawp-start');
		var stop = document.getElementById('dawp-stop');
		var wrap = document.getElementById('dawp-progress-wrap');
		var bar = document.getElementById('dawp-progress-bar');
		var status = document.getElementById('dawp-status');
		var totalEl = document.getElementById('dawp-total');
		var total = 0;
		var stopped = false;

		function updateCount() {
			var option = target.options[target.selectedIndex];
			total = option ? parseInt(option.dataset.count, 10) || 0 : 0;
			totalEl.textContent = total;
			start.disabled = !option || total === 0;
		}
		function refreshOptions() {
			var selectedKind = kind.value;
			target.innerHTML = '';
			allOptions.forEach(function (option) { if (option.dataset.kind === selectedKind) target.appendChild(option); });
			updateCount();
		}
		kind.addEventListener('change', refreshOptions);
		target.addEventListener('change', updateCount);
		refreshOptions();

		start.addEventListener('click', function () {
			var option = target.options[target.selectedIndex];
			if (!option) return;
			var noun = kind.value === 'taxonomy' ? 'terms' : 'items';
			if (!confirm('Permanently delete all ' + total + ' ' + noun + ' from "' + option.text + '"? This cannot be undone.')) return;
			stopped = false;
			start.disabled = kind.disabled = target.disabled = true;
			stop.disabled = false;
			stop.style.display = 'inline-block';
			wrap.style.display = 'block';
			bar.style.width = '0%';
			status.textContent = 'Starting…';
			runBatch(kind.value, option.value);
		});

		stop.addEventListener('click', function () {
			stopped = true;
			stop.disabled = true;
			status.textContent = 'Stopping after the current batch…';
		});

		function runBatch(selectedKind, selectedTarget) {
			var data = new FormData();
			data.append('action', 'dawp_delete_batch');
			data.append('nonce', <?php echo wp_json_encode( $nonce ); ?>);
			data.append('kind', selectedKind);
			data.append('target', selectedTarget);
			fetch(ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' })
				.then(function (response) {
					return response.json().then(function (json) {
						if (!response.ok || !json.success) throw new Error(json.data && json.data.message ? json.data.message : (json.data || 'The server rejected the request.'));
						return json;
					});
				})
				.then(function (json) {
					var remaining = json.data.remaining;
					var done = Math.max(0, total - remaining);
					var pct = total ? Math.min(100, Math.round(done / total * 100)) : 100;
					bar.style.width = pct + '%';
					totalEl.textContent = remaining;
					status.textContent = done + ' of ' + total + ' deleted (' + pct + '%) — ' + remaining + ' remaining';
					if (json.data.blocked) {
						status.textContent += '. WordPress protected the remaining item(s), so deletion stopped.';
						reset(remaining);
					} else if (remaining > 0 && !stopped) {
						runBatch(selectedKind, selectedTarget);
					} else if (stopped && remaining > 0) {
						status.textContent = 'Stopped. ' + remaining + ' item(s) remain; start again to resume.';
						reset(remaining);
					} else {
						bar.style.width = '100%';
						status.textContent = 'Done. All deletable items have been removed.';
						reset(remaining);
					}
				})
				.catch(function (error) {
					status.textContent = 'Error: ' + error.message + ' You can start again to resume.';
					reset(parseInt(totalEl.textContent, 10) || 0);
				});
		}
		function reset(remaining) {
			var option = target.options[target.selectedIndex];
			if (option) option.dataset.count = remaining;
			kind.disabled = target.disabled = false;
			start.disabled = remaining === 0;
			stop.style.display = 'none';
			stop.disabled = false;
		}
	})();
	</script>
	<?php
}

add_action( 'wp_ajax_dawp_delete_batch', 'dawp_ajax_delete_batch' );
function dawp_ajax_delete_batch() {
	check_ajax_referer( 'dawp_batch_delete', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
	}
	$kind   = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
	$target = isset( $_POST['target'] ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : '';
	if ( 'post_type' === $kind ) {
		dawp_delete_post_batch( $target );
	}
	if ( 'taxonomy' === $kind ) {
		dawp_delete_term_batch( $target );
	}
	wp_send_json_error( array( 'message' => 'Invalid content kind.' ), 400 );
}

function dawp_delete_post_batch( $post_type ) {
	global $wpdb;
	if ( ! post_type_exists( $post_type ) ) {
		wp_send_json_error( array( 'message' => 'That post type is not registered.' ), 400 );
	}
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID ASC LIMIT %d", $post_type, DAWP_BATCH_SIZE ) );
	wp_defer_term_counting( true );
	wp_defer_comment_counting( true );
	$deleted = 0;
	foreach ( $ids as $id ) {
		$id = (int) $id;
		if ( 'attachment' === $post_type ) {
			$result = wp_delete_attachment( $id, true );
		} elseif ( 'product' === $post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$product->delete( true );
				$result = ! get_post( $id );
			} else {
				$result = wp_delete_post( $id, true );
			}
		} else {
			$result = wp_delete_post( $id, true );
		}
		if ( $result ) {
			$deleted++;
		}
	}
	wp_defer_term_counting( false );
	wp_defer_comment_counting( false );
	$remaining = dawp_count_posts( $post_type );
	wp_send_json_success( array( 'deleted' => $deleted, 'remaining' => $remaining, 'blocked' => ! empty( $ids ) && 0 === $deleted && $remaining > 0 ) );
}

function dawp_delete_term_batch( $taxonomy ) {
	if ( ! taxonomy_exists( $taxonomy ) ) {
		wp_send_json_error( array( 'message' => 'That taxonomy is not registered.' ), 400 );
	}
	$ids = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'ids', 'number' => DAWP_BATCH_SIZE, 'orderby' => 'term_id', 'order' => 'ASC' ) );
	if ( is_wp_error( $ids ) ) {
		wp_send_json_error( array( 'message' => $ids->get_error_message() ), 500 );
	}
	$deleted = 0;
	foreach ( $ids as $id ) {
		$result = wp_delete_term( (int) $id, $taxonomy );
		if ( true === $result ) {
			$deleted++;
		}
	}
	$remaining = dawp_count_terms( $taxonomy );
	wp_send_json_success( array( 'deleted' => $deleted, 'remaining' => $remaining, 'blocked' => ! empty( $ids ) && 0 === $deleted && $remaining > 0 ) );
}
