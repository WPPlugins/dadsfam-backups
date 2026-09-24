<?php
/**
 * "What will I lose?" — a plain-English preview of what a restore removes or
 * changes, shown before anyone presses the button.
 *
 * Restoring the database puts every table back exactly as it was when the
 * backup was made, so anything added since — orders, posts, comments, new
 * customer accounts, uploads — disappears. Nothing warned about that before,
 * and on a shop it can quietly erase a week of orders. Everything here is a
 * read-only count; nothing is changed.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Work out what a restore will cost.
 */
class DadsFam_Backups_Impact {

	/**
	 * Post types that are plumbing, not content anyone would miss by name.
	 *
	 * @return array
	 */
	private static function skipped_types() {
		return array( 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'attachment', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'scheduled-action' );
	}

	/**
	 * Preview a restore.
	 *
	 * @param string $id   Backup ID.
	 * @param array  $opts Restore options (database, plugins, themes, uploads, content, core).
	 * @return array|WP_Error
	 */
	public static function preview( $id, array $opts = array() ) {
		$fs   = DadsFam_Backups_Filesystem::instance();
		$id   = $fs->sanitize_id( $id );
		$meta = $fs->get_meta( $id );
		if ( '' === $id || empty( $meta ) || ! file_exists( $fs->archive_path( $id ) ) ) {
			return new WP_Error( 'dadsfam_backups_not_found', __( 'No backup with that ID is stored on this site.', 'dadsfam-backups' ), array( 'status' => 404 ) );
		}

		$parts = array();
		foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			$wanted      = array_key_exists( $c, $opts ) ? wp_validate_boolean( $opts[ $c ] ) : true;
			$parts[ $c ] = $wanted && ! empty( $meta['components'][ $c ] );
		}

		$created = isset( $meta['created'] ) ? (int) $meta['created'] : 0;
		$origin  = ! empty( $meta['origin_site'] ) ? (string) $meta['origin_site'] : ( ! empty( $meta['site_url'] ) ? (string) $meta['site_url'] : '' );
		$foreign = '' !== $origin && untrailingslashit( $origin ) !== untrailingslashit( site_url() );

		$out = array(
			'id'            => $id,
			'created'       => $created,
			'created_label' => $created ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created ) : '',
			'age'           => $created ? human_time_diff( $created, time() ) : '',
			'foreign'       => $foreign,
			'origin'        => $origin,
			'parts'         => $parts,
			'lost'          => array(),
			'changes'       => array(),
			'lines'         => array(),
			'tone'          => 'info',
			'safety'        => DadsFam_Backups_Safety::space_check( $id, DadsFam_Backups_Safety::components_for( $parts ) ),
		);

		if ( $foreign ) {
			$out['tone']    = 'warn';
			$out['lines'][] = sprintf(
				/* translators: %s: address of the site the backup came from */
				__( 'This backup was made on another site (%s). Everything you tick is replaced with that site\'s copy — nothing currently on this site in those parts is kept.', 'dadsfam-backups' ),
				$origin
			);
			return $out;
		}

		if ( $parts['database'] && $created > 0 ) {
			$out['lost'] = self::added_since( $created );
			if ( ! empty( $out['lost'] ) ) {
				$bits = array();
				foreach ( $out['lost'] as $item ) {
					$bits[] = number_format_i18n( $item['count'] ) . ' ' . $item['label'];
				}
				$out['tone']    = 'risk';
				$out['lines'][] = sprintf(
					/* translators: 1: list such as "12 orders, 3 pages", 2: how long ago the backup was made */
					__( 'Since this backup was made (%2$s ago): %1$s. Restoring the database removes them.', 'dadsfam-backups' ),
					wp_sprintf( '%l', $bits ),
					$out['age']
				);
			} else {
				$out['lines'][] = __( 'Nothing has been added to the database since this backup was made, so restoring it loses no new orders, posts, comments or accounts.', 'dadsfam-backups' );
			}
		}

		if ( ! empty( $meta['manifest'] ) && is_array( $meta['manifest'] ) ) {
			$out['changes'] = self::version_changes( $meta['manifest'], $parts );
			foreach ( $out['changes'] as $change ) {
				$out['lines'][] = $change['text'];
			}
			if ( ! empty( $out['changes'] ) && 'risk' !== $out['tone'] ) {
				$out['tone'] = 'warn';
			}
		}

		if ( empty( $out['lines'] ) ) {
			$out['lines'][] = __( 'This puts the parts you have ticked back exactly as they were when the backup was made.', 'dadsfam-backups' );
		}

		return $out;
	}

	/**
	 * Count what has been added to the database since a moment in time.
	 *
	 * @param int $since Unix timestamp (UTC).
	 * @return array List of array( key, count, label ).
	 */
	public static function added_since( $since ) {
		global $wpdb;
		$gmt   = gmdate( 'Y-m-d H:i:s', (int) $since );
		$items = array();

		// Orders — through WooCommerce's own API so it works with both the
		// classic posts storage and HPOS order tables.
		if ( function_exists( 'wc_get_orders' ) ) {
			try {
				$result = wc_get_orders(
					array(
						'limit'        => 1,
						'paginate'     => true,
						'return'       => 'ids',
						'type'         => 'shop_order',
						'date_created' => '>' . (int) $since,
					)
				);
				$orders = ( is_object( $result ) && isset( $result->total ) ) ? (int) $result->total : 0;
				if ( $orders > 0 ) {
					$items[] = array(
						'key'   => 'orders',
						'count' => $orders,
						'label' => _n( 'order', 'orders', $orders, 'dadsfam-backups' ),
					);
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // Counting orders is a courtesy; never block a restore over it.
			}
		}

		// New content, by type. Drafts carry a zero GMT date until published.
		$skip  = self::skipped_types();
		$holes = implode( ',', array_fill( 0, count( $skip ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- read-only counts; the IN () placeholder list is built from a fixed array, so every value is still bound by prepare() and only its length varies.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts}
				WHERE ( post_date_gmt > %s OR ( post_date_gmt = '0000-00-00 00:00:00' AND post_modified_gmt > %s ) )
				AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				AND post_type NOT IN ( $holes )
				GROUP BY post_type ORDER BY n DESC",
				array_merge( array( $gmt, $gmt ), $skip )
			)
		);
		foreach ( (array) $rows as $row ) {
			$n = (int) $row->n;
			if ( $n < 1 ) {
				continue;
			}
			$items[] = array(
				'key'   => 'type_' . sanitize_key( $row->post_type ),
				'count' => $n,
				'label' => self::type_label( (string) $row->post_type, $n ),
			);
		}

		// Existing content edited since.
		$edited = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				WHERE post_date_gmt <= %s AND post_date_gmt <> '0000-00-00 00:00:00'
				AND post_modified_gmt > %s
				AND post_status IN ( 'publish', 'private', 'future', 'draft', 'pending' )
				AND post_type NOT IN ( $holes )",
				array_merge( array( $gmt, $gmt ), $skip )
			)
		);
		// phpcs:enable
		if ( $edited > 0 ) {
			$items[] = array(
				'key'   => 'edited',
				'count' => $edited,
				'label' => _n( 'edit to an existing page or post', 'edits to existing pages or posts', $edited, 'dadsfam-backups' ),
			);
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only counts.
		$media = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_date_gmt > %s", $gmt ) );
		if ( $media > 0 ) {
			$items[] = array(
				'key'   => 'media',
				'count' => $media,
				'label' => _n( 'media library item', 'media library items', $media, 'dadsfam-backups' ),
			);
		}

		$comments = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_date_gmt > %s AND comment_approved IN ( '0', '1' ) AND comment_type NOT IN ( 'order_note', 'webhook_delivery', 'action_log', 'note' )",
				$gmt
			)
		);
		if ( $comments > 0 ) {
			$items[] = array(
				'key'   => 'comments',
				'count' => $comments,
				'label' => _n( 'comment or review', 'comments or reviews', $comments, 'dadsfam-backups' ),
			);
		}

		$users = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered > %s", $gmt ) );
		// phpcs:enable
		if ( $users > 0 ) {
			$items[] = array(
				'key'   => 'users',
				'count' => $users,
				'label' => _n( 'new user or customer account', 'new user or customer accounts', $users, 'dadsfam-backups' ),
			);
		}

		return $items;
	}

	/**
	 * Lower-case label for a post type, singular or plural.
	 *
	 * @param string $type Post type.
	 * @param int    $n    Count.
	 * @return string
	 */
	private static function type_label( $type, $n ) {
		switch ( $type ) {
			case 'post':
				return _n( 'post', 'posts', $n, 'dadsfam-backups' );
			case 'page':
				return _n( 'page', 'pages', $n, 'dadsfam-backups' );
			case 'product':
				return _n( 'product', 'products', $n, 'dadsfam-backups' );
		}
		$obj = get_post_type_object( $type );
		if ( $obj && ! empty( $obj->labels ) ) {
			$label = 1 === (int) $n ? $obj->labels->singular_name : $obj->labels->name;
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $label ) : strtolower( $label );
		}
		/* translators: %s: internal content type name */
		return sprintf( __( '"%s" items', 'dadsfam-backups' ), $type );
	}

	/**
	 * What a restore would change about installed software, from the manifest
	 * recorded when the backup was made (backups from 1.14.0 onwards).
	 *
	 * @param array $manifest Manifest from the backup.
	 * @param array $parts    Parts being restored.
	 * @return array List of array( kind, text ).
	 */
	public static function version_changes( array $manifest, array $parts ) {
		global $wp_version;
		$out = array();

		if ( ! empty( $parts['core'] ) && ! empty( $manifest['wp'] ) && isset( $wp_version ) && 0 !== version_compare( (string) $manifest['wp'], $wp_version ) ) {
			$out[] = array(
				'kind' => 'core',
				'text' => sprintf(
					/* translators: 1: version now, 2: version in the backup */
					__( 'WordPress itself goes from %1$s to %2$s.', 'dadsfam-backups' ),
					$wp_version,
					(string) $manifest['wp']
				),
			);
		}

		if ( ! empty( $parts['themes'] ) && ! empty( $manifest['theme']['stylesheet'] ) ) {
			$theme = wp_get_theme( (string) $manifest['theme']['stylesheet'] );
			if ( $theme->exists() && ! empty( $manifest['theme']['version'] ) && 0 !== version_compare( (string) $manifest['theme']['version'], (string) $theme->get( 'Version' ) ) ) {
				$out[] = array(
					'kind' => 'theme',
					'text' => sprintf(
						/* translators: 1: theme name, 2: version now, 3: version in the backup */
						__( 'Your theme %1$s goes from version %2$s to %3$s.', 'dadsfam-backups' ),
						(string) $theme->get( 'Name' ),
						(string) $theme->get( 'Version' ),
						(string) $manifest['theme']['version']
					),
				);
			}
		}

		if ( ( ! empty( $parts['plugins'] ) || ! empty( $parts['database'] ) ) && isset( $manifest['plugins'] ) && is_array( $manifest['plugins'] ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$now     = get_plugins();
			$moves   = array();
			$newbies = array();
			foreach ( $now as $file => $data ) {
				$then = isset( $manifest['plugins'][ $file ] ) ? $manifest['plugins'][ $file ] : null;
				if ( ! is_array( $then ) ) {
					if ( ! empty( $parts['database'] ) && is_plugin_active( $file ) ) {
						$newbies[] = (string) $data['Name'];
					}
					continue;
				}
				if ( ! empty( $parts['plugins'] ) && ! empty( $then['version'] ) && 0 !== version_compare( (string) $then['version'], (string) $data['Version'] ) ) {
					/* translators: 1: plugin name, 2: version now, 3: version in the backup */
					$moves[] = sprintf( __( '%1$s %2$s → %3$s', 'dadsfam-backups' ), (string) $data['Name'], (string) $data['Version'], (string) $then['version'] );
				}
			}
			if ( ! empty( $moves ) ) {
				$shown = array_slice( $moves, 0, 8 );
				$more  = count( $moves ) - count( $shown );
				$text  = sprintf(
					/* translators: %s: list of plugin version changes */
					__( 'Plugins change version: %s.', 'dadsfam-backups' ),
					implode( '; ', $shown )
				);
				if ( $more > 0 ) {
					/* translators: %d: number of further plugins */
					$text .= ' ' . sprintf( _n( '(and %d more)', '(and %d more)', $more, 'dadsfam-backups' ), $more );
				}
				$out[] = array(
					'kind' => 'plugins',
					'text' => $text,
				);
			}
			if ( ! empty( $newbies ) ) {
				$shown = array_slice( $newbies, 0, 6 );
				$out[] = array(
					'kind' => 'new_plugins',
					'text' => sprintf(
						/* translators: %s: list of plugin names */
						__( 'Installed since the backup, so they will be switched off afterwards (their files stay): %s.', 'dadsfam-backups' ),
						implode( ', ', $shown ) . ( count( $newbies ) > count( $shown ) ? ' …' : '' )
					),
				);
			}
		}

		return $out;
	}

	/**
	 * A small record of the site's software, stored with each new backup so a
	 * later restore can say what it would change.
	 *
	 * @return array
	 */
	public static function manifest() {
		global $wp_version;
		$out = array(
			'wp'      => isset( $wp_version ) ? (string) $wp_version : '',
			'theme'   => array(),
			'plugins' => array(),
		);
		try {
			$theme        = wp_get_theme();
			$out['theme'] = array(
				'stylesheet' => get_stylesheet(),
				'name'       => (string) $theme->get( 'Name' ),
				'version'    => (string) $theme->get( 'Version' ),
			);
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $file => $data ) {
				$out['plugins'][ $file ] = array(
					'name'    => (string) $data['Name'],
					'version' => (string) $data['Version'],
					'active'  => is_plugin_active( $file ) ? 1 : 0,
				);
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // A manifest is a nicety; a backup must never fail over it.
		}
		return $out;
	}
}
