<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Drag-and-drop ordering for any post type.
 *
 * Works on every post type with an admin screen — the ones this extension
 * creates AND the ones a theme or plugin registers in code — because the order
 * is plain WordPress `menu_order`, which every post already carries.
 *
 *   - Settings: the "Ordering" tab of Unyson+ -> Post Types switches it on per
 *     post type. Stored in the WP option `fw_ext_post_types_ordering` (a list of
 *     post type keys), and carried by the extension's JSON export / import.
 *   - List screen: on an ordered type's All Items screen, rows get a drag handle
 *     and are sorted by `menu_order`; dropping a row saves at once over AJAX.
 *   - Everywhere else: a query for ONE ordered post type that asks for no
 *     particular order (archives, widgets, shortcodes left on their default) is
 *     sorted by `menu_order` too. Queries that name an order keep it, so nothing
 *     that chose "Date" or "Rating" changes behind its back.
 *
 * Turning a type on numbers its items once, in their current date order (newest
 * first), so a list sorted by date looks the same on the first visit.
 */
class FW_Post_Types_Ordering {

	const OPTION = 'fw_ext_post_types_ordering';
	const NONCE  = 'fw_pt_reorder';
	const AJAX   = 'fw_pt_reorder';

	/** Post types that can never be ordered here. */
	private static $excluded = array( 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face' );

	public function __construct() {
		// Priority 20: after the archive settings of this extension's own types, which win.
		add_action( 'pre_get_posts', array( $this, '_action_pre_get_posts' ), 20 );

		if ( is_admin() ) {
			add_action( 'load-edit.php', array( $this, '_action_load_list' ) );
			add_action( 'wp_ajax_' . self::AJAX, array( $this, '_ajax_reorder' ) );
		}
	}

	/* ---------------------------------------------------------------------- *
	 * Settings
	 * ---------------------------------------------------------------------- */

	/**
	 * The post type keys that use drag-and-drop ordering.
	 *
	 * @return string[]
	 */
	public static function enabled() {
		$v = get_option( self::OPTION, array() );

		return is_array( $v ) ? array_values( array_unique( array_filter( array_map( 'sanitize_key', $v ) ) ) ) : array();
	}

	/**
	 * @param string $post_type
	 *
	 * @return bool
	 */
	public static function is_ordered( $post_type ) {
		return is_string( $post_type ) && in_array( $post_type, self::enabled(), true );
	}

	/**
	 * Save the list. Types switched on for the first time get numbered.
	 *
	 * @param string[] $types
	 */
	public static function save( array $types ) {
		$types  = array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
		$before = self::enabled();

		update_option( self::OPTION, $types, true );

		foreach ( array_diff( $types, $before ) as $type ) {
			if ( post_type_exists( $type ) ) {
				self::renumber( $type, true );
			}
		}
	}

	/**
	 * Every post type that can be ordered, split by who registered it.
	 *
	 * @param array $own_keys keys this extension defines
	 *
	 * @return array { own: WP_Post_Type[], other: WP_Post_Type[] }
	 */
	public static function candidates( array $own_keys ) {
		$out = array( 'own' => array(), 'other' => array() );

		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $key => $obj ) {
			if ( in_array( $key, self::$excluded, true ) ) {
				continue;
			}
			$out[ in_array( $key, $own_keys, true ) ? 'own' : 'other' ][ $key ] = $obj;
		}

		return $out;
	}

	/* ---------------------------------------------------------------------- *
	 * Numbering
	 * ---------------------------------------------------------------------- */

	/**
	 * Item ids of a type in their current order (trash and auto-drafts left out).
	 *
	 * @param string $type
	 * @param bool   $by_date use date order (newest first) instead of menu_order
	 *
	 * @return int[]
	 */
	private static function ordered_ids( $type, $by_date = false ) {
		global $wpdb;

		$order = $by_date ? 'post_date DESC, ID DESC' : 'menu_order ASC, post_date DESC, ID DESC';

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft','inherit') ORDER BY {$order}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$type
		) ) );
	}

	/**
	 * Write menu_order 1..n for a list of ids, touching only rows that change.
	 *
	 * @param int[] $ids
	 */
	private static function write_order( array $ids ) {
		global $wpdb;

		$current = array();
		if ( $ids ) {
			$in   = implode( ',', array_map( 'intval', $ids ) );
			$rows = $wpdb->get_results( "SELECT ID, menu_order FROM {$wpdb->posts} WHERE ID IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $rows as $r ) {
				$current[ (int) $r->ID ] = (int) $r->menu_order;
			}
		}

		foreach ( array_values( $ids ) as $i => $id ) {
			$n = $i + 1;
			if ( ! isset( $current[ $id ] ) || $current[ $id ] !== $n ) {
				$wpdb->update( $wpdb->posts, array( 'menu_order' => $n ), array( 'ID' => $id ) );
				clean_post_cache( $id );
			}
		}
	}

	/**
	 * Number a type 1..n. When every item still has menu_order 0 (never ordered)
	 * and $first_time is set, start from date order so nothing visibly moves.
	 *
	 * @param string $type
	 * @param bool   $first_time
	 */
	public static function renumber( $type, $first_time = false ) {
		global $wpdb;

		$by_date = false;
		if ( $first_time ) {
			$max     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(menu_order) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft','inherit')", $type ) );
			$by_date = ( 0 === $max );
		}

		self::write_order( self::ordered_ids( $type, $by_date ) );
	}

	/* ---------------------------------------------------------------------- *
	 * Queries
	 * ---------------------------------------------------------------------- */

	/**
	 * @internal
	 * Sort queries for one ordered type by menu_order when they asked for no order.
	 *
	 * @param WP_Query $q
	 */
	public function _action_pre_get_posts( $q ) {
		$type = $q->get( 'post_type' );
		if ( is_array( $type ) ) {
			$type = 1 === count( $type ) ? reset( $type ) : '';
		}
		if ( ! $type || ! self::is_ordered( $type ) ) {
			return;
		}

		if ( is_admin() ) {
			// Only the main list query, and only when no column sort was clicked.
			if ( ! $q->is_main_query() || ! empty( $_GET['orderby'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				return;
			}
		} elseif ( '' !== (string) $q->get( 'orderby' ) || $q->get( 'post__in' ) ) {
			return; // the query chose its own order
		}

		/**
		 * Filters whether a query for an ordered post type is sorted by its drag-and-drop order.
		 *
		 * @param bool     $apply
		 * @param WP_Query $q
		 * @param string   $type
		 */
		if ( ! apply_filters( 'fw_ext_post_types_apply_order', true, $q, $type ) ) {
			return;
		}

		$q->set( 'orderby', array( 'menu_order' => 'ASC', 'date' => 'DESC' ) );
		$q->set( 'order', 'ASC' );
	}

	/* ---------------------------------------------------------------------- *
	 * List screen
	 * ---------------------------------------------------------------------- */

	/**
	 * Is this list request one where dragging makes sense (no sort, search or filter)?
	 *
	 * @return bool
	 */
	private function list_is_plain() {
		foreach ( array( 'orderby', 's', 'm', 'cat', 'author', 'post_status' ) as $k ) {
			if ( ! empty( $_GET[ $k ] ) && ! ( 'post_status' === $k && 'all' === $_GET[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				return false;
			}
		}
		foreach ( array_keys( $_GET ) as $k ) { // phpcs:ignore WordPress.Security.NonceVerification
			if ( taxonomy_exists( $k ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @internal
	 */
	public function _action_load_list() {
		$type = isset( $_GET['post_type'] ) ? sanitize_key( $_GET['post_type'] ) : 'post'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! self::is_ordered( $type ) ) {
			return;
		}
		$obj = get_post_type_object( $type );
		if ( ! $obj || ! current_user_can( $obj->cap->edit_others_posts ) ) {
			return;
		}

		$plain = $this->list_is_plain();

		add_filter( "manage_{$type}_posts_columns", array( $this, '_filter_columns' ), 999 );
		add_action( "manage_{$type}_posts_custom_column", array( $this, '_render_column' ), 10, 2 );
		add_action( 'admin_notices', function () use ( $plain ) {
			echo '<div class="notice notice-info fw-pt-order-notice"><p>';
			if ( $plain ) {
				esc_html_e( 'Drag rows by the handle to change their order. It saves as soon as you drop, and lists set to the manual (drag-and-drop) order follow it.', 'fw' );
			} else {
				esc_html_e( 'Drag-and-drop ordering is paused while the list is sorted, searched or filtered. Clear them to reorder.', 'fw' );
			}
			echo '</p></div>';
		} );

		add_action( 'admin_enqueue_scripts', function () use ( $type, $plain ) {
			$ext = fw_ext( 'post-types' );
			$ver = $ext ? $ext->manifest->get_version() : '1';
			$uri = $ext ? $ext->get_uri() : '';

			wp_enqueue_style( 'fw-ext-post-types-order', $uri . '/static/css/ordering.css', array(), $ver );
			if ( ! $plain ) {
				return;
			}
			wp_enqueue_script( 'fw-ext-post-types-order', $uri . '/static/js/ordering.js', array( 'jquery', 'jquery-ui-sortable' ), $ver, true );
			wp_localize_script( 'fw-ext-post-types-order', 'fwPtOrder', array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'action'   => self::AJAX,
				'nonce'    => wp_create_nonce( self::NONCE ),
				'postType' => $type,
				'saving'   => __( 'Saving order…', 'fw' ),
				'saved'    => __( 'Order saved.', 'fw' ),
				'failed'   => __( 'The new order could not be saved. Reload the page and try again.', 'fw' ),
			) );
		} );
	}

	/**
	 * @internal
	 */
	public function _filter_columns( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'cb' === $k ) {
				$out['fw_pt_order'] = '<span class="screen-reader-text">' . esc_html__( 'Order', 'fw' ) . '</span>';
			}
		}
		if ( ! isset( $out['fw_pt_order'] ) ) {
			$out = array( 'fw_pt_order' => '' ) + $out;
		}

		return $out;
	}

	/**
	 * @internal
	 */
	public function _render_column( $col, $post_id ) {
		if ( 'fw_pt_order' !== $col ) {
			return;
		}
		$n = (int) get_post_field( 'menu_order', $post_id );
		echo '<span class="fw-pt-handle" title="' . esc_attr__( 'Drag to reorder', 'fw' ) . '" aria-hidden="true"></span>';
		echo '<span class="fw-pt-pos">' . ( $n > 0 ? (int) $n : '&ndash;' ) . '</span>';
	}

	/* ---------------------------------------------------------------------- *
	 * AJAX
	 * ---------------------------------------------------------------------- */

	/**
	 * @internal
	 * Save a dragged page. The ids are the rows of ONE list page in their new
	 * order; they take the places that page's items held in the full order, so
	 * items on other pages never move.
	 */
	public function _ajax_reorder() {
		check_ajax_referer( self::NONCE, 'nonce' );

		$type = isset( $_POST['post_type'] ) ? sanitize_key( $_POST['post_type'] ) : '';
		$obj  = $type ? get_post_type_object( $type ) : null;
		if ( ! $obj || ! self::is_ordered( $type ) || ! current_user_can( $obj->cap->edit_others_posts ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$ids = isset( $_POST['ids'] ) ? array_values( array_filter( array_map( 'intval', (array) $_POST['ids'] ) ) ) : array();
		if ( ! $ids ) {
			wp_send_json_error( array( 'message' => 'empty' ), 400 );
		}

		$all = self::ordered_ids( $type );
		$pos = array();
		foreach ( $ids as $id ) {
			$i = array_search( $id, $all, true );
			if ( false === $i ) {
				wp_send_json_error( array( 'message' => 'unknown item' ), 400 );
			}
			$pos[] = $i;
		}
		sort( $pos );
		foreach ( $pos as $k => $i ) {
			$all[ $i ] = $ids[ $k ];
		}

		self::write_order( $all );

		$numbers = array();
		foreach ( $ids as $id ) {
			$numbers[ $id ] = array_search( $id, $all, true ) + 1;
		}

		/**
		 * Fires after items of an ordered post type are reordered by drag and drop.
		 *
		 * @param string $type
		 * @param int[]  $all  every item id in its new order
		 */
		do_action( 'fw_ext_post_types_reordered', $type, $all );

		wp_send_json_success( array( 'numbers' => $numbers ) );
	}
}
