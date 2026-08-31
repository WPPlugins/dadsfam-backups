<?php
/**
 * DadsFam Backups — WordPress Abilities API integration.
 *
 * Registers the plugin's operations as WordPress abilities (WordPress 6.9+), so
 * an AI assistant connected through an MCP plugin such as WPVibe can operate the
 * plugin: check whether a backup is running, read health and history, list and
 * verify backups, start or cancel a backup, and read or change the schedule and
 * settings.
 *
 * Registration is fully gated behind function_exists( 'wp_register_ability' ), so
 * on WordPress versions without the Abilities API nothing is registered and the
 * plugin behaves exactly as before. Every ability requires the plugin's own
 * capability (`manage_options` by default, filterable via `dadsfam_backups_capability`).
 *
 * Restoring a backup is deliberately NOT exposed here. A restore overwrites the
 * live site and is not something an assistant should be able to trigger; it
 * stays a deliberate action behind the admin screens.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers DadsFam Backups abilities and their category.
 */
class DadsFam_Backups_Abilities {

	const CATEGORY = 'dadsfam-backups';

	/**
	 * Hook registration onto the Abilities API actions. Any other hook is
	 * silently discarded by the API, so these two are required.
	 */
	public static function init(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return; // Abilities API not available (WordPress < 6.9).
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Register the category all DadsFam Backups abilities belong to.
	 */
	public static function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'DadsFam Backups', 'dadsfam-backups' ),
				'description' => __( 'Check backup status and health, list and verify backups, start or cancel a backup, and manage the schedule.', 'dadsfam-backups' ),
			)
		);
	}

	/**
	 * Permission gate, honouring the plugin's own capability filter.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return current_user_can( DadsFam_Backups_Operations::capability() );
	}

	/**
	 * Register one ability with the shared defaults applied.
	 *
	 * @param string $name Ability suffix (without namespace).
	 * @param array  $args Ability arguments plus _readonly/_destructive/_idempotent/_instructions hints.
	 */
	private static function add( string $name, array $args ): void {
		$readonly    = ! empty( $args['_readonly'] );
		$destructive = ! empty( $args['_destructive'] );
		$idempotent  = ! empty( $args['_idempotent'] );
		$instr       = $args['_instructions'] ?? '';
		unset( $args['_readonly'], $args['_destructive'], $args['_idempotent'], $args['_instructions'] );

		$defaults = array(
			'category'            => self::CATEGORY,
			'permission_callback' => array( __CLASS__, 'can_manage' ),
			'output_schema'       => array( 'type' => 'object' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'     => $readonly,
					'destructive'  => $destructive,
					'idempotent'   => $idempotent,
					'instructions' => $instr,
				),
			),
		);

		wp_register_ability( 'dadsfam-backups/' . $name, array_merge( $defaults, $args ) );
	}

	/**
	 * Register every DadsFam Backups ability.
	 */
	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		self::add(
			'get-status',
			array(
				'label'            => __( 'Get backup status', 'dadsfam-backups' ),
				'description'      => __( 'Report whether a backup is running right now, how far along it is, and details of the most recent backup.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::get_status(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-health',
			array(
				'label'            => __( 'Check backup health', 'dadsfam-backups' ),
				'description'      => __( 'Run the environment checks: is the backup folder writable, is archive support present, is there enough disk space, is cron working. Use this first when backups are failing.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::get_health(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'list-backups',
			array(
				'label'            => __( 'List backups', 'dadsfam-backups' ),
				'description'      => __( 'List the backups stored on this site, newest first, with their size, date and what each one contains.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'per_page' => array( 'type' => 'integer' ),
						'page'     => array( 'type' => 'integer' ),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::list_backups( is_array( $input ) ? $input : array() ),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-backup',
			array(
				'label'            => __( 'Get a backup', 'dadsfam-backups' ),
				'description'      => __( 'Return the details of a single backup by its id.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array( 'type' => 'string' ),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::get_backup( is_array( $input ) ? $input : array() ),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'start-backup',
			array(
				'label'            => __( 'Start a backup', 'dadsfam-backups' ),
				'description'      => __( 'Start a backup now. Optionally choose which parts to include: database, plugins, themes, uploads, other wp-content, and WordPress core. Returns the new job so progress can be followed with get-status.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'components' => array(
							'type'        => 'object',
							'description' => 'Optional map of component name to true/false, e.g. {"database":true,"uploads":false}. Omit to use the saved settings.',
							'properties'  => array(
								'database' => array( 'type' => 'boolean' ),
								'plugins'  => array( 'type' => 'boolean' ),
								'themes'   => array( 'type' => 'boolean' ),
								'uploads'  => array( 'type' => 'boolean' ),
								'content'  => array( 'type' => 'boolean' ),
								'core'     => array( 'type' => 'boolean' ),
							),
						),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::start_backup( is_array( $input ) ? $input : array() ),
				'_instructions'    => 'This starts real work on the server and can take a while on a large site. Confirm with the user first, then follow progress with get-status rather than starting again.',
			)
		);

		self::add(
			'cancel-backup',
			array(
				'label'            => __( 'Cancel the running backup', 'dadsfam-backups' ),
				'description'      => __( 'Stop the backup that is currently running. Any partial archive is cleaned up. Backups already completed are not affected.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::cancel_backup(),
				'_destructive'     => true,
				'_instructions'    => 'This abandons the backup in progress. Confirm with the user before running.',
			)
		);

		self::add(
			'verify-backup',
			array(
				'label'            => __( 'Verify a backup', 'dadsfam-backups' ),
				'description'      => __( 'Check that a stored backup archive is present, readable and intact, so you know it would actually restore.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array( 'type' => 'string' ),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::verify_backup( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-history',
			array(
				'label'            => __( 'Get backup history', 'dadsfam-backups' ),
				'description'      => __( 'Return recent backup runs with their outcome, so you can see how often backups succeed or fail.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'per_page' => array( 'type' => 'integer' ),
						'page'     => array( 'type' => 'integer' ),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::get_history( is_array( $input ) ? $input : array() ),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-log',
			array(
				'label'            => __( 'Get the backup log', 'dadsfam-backups' ),
				'description'      => __( 'Return recent lines from the plugin\'s activity log. Useful for diagnosing why a backup failed.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'lines' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::get_log( is_array( $input ) ? $input : array() ),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-settings',
			array(
				'label'            => __( 'Get backup settings', 'dadsfam-backups' ),
				'description'      => __( 'Return the backup settings: which components are included, the schedule and next run, retention, exclusions, email notifications and download-link options.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::get_settings(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'update-settings',
			array(
				'label'            => __( 'Update backup settings', 'dadsfam-backups' ),
				'description'      => __( 'Change one or more backup settings, including the schedule, retention, exclusions, email notifications and performance tuning. Only the fields you pass are changed, and the schedule is rebuilt automatically when it moves.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'schedule_enabled'    => array( 'type' => 'boolean' ),
						'schedule_freq'       => array(
							'type' => 'string',
							'enum' => array( 'daily', 'weekly', 'monthly' ),
						),
						'schedule_time'       => array(
							'type'        => 'string',
							'description' => '24-hour HH:MM in the site timezone, e.g. "03:00".',
						),
						'retention'           => array( 'type' => 'integer' ),
						'exclusions'          => array( 'type' => 'string' ),
						'email_enabled'       => array( 'type' => 'boolean' ),
						'email_to'            => array( 'type' => 'string' ),
						'email_on'            => array(
							'type' => 'string',
							'enum' => array( 'all', 'fail' ),
						),
						'email_download_link' => array( 'type' => 'boolean' ),
						'dl_link_hours'       => array( 'type' => 'integer' ),
						'dl_link_single_use'  => array( 'type' => 'boolean' ),
						'tick_seconds'        => array( 'type' => 'integer' ),
						'tick_files'          => array( 'type' => 'integer' ),
						'tick_bytes'          => array( 'type' => 'integer' ),
						'db_batch'            => array( 'type' => 'integer' ),
						'components'          => array( 'type' => 'object' ),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::update_settings( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
				'_instructions'    => 'Confirm the values with the user before writing, especially the schedule and retention.',
			)
		);

		self::add(
			'list-destinations',
			array(
				'label'            => __( 'List off-site destinations', 'dadsfam-backups' ),
				'description'      => __( 'List the off-site destinations this site can send backups to, and whether each one is connected and switched on. No credentials or tokens are ever returned.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::list_destinations(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'upload-backup',
			array(
				'label'            => __( 'Send a backup off-site', 'dadsfam-backups' ),
				'description'      => __( 'Send an existing backup to the connected off-site destinations. It is queued and uploaded in the background; follow it with get-offsite-status rather than starting it again.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'string',
							'description' => 'The backup ID to send off-site.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::upload_backup( is_array( $input ) ? $input : array() ),
				'_instructions'    => 'Confirm which backup with the user first. Starting this twice for the same backup wastes bandwidth.',
			)
		);

		self::add(
			'get-offsite-status',
			array(
				'label'            => __( 'Get off-site upload status', 'dadsfam-backups' ),
				'description'      => __( 'Report how many backups are waiting to go off-site and how the current upload is progressing.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::offsite_status(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'list-restore-points',
			array(
				'label'            => __( 'List restore points', 'dadsfam-backups' ),
				'description'      => __( 'List every backup that could be restored — those on this site and those held off-site — in one list, showing which destinations hold each and whether it is already here.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'refresh' => array(
							'type'        => 'boolean',
							'description' => 'Contact each destination again instead of using the cached list.',
						),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::list_restore_points( is_array( $input ) ? $input : array() ),
				'_readonly'        => true,
				'_instructions'    => 'Set refresh to true only when a fresh check is wanted; it contacts every destination and is slower.',
			)
		);

		self::add(
			'pull-from-cloud',
			array(
				'label'            => __( 'Bring an off-site backup back', 'dadsfam-backups' ),
				'description'      => __( 'Download a backup from an off-site destination onto this site so it can be restored, resuming by itself if the connection drops. When it finishes it appears in the normal backups list. This does not restore anything on its own.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'destination' => array(
							'type'        => 'string',
							'description' => 'Destination key to download from, e.g. gdrive or onedrive.',
						),
						'file'        => array(
							'type'        => 'string',
							'description' => 'The backup file name at that destination.',
						),
						'passphrase'  => array(
							'type'        => 'string',
							'description' => 'Only for an encrypted backup. It is used on the server and never stored or returned.',
						),
					),
					'required'   => array( 'destination', 'file' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::pull_from_cloud( is_array( $input ) ? $input : array() ),
				'_instructions'    => 'Confirm which backup with the user, then follow progress with cloud-pull-status rather than starting again. This never restores anything — restoring stays a separate step the user takes.',
			)
		);

		self::add(
			'cloud-pull-status',
			array(
				'label'            => __( 'Cloud download status', 'dadsfam-backups' ),
				'description'      => __( 'Report how a cloud download is going, advancing it by one slice each time it is called. Call it repeatedly after starting a download until it reports done.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::cloud_pull_status(),
				'_instructions'    => 'Not read-only: each call moves the download forward.',
			)
		);

		/**
		 * Fires after the free backup abilities are registered, so the PRO
		 * add-on can register its own abilities in the same category.
		 */
		do_action( 'dadsfam_backups_register_abilities', self::CATEGORY );
	}
}
