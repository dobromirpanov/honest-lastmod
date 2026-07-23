<?php
/**
 * Plugin Name:       Honest Lastmod
 * Description:        Keeps your last-modified date honest. It stops WordPress from bumping a post's modified date (and therefore your sitemap lastmod and schema dateModified) when the actual content did not change. Works with Yoast, Rank Math, AIOSEO, SEOPress and the core WordPress sitemap, because it operates on the post's modified date - the value all of them read.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Dobromir Panov
 * Author URI:        https://dpanov.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       honest-lastmod
 *
 * @package HonestLastmod
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'HONEST_LASTMOD_VERSION', '0.1.0' );
define( 'HONEST_LASTMOD_FILE', __FILE__ );
define( 'HONEST_LASTMOD_URL', plugin_dir_url( __FILE__ ) );

/**
 * Main plugin class. Everything lives here to keep the plugin a single,
 * predictable unit with a very small surface area.
 */
final class Honest_Lastmod {

	/** @var Honest_Lastmod|null */
	private static $instance = null;

	/** @var array Per-request record of what we decided per post ID. */
	private static $decisions = array();

	/** Default settings. */
	private $defaults = array(
		'enabled'    => 1,
		'post_types' => array( 'post', 'page' ),
		'threshold'  => 0,   // Percent. 0 = hold only when content is identical.
		'logging'    => 1,
		'log_limit'  => 50,
	);

	/** Singleton bootstrap. */
	public static function init() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Core behaviour (runs everywhere, including REST / block editor saves).
		add_filter( 'wp_insert_post_data', array( $this, 'maybe_hold_modified_date' ), 20, 2 );
		add_action( 'save_post', array( $this, 'after_save' ), 99, 2 );

		// Admin UI.
		add_action( 'admin_menu', array( $this, 'register_menus' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );

		// Editor meta box save (freeze checkbox).
		add_action( 'save_post', array( $this, 'save_meta_box' ), 10, 2 );

		// One-click actions (work in any editor).
		add_action( 'admin_post_honest_lastmod_force', array( $this, 'handle_force' ) );
		add_action( 'admin_post_honest_lastmod_freeze', array( $this, 'handle_freeze_toggle' ) );

		// List table column + row actions.
		add_filter( 'manage_posts_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_pages_columns', array( $this, 'add_column' ) );
		add_action( 'manage_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'manage_pages_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );

		add_action( 'admin_notices', array( $this, 'admin_notice' ) );
	}

	/* --------------------------------------------------------------------- *
	 * Settings helpers
	 * --------------------------------------------------------------------- */

	public function settings() {
		$saved = get_option( 'honest_lastmod_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, $this->defaults );
	}

	private function is_enabled() {
		$s = $this->settings();
		return ! empty( $s['enabled'] );
	}

	private function managed_post_types() {
		$s     = $this->settings();
		$types = isset( $s['post_types'] ) && is_array( $s['post_types'] ) ? $s['post_types'] : array( 'post', 'page' );
		return $types;
	}

	private function threshold_ratio() {
		$s = $this->settings();
		$p = isset( $s['threshold'] ) ? (float) $s['threshold'] : 0;
		return max( 0, $p ) / 100;
	}

	/* --------------------------------------------------------------------- *
	 * Core: decide whether to keep the old modified date
	 * --------------------------------------------------------------------- */

	/**
	 * Runs right before a post is written to the database.
	 * If the content did not meaningfully change, we restore the previous
	 * post_modified / post_modified_gmt values so the lastmod stays honest.
	 *
	 * @param array $data    The sanitised post data about to be saved.
	 * @param array $postarr The raw post array (contains the ID for updates).
	 * @return array
	 */
	public function maybe_hold_modified_date( $data, $postarr ) {
		if ( ! $this->is_enabled() ) {
			return $data;
		}

		$id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( ! $id ) {
			return $data; // Brand new post - let the date be set normally.
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return $data;
		}
		if ( wp_is_post_revision( $id ) ) {
			return $data;
		}
		if ( in_array( $data['post_status'], array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
			return $data;
		}
		if ( ! in_array( $data['post_type'], $this->managed_post_types(), true ) ) {
			return $data;
		}

		/**
		 * Allow developers to skip processing for specific posts.
		 *
		 * @param bool  $process Whether to process. Default true.
		 * @param int   $id      Post ID.
		 * @param array $data    Post data.
		 */
		if ( ! apply_filters( 'honest_lastmod_should_process', true, $id, $data ) ) {
			return $data;
		}

		$old = get_post( $id );
		if ( ! $old ) {
			return $data;
		}

		// Frozen posts: always keep the old date.
		if ( (bool) get_post_meta( $id, '_honest_lastmod_freeze', true ) ) {
			$data['post_modified']     = $old->post_modified;
			$data['post_modified_gmt'] = $old->post_modified_gmt;
			$this->remember( $id, 'held', __( 'Frozen date', 'honest-lastmod' ) );
			return $data;
		}

		$old_norm = $this->normalize( $old->post_content );
		$new_norm = $this->normalize( $data['post_content'] );

		// Identical content -> hold.
		if ( $old_norm === $new_norm ) {
			$data['post_modified']     = $old->post_modified;
			$data['post_modified_gmt'] = $old->post_modified_gmt;
			$this->remember( $id, 'held', __( 'No content change', 'honest-lastmod' ) );
			return $data;
		}

		// Optional typo tolerance.
		$threshold = $this->threshold_ratio();
		if ( $threshold > 0 ) {
			$ratio = $this->change_ratio( $old_norm, $new_norm );
			if ( $ratio < $threshold ) {
				$data['post_modified']     = $old->post_modified;
				$data['post_modified_gmt'] = $old->post_modified_gmt;
				$this->remember(
					$id,
					'held',
					sprintf(
						/* translators: %s: change percentage */
						__( 'Change below threshold (%s)', 'honest-lastmod' ),
						$this->pct( $ratio )
					)
				);
				return $data;
			}
			$this->remember(
				$id,
				'bumped',
				sprintf(
					/* translators: %s: change percentage */
					__( 'Content changed (%s)', 'honest-lastmod' ),
					$this->pct( $ratio )
				)
			);
			return $data;
		}

		$this->remember( $id, 'bumped', __( 'Content changed', 'honest-lastmod' ) );
		return $data;
	}

	/**
	 * Normalise content so cosmetic differences (tags, entities, whitespace)
	 * do not count as a change.
	 */
	private function normalize( $content ) {
		$content = (string) $content;
		$content = wp_strip_all_tags( $content );
		$content = html_entity_decode( $content, ENT_QUOTES );
		$content = preg_replace( '/\s+/u', ' ', $content );
		return trim( (string) $content );
	}

	/**
	 * Cheap O(n) bag-of-words change ratio. 0 = identical, higher = more change.
	 */
	private function change_ratio( $old, $new ) {
		$ow = array_count_values( array_filter( explode( ' ', $old ) ) );
		$nw = array_count_values( array_filter( explode( ' ', $new ) ) );

		$total = max( (int) array_sum( $ow ), (int) array_sum( $nw ), 1 );

		$keys = array_keys( $ow + $nw );
		$diff = 0;
		foreach ( $keys as $w ) {
			$a     = isset( $ow[ $w ] ) ? $ow[ $w ] : 0;
			$b     = isset( $nw[ $w ] ) ? $nw[ $w ] : 0;
			$diff += abs( $a - $b );
		}
		return $diff / $total;
	}

	private function pct( $ratio ) {
		return round( $ratio * 100, 1 ) . '%';
	}

	private function remember( $id, $action, $reason ) {
		self::$decisions[ (int) $id ] = array( $action, $reason );
	}

	/**
	 * After a post is saved: write the log entry and remember the last action
	 * so we can show a badge in the posts list.
	 */
	public function after_save( $id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $id ) ) {
			return;
		}
		if ( ! isset( self::$decisions[ $id ] ) ) {
			return;
		}

		list( $action, $reason ) = self::$decisions[ $id ];
		unset( self::$decisions[ $id ] );

		update_post_meta( $id, '_honest_lastmod_last', $action . '|' . current_time( 'mysql' ) );
		$this->log( $id, $action, $reason );
	}

	private function log( $id, $action, $reason ) {
		$s = $this->settings();
		if ( empty( $s['logging'] ) ) {
			return;
		}
		$log = get_option( 'honest_lastmod_log', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				't'      => current_time( 'mysql' ),
				'id'     => (int) $id,
				'title'  => get_the_title( $id ),
				'action' => $action,
				'reason' => $reason,
			)
		);
		$limit = isset( $s['log_limit'] ) ? (int) $s['log_limit'] : 50;
		$log   = array_slice( $log, 0, max( 1, $limit ) );
		update_option( 'honest_lastmod_log', $log, false );
	}

	/* --------------------------------------------------------------------- *
	 * One-click actions
	 * --------------------------------------------------------------------- */

	/** Force the modified date to "now" for a post, bypassing the content check. */
	public function handle_force() {
		$id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		check_admin_referer( 'honest_lastmod_force_' . $id );
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'honest-lastmod' ) );
		}

		global $wpdb;
		$now = current_time( 'mysql' );
		$gmt = current_time( 'mysql', true );
		// Direct write so our own filter does not "hold" it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required to set post_modified without triggering this plugin's own save filter; core has no API for that.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => $now,
				'post_modified_gmt' => $gmt,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );

		update_post_meta( $id, '_honest_lastmod_last', 'bumped|' . $now );
		$this->log( $id, 'bumped', __( 'Manually marked as updated', 'honest-lastmod' ) );

		$this->redirect_back( 'forced' );
	}

	/** Toggle the freeze flag for a post. */
	public function handle_freeze_toggle() {
		$id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		check_admin_referer( 'honest_lastmod_freeze_' . $id );
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'honest-lastmod' ) );
		}

		if ( (bool) get_post_meta( $id, '_honest_lastmod_freeze', true ) ) {
			delete_post_meta( $id, '_honest_lastmod_freeze' );
			$this->redirect_back( 'unfrozen' );
		} else {
			update_post_meta( $id, '_honest_lastmod_freeze', '1' );
			$this->redirect_back( 'frozen' );
		}
	}

	private function redirect_back( $flag ) {
		$ref = wp_get_referer();
		if ( ! $ref ) {
			$ref = admin_url();
		}
		$ref = add_query_arg( 'honest_lastmod_msg', $flag, $ref );
		wp_safe_redirect( $ref );
		exit;
	}

	public function admin_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag from our own nonce-verified redirect.
		if ( empty( $_GET['honest_lastmod_msg'] ) ) {
			return;
		}
		$map = array(
			'forced'   => __( 'Last-modified date updated to now.', 'honest-lastmod' ),
			'frozen'   => __( 'Date frozen - it will no longer change on save.', 'honest-lastmod' ),
			'unfrozen' => __( 'Date unfrozen.', 'honest-lastmod' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag; sanitized on this line.
		$key = sanitize_key( wp_unslash( $_GET['honest_lastmod_msg'] ) );
		if ( isset( $map[ $key ] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( $map[ $key ] )
			);
		}
	}

	/* --------------------------------------------------------------------- *
	 * Meta box (editor)
	 * --------------------------------------------------------------------- */

	public function register_meta_box() {
		foreach ( $this->managed_post_types() as $type ) {
			add_meta_box(
				'honest_lastmod_box',
				__( 'Honest Lastmod', 'honest-lastmod' ),
				array( $this, 'render_meta_box' ),
				$type,
				'side',
				'default'
			);
		}
	}

	public function render_meta_box( $post ) {
		wp_nonce_field( 'honest_lastmod_save', 'honest_lastmod_nonce' );
		$frozen   = (bool) get_post_meta( $post->ID, '_honest_lastmod_freeze', true );
		$modified = get_post_modified_time( 'Y-m-d H:i', false, $post );

		$force_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=honest_lastmod_force&post=' . $post->ID ),
			'honest_lastmod_force_' . $post->ID
		);

		echo '<p><strong>' . esc_html__( 'Last content change:', 'honest-lastmod' ) . '</strong><br>';
		echo esc_html( $modified ) . '</p>';

		echo '<p><label><input type="checkbox" name="honest_lastmod_freeze" value="1" ' . checked( $frozen, true, false ) . '> ';
		echo esc_html__( 'Freeze this date (never change on save)', 'honest-lastmod' ) . '</label></p>';

		echo '<p><a href="' . esc_url( $force_url ) . '" class="button button-secondary">';
		echo esc_html__( 'Mark as updated now', 'honest-lastmod' ) . '</a></p>';

		echo '<p class="description">' . esc_html__( 'Saving without changing the content keeps this date the same.', 'honest-lastmod' ) . '</p>';
	}

	public function save_meta_box( $id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['honest_lastmod_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['honest_lastmod_nonce'] ) ), 'honest_lastmod_save' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return;
		}

		if ( ! empty( $_POST['honest_lastmod_freeze'] ) ) {
			update_post_meta( $id, '_honest_lastmod_freeze', '1' );
		} else {
			delete_post_meta( $id, '_honest_lastmod_freeze' );
		}
	}

	/* --------------------------------------------------------------------- *
	 * List table column + row actions
	 * --------------------------------------------------------------------- */

	public function add_column( $columns ) {
		$columns['honest_lastmod'] = __( 'Honest Lastmod', 'honest-lastmod' );
		return $columns;
	}

	public function render_column( $column, $id ) {
		if ( 'honest_lastmod' !== $column ) {
			return;
		}
		echo esc_html( get_post_modified_time( 'Y-m-d H:i', false, $id ) );

		$last = get_post_meta( $id, '_honest_lastmod_last', true );
		if ( $last ) {
			$parts  = explode( '|', $last );
			$action = $parts[0];
			echo '<br>' . $this->badge( $action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
		}
		if ( (bool) get_post_meta( $id, '_honest_lastmod_freeze', true ) ) {
			echo ' <span class="honest-lastmod-badge honest-lastmod-frozen">' . esc_html__( 'Frozen', 'honest-lastmod' ) . '</span>';
		}
	}

	private function badge( $action ) {
		$class = ( 'held' === $action ) ? 'honest-lastmod-held' : 'honest-lastmod-bumped';
		$label = ( 'held' === $action ) ? __( 'Held', 'honest-lastmod' ) : __( 'Bumped', 'honest-lastmod' );
		return '<span class="honest-lastmod-badge ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	public function row_actions( $actions, $post ) {
		if ( ! in_array( $post->post_type, $this->managed_post_types(), true ) ) {
			return $actions;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$force_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=honest_lastmod_force&post=' . $post->ID ),
			'honest_lastmod_force_' . $post->ID
		);
		$freeze_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=honest_lastmod_freeze&post=' . $post->ID ),
			'honest_lastmod_freeze_' . $post->ID
		);
		$frozen = (bool) get_post_meta( $post->ID, '_honest_lastmod_freeze', true );

		$actions['honest_lastmod_force']  = '<a href="' . esc_url( $force_url ) . '">' . esc_html__( 'Update lastmod now', 'honest-lastmod' ) . '</a>';
		$actions['honest_lastmod_freeze'] = '<a href="' . esc_url( $freeze_url ) . '">' . ( $frozen ? esc_html__( 'Unfreeze', 'honest-lastmod' ) : esc_html__( 'Freeze', 'honest-lastmod' ) ) . '</a>';

		return $actions;
	}

	/* --------------------------------------------------------------------- *
	 * Admin pages
	 * --------------------------------------------------------------------- */

	public function register_menus() {
		add_menu_page(
			__( 'Honest Lastmod', 'honest-lastmod' ),
			__( 'Honest Lastmod', 'honest-lastmod' ),
			'manage_options',
			'honest-lastmod',
			array( $this, 'render_activity_page' ),
			'dashicons-clock',
			81
		);
		add_submenu_page(
			'honest-lastmod',
			__( 'Activity', 'honest-lastmod' ),
			__( 'Activity', 'honest-lastmod' ),
			'manage_options',
			'honest-lastmod',
			array( $this, 'render_activity_page' )
		);
		add_submenu_page(
			'honest-lastmod',
			__( 'Settings', 'honest-lastmod' ),
			__( 'Settings', 'honest-lastmod' ),
			'manage_options',
			'honest-lastmod-settings',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings() {
		register_setting(
			'honest_lastmod_settings_group',
			'honest_lastmod_settings',
			array( $this, 'sanitize_settings' )
		);

		// Clear-log handler.
		if ( isset( $_POST['honest_lastmod_clear_log'] ) && check_admin_referer( 'honest_lastmod_clear_log' ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				delete_option( 'honest_lastmod_log' );
			}
		}
	}

	public function sanitize_settings( $input ) {
		$out                = array();
		$out['enabled']     = empty( $input['enabled'] ) ? 0 : 1;
		$out['logging']     = empty( $input['logging'] ) ? 0 : 1;
		$out['threshold']   = isset( $input['threshold'] ) ? max( 0, min( 20, (float) $input['threshold'] ) ) : 0;
		$out['log_limit']   = isset( $input['log_limit'] ) ? max( 10, min( 500, (int) $input['log_limit'] ) ) : 50;
		$types              = isset( $input['post_types'] ) && is_array( $input['post_types'] ) ? array_map( 'sanitize_key', $input['post_types'] ) : array();
		$out['post_types']  = ! empty( $types ) ? array_values( $types ) : array( 'post', 'page' );
		return $out;
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = $this->settings();
		$types = get_post_types( array( 'public' => true ), 'objects' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Honest Lastmod - Settings', 'honest-lastmod' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'honest_lastmod_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enabled', 'honest-lastmod' ); ?></th>
						<td><label><input type="checkbox" name="honest_lastmod_settings[enabled]" value="1" <?php checked( ! empty( $s['enabled'] ) ); ?>> <?php esc_html_e( 'Keep last-modified dates honest', 'honest-lastmod' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Post types', 'honest-lastmod' ); ?></th>
						<td>
							<?php foreach ( $types as $t ) : ?>
								<label style="display:inline-block;margin-right:12px;">
									<input type="checkbox" name="honest_lastmod_settings[post_types][]" value="<?php echo esc_attr( $t->name ); ?>" <?php checked( in_array( $t->name, (array) $s['post_types'], true ) ); ?>>
									<?php echo esc_html( $t->labels->singular_name ); ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Typo tolerance', 'honest-lastmod' ); ?></th>
						<td>
							<input type="number" min="0" max="20" step="0.5" name="honest_lastmod_settings[threshold]" value="<?php echo esc_attr( $s['threshold'] ); ?>"> %
							<p class="description"><?php esc_html_e( '0 = only hold the date when the content is identical. A small value (e.g. 2%) also ignores tiny edits like fixing one word.', 'honest-lastmod' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Activity log', 'honest-lastmod' ); ?></th>
						<td>
							<label><input type="checkbox" name="honest_lastmod_settings[logging]" value="1" <?php checked( ! empty( $s['logging'] ) ); ?>> <?php esc_html_e( 'Record recent decisions', 'honest-lastmod' ); ?></label>
							&nbsp;&nbsp;
							<?php esc_html_e( 'Keep last', 'honest-lastmod' ); ?>
							<input type="number" min="10" max="500" name="honest_lastmod_settings[log_limit]" value="<?php echo esc_attr( $s['log_limit'] ); ?>" style="width:80px;">
							<?php esc_html_e( 'entries', 'honest-lastmod' ); ?>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public function render_activity_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = $this->settings();
		$log = get_option( 'honest_lastmod_log', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Honest Lastmod - Activity', 'honest-lastmod' ); ?></h1>

			<p>
				<?php
				printf(
					/* translators: 1: status, 2: post types, 3: threshold */
					esc_html__( 'Status: %1$s - Post types: %2$s - Typo tolerance: %3$s%%', 'honest-lastmod' ),
					! empty( $s['enabled'] ) ? '<strong style="color:#008a20;">' . esc_html__( 'On', 'honest-lastmod' ) . '</strong>' : '<strong style="color:#b32d2e;">' . esc_html__( 'Off', 'honest-lastmod' ) . '</strong>',
					esc_html( implode( ', ', (array) $s['post_types'] ) ),
					esc_html( $s['threshold'] )
				);
				// phpcs:ignore -- status string built from escaped parts above.
				?>
				&nbsp; <a href="<?php echo esc_url( admin_url( 'admin.php?page=honest-lastmod-settings' ) ); ?>"><?php esc_html_e( 'Settings', 'honest-lastmod' ); ?></a>
			</p>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'When', 'honest-lastmod' ); ?></th>
						<th><?php esc_html_e( 'Post', 'honest-lastmod' ); ?></th>
						<th><?php esc_html_e( 'Action', 'honest-lastmod' ); ?></th>
						<th><?php esc_html_e( 'Reason', 'honest-lastmod' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $log ) ) : ?>
						<tr><td colspan="4"><?php esc_html_e( 'No activity yet. Edit and save a post to see what happens here.', 'honest-lastmod' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $log as $row ) : ?>
							<tr>
								<td><?php echo esc_html( $row['t'] ); ?></td>
								<td><a href="<?php echo esc_url( get_edit_post_link( $row['id'] ) ); ?>"><?php echo esc_html( $row['title'] ? $row['title'] : ( '#' . $row['id'] ) ); ?></a></td>
								<td><?php echo $this->badge( $row['action'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes. ?></td>
								<td><?php echo esc_html( $row['reason'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<form method="post" style="margin-top:16px;">
				<?php wp_nonce_field( 'honest_lastmod_clear_log' ); ?>
				<button type="submit" name="honest_lastmod_clear_log" value="1" class="button"><?php esc_html_e( 'Clear log', 'honest-lastmod' ); ?></button>
			</form>
		</div>
		<?php
	}

	public function enqueue_assets( $hook ) {
		wp_register_style( 'honest-lastmod-admin', HONEST_LASTMOD_URL . 'assets/admin.css', array(), HONEST_LASTMOD_VERSION );
		wp_enqueue_style( 'honest-lastmod-admin' );
	}
}

Honest_Lastmod::init();
