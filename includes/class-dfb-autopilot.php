<?php
/**
 * Autopilot — its screens, and the requests they make.
 *
 * The learning is in DadsFam_Backups_Brain, the repairs in
 * DadsFam_Backups_Doctor and the answers in DadsFam_Backups_Assistant. This
 * class puts them on the Home screen and on Help & tools → Autopilot.
 *
 * @package DadsFam_Backups
 * @since   2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Autopilot's screens.
 */
class DadsFam_Backups_Autopilot {

	/**
	 * Hook everything in.
	 */
	public static function hooks() {
		DadsFam_Backups_Brain::hooks();
		DadsFam_Backups_Doctor::hooks();

		add_action( 'dadsfam_backups_dashboard_after_stats', array( __CLASS__, 'card' ), 5 );
		add_filter( 'dadsfam_backups_help_views', array( __CLASS__, 'add_view' ) );
		add_action( 'dadsfam_backups_help_view_autopilot', array( __CLASS__, 'view' ) );
		add_action( 'dadsfam_backups_admin_assets', array( __CLASS__, 'assets' ) );

		foreach ( array( 'ask', 'teach', 'check', 'switch', 'forget' ) as $what ) {
			add_action( 'wp_ajax_dadsfam_backups_autopilot_' . $what, array( __CLASS__, 'ajax_' . $what ) );
		}
	}

	/**
	 * Script and words for the plugin's screens. The look-over also runs
	 * here when it has not run for an hour, after the page has been sent, so
	 * a site whose scheduler is not working is still looked after whenever
	 * its owner opens these screens.
	 */
	public static function assets() {
		wp_enqueue_script( 'dadsfam-backups-autopilot', DADSFAM_BACKUPS_URL . 'assets/js/autopilot.js', array( 'dadsfam-backups-ui' ), DADSFAM_BACKUPS_VERSION, true );
		wp_localize_script(
			'dadsfam-backups-autopilot',
			'DadsFamBackupsAutopilot',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'dadsfam_backups_admin' ),
				'i18n'    => array(
					'thinking' => __( 'Looking that up…', 'dadsfam-backups' ),
					'helpful'  => __( 'Was that the right answer?', 'dadsfam-backups' ),
					'yes'      => __( 'Yes', 'dadsfam-backups' ),
					'no'       => __( 'No', 'dadsfam-backups' ),
					'thanks'   => __( 'Thanks — it has learned from that.', 'dadsfam-backups' ),
					'sorry'    => __( 'Noted — it will weigh those words differently next time. Try asking another way, or pick an example.', 'dadsfam-backups' ),
					'failed'   => __( 'That did not go through. Reload the page and try again.', 'dadsfam-backups' ),
					'checking' => __( 'Checking…', 'dadsfam-backups' ),
					'forget'   => __( 'Forget everything Autopilot has learned about this site? It starts again from the next backup. No backup and no setting is touched.', 'dadsfam-backups' ),
					'states'   => array(
						'ok'        => __( 'Fine', 'dadsfam-backups' ),
						'fixed'     => __( 'Put right', 'dadsfam-backups' ),
						'needs_you' => __( 'Needs you', 'dadsfam-backups' ),
						'note'      => __( 'Worth knowing', 'dadsfam-backups' ),
					),
				),
			)
		);

		$last = DadsFam_Backups_Doctor::last();
		if ( ( time() - $last['t'] ) > HOUR_IN_SECONDS && ! wp_doing_ajax() ) {
			add_action( 'shutdown', array( 'DadsFam_Backups_Doctor', 'hourly' ), 20, 0 );
		}
	}

	/**
	 * Add the Autopilot view to Help & tools, straight after Health check.
	 *
	 * @param array $views slug => array( label, dashicon ).
	 * @return array
	 */
	public static function add_view( $views ) {
		$out = array();
		foreach ( (array) $views as $slug => $info ) {
			$out[ $slug ] = $info;
			if ( 'health' === $slug ) {
				$out['autopilot'] = array( __( 'Autopilot', 'dadsfam-backups' ), 'dashicons-lightbulb' );
			}
		}
		if ( ! isset( $out['autopilot'] ) ) {
			$out['autopilot'] = array( __( 'Autopilot', 'dadsfam-backups' ), 'dashicons-lightbulb' );
		}
		return $out;
	}

	/* ----------------------------------------------------------------- */
	/* Pieces both screens use                                           */
	/* ----------------------------------------------------------------- */

	/**
	 * One finding.
	 *
	 * @param string $tone  good|info|warn|bad.
	 * @param string $title Title.
	 * @param string $text  Text.
	 */
	private static function finding( $tone, $title, $text ) {
		?>
		<li class="dfb-ap-line is-<?php echo esc_attr( $tone ); ?>">
			<span class="dfb-ap-dot" aria-hidden="true"></span>
			<span class="dfb-ap-words"><strong><?php echo esc_html( $title ); ?></strong><span><?php echo esc_html( $text ); ?></span></span>
		</li>
		<?php
	}

	/**
	 * The question box.
	 *
	 * @param string $id Suffix that keeps ids unique when the box is on a page twice.
	 */
	private static function ask_box( $id ) {
		$subjects = DadsFam_Backups_Assistant::subjects();
		$examples = array( 'safe', 'failed', 'restore', 'space' );
		?>
		<form class="dfb-ap-ask" data-dfb-ask autocomplete="off">
			<label class="dfb-ap-ask-label" for="dfb-ap-q-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Ask about this site\'s backups', 'dadsfam-backups' ); ?></label>
			<div class="dfb-ap-ask-row">
				<input type="text" id="dfb-ap-q-<?php echo esc_attr( $id ); ?>" class="dfb-ap-q" maxlength="160" placeholder="<?php esc_attr_e( 'For example: why did my backup fail?', 'dadsfam-backups' ); ?>" />
				<button type="submit" class="dfb-btn dfb-btn-primary"><?php esc_html_e( 'Ask', 'dadsfam-backups' ); ?></button>
			</div>
			<div class="dfb-ap-chips" role="group" aria-label="<?php esc_attr_e( 'Example questions', 'dadsfam-backups' ); ?>">
				<?php foreach ( $examples as $key ) : ?>
					<button type="button" class="dfb-ap-chip" data-dfb-pick="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $subjects[ $key ][0] ); ?></button>
				<?php endforeach; ?>
			</div>
			<div class="dfb-ap-answer" data-dfb-answer hidden aria-live="polite"></div>
		</form>
		<?php
	}

	/**
	 * The newest repair, as one line; empty if there has been none.
	 *
	 * @return string
	 */
	private static function newest_repair() {
		$log = DadsFam_Backups_Doctor::log( 1 );
		if ( empty( $log ) ) {
			return '';
		}
		/* translators: 1: what Autopilot did, 2: length of time, e.g. "3 hours" */
		return sprintf( __( 'Put right by itself: %1$s (%2$s ago)', 'dadsfam-backups' ), $log[0]['m'], DadsFam_Backups_Brain::span( max( 1, time() - (int) $log[0]['t'] ) ) );
	}

	/* ----------------------------------------------------------------- */
	/* Home                                                              */
	/* ----------------------------------------------------------------- */

	/**
	 * The card on the Home screen.
	 */
	public static function card() {
		$brain    = DadsFam_Backups_Brain::instance();
		$prefs    = DadsFam_Backups_Brain::prefs();
		$insights = array_slice( $brain->insights(), 0, 3 );
		$repair   = self::newest_repair();
		$model    = $brain->model();
		?>
		<section class="dfb-card dfb-ap" id="dfb-autopilot" aria-label="<?php esc_attr_e( 'Autopilot', 'dadsfam-backups' ); ?>">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span> <?php esc_html_e( 'Autopilot', 'dadsfam-backups' ); ?> <span class="dfb-ap-tag"><?php esc_html_e( 'Runs on this server. Sends nothing anywhere.', 'dadsfam-backups' ); ?></span></h2>
				<a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="<?php echo esc_url( DadsFam_Backups_Assistant::url( 'help', 'autopilot' ) ); ?>"><?php esc_html_e( 'Everything it knows', 'dadsfam-backups' ); ?></a>
			</div>
			<div class="dfb-ap-cols">
				<div class="dfb-ap-col">
					<ul class="dfb-ap-lines">
						<?php
						foreach ( $insights as $insight ) {
							self::finding( $insight[0], $insight[1], $insight[2] );
						}
						?>
					</ul>
					<p class="dfb-ap-foot">
						<?php
						if ( '' !== $repair ) {
							echo esc_html( $repair );
						} elseif ( $prefs['fix'] ) {
							esc_html_e( 'It looks the site over every hour and puts right what it safely can. Nothing has needed it so far.', 'dadsfam-backups' );
						} else {
							esc_html_e( 'Repairs are switched off: it watches and tells you, and changes nothing.', 'dadsfam-backups' );
						}
						if ( $model['runs'] > 0 ) {
							echo ' ';
							/* translators: %d: number of backups */
							echo esc_html( sprintf( _n( 'Learning from %d backup.', 'Learning from %d backups.', (int) $model['runs'], 'dadsfam-backups' ), (int) $model['runs'] ) );
						}
						?>
					</p>
				</div>
				<div class="dfb-ap-col">
					<?php self::ask_box( 'home' ); ?>
				</div>
			</div>
		</section>
		<?php
	}

	/* ----------------------------------------------------------------- */
	/* Help & tools → Autopilot                                          */
	/* ----------------------------------------------------------------- */

	/**
	 * Whether WordPress is set to keep this plugin up to date by itself.
	 *
	 * @return bool
	 */
	public static function updates_itself() {
		$list = (array) get_site_option( 'auto_update_plugins', array() );
		return in_array( plugin_basename( DADSFAM_BACKUPS_PATH . 'dadsfam-backups.php' ), $list, true );
	}

	/**
	 * The results of a look-over, as a list.
	 *
	 * @param array $results Result lines.
	 */
	private static function results( array $results ) {
		$states = array(
			'ok'        => array( 'good', __( 'Fine', 'dadsfam-backups' ) ),
			'fixed'     => array( 'good', __( 'Put right', 'dadsfam-backups' ) ),
			'needs_you' => array( 'warn', __( 'Needs you', 'dadsfam-backups' ) ),
			'note'      => array( 'info', __( 'Worth knowing', 'dadsfam-backups' ) ),
		);
		// What needs the owner comes first.
		usort(
			$results,
			static function ( $a, $b ) {
				$order = array(
					'needs_you' => 0,
					'fixed'     => 1,
					'note'      => 2,
					'ok'        => 3,
				);
				return ( isset( $order[ $a['state'] ] ) ? $order[ $a['state'] ] : 4 ) - ( isset( $order[ $b['state'] ] ) ? $order[ $b['state'] ] : 4 );
			}
		);
		foreach ( $results as $r ) {
			$state = isset( $states[ $r['state'] ] ) ? $states[ $r['state'] ] : $states['note'];
			?>
			<li class="dfb-ap-line is-<?php echo esc_attr( $state[0] ); ?>" data-dfb-state="<?php echo esc_attr( $r['state'] ); ?>">
				<span class="dfb-ap-dot" aria-hidden="true"></span>
				<span class="dfb-ap-words"><strong><?php echo esc_html( $r['title'] ); ?></strong><span><?php echo esc_html( $r['text'] ); ?></span></span>
				<span class="dfb-ap-state"><?php echo esc_html( $state[1] ); ?></span>
			</li>
			<?php
		}
	}

	/**
	 * A switch.
	 *
	 * @param string $key   Which.
	 * @param bool   $on    Its state.
	 * @param string $label Label.
	 * @param string $help  One line under it.
	 */
	private static function a_switch( $key, $on, $label, $help ) {
		?>
		<div class="dfb-ap-switch">
			<label class="dfb-switch">
				<input type="checkbox" data-dfb-ap-switch="<?php echo esc_attr( $key ); ?>" <?php checked( $on ); ?> aria-label="<?php echo esc_attr( $label ); ?>" />
				<span class="dfb-slider"></span>
			</label>
			<span class="dfb-ap-switch-words"><strong><?php echo esc_html( $label ); ?></strong><span><?php echo esc_html( $help ); ?></span></span>
		</div>
		<?php
	}

	/**
	 * The Autopilot view.
	 */
	public static function view() {
		$brain    = DadsFam_Backups_Brain::instance();
		$prefs    = DadsFam_Backups_Brain::prefs();
		$model    = $brain->model();
		$last     = DadsFam_Backups_Doctor::last();
		$results  = empty( $last['results'] ) ? DadsFam_Backups_Doctor::run( 'asked' ) : $last['results'];
		$checked  = empty( $last['t'] ) ? time() : $last['t'];
		$repairs  = DadsFam_Backups_Doctor::log( 10 );
		$misses   = DadsFam_Backups_Assistant::misses();
		$taught   = DadsFam_Backups_Assistant::taught();
		$subjects = DadsFam_Backups_Assistant::subjects();
		?>
		<section class="dfb-card dfb-ap dfb-ap-full" id="dfb-autopilot" aria-label="<?php esc_attr_e( 'Autopilot', 'dadsfam-backups' ); ?>">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span> <?php esc_html_e( 'Autopilot', 'dadsfam-backups' ); ?> <span class="dfb-ap-tag"><?php esc_html_e( 'Runs on this server. Sends nothing anywhere.', 'dadsfam-backups' ); ?></span></h2>
			</div>
			<p class="dfb-ap-intro"><?php esc_html_e( 'The plugin looking after itself. It learns what a normal backup of this site looks like, speaks up when one does not, repairs a short list of known faults without being asked, and answers questions about your backups in plain English.', 'dadsfam-backups' ); ?></p>

			<div class="dfb-ap-switches">
				<?php
				self::a_switch( 'learn', $prefs['learn'], __( 'Learn from every backup', 'dadsfam-backups' ), __( 'Keeps a few figures about each backup and upload: how long, how big, how many files. Kept in this site\'s own database.', 'dadsfam-backups' ) );
				self::a_switch( 'fix', $prefs['fix'], __( 'Put things right by itself', 'dadsfam-backups' ), __( 'Books a schedule that has lost its booking, makes up a missed backup, clears leftovers, and tries a failed backup once more. It never deletes a backup and never restores anything.', 'dadsfam-backups' ) );
				if ( current_user_can( 'update_plugins' ) ) {
					self::a_switch( 'update', self::updates_itself(), __( 'Keep this plugin up to date by itself', 'dadsfam-backups' ), __( 'Lets WordPress install new versions of DadsFam Backups from WordPress.org as they come out. This is WordPress\'s own switch, the same one as on the Plugins screen.', 'dadsfam-backups' ) );
				}
				?>
			</div>
		</section>

		<div class="dfb-cols">
			<section class="dfb-card dfb-ap" aria-label="<?php esc_attr_e( 'What it has noticed', 'dadsfam-backups' ); ?>">
				<div class="dfb-card-head">
					<h2><span class="dashicons dashicons-visibility" aria-hidden="true"></span> <?php esc_html_e( 'What it has noticed', 'dadsfam-backups' ); ?></h2>
				</div>
				<ul class="dfb-ap-lines">
					<?php
					foreach ( $brain->insights() as $insight ) {
						self::finding( $insight[0], $insight[1], $insight[2] );
					}
					?>
				</ul>
				<p class="dfb-ap-foot">
					<?php
					if ( $model['since'] > 0 ) {
						/* translators: 1: number of backups, 2: date */
						echo esc_html( sprintf( _n( 'Worked out from %1$d backup, going back to %2$s. It is worked out afresh after every backup.', 'Worked out from %1$d backups, going back to %2$s. It is worked out afresh after every backup.', (int) $model['runs'], 'dadsfam-backups' ), (int) $model['runs'], wp_date( (string) get_option( 'date_format' ), $model['since'] ) ) );
					} else {
						esc_html_e( 'It has not seen a backup yet. Make one and it starts learning.', 'dadsfam-backups' );
					}
					?>
				</p>
			</section>

			<section class="dfb-card dfb-ap" aria-label="<?php esc_attr_e( 'The hourly look-over', 'dadsfam-backups' ); ?>">
				<div class="dfb-card-head">
					<h2><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'The hourly look-over', 'dadsfam-backups' ); ?></h2>
					<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" data-dfb-ap-check><?php esc_html_e( 'Look now', 'dadsfam-backups' ); ?></button>
				</div>
				<ul class="dfb-ap-lines" data-dfb-ap-results>
					<?php self::results( $results ); ?>
				</ul>
				<p class="dfb-ap-foot" data-dfb-ap-checked>
					<?php
					/* translators: %s: length of time, e.g. "12 minutes" */
					echo esc_html( sprintf( __( 'Last looked %s ago.', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( max( 1, time() - $checked ) ) ) );
					?>
				</p>
			</section>
		</div>

		<div class="dfb-cols">
			<section class="dfb-card dfb-ap" aria-label="<?php esc_attr_e( 'Ask it', 'dadsfam-backups' ); ?>">
				<div class="dfb-card-head">
					<h2><span class="dashicons dashicons-format-chat" aria-hidden="true"></span> <?php esc_html_e( 'Ask it', 'dadsfam-backups' ); ?></h2>
				</div>
				<?php self::ask_box( 'view' ); ?>
				<p class="dfb-ap-foot">
					<?php
					/* translators: 1: number of subjects, 2: number of thumbs-ups and thumbs-downs given */
					echo esc_html( sprintf( __( 'It knows %1$d subjects. On this site it has been taught %2$d times by the thumbs under its answers.', 'dadsfam-backups' ), count( $subjects ), (int) ( $taught['up'] + $taught['down'] ) ) );
					?>
				</p>
				<?php if ( ! empty( $misses ) ) : ?>
					<details class="dfb-ap-more">
						<summary><?php esc_html_e( 'Questions it could not answer', 'dadsfam-backups' ); ?></summary>
						<p><?php esc_html_e( 'Kept on this site only. If one of these should have an answer, tell DadsFam and it can be taught.', 'dadsfam-backups' ); ?></p>
						<ul class="dfb-ap-misses">
							<?php foreach ( array_reverse( $misses ) as $miss ) : ?>
								<li><?php echo esc_html( $miss ); ?></li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endif; ?>
			</section>

			<section class="dfb-card dfb-ap" aria-label="<?php esc_attr_e( 'What it has put right', 'dadsfam-backups' ); ?>">
				<div class="dfb-card-head">
					<h2><span class="dashicons dashicons-admin-tools" aria-hidden="true"></span> <?php esc_html_e( 'What it has put right', 'dadsfam-backups' ); ?></h2>
				</div>
				<?php if ( empty( $repairs ) ) : ?>
					<p class="dfb-ap-empty"><?php esc_html_e( 'Nothing has needed putting right so far.', 'dadsfam-backups' ); ?></p>
				<?php else : ?>
					<ul class="dfb-ap-lines">
						<?php
						foreach ( $repairs as $repair ) {
							/* translators: %s: length of time, e.g. "3 hours" */
							self::finding( empty( $repair['w'] ) ? 'warn' : 'good', sprintf( __( '%s ago', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( max( 1, time() - (int) $repair['t'] ) ) ), ucfirst( (string) $repair['m'] ) );
						}
						?>
					</ul>
				<?php endif; ?>
				<details class="dfb-ap-more">
					<summary><?php esc_html_e( 'How it works — no magic', 'dadsfam-backups' ); ?></summary>
					<ul class="dfb-ap-how">
						<li><?php esc_html_e( 'It is not ChatGPT and there is no language model in it. Nothing leaves this server: no account, no key, no outside service.', 'dadsfam-backups' ); ?></li>
						<li><?php esc_html_e( 'Learning: after each backup it keeps how long it took, its size, its file and database-row counts and the free space on the server. “Normal” is the middle value of the last 30 backups, so one odd run cannot skew it. When backups change pace for good — five or more in a row at a new speed — the time it quotes comes from the backups since the change.', 'dadsfam-backups' ); ?></li>
						<li><?php esc_html_e( 'Noticing: a new backup is flagged only when it is both a long way from normal in plain terms (for example a quarter smaller) and far outside this site\'s usual spread.', 'dadsfam-backups' ); ?></li>
						<li><?php esc_html_e( 'Trends: growth and shrinking free space are read from the middle slope between every pair of backups, which a single spike does not move.', 'dadsfam-backups' ); ?></li>
						<li><?php esc_html_e( 'Repairs: a fixed list, shown above. Each is tried, checked and logged. One that fails twice running is handed to you instead of being tried again.', 'dadsfam-backups' ); ?></li>
						<li><?php esc_html_e( 'Answers: your question is matched by its words to the subjects it knows, and the answer is written from this site\'s own figures. The thumbs change how much each word counts, on this site only. When it is not sure it says so.', 'dadsfam-backups' ); ?></li>
					</ul>
					<p><button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" data-dfb-ap-forget><?php esc_html_e( 'Forget everything it has learned', 'dadsfam-backups' ); ?></button></p>
				</details>
			</section>
		</div>
		<?php
	}

	/* ----------------------------------------------------------------- */
	/* Requests from the screens                                         */
	/* ----------------------------------------------------------------- */

	/**
	 * Only a signed-in administrator, from one of the plugin's own screens.
	 */
	private static function guard() {
		if ( ! current_user_can( DadsFam_Backups_Operations::capability() ) || ! check_ajax_referer( 'dadsfam_backups_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page and try again.', 'dadsfam-backups' ) ), 403 );
		}
	}

	/**
	 * A question, or a subject picked from the examples.
	 */
	public static function ajax_ask() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above has just verified the nonce.
		$question = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$pick     = isset( $_POST['pick'] ) ? sanitize_key( wp_unslash( $_POST['pick'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' !== $pick ) {
			$reply         = DadsFam_Backups_Assistant::answer( $pick );
			$reply['q']    = $question;
			$reply['sure'] = true;
			if ( '' !== $question ) {
				// Picking one of the "did you mean" choices is how it learns a new way of asking.
				DadsFam_Backups_Assistant::teach( $question, $pick, true );
			}
			wp_send_json_success( $reply );
		}
		wp_send_json_success( DadsFam_Backups_Assistant::ask( $question ) );
	}

	/**
	 * A thumbs-up or a thumbs-down.
	 */
	public static function ajax_teach() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above has just verified the nonce.
		$question = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$subject  = isset( $_POST['subject'] ) ? sanitize_key( wp_unslash( $_POST['subject'] ) ) : '';
		$good     = ! empty( $_POST['good'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		DadsFam_Backups_Assistant::teach( $question, $subject, $good );
		wp_send_json_success( array( 'taught' => true ) );
	}

	/**
	 * Look the site over now.
	 */
	public static function ajax_check() {
		self::guard();
		$results = DadsFam_Backups_Doctor::run( 'asked' );
		wp_send_json_success(
			array(
				'results' => array_values( $results ),
				'checked' => __( 'Looked just now.', 'dadsfam-backups' ),
			)
		);
	}

	/**
	 * Flip a switch.
	 */
	public static function ajax_switch() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above has just verified the nonce.
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$on  = ! empty( $_POST['on'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( 'update' === $key ) {
			if ( ! current_user_can( 'update_plugins' ) ) {
				wp_send_json_error( array( 'message' => __( 'Your account is not allowed to change how plugins are updated.', 'dadsfam-backups' ) ), 403 );
			}
			$file = plugin_basename( DADSFAM_BACKUPS_PATH . 'dadsfam-backups.php' );
			$list = array_values( array_diff( (array) get_site_option( 'auto_update_plugins', array() ), array( $file ) ) );
			if ( $on ) {
				$list[] = $file;
			}
			update_site_option( 'auto_update_plugins', $list );
			wp_send_json_success( array( 'on' => self::updates_itself() ) );
		}
		if ( 'learn' !== $key && 'fix' !== $key ) {
			wp_send_json_error( array( 'message' => __( 'Unknown switch.', 'dadsfam-backups' ) ), 400 );
		}
		$prefs = DadsFam_Backups_Brain::set_pref( $key, $on );
		DadsFam_Backups_Logger::log(
			'fix' === $key
				? ( $on ? __( 'Autopilot: repairs switched on.', 'dadsfam-backups' ) : __( 'Autopilot: repairs switched off. It will watch and report, and change nothing.', 'dadsfam-backups' ) )
				: ( $on ? __( 'Autopilot: learning switched on.', 'dadsfam-backups' ) : __( 'Autopilot: learning switched off. Nothing new is recorded.', 'dadsfam-backups' ) ),
			'info'
		);
		wp_send_json_success( array( 'on' => ! empty( $prefs[ $key ] ) ) );
	}

	/**
	 * Forget everything it has learned.
	 */
	public static function ajax_forget() {
		self::guard();
		DadsFam_Backups_Brain::instance()->forget();
		DadsFam_Backups_Logger::log( __( 'Autopilot: everything it had learned about this site was forgotten, on request.', 'dadsfam-backups' ), 'info' );
		wp_send_json_success( array( 'forgotten' => true ) );
	}
}
