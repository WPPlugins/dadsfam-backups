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
		$header  = "-- DadsFam Backups SQL dump\n";
		$header .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$header .= '-- Host: ' . DB_HOST . " | DB: " . DB_NAME . "\n";
		$header .= '-- Site: ' . home_url() . "\n";
		$header .= '-- Table prefix: ' . $wpdb->prefix . "\n";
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

		// Column list.
		$columns = array_keys( $rows[0] );
		$col_sql = '`' . implode( '`, `', array_map(
			function ( $c ) {
				return str_replace( '`', '', $c );
			},
			$columns
		) ) . '`';

		$chunk    = '';
		$values   = array();
		$max_pack = 100; // Rows per INSERT statement.

		foreach ( $rows as $row ) {
			$vals = array();
			foreach ( $row as $value ) {
				$vals[] = $this->escape_value( $value );
			}
			$values[] = '(' . implode( ',', $vals ) . ')';

			if ( count( $values ) >= $max_pack ) {
				$chunk   .= 'INSERT INTO `' . $safe_table . '` (' . $col_sql . ') VALUES ' . implode( ',', $values ) . ";\n";
				$values   = array();
			}
		}
		if ( ! empty( $values ) ) {
			$chunk .= 'INSERT INTO `' . $safe_table . '` (' . $col_sql . ') VALUES ' . implode( ',', $values ) . ";\n";
		}

		file_put_contents( $file, $chunk, FILE_APPEND );
		return count( $rows );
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
