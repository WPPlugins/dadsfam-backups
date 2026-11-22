<?php
/**
 * WP-CLI commands: run, list and verify backups from the command line.
 *
 * `wp dadsfam-backups backup` is the most dependable way to drive backups from real
 * server cron (it doesn't rely on site visits like WP-Cron does):
 *
 *     0 3 * * * cd /path/to/site && wp dadsfam-backups backup --quiet
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {

	class DadsFam_Backups_CLI {

		/**
		 * Run a full backup now and wait for it to finish.
		 *
		 * ## EXAMPLES
		 *
		 *     wp dadsfam-backups backup
		 *
		 * @param array $args       Positional args.
		 * @param array $assoc_args Assoc args.
		 */
		public function backup( $args, $assoc_args ) {
			$engine = DadsFam_Backups_Engine::instance();
			if ( $engine->is_running() ) {
				WP_CLI::error( 'A backup is already in progress.' );
			}
			$job = $engine->start( 'manual' );
			if ( is_wp_error( $job ) ) {
				WP_CLI::error( $job->get_error_message() );
			}

			$last_stage = '';
			$guard      = 0;
			do {
				$state = $engine->tick();
				$guard++;
				$stage = isset( $state['stage'] ) ? (string) $state['stage'] : '';
				if ( $stage !== $last_stage && '' !== $stage ) {
					WP_CLI::log( '  -> ' . $stage . ( isset( $state['message'] ) ? ' — ' . $state['message'] : '' ) );
					$last_stage = $stage;
				}
				if ( 'error' === $stage || ! empty( $state['error'] ) ) {
					WP_CLI::error( isset( $state['message'] ) ? $state['message'] : 'Backup failed.' );
				}
			} while ( empty( $state['done'] ) && $guard < 200000 );

			if ( empty( $state['done'] ) ) {
				WP_CLI::error( 'Backup did not finish (tick guard reached).' );
			}
			WP_CLI::success( isset( $state['message'] ) ? $state['message'] : 'Backup complete.' );
		}

		/**
		 * List backups stored on this server.
		 *
		 * ## EXAMPLES
		 *
		 *     wp dadsfam-backups list
		 *
		 * @param array $args       Positional args.
		 * @param array $assoc_args Assoc args.
		 */
		public function list( $args, $assoc_args ) { // phpcs:ignore Universal.NamingConventions -- reserved-word method names are valid in PHP 7+.
			$rows = array();
			foreach ( DadsFam_Backups_Filesystem::instance()->list_backups() as $id => $meta ) {
				$rows[] = array(
					'id'      => $id,
					'created' => isset( $meta['created'] ) ? gmdate( 'Y-m-d H:i:s', (int) $meta['created'] ) : '—',
					'type'    => isset( $meta['type'] ) ? $meta['type'] : '—',
					'size'    => DadsFam_Backups_Filesystem::human_size( isset( $meta['size'] ) ? $meta['size'] : 0 ),
					'files'   => isset( $meta['file_count'] ) ? (int) $meta['file_count'] : 0,
					'db_rows' => isset( $meta['db_rows'] ) ? (int) $meta['db_rows'] : 0,
				);
			}
			if ( empty( $rows ) ) {
				WP_CLI::log( 'No backups found.' );
				return;
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'created', 'type', 'size', 'files', 'db_rows' ) );
		}

		/**
		 * Verify a backup's integrity (structure + SHA-256 checksum).
		 *
		 * ## OPTIONS
		 *
		 * <id>
		 * : The backup ID (see `wp dadsfam-backups list`).
		 *
		 * ## EXAMPLES
		 *
		 *     wp dadsfam-backups verify dfb_20260701_154346_a3d0b3e0
		 *
		 * @param array $args       Positional args.
		 * @param array $assoc_args Assoc args.
		 */
		public function verify( $args, $assoc_args ) {
			$id = isset( $args[0] ) ? (string) $args[0] : '';
			if ( '' === $id ) {
				WP_CLI::error( 'Please provide a backup ID (see `wp dadsfam-backups list`).' );
			}
			$result = DadsFam_Backups_Filesystem::instance()->verify_backup( $id );
			foreach ( $result['checks'] as $c ) {
				WP_CLI::log( ( $c['pass'] ? '  [ok]   ' : '  [FAIL] ' ) . $c['label'] . ( $c['note'] ? ' — ' . $c['note'] : '' ) );
			}
			if ( $result['ok'] ) {
				DadsFam_Backups_Logger::log( sprintf( 'Backup %s passed verification (archive intact).', $id ), 'success' );
				WP_CLI::success( 'Backup verified — everything checks out.' );
			} else {
				DadsFam_Backups_Logger::log( sprintf( 'Backup %s FAILED verification.', $id ), 'error' );
				WP_CLI::error( 'Backup FAILED verification.' );
			}
		}
	}

	WP_CLI::add_command( 'dadsfam-backups', 'DadsFam_Backups_CLI' );
}
