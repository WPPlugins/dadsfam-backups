<?php
/**
 * Chunked, resumable database export to a single .sql file.
 *
 * Values are escaped so that no statement contains a literal newline inside
 * a quoted value, which keeps the restore-time statement splitter simple and
 * reliable (each statement is terminated by ";\n").
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This class reads the site's own tables to build a backup. Table/column names cannot be bound parameters, the direct queries are intentional and results must not be cached.

class DadsFam_Backups_Database {

	/**
	 * Column types of the table being dumped (one table at a time).
	 *
	 * @var array
	 */
	private $types = array();

	/**
	 * Build the ordered list of tables to export.
	 *
	 * By default this exports every table sharing the current site's DB prefix.
	 * Filter `dadsfam_backups_db_tables` to customise.
	 *
	 * @return array
	 */
	public function get_tables() {
		global $wpdb;
		$like   = $wpdb->esc_like( $wpdb->prefix ) . '%';
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		if ( empty( $tables ) ) {
			$tables = $wpdb->get_col( 'SHOW TABLES' );
		}
		/**
		 * Filter the tables included in a database backup.
		 *
		 * @param array $tables Table names.
		 */
		return apply_filters( 'dadsfam_backups_db_tables', (array) $tables );
	}

	/**
	 * Write the dump header to a fresh file.
	 *
	 * @param string $file Target .sql path.
	 */
	public function write_header( $file ) {
		global $wpdb;
		$header       = "-- DadsFam Backups SQL dump\n";
		$header      .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$header      .= '-- Host: ' . DB_HOST . " | DB: " . DB_NAME . "\n";
		$header      .= '-- Site: ' . home_url() . "\n";
		$header      .= '-- Table prefix: ' . $wpdb->prefix . "\n";
		$dump_charset = ( isset( $wpdb->charset ) && '' !== $wpdb->charset )
			? $wpdb->charset
			: ( defined( 'DB_CHARSET' ) && DB_CHARSET ? DB_CHARSET : 'utf8mb4' );
		if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', $dump_charset ) ) {
			$dump_charset = 'utf8mb4';
		}
		$header .= "/*!40101 SET NAMES " . $dump_charset . " */;\n";
		$header .= "SET FOREIGN_KEY_CHECKS=0;\n";
		$header .= "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";
		file_put_contents( $file, $header );
	}

	/**
	 * Write the table structure (DROP + CREATE).
	 *
	 * @param string $file  Target file.
	 * @param string $table Table name.
	 */
	public function write_structure( $file, $table ) {
		global $wpdb;
		$create = $wpdb->get_row( 'SHOW CREATE TABLE `' . esc_sql( str_replace( '`', '', $table ) ) . '`', ARRAY_N );
		$ddl    = isset( $create[1] ) ? $create[1] : '';
		$out    = "\n-- ----------------------------\n";
		$out   .= '-- Table structure for ' . $table . "\n";
		$out   .= "-- ----------------------------\n";
		$out   .= 'DROP TABLE IF EXISTS `' . $table . "`;\n";
		$out   .= $ddl . ";\n\n";
		file_put_contents( $file, $out, FILE_APPEND );
	}

	/**
	 * Count rows in a table.
	 *
	 * @param string $table Table name.
	 * @return int
	 */
	public function count_rows( $table ) {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . esc_sql( str_replace( '`', '', $table ) ) . '`' );
	}

	/**
	 * Export one batch of rows from a table as multi-row INSERT statements.
	 *
	 * @param string $file   Target file.
	 * @param string $table  Table name.
	 * @param int    $offset Row offset.
	 * @param int    $limit  Batch size.
	 * @return int Number of rows written in this batch.
	 */
	public function write_rows( $file, $table, $offset, $limit ) {
		global $wpdb;
		$safe_table = esc_sql( str_replace( '`', '', $table ) );
		$rows       = $wpdb->get_results( "SELECT * FROM `{$safe_table}` LIMIT " . (int) $offset . ', ' . (int) $limit, ARRAY_A );

		if ( $wpdb->last_error ) {
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: 1: table name, 2: db error */
						__( 'Skipped table %1$s (database error): %2$s', 'dadsfam-backups' ),
						$safe_table,
						$wpdb->last_error
					),
					'warning'
				);
			}
			return 0; // Treat as finished so the backup continues with the rest.
		}

		if ( empty( $rows ) ) {
			return 0;
		}

		$chunk = $this->rows_to_sql( $safe_table, $rows );
		file_put_contents( $file, $chunk, FILE_APPEND );
		return count( $rows );
	}

	/**
	 * Turn a batch of rows into multi-row INSERT statements.
	 *
	 * A statement closes after 100 rows or about 1 MB, whichever comes first,
	 * so a table of very large rows can never produce one statement bigger
	 * than the database it is restored into is willing to accept.
	 *
	 * @since 2.0.0
	 *
	 * @param string $safe_table Table name, already made safe.
	 * @param array  $rows       Rows as associative arrays.
	 * @param array  $bits       BIT columns, written as numbers (2.0.0).
	 * @return string
	 */
	private function rows_to_sql( $safe_table, $rows, $bits = array() ) {
		$bits    = array_flip( $bits );
		$columns = array_keys( $rows[0] );
		$col_sql = '`' . implode(
			'`, `',
			array_map(
				function ( $c ) {
					return str_replace( '`', '', $c );
				},
				$columns
			)
		) . '`';
		$head    = 'INSERT INTO `' . $safe_table . '` (' . $col_sql . ') VALUES ';

		$chunk    = '';
		$values   = array();
		$bytes    = 0;
		$max_pack = 100;     // Rows per INSERT statement.
		$max_size = 1048576; // Bytes per INSERT statement, give or take one row.

		foreach ( $rows as $row ) {
			$vals = array();
			foreach ( $row as $col => $value ) {
				if ( null !== $value && isset( $bits[ $col ] ) ) {
					$value  = (string) $value;
					$vals[] = ctype_digit( $value ) ? $value : ( '' === $value ? '0' : '0x' . bin2hex( $value ) );
					continue;
				}
				$vals[] = $this->escape_value( $value );
			}
			$one      = '(' . implode( ',', $vals ) . ')';
			$values[] = $one;
			$bytes   += strlen( $one ) + 1;

			if ( count( $values ) >= $max_pack || $bytes >= $max_size ) {
				$chunk .= $head . implode( ',', $values ) . ";\n";
				$values = array();
				$bytes  = 0;
			}
		}
		if ( ! empty( $values ) ) {
			$chunk .= $head . implode( ',', $values ) . ";\n";
		}
		return $chunk;
	}

	/**
	 * The column(s) a table can be read in order by, without counting past
	 * everything already read: a whole-number primary key of one or two
	 * columns. Anything else returns an empty list and is read the old way.
	 *
	 * Reading "the next rows after this key" costs the same on the last batch
	 * of a huge table as on the first. Reading "rows 900,000 to 900,200" makes
	 * the database walk 900,000 rows to throw them away, every single batch.
	 *
	 * @since 2.0.0
	 *
	 * @param string $table Table name.
	 * @return array Column names, in key order.
	 */
	public function key_columns( $table ) {
		global $wpdb;
		$safe_table = esc_sql( str_replace( '`', '', $table ) );

		$types = $this->column_types( $table );

		$was = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- identifier only (a table name cannot be a placeholder), made safe above; schema lookups are not cacheable.
		$keys = $wpdb->get_results( "SHOW KEYS FROM `{$safe_table}` WHERE Key_name = 'PRIMARY'", ARRAY_A );
		$wpdb->suppress_errors( $was );
		$wpdb->last_error = '';

		if ( empty( $keys ) || empty( $types ) || count( $keys ) > 2 ) {
			return array();
		}
		usort(
			$keys,
			static function ( $a, $b ) {
				return (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'];
			}
		);
		$out = array();
		foreach ( $keys as $key ) {
			$name = isset( $key['Column_name'] ) ? (string) $key['Column_name'] : '';
			// A key on only the first few characters of a column cannot order rows.
			if ( '' === $name || ! empty( $key['Sub_part'] ) || ! isset( $types[ $name ] ) ) {
				return array();
			}
			if ( ! preg_match( '/^(tiny|small|medium|big)?int(\(|\s|$)/', $types[ $name ] ) || false !== strpos( $name, '`' ) ) {
				return array();
			}
			$out[] = $name;
		}
		return $out;
	}

	/**
	 * Column name => column type for a table (lower case), or empty when the
	 * database will not say.
	 *
	 * @since 2.0.0
	 *
	 * @param string $table Table name.
	 * @return array
	 */
	private function column_types( $table ) {
		global $wpdb;
		if ( isset( $this->types[ $table ] ) ) {
			return $this->types[ $table ];
		}
		$safe_table = esc_sql( str_replace( '`', '', $table ) );
		$was        = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- identifier only (a table name cannot be a placeholder), made safe above; schema lookups are not cacheable.
		$cols = $wpdb->get_results( "SHOW COLUMNS FROM `{$safe_table}`", ARRAY_A );
		$wpdb->suppress_errors( $was );
		$wpdb->last_error = '';

		$types = array();
		foreach ( (array) $cols as $col ) {
			if ( isset( $col['Field'], $col['Type'] ) ) {
				$types[ $col['Field'] ] = strtolower( (string) $col['Type'] );
			}
		}
		$this->types = array( $table => $types ); // One table at a time is all a dump needs.
		return $types;
	}

	/**
	 * The BIT columns of a table.
	 *
	 * A BIT value written as a quoted string is read back as the characters of
	 * that string, not the number: 165 came back as "all ones". These columns
	 * are written as plain numbers instead, so they restore exactly.
	 *
	 * @since 2.0.0
	 *
	 * @param string $table Table name.
	 * @return array Column names.
	 */
	public function bit_columns( $table ) {
		$out = array();
		foreach ( $this->column_types( $table ) as $name => $type ) {
			if ( 0 === strpos( $type, 'bit' ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Export the next batch of rows from a table.
	 *
	 * With key columns it carries on from the last key read; without, it reads
	 * by position exactly as earlier versions did.
	 *
	 * @since 2.0.0
	 *
	 * @param string     $file   Target file.
	 * @param string     $table  Table name.
	 * @param array      $keys   Key columns from key_columns(), or empty.
	 * @param array|null $last   Key values of the last row already written, or null at the start.
	 * @param int        $offset Rows already written (used when there is no key).
	 * @param int        $limit  Batch size.
	 * @param array      $bits   BIT columns from bit_columns(), or empty.
	 * @return array rows => rows written, last => key values of the last one, bytes => bytes written.
	 */
	public function write_rows_fast( $file, $table, $keys, $last, $offset, $limit, $bits = array() ) {
		global $wpdb;
		$safe_table = esc_sql( str_replace( '`', '', $table ) );
		$limit      = max( 1, (int) $limit );
		$none       = array(
			'rows'  => 0,
			'last'  => $last,
			'bytes' => 0,
		);

		$where = '';
		$order = '';
		$range = ' LIMIT ' . (int) $offset . ', ' . $limit;
		if ( ! empty( $keys ) ) {
			$quoted = array();
			foreach ( $keys as $k ) {
				$quoted[] = '`' . str_replace( '`', '', $k ) . '`';
			}
			$order = ' ORDER BY ' . implode( ' ASC, ', $quoted ) . ' ASC';

			$usable = is_array( $last ) && count( $last ) === count( $keys );
			if ( $usable ) {
				foreach ( $last as $v ) {
					if ( ! is_scalar( $v ) || ! preg_match( '/^-?\d+$/', (string) $v ) ) {
						$usable = false; // Not a whole number after all: read by position, in the same order.
					}
				}
			}
			if ( $usable ) {
				$range = ' LIMIT ' . $limit;
				$where = ( 1 === count( $keys ) )
					? ' WHERE ' . $quoted[0] . ' > ' . $last[0]
					: ' WHERE ( ' . $quoted[0] . ' > ' . $last[0] . ' OR ( ' . $quoted[0] . ' = ' . $last[0] . ' AND ' . $quoted[1] . ' > ' . $last[1] . ' ) )';
			} elseif ( null === $last ) {
				$range = ' LIMIT ' . $limit;
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- identifiers made safe above, key values checked to be whole numbers, limits cast to int; a backup has to read the live table.
		$rows = $wpdb->get_results( "SELECT * FROM `{$safe_table}`" . $where . $order . $range, ARRAY_A );

		if ( $wpdb->last_error ) {
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: 1: table name, 2: db error */
						__( 'Skipped table %1$s (database error): %2$s', 'dadsfam-backups' ),
						$safe_table,
						$wpdb->last_error
					),
					'warning'
				);
			}
			return $none; // Treat as finished so the backup continues with the rest.
		}
		if ( empty( $rows ) ) {
			return $none;
		}

		$chunk = $this->rows_to_sql( $safe_table, $rows, (array) $bits );
		file_put_contents( $file, $chunk, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- appends one batch to the dump; WP_Filesystem cannot append.

		$new_last = $last;
		if ( ! empty( $keys ) ) {
			$tail     = $rows[ count( $rows ) - 1 ];
			$new_last = array();
			foreach ( $keys as $k ) {
				$new_last[] = isset( $tail[ $k ] ) ? (string) $tail[ $k ] : '';
			}
		}
		return array(
			'rows'  => count( $rows ),
			'last'  => $new_last,
			'bytes' => strlen( $chunk ),
		);
	}

	/**
	 * Write the dump footer.
	 *
	 * @param string $file Target file.
	 */
	public function write_footer( $file ) {
		file_put_contents( $file, "\nSET FOREIGN_KEY_CHECKS=1;\n", FILE_APPEND );
	}

	/**
	 * Escape a single value for safe single-line SQL output.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function escape_value( $value ) {
		if ( null === $value ) {
			return 'NULL';
		}
		$value = (string) $value;
		$value = str_replace(
			array( '\\', "'", "\n", "\r", "\x00", "\x1a" ),
			array( '\\\\', "\\'", '\\n', '\\r', '\\0', '\\Z' ),
			$value
		);
		return "'" . $value . "'";
	}
}
