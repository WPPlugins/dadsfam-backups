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
				'description'      => __( 'Return recent backup runs with their outcome, so you can see how often backups succeed or fail. Newest first, 20 at a time unless per_page says otherwise; total says how many are on record.', 'dadsfam-backups' ),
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
						'schedule_db_enabled' => array( 'type' => 'boolean' ),
						'schedule_db_freq'    => array(
							'type' => 'string',
							'enum' => array( 'daily', 'weekly' ),
						),
						'schedule_db_time'    => array(
							'type'        => 'string',
							'description' => '24-hour HH:MM in the site timezone.',
						),
						'admin_bar'           => array( 'type' => 'boolean' ),
						'email_weekly'        => array( 'type' => 'boolean' ),
						'perf_mode'           => array(
							'type'        => 'string',
							'enum'        => array( 'auto', 'gentle', 'custom' ),
							'description' => 'How hard a backup works the server: auto tunes itself, gentle goes easy, custom uses the step sizes exactly as set.',
						),
						'engine_classic'      => array(
							'type'        => 'boolean',
							'description' => 'Build archives with the classic ZipArchive builder instead of the append-only writer.',
						),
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
				'_instructions'    => 'When retention_in_use is false, the retention number is saved but not used: retention_rule says, in plain words, what decides what is kept there. Report that rule, not the number.',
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

		self::add(
			'delete-backup',
			array(
				'label'            => __( 'Delete a backup', 'dadsfam-backups' ),
				'description'      => __( 'Permanently delete one backup from this server. There is no undo. Ask which backup is meant, confirm it with list-backups, and only then call this with confirm set to true. If the backup is also held off-site, that copy is not touched.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array(
							'type'        => 'string',
							'description' => 'The backup ID, exactly as list-backups reports it.',
						),
						'confirm' => array(
							'type'        => 'boolean',
							'description' => 'Must be true. Set it only after the person has said which backup to delete.',
						),
					),
					'required'   => array( 'id', 'confirm' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::delete_backup( is_array( $input ) ? $input : array() ),
				'_destructive'     => true,
				'_instructions'    => 'Never guess the ID and never delete more than the person asked for. Deleting the only copy of a backup leaves the site less protected — say so if that is what is about to happen.',
			)
		);

		self::add(
			'get-download-link',
			array(
				'label'            => __( 'Get a download link for a backup', 'dadsfam-backups' ),
				'description'      => __( 'Create a private, time-limited link for downloading a backup to a computer. The link works without logging in, so it is only for the person who asked.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'    => array(
							'type'        => 'string',
							'description' => 'The backup ID, exactly as list-backups reports it.',
						),
						'hours' => array(
							'type'        => 'integer',
							'description' => 'How long the link should work for. Leave it out to use the site setting.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::get_download_link( is_array( $input ) ? $input : array() ),
				'_instructions'    => 'Anyone holding this link can download a full copy of the site. Give it only to the person who asked for it, and do not put it anywhere public.',
			)
		);

		self::add(
			'scan-for-backups',
			array(
				'label'            => __( 'Scan the server for backups', 'dadsfam-backups' ),
				'description'      => __( 'Look in the backups folder for DadsFam backup files that are not in the list — for example ones copied over from another site or left behind by a migration — and add them.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::scan_for_backups(),
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-storage-usage',
			array(
				'label'            => __( 'Check backup storage use', 'dadsfam-backups' ),
				'description'      => __( 'How many backups are stored, how much room they take, how much disk space is left, and how many copies are off-site. Use this when someone asks whether backups are filling up their hosting, or how many backups are held off-site.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'refresh' => array(
							'type'        => 'boolean',
							'description' => 'When the off-site list has not been read in the last fifteen minutes, ask the destinations for it. On by default. Set false for a quick answer that never touches the network.',
						),
					),
				),
				'execute_callback' => static fn( $input = null ) => DadsFam_Backups_Operations::get_storage_usage( is_array( $input ) ? $input : array() ),
				'_instructions'    => 'offsite_copies is null when the count could not be read; say it is unknown and give offsite_note, never report it as zero.',
				'_idempotent'      => true,
			)
		);

		self::add(
			'preview-restore',
			array(
				'label'            => __( 'Preview what a restore would change', 'dadsfam-backups' ),
				'description'      => __( 'Before restoring, find out what would be lost or changed: orders, posts, comments and accounts added since the backup was made, and plugin or WordPress versions that would change. Nothing is changed.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'       => array(
							'type'        => 'string',
							'description' => 'The backup ID, exactly as list-backups reports it.',
						),
						'database' => array( 'type' => 'boolean' ),
						'plugins'  => array( 'type' => 'boolean' ),
						'themes'   => array( 'type' => 'boolean' ),
						'uploads'  => array( 'type' => 'boolean' ),
						'content'  => array( 'type' => 'boolean' ),
						'core'     => array( 'type' => 'boolean' ),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::preview_restore( is_array( $input ) ? $input : array() ),
				'_readonly'        => true,
				'_idempotent'      => true,
				'_instructions'    => 'Give the person the lines verbatim; they are written for non-technical readers. Parts left out default to everything the backup contains.',
			)
		);

		self::add(
			'browse-backup',
			array(
				'label'            => __( 'Look inside a backup', 'dadsfam-backups' ),
				'description'      => __( 'List the files and folders in one folder of a backup, with sizes, to check whether a file is in it. Nothing is changed.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array(
							'type'        => 'string',
							'description' => 'The backup ID, exactly as list-backups reports it.',
						),
						'path' => array(
							'type'        => 'string',
							'description' => 'Folder relative to the WordPress root, e.g. "wp-content/uploads/2026". Empty for the top.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::browse_backup( is_array( $input ) ? $input : array() ),
				'_readonly'        => true,
				'_idempotent'      => true,
				'_instructions'    => 'To put a file back, the person uses the Browse button on the Backups screen; putting files back is not available to assistants.',
			)
		);

		self::add(
			'update-backup',
			array(
				'label'            => __( 'Pin a backup or add a note', 'dadsfam-backups' ),
				'description'      => __( 'Pin a backup so it is kept on this server until unpinned (retention and clean-up skip it), and/or give it a short note such as "Before the redesign".', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'     => array(
							'type'        => 'string',
							'description' => 'The backup ID, exactly as list-backups reports it.',
						),
						'pinned' => array( 'type' => 'boolean' ),
						'note'   => array(
							'type'        => 'string',
							'description' => 'Up to 120 characters. An empty string removes the note.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::update_backup( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
			)
		);

		self::add(
			'check-privacy',
			array(
				'label'            => __( 'Check the backups folder is private', 'dadsfam-backups' ),
				'description'      => __( 'Whether the backups folder can be downloaded from the internet. Uses the last result unless refresh is true, which places a harmless test file, tries to fetch it over the web and deletes it.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'refresh' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback' => static fn( $input = null ) => DadsFam_Backups_Operations::check_privacy( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
				'_instructions'    => 'If status is exposed, give the person fix.text and fix.snippet so they can send it to their host.',
			)
		);

		self::add(
			'get-schedule',
			array(
				'label'            => __( 'Get the backup schedule', 'dadsfam-backups' ),
				'description'      => __( 'Whether automatic backups are on, how often they run, what time, when the next one is due, and whether its cron event actually exists.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::get_schedule(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'fix-schedule',
			array(
				'label'            => __( 'Rebuild the backup schedule', 'dadsfam-backups' ),
				'description'      => __( 'Book the next automatic backup again when its cron event has gone missing — which is what has usually happened when scheduled backups quietly stop. Settings are not changed.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::fix_schedule(),
				'_idempotent'      => true,
				'_instructions'    => 'Check get-schedule first: if cron_ok is already true there is nothing to fix.',
			)
		);

		self::add(
			'clear-log',
			array(
				'label'            => __( 'Clear the activity log', 'dadsfam-backups' ),
				'description'      => __( 'Empty the plugin activity log. The backups themselves are not affected, but the record of what happened is gone.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::clear_log(),
				'_destructive'     => true,
				'_instructions'    => 'If someone is diagnosing a failure, read the log with get-log before clearing it.',
			)
		);

		self::add(
			'send-test-email',
			array(
				'label'            => __( 'Send a test notification email', 'dadsfam-backups' ),
				'description'      => __( 'Send the backup notification email to whoever is set to receive it, to prove the site can send mail at all. Useful when someone says they never get backup emails.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::send_test_email(),
			)
		);

		self::add(
			'test-destination',
			array(
				'label'            => __( 'Test an off-site destination', 'dadsfam-backups' ),
				'description'      => __( 'Check that an off-site destination is still reachable and writable with its saved settings. Run this when uploads start failing, before changing anything.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'destination' => array(
							'type'        => 'string',
							'description' => 'Destination key, e.g. gdrive or onedrive. list-destinations gives the ones set up here.',
						),
					),
					'required'   => array( 'destination' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::test_destination( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
			)
		);

		self::add(
			'list-remote-backups',
			array(
				'label'            => __( 'List what is stored off-site', 'dadsfam-backups' ),
				'description'      => __( 'What is actually sitting at each off-site destination right now, with sizes and dates. Set refresh to true only when a fresh check is wanted; it contacts every destination and is slower.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'refresh' => array(
							'type'        => 'boolean',
							'description' => 'Contact each destination instead of using the last check.',
						),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::list_remote_backups( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-upload-queue',
			array(
				'label'            => __( 'Get the off-site upload queue', 'dadsfam-backups' ),
				'description'      => __( 'Which backups are still waiting to go off-site, how many attempts each has had, and how the current upload is progressing.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::get_upload_queue(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'cancel-offsite-upload',
			array(
				'label'            => __( 'Stop off-site uploading', 'dadsfam-backups' ),
				'description'      => __( 'Stop the upload that is running and clear anything still queued. The backups on this server are untouched, and nothing already uploaded is removed.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::cancel_offsite_upload(),
				'_instructions'    => 'A slow upload is not a stuck one — large backups take a long time on shared hosting. Check get-upload-queue before stopping anything.',
			)
		);

		self::add(
			'cancel-cloud-pull',
			array(
				'label'            => __( 'Stop a cloud download', 'dadsfam-backups' ),
				'description'      => __( 'Stop a backup that is being downloaded from off-site storage. What has already been fetched is discarded; the copy in the cloud is untouched.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::cancel_cloud_pull(),
			)
		);

		self::add(
			'update-destination',
			array(
				'label'            => __( 'Change an off-site destination', 'dadsfam-backups' ),
				'description'      => __( 'Change how one off-site destination behaves: switch it on or off, set how many copies it keeps, and set the folder or path backups go into. Credentials are never set here — connecting a destination stays a deliberate action on the Off-site screen.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'destination' => array(
							'type'        => 'string',
							'description' => 'Which destination: gdrive, onedrive, or one added by an add-on (s3, ftp, sftp). Use list-destinations to see what this site has.',
						),
						'enabled'     => array(
							'type'        => 'boolean',
							'description' => 'Whether backups are sent here. Switching on requires the destination to already be connected.',
						),
						'retention'   => array(
							'type'        => 'integer',
							'description' => 'How many backups to keep at this destination. 0 keeps everything.',
						),
						'folder'      => array(
							'type'        => 'string',
							'description' => 'Folder name at the destination (Google Drive, OneDrive).',
						),
						'prefix'      => array(
							'type'        => 'string',
							'description' => 'Key prefix within the bucket (S3).',
						),
						'path'        => array(
							'type'        => 'string',
							'description' => 'Remote directory (FTP, SFTP).',
						),
					),
					'required'   => array( 'destination' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::update_destination( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
				'_instructions'    => 'Read the current values with list-destinations first and say what is changing. Lowering retention means older copies are removed from that destination on the next upload, unless the result carries a note: then another rule decides what is kept there and the number is not used for now.',
			)
		);

		self::add(
			'update-offsite-settings',
			array(
				'label'            => __( 'Change off-site behaviour', 'dadsfam-backups' ),
				'description'      => __( 'Change the off-site settings that are not tied to one destination — currently whether an archive is removed from this server once it is safely uploaded.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'delete_local_after_upload' => array(
							'type'        => 'boolean',
							'description' => 'Remove the local archive once it has uploaded. Keeps hosting disk use down; the off-site copy becomes the only copy.',
						),
					),
					'required'   => array( 'delete_local_after_upload' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::update_offsite_settings( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
			)
		);

		self::add(
			'prune-destination',
			array(
				'label'            => __( 'Apply retention off-site now', 'dadsfam-backups' ),
				'description'      => __( 'Enforce a destination\'s retention immediately, deleting the oldest copies beyond the limit, instead of waiting for the next upload to do it. Backups on this server are not touched.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'destination' => array(
							'type'        => 'string',
							'description' => 'Which destination to prune.',
						),
						'keep'        => array(
							'type'        => 'integer',
							'description' => 'Override how many to keep for this run only. Defaults to the destination\'s own retention.',
						),
						'confirm'     => array(
							'type'        => 'boolean',
							'description' => 'Must be true. Deleted copies cannot be recovered.',
						),
					),
					'required'   => array( 'destination', 'confirm' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::prune_destination( is_array( $input ) ? $input : array() ),
				'_destructive'     => true,
				'_instructions'    => 'Show what is stored there with list-remote-backups first and say how many would go, then ask before setting confirm. If list-destinations shows retention_in_use false for this destination, pruning applies retention_rule instead of a number, and keep is ignored.',
			)
		);

		self::add(
			'prune-local-backups',
			array(
				'label'            => __( 'Apply retention on this server now', 'dadsfam-backups' ),
				'description'      => __( 'Enforce the local retention limit immediately, deleting the oldest backups on this server beyond the limit. Copies held off-site are not touched.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'keep'    => array(
							'type'        => 'integer',
							'description' => 'Override how many to keep for this run only. Defaults to the retention setting.',
						),
						'confirm' => array(
							'type'        => 'boolean',
							'description' => 'Must be true. Deleted backups cannot be recovered.',
						),
					),
					'required'   => array( 'confirm' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::prune_local_backups( is_array( $input ) ? $input : array() ),
				'_destructive'     => true,
				'_instructions'    => 'List the backups first and say which would go. A backup that has not reached its destination yet is the only copy — check get-upload-queue before pruning.',
			)
		);

		self::add(
			'disconnect-destination',
			array(
				'label'            => __( 'Disconnect an off-site destination', 'dadsfam-backups' ),
				'description'      => __( 'Forget the stored connection for a destination and stop sending backups there. Everything already uploaded stays exactly where it is; reconnecting has to be authorised by hand.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'destination' => array(
							'type'        => 'string',
							'description' => 'Which destination to disconnect.',
						),
						'confirm'     => array(
							'type'        => 'boolean',
							'description' => 'Must be true. The connection has to be set up again by hand afterwards.',
						),
					),
					'required'   => array( 'destination', 'confirm' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::disconnect_destination( is_array( $input ) ? $input : array() ),
				'_destructive'     => true,
				'_instructions'    => 'If the aim is only to stop uploads for now, update-destination with enabled false does that and keeps the connection. Offer that first.',
			)
		);

		self::add(
			'retry-failed-uploads',
			array(
				'label'            => __( 'Retry off-site uploads', 'dadsfam-backups' ),
				'description'      => __( 'Clear the waiting period that follows a failed upload and start the uploader again straight away. Use after fixing whatever the destination was unhappy about.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::retry_failed_uploads(),
				'_idempotent'      => true,
				'_instructions'    => 'Find out why it failed first with get-log and test-destination — retrying a wrong password just fails again.',
			)
		);

		self::add(
			'export-settings',
			array(
				'label'            => __( 'Export the backup configuration', 'dadsfam-backups' ),
				'description'      => __( 'Return this site\'s backup configuration — schedule, what is included, retention, exclusions, notifications and per-destination settings — in a form that can be applied to another site. No credentials, tokens or passphrases are included.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::export_settings(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'import-settings',
			array(
				'label'            => __( 'Apply a backup configuration', 'dadsfam-backups' ),
				'description'      => __( 'Apply a configuration produced by export-settings to this site, so a fleet of sites can be set up the same way. A destination is only reconfigured if this site already has it connected, so this can never switch on storage that was never authorised here.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'settings'     => array(
							'type'        => 'object',
							'description' => 'The settings block from an export.',
						),
						'destinations' => array(
							'type'        => 'object',
							'description' => 'The destinations block from an export, keyed by destination.',
						),
					),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Operations::import_settings( is_array( $input ) ? $input : array() ),
				'_idempotent'      => true,
				'_instructions'    => 'Say what will change on this site before applying it, and report anything that was skipped rather than treating a partial apply as a clean one.',
			)
		);

		self::add(
			'get-system-report',
			array(
				'label'            => __( 'Get the support report', 'dadsfam-backups' ),
				'description'      => __( 'The environment line the Get help screen shows, plus versions, health, schedule and storage in one call. This is what to gather before reporting a problem.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => DadsFam_Backups_Operations::get_system_report(),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'get-insights',
			array(
				'label'            => __( 'What Autopilot has learned and noticed', 'dadsfam-backups' ),
				'description'      => __( 'What is normal for this site (how long a backup takes, its size, how often backups run, how fast each destination is), anything about the newest backup that is not normal, and what Autopilot has put right by itself. Worked out on the site from its own backup history.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => array(
					'model'    => DadsFam_Backups_Brain::instance()->model(),
					'insights' => array_map(
						static fn( $i ) => array(
							'tone'  => $i[0],
							'title' => $i[1],
							'text'  => $i[2],
						),
						DadsFam_Backups_Brain::instance()->insights()
					),
					'repairs'  => DadsFam_Backups_Doctor::log( 10 ),
					'switches' => DadsFam_Backups_Brain::prefs(),
				),
				'_readonly'        => true,
				'_idempotent'      => true,
			)
		);

		self::add(
			'run-self-check',
			array(
				'label'            => __( 'Have Autopilot look the site over now', 'dadsfam-backups' ),
				'description'      => __( 'Run the hourly look-over immediately: is the schedule booked, is a backup overdue, is the backups folder private, are leftovers taking up room, is there room for the next backup, was the newest backup normal, is each destination taking copies. Safe repairs are applied when repairs are switched on, and each result says whether it was fine, put right, or needs a person.', 'dadsfam-backups' ),
				'execute_callback' => static fn() => array(
					'repairs_on' => DadsFam_Backups_Doctor::may_fix(),
					'results'    => DadsFam_Backups_Doctor::run( 'asked' ),
				),
				'_instructions'    => 'A result with state needs_you cannot be repaired automatically: relay its text to the person as it is.',
			)
		);

		self::add(
			'ask',
			array(
				'label'            => __( 'Ask Autopilot a question', 'dadsfam-backups' ),
				'description'      => __( 'Ask a question about this site\'s backups in plain English and get the answer the site\'s own Autopilot would give on screen, written from live figures. If it is not sure it returns the nearest subjects instead of guessing.', 'dadsfam-backups' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'question' => array( 'type' => 'string' ),
					),
					'required'   => array( 'question' ),
				),
				'execute_callback' => static fn( $input ) => DadsFam_Backups_Assistant::ask( isset( $input['question'] ) ? (string) $input['question'] : '' ),
				'_idempotent'      => true,
			)
		);

		/**
		 * Fires after the free backup abilities are registered, so the PRO
		 * add-on can register its own abilities in the same category.
		 */
		do_action( 'dadsfam_backups_register_abilities', self::CATEGORY );
	}
}
