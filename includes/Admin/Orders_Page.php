<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Admin;

defined( 'ABSPATH' ) || exit;

use Supertext\Polylang\Human_Translation\Client as Human_Client;
use Supertext\Polylang\Human_Translation\Orders;
use Supertext\Polylang\Human_Translation\Reviews;

/**
 * "Orders" submenu under Supertext: lists human-translation orders placed through
 * the plugin, lets you refresh their status and cancel ongoing ones.
 *
 * @since 0.8.0
 */
class Orders_Page {
	/**
	 * Submenu slug.
	 *
	 * @var string
	 */
	const SLUG = 'supertext-polylang-orders';

	/**
	 * admin-post action: cancel an order.
	 *
	 * @var string
	 */
	const CANCEL_ACTION = 'supertext_polylang_cancel_order';

	/**
	 * admin-post action: refresh order statuses.
	 *
	 * @var string
	 */
	const REFRESH_ACTION = 'supertext_polylang_refresh_orders';

	/**
	 * Transient key for one-off notices.
	 *
	 * @var string
	 */
	const NOTICE_TRANSIENT = 'supertext_polylang_orders_notice';

	/**
	 * admin-post action: ask Supertext where the open reviewed translations are.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const REVIEW_CHECK_ACTION = 'supertext_polylang_check_reviews';

	/**
	 * The page's address.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 11 );
		add_action( 'admin_post_' . self::CANCEL_ACTION, array( self::class, 'handle_cancel' ) );
		add_action( 'admin_post_' . self::REFRESH_ACTION, array( self::class, 'handle_refresh' ) );
		add_action( 'admin_post_' . self::REVIEW_CHECK_ACTION, array( self::class, 'handle_review_check' ) );
	}

	/**
	 * Registers the submenu.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_submenu_page(
			Page::SLUG,
			__( 'Orders', 'supertext-polylang' ),
			__( 'Orders', 'supertext-polylang' ),
			'manage_options',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Handles cancelling an order.
	 *
	 * This is an internal cancel: it marks the order Cancelled and removes the
	 * per-post lock so the post can be ordered again. It does not call Supertext.
	 *
	 * @return void
	 */
	public static function handle_cancel(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'supertext-polylang' ) );
		}
		check_admin_referer( self::CANCEL_ACTION );

		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$order    = $order_id > 0 ? Orders::get( $order_id ) : null;

		if ( null === $order ) {
			self::notice( 'error', __( 'Order not found.', 'supertext-polylang' ) );
		} else {
			// Remove the per-post/language lock so the post can be ordered again.
			if ( ! empty( $order['post_id'] ) && ! empty( $order['lang'] ) ) {
				delete_post_meta( (int) $order['post_id'], '_supertext_order_' . $order['lang'] );
			}
			Orders::update( $order_id, array( 'status' => 'Cancelled' ) );
			self::notice( 'success', __( 'Order reset locally. You can order this post again. (The Supertext order was not cancelled.)', 'supertext-polylang' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Handles refreshing all order statuses from Supertext.
	 *
	 * @return void
	 */
	public static function handle_refresh(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'supertext-polylang' ) );
		}
		check_admin_referer( self::REFRESH_ACTION );

		$client  = new Human_Client();
		$updated = 0;
		foreach ( Orders::all() as $order ) {
			$data = $client->get_order( (int) $order['order_id'] );
			if ( is_wp_error( $data ) || empty( $data['Status'] ) ) {
				continue;
			}
			Orders::update( (int) $order['order_id'], array( 'status' => (string) $data['Status'] ) );
			$updated++;
		}

		/* translators: %d is a number of orders. */
		self::notice( 'success', sprintf( __( 'Refreshed %d order(s).', 'supertext-polylang' ), $updated ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Asks Supertext where the open reviewed translations are and writes delivered ones
	 * (the fallback when Supertext can't call the site's webhook).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function handle_review_check(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'supertext-polylang' ) );
		}
		check_admin_referer( self::REVIEW_CHECK_ACTION );

		$written = 0;
		$errors  = array();
		foreach ( Reviews::all() as $record ) {
			if ( Reviews::STATUS_IN_PROGRESS !== $record['status'] ) {
				continue;
			}
			$after = Reviews::check( $record );
			if ( is_wp_error( $after ) ) {
				$errors[] = $after->get_error_message();
			} elseif ( ! empty( $after['written_at'] ) ) {
				++$written;
			}
		}
		if ( array() !== $errors ) {
			self::notice( 'error', implode( ' ', array_unique( $errors ) ) );
		} else {
			/* translators: %d: number of reviewed translations */
			self::notice( 'success', sprintf( __( 'Reviewed translations written: %d.', 'supertext-polylang' ), $written ) );
		}
		wp_safe_redirect( self::url() . '#supertext-reviews' );
		exit;
	}

	/**
	 * Renders the reviewed translations.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private static function render_reviews(): void {
		$records = Reviews::all();
		if ( array() === $records && ! Reviews::available() ) {
			return;
		}
		$labels = array(
			Reviews::STATUS_ORDERING    => __( 'Ordering', 'supertext-polylang' ),
			Reviews::STATUS_IN_PROGRESS => __( 'With the linguist', 'supertext-polylang' ),
			Reviews::STATUS_COMPLETED   => __( 'Written', 'supertext-polylang' ),
			Reviews::STATUS_FAILED      => __( 'Failed', 'supertext-polylang' ),
		);
		?>
		<h2 id="supertext-reviews"><?php esc_html_e( 'Reviewed translations', 'supertext-polylang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'AI translations checked by a Supertext linguist. A delivered review is written into the translation automatically when Supertext can reach this site; otherwise use Update status.', 'supertext-polylang' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:8px 0;">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::REVIEW_CHECK_ACTION ); ?>" />
			<?php wp_nonce_field( self::REVIEW_CHECK_ACTION ); ?>
			<?php submit_button( __( 'Update status', 'supertext-polylang' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php if ( array() === $records ) : ?>
			<p><?php esc_html_e( 'No reviewed translations yet. Order one from the posts list: Bulk actions → Supertext Reviewed Translation.', 'supertext-polylang' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Posts', 'supertext-polylang' ); ?></th>
						<th><?php esc_html_e( 'Languages', 'supertext-polylang' ); ?></th>
						<th><?php esc_html_e( 'Service', 'supertext-polylang' ); ?></th>
						<th><?php esc_html_e( 'Price', 'supertext-polylang' ); ?></th>
						<th><?php esc_html_e( 'Status', 'supertext-polylang' ); ?></th>
						<th><?php esc_html_e( 'Ordered', 'supertext-polylang' ); ?></th>
						<th><?php esc_html_e( 'Expected', 'supertext-polylang' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $records as $record ) : ?>
						<tr>
							<td>
								<?php
								$links = array();
								foreach ( (array) $record['posts'] as $item ) {
									$edit    = get_edit_post_link( (int) $item['post_id'] );
									$links[] = $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( (string) $item['title'] ) . '</a>' : esc_html( (string) $item['title'] );
								}
								echo implode( ', ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
								?>
							</td>
							<td><?php echo esc_html( $record['source'] . ' → ' . $record['target'] ); ?></td>
							<td><?php echo esc_html( (string) $record['service'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $record['price'], 2 ) . ' ' . $record['currency'] ); ?></td>
							<td>
								<?php echo esc_html( $labels[ $record['status'] ] ?? (string) $record['status'] ); ?>
								<?php if ( '' !== (string) $record['error'] ) : ?>
									<br><span class="description"><?php echo esc_html( (string) $record['error'] ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( (string) $record['created_at'] ) ) ); ?></td>
							<td><?php echo '' !== (string) $record['due'] && empty( $record['written_at'] ) ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( (string) $record['due'] ) ) ) : '—'; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * Stores a one-off notice.
	 *
	 * @param string $type    'success' or 'error'.
	 * @param string $message Message.
	 * @return void
	 */
	private static function notice( string $type, string $message ): void {
		set_transient( self::NOTICE_TRANSIENT . '_' . get_current_user_id(), array( 'type' => $type, 'text' => $message ), 60 );
	}

	/**
	 * Statuses considered "collected" (hidden by the "In progress" filter).
	 *
	 * @return string[] Lower-cased status strings.
	 */
	private static function collected_statuses(): array {
		/** @var string[] $statuses */
		$statuses = apply_filters( 'supertext_polylang_collected_statuses', array( 'Collected' ) );
		return array_map( 'strtolower', array_map( 'strval', $statuses ) );
	}

	/**
	 * Renders the orders table.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice_key = self::NOTICE_TRANSIENT . '_' . get_current_user_id();
		$notice     = get_transient( $notice_key );
		if ( is_array( $notice ) ) {
			delete_transient( $notice_key );
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( 'error' === $notice['type'] ? 'error' : 'success' ),
				esc_html( $notice['text'] )
			);
		}

		$orders = Orders::all();

		// Status filter: "in_progress" (default) hides collected orders; "all" shows everything.
		$view         = ( isset( $_GET['view'] ) && 'all' === sanitize_key( wp_unslash( $_GET['view'] ) ) ) ? 'all' : 'in_progress'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$collected    = self::collected_statuses();
		$is_collected = static function ( $order ) use ( $collected ) {
			return in_array( strtolower( (string) ( $order['status'] ?? '' ) ), $collected, true );
		};
		$in_progress_count = count( array_filter( $orders, static fn( $o ) => ! $is_collected( $o ) ) );
		$visible           = 'all' === $view ? $orders : array_filter( $orders, static fn( $o ) => ! $is_collected( $o ) );
		?>
		<div class="wrap supertext-admin">
			<?php
			Page::hero(
				__( 'Supertext Orders', 'supertext-polylang' ),
				__( 'Human-translation orders placed from WordPress through this plugin.', 'supertext-polylang' )
			);
			?>

			<p class="description" style="max-width:640px;">
				<?php
				printf(
					/* translators: %s is a link to the Supertext orders overview. */
					esc_html__( 'This list shows only translation orders placed from WordPress through this plugin. For a list of all your orders, go to %s.', 'supertext-polylang' ),
					sprintf(
						'<a href="%s" target="_blank" rel="noopener">%s</a>',
						esc_url( Settings::orders_url() ),
						esc_html__( 'your Supertext orders', 'supertext-polylang' )
					)
				); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link built from escaped parts.
				?>
			</p>

			<p style="margin:1em 0;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::REFRESH_ACTION ); ?>" />
					<?php wp_nonce_field( self::REFRESH_ACTION ); ?>
					<?php
					submit_button(
						__( 'Refresh statuses', 'supertext-polylang' ),
						'secondary',
						'submit',
						false,
						array( 'title' => esc_attr__( 'Refreshes each order\'s status from the Supertext system.', 'supertext-polylang' ) )
					);
					?>
				</form>
			</p>

			<?php if ( empty( $orders ) ) : ?>
				<p><?php esc_html_e( 'No orders yet.', 'supertext-polylang' ); ?></p>
			<?php else : ?>
				<ul class="subsubsub">
					<li>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>" class="<?php echo 'in_progress' === $view ? 'current' : ''; ?>">
							<?php esc_html_e( 'In progress', 'supertext-polylang' ); ?> <span class="count">(<?php echo (int) $in_progress_count; ?>)</span>
						</a> |
					</li>
					<li>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&view=all' ) ); ?>" class="<?php echo 'all' === $view ? 'current' : ''; ?>">
							<?php esc_html_e( 'All', 'supertext-polylang' ); ?> <span class="count">(<?php echo (int) count( $orders ); ?>)</span>
						</a>
					</li>
				</ul>
				<table class="widefat striped" style="clear:both;">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Order', 'supertext-polylang' ); ?></th>
							<th><?php esc_html_e( 'Post', 'supertext-polylang' ); ?></th>
							<th><?php esc_html_e( 'Target', 'supertext-polylang' ); ?></th>
							<th><?php esc_html_e( 'Type', 'supertext-polylang' ); ?></th>
							<th><?php esc_html_e( 'Delivery', 'supertext-polylang' ); ?></th>
							<th><?php esc_html_e( 'Status', 'supertext-polylang' ); ?></th>
							<th><?php esc_html_e( 'Ordered', 'supertext-polylang' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'supertext-polylang' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $visible ) ) : ?>
							<tr><td colspan="8"><?php esc_html_e( 'No orders to show in this view.', 'supertext-polylang' ); ?></td></tr>
						<?php endif; ?>
						<?php foreach ( $visible as $order ) : ?>
							<?php
							$type_label     = Bulk_Actions::service_label( (int) $order['type_id'] );
							$delivery_label = Bulk_Actions::EXPRESS_OPTIONS[ (string) $order['delivery_id'] ] ?? (string) $order['delivery_id'];
							$is_open        = empty( $order['completed_at'] ) && 'Cancelled' !== ( $order['status'] ?? '' );
							?>
							<tr>
								<td>
									<a href="<?php echo esc_url( Settings::order_url( (int) $order['order_id'] ) ); ?>" target="_blank" rel="noopener">
										<?php echo esc_html( (string) $order['order_id'] ); ?>
									</a>
								</td>
								<td>
									<?php if ( $order['post_id'] ) : ?>
										<a href="<?php echo esc_url( get_edit_post_link( (int) $order['post_id'] ) ); ?>">
											<?php echo esc_html( $order['order_name'] !== '' ? $order['order_name'] : get_the_title( (int) $order['post_id'] ) ); ?>
										</a>
									<?php else : ?>
										<?php echo esc_html( (string) $order['order_name'] ); ?>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( (string) $order['target'] ); ?></td>
								<td><?php echo esc_html( (string) $type_label ); ?></td>
								<td><?php echo esc_html( (string) $delivery_label ); ?></td>
								<td><?php echo esc_html( (string) ( $order['status'] ?? '' ) ); ?></td>
								<td><?php echo esc_html( (string) ( $order['created_at'] ?? '' ) ); ?></td>
								<td>
									<?php if ( $is_open ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( "Reset this order locally?\n\nThis is for debugging only. It removes the local lock so you can order this post again — it does NOT cancel the order at Supertext.", 'supertext-polylang' ) ); ?>');">
											<input type="hidden" name="action" value="<?php echo esc_attr( self::CANCEL_ACTION ); ?>" />
											<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order['order_id'] ); ?>" />
											<?php wp_nonce_field( self::CANCEL_ACTION ); ?>
											<?php
											submit_button(
												__( 'Reset', 'supertext-polylang' ),
												'secondary small',
												'submit',
												false,
												array( 'title' => esc_attr__( 'Debug only: removes the local lock so the post can be ordered again. Does not cancel the Supertext order.', 'supertext-polylang' ) )
											);
											?>
										</form>
									<?php else : ?>
										—
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php self::render_reviews(); ?>
		</div>
		<?php
	}
}
