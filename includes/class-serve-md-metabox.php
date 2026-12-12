<?php
/**
 * Per-post meta box for opting out of Markdown serving
 * and for adding a "Preview Markdown" button.
 *
 * @package Serve_Markdown
 */

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Post editor meta box and list-table row action.
 */
final class Serve_MD_Metabox {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Get the singleton instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook the meta box, save handler, and row actions.
	 */
	private function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_meta' ) );
		add_filter( 'post_row_actions', array( $this, 'add_markdown_row_action' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'add_markdown_row_action' ), 10, 2 );
	}

	/**
	 * Register the meta box on all enabled post types.
	 */
	public function register_meta_box(): void {
		$post_types = Serve_MD_Core::enabled_post_types();

		foreach ( $post_types as $pt ) {
			add_meta_box(
				'serve_md_options',
				'Serve Markdown',
				array( $this, 'render_meta_box' ),
				$pt,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the meta box.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public function render_meta_box( WP_Post $post ): void {
		$disabled = (bool) get_post_meta( $post->ID, '_serve_md_disabled', true );
		$md_url   = Serve_MD_Core::get_markdown_url( $post );

		wp_nonce_field( 'serve_md_metabox', 'serve_md_nonce' );
		?>
		<p>
			<label>
				<input type="checkbox" name="serve_md_disabled" value="1" <?php checked( $disabled ); ?>>
				Disable Markdown for this post
			</label>
		</p>
		<p class="description">
			When checked, this post will not be served as Markdown via <code>.md</code> URL or content negotiation.
		</p>
		<?php if ( 'publish' === $post->post_status ) : ?>
			<p style="margin-top:12px">
				<a href="<?php echo esc_url( $md_url ); ?>" target="_blank" class="button button-secondary">
					Preview Markdown &#8599;
				</a>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Save the meta box value.
	 *
	 * @param int $post_id Post ID being saved.
	 */
	public function save_meta( int $post_id ): void {
		if ( ! isset( $_POST['serve_md_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['serve_md_nonce'] ) ), 'serve_md_metabox' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! empty( $_POST['serve_md_disabled'] ) ) {
			update_post_meta( $post_id, '_serve_md_disabled', '1' );
		} else {
			delete_post_meta( $post_id, '_serve_md_disabled' );
		}
	}

	/**
	 * Add a "View Markdown" link in the post list row actions.
	 *
	 * @param array   $actions Existing row action links.
	 * @param WP_Post $post    Post in the current row.
	 */
	public function add_markdown_row_action( array $actions, WP_Post $post ): array {
		$enabled_types = Serve_MD_Core::enabled_post_types();

		if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
			return $actions;
		}

		if ( 'publish' !== $post->post_status ) {
			return $actions;
		}

		$disabled = (bool) get_post_meta( $post->ID, '_serve_md_disabled', true );
		if ( $disabled ) {
			return $actions;
		}

		$md_url                      = Serve_MD_Core::get_markdown_url( $post );
		$actions['serve_md_preview'] = sprintf(
			'<a href="%s" target="_blank">View Markdown</a>',
			esc_url( $md_url )
		);

		return $actions;
	}
}
