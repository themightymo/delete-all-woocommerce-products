<?php
/**
 * Plugin Name: Delete All WooCommerce Products
 * Description: Adds an admin page with a button to delete all WooCommerce products via AJAX batches with a progress bar. Safe for large catalogs (3,000+ products).
 * Version: 2.0.0
 * Author: You
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Block direct access.
}

/**
 * Number of products deleted per AJAX request.
 * 50 keeps each request comfortably under typical 30s PHP timeouts,
 * even for variable products with many variations.
 */
define( 'DAWP_BATCH_SIZE', 50 );

/**
 * Register the admin page under Tools.
 */
add_action( 'admin_menu', 'dawp_register_admin_page' );
function dawp_register_admin_page() {
	add_management_page(
		'Delete All Products',
		'Delete All Products',
		'manage_woocommerce',
		'dawp-delete-all-products',
		'dawp_render_admin_page'
	);
}

/**
 * Render the admin page with progress UI.
 */
function dawp_render_admin_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'You do not have permission to access this page.' );
	}

	$count = dawp_count_products();
	$nonce = wp_create_nonce( 'dawp_batch_delete' );
	?>
	<div class="wrap">
		<h1>Delete All WooCommerce Products</h1>

		<p>There are currently <strong id="dawp-total"><?php echo intval( $count ); ?></strong> products in your store.</p>
		<p style="color:#b32d2e;"><strong>Warning:</strong> This permanently deletes ALL products and their variations. It cannot be undone. Back up your database first.</p>

		<p>
			<button id="dawp-start" class="button button-primary" style="background:#b32d2e;border-color:#b32d2e;" <?php disabled( $count, 0 ); ?>>
				Delete All Products
			</button>
			<button id="dawp-stop" class="button" style="display:none;">Stop</button>
		</p>

		<div id="dawp-progress-wrap" style="display:none;max-width:500px;">
			<div style="background:#e0e0e0;border-radius:4px;overflow:hidden;height:24px;">
				<div id="dawp-progress-bar" style="background:#b32d2e;height:100%;width:0%;transition:width .3s;"></div>
			</div>
			<p id="dawp-status" style="margin-top:8px;"></p>
		</div>
	</div>

	<script>
	(function () {
		var startBtn  = document.getElementById('dawp-start');
		var stopBtn   = document.getElementById('dawp-stop');
		var wrap      = document.getElementById('dawp-progress-wrap');
		var bar       = document.getElementById('dawp-progress-bar');
		var status    = document.getElementById('dawp-status');
		var totalEl   = document.getElementById('dawp-total');

		var total     = <?php echo intval( $count ); ?>;
		var deleted   = 0;
		var stopped   = false;

		startBtn.addEventListener('click', function () {
			if (!confirm('Are you absolutely sure? This will permanently delete ALL ' + total + ' products and cannot be undone.')) {
				return;
			}
			deleted = 0;
			stopped = false;
			startBtn.disabled = true;
			stopBtn.style.display = 'inline-block';
			wrap.style.display = 'block';
			status.textContent = 'Starting…';
			runBatch();
		});

		stopBtn.addEventListener('click', function () {
			stopped = true;
			stopBtn.disabled = true;
			status.textContent = 'Stopping after current batch…';
		});

		function runBatch() {
			var data = new FormData();
			data.append('action', 'dawp_delete_batch');
			data.append('nonce', '<?php echo esc_js( $nonce ); ?>');

			fetch(ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' })
				.then(function (res) {
					if (!res.ok) { throw new Error('Server returned ' + res.status); }
					return res.json();
				})
				.then(function (json) {
					if (!json.success) {
						throw new Error(json.data || 'Unknown error');
					}

					deleted += json.data.deleted;
					var remaining = json.data.remaining;
					var done = total - remaining;
					var pct = total > 0 ? Math.round((done / total) * 100) : 100;

					bar.style.width = pct + '%';
					status.textContent = done + ' of ' + total + ' deleted (' + pct + '%) — ' + remaining + ' remaining';
					totalEl.textContent = remaining;

					if (remaining > 0 && !stopped) {
						runBatch(); // Next batch immediately.
					} else if (stopped && remaining > 0) {
						status.textContent = 'Stopped. ' + remaining + ' products remain. Click "Delete All Products" to resume.';
						resetButtons();
					} else {
						bar.style.width = '100%';
						status.textContent = 'Done! All products deleted.';
						resetButtons();
					}
				})
				.catch(function (err) {
					status.textContent = 'Error: ' + err.message + ' — you can click "Delete All Products" to retry/resume.';
					resetButtons();
				});
		}

		function resetButtons() {
			startBtn.disabled = false;
			stopBtn.style.display = 'none';
			stopBtn.disabled = false;
		}
	})();
	</script>
	<?php
}

/**
 * AJAX handler: delete one batch of products.
 */
add_action( 'wp_ajax_dawp_delete_batch', 'dawp_ajax_delete_batch' );
function dawp_ajax_delete_batch() {
	check_ajax_referer( 'dawp_batch_delete', 'nonce' );

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( 'Insufficient permissions.' );
	}

	if ( ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'WooCommerce is not active.' );
	}

	// Speed things up: skip term/comment count recalculation during the batch.
	wp_defer_term_counting( true );
	wp_defer_comment_counting( true );

	$product_ids = get_posts( array(
		'post_type'      => 'product',
		'post_status'    => 'any',
		'posts_per_page' => DAWP_BATCH_SIZE,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'no_found_rows'  => true,
	) );

	$deleted = 0;

	foreach ( $product_ids as $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			// Orphaned post row — remove it directly so it can't block progress.
			wp_delete_post( $product_id, true );
			continue;
		}

		// Delete variations first for variable products.
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child ) {
					$child->delete( true );
				}
			}
		}

		$product->delete( true ); // Force delete, skip trash.
		$deleted++;
	}

	wp_defer_term_counting( false );
	wp_defer_comment_counting( false );

	wp_send_json_success( array(
		'deleted'   => $deleted,
		'remaining' => dawp_count_products(),
	) );
}

/**
 * Count all products (any status).
 */
function dawp_count_products() {
	$counts = wp_count_posts( 'product' );
	$total  = 0;
	foreach ( (array) $counts as $num ) {
		$total += (int) $num;
	}
	return $total;
}
