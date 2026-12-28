<?php
/**
 * Admin screens: Settings, Forms (chain + mapping), Status, Purge.
 * Every action checks a nonce and manage_options on the server.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Admin {

	const CAP = 'manage_options';
	const GUIDES  = 'https://support.amrnetguy.com/knowledgebase.php?category=4';
	const SUPPORT = 'https://support.amrnetguy.com/index.php?a=add';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'save_settings', 'test', 'save_form', 'retry', 'purge', 'run_now', 'backfill', 'backfill_cancel', 'send_anyway', 'licence', 'request', 'webhook_secret', 'webhook_test' ) as $a ) {
			add_action( 'admin_post_fsc_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_action( 'admin_notices', array( __CLASS__, 'dependency_notice' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_filter( 'admin_footer_text', array( __CLASS__, 'footer' ) );
	}

	public static function menu() {
		add_menu_page( 'Form Sync', 'Form Sync', self::CAP, 'fsc-status', array( __CLASS__, 'page_status' ), 'dashicons-randomize', 81 );
		add_submenu_page( 'fsc-status', __( 'Status', 'form-sync-core' ), __( 'Status', 'form-sync-core' ), self::CAP, 'fsc-status', array( __CLASS__, 'page_status' ) );
		add_submenu_page( 'fsc-status', __( 'Forms', 'form-sync-core' ), __( 'Forms', 'form-sync-core' ), self::CAP, 'fsc-forms', array( __CLASS__, 'page_forms' ) );
		add_submenu_page( 'fsc-status', __( 'Settings', 'form-sync-core' ), __( 'Settings', 'form-sync-core' ), self::CAP, 'fsc-settings', array( __CLASS__, 'page_settings' ) );
		add_submenu_page( 'fsc-status', __( 'Send older entries', 'form-sync-core' ), __( 'Send older entries', 'form-sync-core' ), self::CAP, 'fsc-backfill', array( __CLASS__, 'page_backfill' ) );
		add_submenu_page( 'fsc-status', __( 'Purge', 'form-sync-core' ), __( 'Purge', 'form-sync-core' ), self::CAP, 'fsc-purge', array( __CLASS__, 'page_purge' ) );
		add_submenu_page( 'fsc-status', __( 'Form Sync Pro', 'form-sync-core' ), FSC_License::is_pro() ? __( 'Pro licence', 'form-sync-core' ) : __( 'Get Pro', 'form-sync-core' ), self::CAP, 'fsc-licence', array( __CLASS__, 'page_licence' ) );
		global $submenu;
		if ( current_user_can( self::CAP ) ) {
			$submenu['fsc-status'][] = array( esc_html__( 'Help', 'form-sync-core' ) . ' &#8599;', self::CAP, esc_url( self::GUIDES ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- adding one item to our own menu.
		}
	}

	/** Guides and support on the Plugins screen. */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( FSC_FILE ) === $file ) {
			$links['fsc_guides']  = self::help_link( self::GUIDES, __( 'Guides and FAQs', 'form-sync-core' ) );
			$links['fsc_support'] = self::help_link( self::SUPPORT, __( 'Contact support', 'form-sync-core' ) );
		}
		return $links;
	}

	/** Guides and support at the bottom of Form Sync screens. */
	public static function footer( $text ) {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'fsc-' ) ) {
			return $text;
		}
		return esc_html__( 'Need help with Form Sync?', 'form-sync-core' ) . ' ' . self::help_link( self::GUIDES, __( 'Guides and FAQs', 'form-sync-core' ) ) . ' | ' . self::help_link( self::SUPPORT, __( 'Contact support', 'form-sync-core' ) );
	}

	private static function help_link( $url, $label ) {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'fsc-' ) ) {
			return;
		}
		wp_enqueue_style( 'fsc-admin', FSC_URL . 'assets/admin.css', array(), FSC_VERSION );
		wp_enqueue_script( 'fsc-admin', FSC_URL . 'assets/admin.js', array(), FSC_VERSION, true );
	}

	public static function dependency_notice() {
		if ( ! current_user_can( self::CAP ) || FSC_Plugin::instance()->adapters() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Form Sync Core needs Formidable Forms, or the Divi theme or Divi Builder, to be active.', 'form-sync-core' ) . '</p></div>';
	}

	/* ---------------- Helpers ---------------- */

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'form-sync-core' ), 403 );
		}
		check_admin_referer( $action );
	}

	private static function back( $page, $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function flash( $type, $message ) {
		set_transient( 'fsc_flash_' . get_current_user_id(), array( $type, $message ), 60 );
	}

	private static function show_flash() {
		$f = get_transient( 'fsc_flash_' . get_current_user_id() );
		if ( $f ) {
			delete_transient( 'fsc_flash_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $f[0] ), esc_html( $f[1] ) );
		}
	}

	private static function header( $title ) {
		echo '<div class="wrap fsc-wrap"><h1>' . esc_html( $title ) . '</h1>';
		self::show_flash();
	}

	private static function badge( $status ) {
		$labels = array(
			'pending' => __( 'Pending', 'form-sync-core' ),
			'success' => __( 'Success', 'form-sync-core' ),
			'failed'  => __( 'Failed', 'form-sync-core' ),
			'na'      => __( 'Not applicable', 'form-sync-core' ),
			'blocked' => __( 'Blocked (email check)', 'form-sync-core' ),
		);
		return '<span class="fsc-badge fsc-' . esc_attr( $status ) . '">' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</span>';
	}

	/** All forms from all adapters: "source:form_id" => "Form name (Adapter)". */
	private static function all_forms( $with_entries_only = false ) {
		$out = array();
		foreach ( FSC_Plugin::instance()->adapters() as $slug => $a ) {
			if ( $with_entries_only && ! $a->stores_entries() ) {
				continue;
			}
			foreach ( $a->forms() as $id => $name ) {
				$out[ $slug . ':' . $id ] = $name;
			}
		}
		return $out;
	}

	/* ---------------- Settings ---------------- */

	public static function page_settings() {
		$s = FSC_Settings::get();
		self::header( __( 'Form Sync: Settings', 'form-sync-core' ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="fsc_save_settings">
			<?php wp_nonce_field( 'fsc_save_settings' ); ?>
			<h2><?php esc_html_e( 'Destinations', 'form-sync-core' ); ?></h2>
			<?php foreach ( FSC_Plugin::destinations() as $slug => $d ) : ?>
				<?php
				$plain    = FSC_Settings::credential( $slug );
				$constant = FSC_Settings::uses_constant( $slug );
				?>
				<?php if ( $d->is_locked() ) : ?>
					<div class="fsc-card fsc-locked">
						<h3><?php echo esc_html( $d->label() ); ?> <span class="fsc-pro-badge">PRO</span></h3>
						<p class="description"><?php echo esc_html( $d->credential_help() ); ?></p>
						<p>
							<?php
							echo esc_html(
								! empty( $s['enabled'][ $slug ] ) || ( is_string( $plain ) && '' !== $plain )
									? __( 'Your settings for this are kept, and it works again as soon as Form Sync Pro is active.', 'form-sync-core' )
									: __( 'Part of Form Sync Pro.', 'form-sync-core' )
							);
							?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=fsc-licence' ) ); ?>"><?php esc_html_e( 'Get Pro or enter your key', 'form-sync-core' ); ?></a>
						</p>
					</div>
					<?php continue; ?>
				<?php endif; ?>
				<div class="fsc-card">
					<h3>
						<label><input type="checkbox" name="enabled[<?php echo esc_attr( $slug ); ?>]" value="1" <?php checked( ! empty( $s['enabled'][ $slug ] ) ); ?>> <?php echo esc_html( $d->label() ); ?></label>
						<?php if ( $d->is_pro() ) : ?>
							<span class="fsc-pro-badge">PRO</span>
						<?php endif; ?>
					</h3>
					<p class="description"><?php echo esc_html( $d->credential_help() ); ?></p>
					<?php if ( ! $d->has_credential_field() ) : ?>
						<?php if ( 'webhook' === $slug ) : ?>
							<details><summary><?php esc_html_e( 'Signing secret (to check requests in your receiver)', 'form-sync-core' ); ?></summary>
								<p><code><?php echo esc_html( FSC_Dest_Webhook::secret() ); ?></code></p>
								<p class="description"><?php esc_html_e( 'Header X-Webhook-Signature is sha256= followed by the HMAC-SHA256 of "timestamp.body" (timestamp from X-Webhook-Timestamp) with this secret. Zapier does not need it.', 'form-sync-core' ); ?></p>
								<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fsc_webhook_secret' ), 'fsc_webhook_secret' ) ); ?>"><?php esc_html_e( 'Make a new secret', 'form-sync-core' ); ?></a></p>
							</details>
						<?php endif; ?>
					</div>
					<?php continue; ?>
					<?php endif; ?>
					<?php if ( false === $plain ) : ?>
						<p class="fsc-error"><?php esc_html_e( 'The saved credential can no longer be decrypted (the site salts probably changed). Please paste it again.', 'form-sync-core' ); ?></p>
					<?php endif; ?>
					<?php if ( $constant ) : ?>
						<p><strong><?php esc_html_e( 'Set in wp-config.php', 'form-sync-core' ); ?></strong> (<?php echo esc_html( FSC_Settings::CONSTANTS[ $slug ] ); ?>): <?php echo esc_html( $d->mask_credential( $plain ) ); ?></p>
					<?php else : ?>
						<?php if ( is_string( $plain ) && '' !== $plain ) : ?>
							<p><?php esc_html_e( 'Saved:', 'form-sync-core' ); ?> <code><?php echo esc_html( $d->mask_credential( $plain ) ); ?></code></p>
						<?php endif; ?>
						<?php if ( 'google_sheets' === $slug ) : ?>
							<textarea name="cred[<?php echo esc_attr( $slug ); ?>]" rows="4" class="large-text code" autocomplete="off" placeholder="<?php esc_attr_e( 'Paste a new JSON key to replace the saved one', 'form-sync-core' ); ?>"></textarea>
						<?php elseif ( $d->credential_fields() ) : ?>
							<?php foreach ( $d->credential_fields() as $part => $part_label ) : ?>
								<p><label><?php echo esc_html( $part_label ); ?><br>
								<input type="<?php echo 'url' === $part ? 'text' : 'password'; ?>" name="cred[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $part ); ?>]" class="regular-text" autocomplete="<?php echo 'url' === $part ? 'off' : 'new-password'; ?>" placeholder="<?php echo esc_attr( is_string( $plain ) && '' !== $plain ? __( 'Leave empty to keep the saved one', 'form-sync-core' ) : '' ); ?>"></label></p>
							<?php endforeach; ?>
						<?php else : ?>
							<input type="password" name="cred[<?php echo esc_attr( $slug ); ?>]" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e( 'Paste a new value to replace the saved one', 'form-sync-core' ); ?>">
						<?php endif; ?>
						<?php if ( is_string( $plain ) && '' !== $plain ) : ?>
							<label class="fsc-inline"><input type="checkbox" name="clear[<?php echo esc_attr( $slug ); ?>]" value="1"> <?php esc_html_e( 'Remove saved credential', 'form-sync-core' ); ?></label>
						<?php endif; ?>
						<p class="description">
							<?php
							/* translators: %s constant name */
							printf( esc_html__( 'Or define %s in wp-config.php.', 'form-sync-core' ), '<code>' . esc_html( FSC_Settings::CONSTANTS[ $slug ] ) . '</code>' );
							?>
						</p>
					<?php endif; ?>
					<?php if ( FSC_Settings::has_credential( $slug ) ) : ?>
						<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fsc_test&dest=' . $slug ), 'fsc_test' ) ); ?>"><?php esc_html_e( 'Test connection', 'form-sync-core' ); ?></a></p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<p class="fsc-request-link">
				<?php if ( FSC_License::is_pro() ) : ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=fsc-licence#fsc-request' ) ); ?>"><?php esc_html_e( 'Need another connection? Request it', 'form-sync-core' ); ?></a>
				<?php else : ?>
					<span class="description"><?php esc_html_e( 'Need another connection? Pro customers can ask for one and we build it.', 'form-sync-core' ); ?></span>
				<?php endif; ?>
			</p>

			<h2><?php esc_html_e( 'Retry policy', 'form-sync-core' ); ?></h2>
			<table class="form-table">
				<tr>
					<th><label for="fsc-max"><?php esc_html_e( 'Maximum attempts', 'form-sync-core' ); ?></label></th>
					<td><input id="fsc-max" type="number" min="1" max="20" name="max_attempts" value="<?php echo esc_attr( $s['retry']['max_attempts'] ); ?>" class="small-text"></td>
				</tr>
				<tr>
					<th><label for="fsc-delays"><?php esc_html_e( 'Delays between attempts (minutes)', 'form-sync-core' ); ?></label></th>
					<td><input id="fsc-delays" type="text" name="delays" value="<?php echo esc_attr( implode( ', ', $s['retry']['delays'] ) ); ?>" class="regular-text">
					<p class="description"><?php esc_html_e( 'Comma separated. Default: 1, 5, 30, 120. The last delay repeats if there are more attempts.', 'form-sync-core' ); ?></p></td>
				</tr>
				<tr>
					<th><label for="fsc-stale"><?php esc_html_e( 'Highlight as stale after (days)', 'form-sync-core' ); ?></label></th>
					<td><input id="fsc-stale" type="number" min="1" max="365" name="stale_days" value="<?php echo esc_attr( $s['stale_days'] ); ?>" class="small-text"></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Email check (spam protection)', 'form-sync-core' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Before sending, Form Sync checks the email address: valid format, a domain that can receive email, and not a throwaway address. Submissions that fail are kept as "Blocked" with the reason, and you can send them anyway. This cannot prove that a mailbox exists at a real provider such as Gmail.', 'form-sync-core' ); ?></p>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Check emails', 'form-sync-core' ); ?></th>
					<td><label><input type="checkbox" name="ec_enabled" value="1" <?php checked( ! empty( $s['email_check']['enabled'] ) ); ?>> <?php esc_html_e( 'Block addresses whose domain cannot receive email', 'form-sync-core' ); ?></label><br>
					<label><input type="checkbox" name="ec_disposable" value="1" <?php checked( ! empty( $s['email_check']['block_disposable'] ) ); ?>> <?php esc_html_e( 'Also block throwaway email services (Mailinator, 10minutemail and about 12,000 others)', 'form-sync-core' ); ?></label></td>
				</tr>
				<tr>
					<th><label for="fsc-extra"><?php esc_html_e( 'Extra domains to block', 'form-sync-core' ); ?></label></th>
					<td><textarea id="fsc-extra" name="ec_extra" rows="3" class="large-text code" placeholder="spamdomain.com"><?php echo esc_textarea( $s['email_check']['extra_blocked'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line. Use this for spam domains you keep seeing.', 'form-sync-core' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'form-sync-core' ) ); ?>
		</form>
		<p class="description">
			<?php
			echo esc_html(
				FSC_Scheduler::has_as()
					? __( 'Background jobs: Action Scheduler (Tools > Scheduled Actions, group "form-sync-core").', 'form-sync-core' )
					: __( 'Background jobs: WP-Cron (Action Scheduler not found).', 'form-sync-core' )
			);
			?>
		</p>
		</div>
		<?php
	}

	public static function handle_save_settings() {
		self::guard( 'fsc_save_settings' );
		$old     = FSC_Settings::get();
		$s       = $old;
		$errors  = array();
		$enabled = isset( $_POST['enabled'] ) ? (array) wp_unslash( $_POST['enabled'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$creds   = isset( $_POST['cred'] ) ? (array) wp_unslash( $_POST['cred'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated per destination below.
		$clear   = isset( $_POST['clear'] ) ? (array) wp_unslash( $_POST['clear'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		foreach ( FSC_Plugin::destinations() as $slug => $d ) {
			if ( $d->is_locked() ) {
				continue; // Not shown without Pro: keep its switch and credential exactly as they are.
			}
			$s['enabled'][ $slug ] = ! empty( $enabled[ $slug ] );
			if ( ! $d->has_credential_field() || FSC_Settings::uses_constant( $slug ) ) {
				continue;
			}
			if ( ! empty( $clear[ $slug ] ) ) {
				FSC_Settings::set_credential( $slug, '' );
				delete_transient( 'fsc_gs_token' );
				continue;
			}
			if ( $d->credential_fields() ) {
				$new = $d->join_credential( isset( $creds[ $slug ] ) ? (array) $creds[ $slug ] : array() );
			} else {
				$new = isset( $creds[ $slug ] ) && is_scalar( $creds[ $slug ] ) ? trim( (string) $creds[ $slug ] ) : '';
			}
			if ( '' !== $new ) {
				$valid = $d->validate_credential( $new );
				if ( is_wp_error( $valid ) ) {
					$errors[] = $d->label() . ': ' . $valid->get_error_message();
				} else {
					FSC_Settings::set_credential( $slug, $valid );
					if ( 'google_sheets' === $slug ) {
						delete_transient( 'fsc_gs_token' );
					}
				}
			}
		}

		$s['retry']['max_attempts'] = min( 20, max( 1, isset( $_POST['max_attempts'] ) ? absint( $_POST['max_attempts'] ) : 5 ) );
		$delays                     = isset( $_POST['delays'] ) ? sanitize_text_field( wp_unslash( $_POST['delays'] ) ) : '';
		$delays                     = array_values( array_filter( array_map( 'absint', explode( ',', $delays ) ) ) );
		$s['retry']['delays']       = $delays ? array_slice( $delays, 0, 20 ) : FSC_Settings::defaults()['retry']['delays'];
		$s['stale_days']            = min( 365, max( 1, isset( $_POST['stale_days'] ) ? absint( $_POST['stale_days'] ) : 7 ) );
		$extra                      = isset( $_POST['ec_extra'] ) ? strtolower( sanitize_textarea_field( wp_unslash( $_POST['ec_extra'] ) ) ) : '';
		$extra                      = array_filter( array_map( 'trim', preg_split( '/[\s,]+/', $extra ) ), static function ( $d ) {
			return (bool) preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $d );
		} );
		$s['email_check']           = array(
			'enabled'          => ! empty( $_POST['ec_enabled'] ),
			'block_disposable' => ! empty( $_POST['ec_disposable'] ),
			'extra_blocked'    => implode( "\n", array_unique( $extra ) ),
		);
		FSC_Settings::save( $s );

		// A destination switched off globally is removed from every form's chain for pending results.
		foreach ( FSC_Plugin::destinations() as $slug => $d ) {
			if ( ! empty( $old['enabled'][ $slug ] ) && empty( $s['enabled'][ $slug ] ) ) {
				foreach ( array_keys( FSC_Settings::forms() ) as $key ) {
					list( $source, $form_id ) = explode( ':', $key, 2 );
					FSC_Submission::mark_destination_removed( $source, $form_id, $slug );
				}
			}
		}

		if ( $errors ) {
			self::flash( 'error', implode( ' ', $errors ) );
		} else {
			self::flash( 'success', __( 'Settings saved.', 'form-sync-core' ) );
		}
		self::back( 'fsc-settings' );
	}

	public static function handle_test() {
		self::guard( 'fsc_test' );
		$slug = isset( $_GET['dest'] ) ? sanitize_key( wp_unslash( $_GET['dest'] ) ) : '';
		$d    = FSC_Plugin::destination( $slug );
		if ( ! $d || $d->is_locked() ) {
			self::back( 'fsc-settings' );
		}
		$r = $d->test_connection();
		self::flash( $r->ok ? 'success' : 'error', $d->label() . ': ' . ( $r->ok ? $r->message : FSC_Util::redact( $r->message ) ) );
		self::back( 'fsc-settings' );
	}

	/* ---------------- Forms: chain + mapping ---------------- */

	public static function page_forms() {
		foreach ( FSC_Plugin::instance()->adapters() as $a ) {
			$a->refresh();
		}
		$forms = self::all_forms();
		$sel   = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		self::header( __( 'Form Sync: Forms', 'form-sync-core' ) );

		if ( ! $forms ) {
			echo '<p>' . esc_html__( 'No forms found. Create a form in Formidable Forms, or add a Contact Form module to a Divi page, first.', 'form-sync-core' ) . '</p></div>';
			return;
		}
		if ( ! isset( $forms[ $sel ] ) ) {
			echo '<table class="widefat striped fsc-table"><thead><tr><th>' . esc_html__( 'Form', 'form-sync-core' ) . '</th><th>' . esc_html__( 'Destinations (in order)', 'form-sync-core' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $forms as $key => $name ) {
				list( $source, $form_id ) = explode( ':', $key, 2 );
				$chain                    = FSC_Settings::active_chain( $source, $form_id );
				$labels                   = array();
				foreach ( $chain as $c ) {
					$cd       = FSC_Plugin::destination( $c );
					$labels[] = $cd->label() . ( $cd->is_locked() ? ' (' . __( 'needs Pro', 'form-sync-core' ) . ')' : '' );
				}
				printf(
					'<tr><td>%s <span class="description">%s</span></td><td>%s</td><td><a class="button" href="%s">%s</a></td></tr>',
					esc_html( $name ),
					esc_html( FSC_Plugin::instance()->adapter( $source )->label() . ' #' . $form_id ),
					$labels ? esc_html( implode( ' → ', $labels ) ) : '<em>' . esc_html__( 'Not connected', 'form-sync-core' ) . '</em>',
					esc_url( add_query_arg( array( 'page' => 'fsc-forms', 'form' => $key ), admin_url( 'admin.php' ) ) ),
					esc_html__( 'Set up', 'form-sync-core' )
				);
			}
			echo '</tbody></table></div>';
			return;
		}

		list( $source, $form_id ) = explode( ':', $sel, 2 );
		$adapter                  = FSC_Plugin::instance()->adapter( $source );
		$cfg                      = FSC_Settings::form( $source, $form_id );
		$keys                     = $adapter->field_keys( $form_id ) + FSC_Plugin::meta_field_keys();
		$s                        = FSC_Settings::get();
		$all                      = FSC_Plugin::destinations();
		$load                     = isset( $_GET['load'] ) ? sanitize_key( wp_unslash( $_GET['load'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Destinations in saved order first, then the rest.
		$order = array_values( array_unique( array_merge( array_intersect( (array) $cfg['chain'], array_keys( $all ) ), array_keys( $all ) ) ) );
		?>
		<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=fsc-forms' ) ); ?>">&larr; <?php esc_html_e( 'All forms', 'form-sync-core' ); ?></a></p>
		<h2><?php echo esc_html( $forms[ $sel ] ); ?> <span class="description">(<?php echo esc_html( $adapter->label() . ' #' . $form_id ); ?>)</span></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="fsc_save_form">
			<input type="hidden" name="form" value="<?php echo esc_attr( $sel ); ?>">
			<?php wp_nonce_field( 'fsc_save_form' ); ?>
			<p><label><strong><?php esc_html_e( 'Form type', 'form-sync-core' ); ?></strong><br>
				<input type="text" class="regular-text" name="form_type" list="fsc-form-types" value="<?php echo esc_attr( isset( $cfg['form_type'] ) ? $cfg['form_type'] : '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. Contact form', 'form-sync-core' ); ?>"></label>
				<datalist id="fsc-form-types"><option value="Contact form"></option><option value="Newsletter signup"></option><option value="Quote request"></option><option value="Event registration"></option></datalist>
				<br><span class="description"><?php esc_html_e( 'A label you choose. Map "Form type", "Form name" and "Website" below to record where each submission came from.', 'form-sync-core' ); ?></span></p>
			<p class="description"><?php esc_html_e( 'Tick the destinations for this form and use the arrows to set the order they run in. Each one runs on its own: if one fails, the others still run.', 'form-sync-core' ); ?></p>
			<div id="fsc-chain">
			<?php
			foreach ( $order as $slug ) :
				$d       = $all[ $slug ];
				$dcfg    = isset( $cfg['dest'][ $slug ] ) ? (array) $cfg['dest'][ $slug ] : array();
				$on      = in_array( $slug, (array) $cfg['chain'], true );
				$global  = ! empty( $s['enabled'][ $slug ] );
				if ( $d->is_locked() ) {
					?>
					<div class="fsc-card fsc-chain-item fsc-locked" data-slug="<?php echo esc_attr( $slug ); ?>">
						<input type="hidden" name="order[]" value="<?php echo esc_attr( $slug ); ?>">
						<div class="fsc-chain-head">
							<span class="fsc-move">
								<button type="button" class="button fsc-up" aria-label="<?php esc_attr_e( 'Move up', 'form-sync-core' ); ?>">↑</button>
								<button type="button" class="button fsc-down" aria-label="<?php esc_attr_e( 'Move down', 'form-sync-core' ); ?>">↓</button>
							</span>
							<strong><?php echo esc_html( $d->label() ); ?></strong> <span class="fsc-pro-badge">PRO</span>
							<span class="description">
								<?php echo esc_html( $on ? __( 'Set up for this form. Its settings are kept and it runs again once Form Sync Pro is active.', 'form-sync-core' ) : __( 'Part of Form Sync Pro.', 'form-sync-core' ) ); ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=fsc-licence' ) ); ?>"><?php esc_html_e( 'Get Pro', 'form-sync-core' ); ?></a>
							</span>
						</div>
					</div>
					<?php
					continue;
				}
				$suggest = array();
				$err     = '';
				if ( $load === $slug ) {
					$r = $d->available_fields( $dcfg );
					if ( is_wp_error( $r ) ) {
						$err = $r->get_error_message();
					} else {
						$suggest = $r;
					}
				} elseif ( 'mailchimp' === $slug ) {
					$suggest = array( FSC_Dest_Mailchimp::EMAIL_FIELD, 'FNAME', 'LNAME', 'PHONE' );
				} elseif ( 'hubspot' === $slug ) {
					$suggest = array( 'email', 'firstname', 'lastname', 'phone', 'company', 'message' );
				} else {
					$suggest = $d->suggested_fields();
				}
				?>
				<div class="fsc-card fsc-chain-item" data-slug="<?php echo esc_attr( $slug ); ?>">
					<input type="hidden" name="order[]" value="<?php echo esc_attr( $slug ); ?>">
					<div class="fsc-chain-head">
						<span class="fsc-move">
							<button type="button" class="button fsc-up" aria-label="<?php esc_attr_e( 'Move up', 'form-sync-core' ); ?>">↑</button>
							<button type="button" class="button fsc-down" aria-label="<?php esc_attr_e( 'Move down', 'form-sync-core' ); ?>">↓</button>
						</span>
						<label><input type="checkbox" name="chain[<?php echo esc_attr( $slug ); ?>]" value="1" <?php checked( $on ); ?>> <strong><?php echo esc_html( $d->label() ); ?></strong></label>
						<?php if ( ! $global ) : ?>
							<span class="fsc-warn"><?php esc_html_e( 'Turned off in Settings, so it will not run.', 'form-sync-core' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="fsc-chain-body">
						<?php foreach ( $d->form_settings_fields( $keys ) as $f ) : ?>
							<?php $val = isset( $dcfg[ $f['key'] ] ) ? $dcfg[ $f['key'] ] : ( isset( $f['default'] ) ? $f['default'] : '' ); ?>
							<p>
								<label><?php echo esc_html( $f['label'] ); ?><br>
								<?php if ( 'secret_url' === $f['type'] ) : ?>
									<?php $saved_url = FSC_Dest_Webhook::url_from_cfg( $dcfg ); ?>
									<input type="url" class="large-text" autocomplete="off" name="dest[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $f['key'] ); ?>]" value="" placeholder="<?php echo esc_attr( '' !== $saved_url ? __( 'Saved: ', 'form-sync-core' ) . substr( $saved_url, 0, 32 ) . '…' . substr( $saved_url, -4 ) . ' ' . __( '(paste a new one to replace it)', 'form-sync-core' ) : 'https://hooks.zapier.com/hooks/catch/…' ); ?>">
									<?php if ( '' !== $saved_url ) : ?>
										<br><label class="fsc-inline"><input type="checkbox" name="dest_clear[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $f['key'] ); ?>]" value="1"> <?php esc_html_e( 'Remove saved address', 'form-sync-core' ); ?></label>
									<?php endif; ?>
								<?php elseif ( 'select' === $f['type'] ) : ?>
									<select name="dest[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $f['key'] ); ?>]">
										<?php foreach ( $f['options'] as $ov => $ol ) : ?>
											<option value="<?php echo esc_attr( $ov ); ?>" <?php selected( $val, $ov ); ?>><?php echo esc_html( $ol ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php else : ?>
									<input type="text" class="regular-text" name="dest[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $f['key'] ); ?>]" value="<?php echo esc_attr( $val ); ?>">
								<?php endif; ?>
								</label>
								<?php if ( ! empty( $f['help'] ) ) : ?>
									<br><span class="description"><?php echo esc_html( $f['help'] ); ?></span>
								<?php endif; ?>
							</p>
						<?php endforeach; ?>

						<h4><?php esc_html_e( 'Field mapping', 'form-sync-core' ); ?></h4>
						<p class="description">
							<?php
							if ( '' !== $d->map_help() ) {
								echo esc_html( $d->map_help() );
							} elseif ( 'google_sheets' === $slug ) {
								esc_html_e( 'Type the column header (row 1 of the tab) each field should go into. Leave blank to skip. Unmapped columns stay blank.', 'form-sync-core' );
							} elseif ( 'mailchimp' === $slug ) {
								esc_html_e( 'Map the email field to email_address (required). Other fields go to merge tags such as FNAME or LNAME.', 'form-sync-core' );
							} else {
								esc_html_e( 'Map fields to HubSpot contact property internal names. Map the email field to "email" so duplicates are updated instead of failing. For Form name, Form type and Website, first create matching contact properties in HubSpot (Settings > Properties), then type their internal names here.', 'form-sync-core' );
							}
							?>
							<?php if ( $global && FSC_Settings::has_credential( $slug ) ) : ?>
								<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'fsc-forms', 'form' => $sel, 'load' => $slug ), admin_url( 'admin.php' ) ) . '#fsc-chain' ); ?>"><?php esc_html_e( 'Load field names from the service (save first)', 'form-sync-core' ); ?></a>
							<?php endif; ?>
						</p>
						<?php if ( $err ) : ?>
							<p class="fsc-error"><?php echo esc_html( FSC_Util::redact( $err ) ); ?></p>
						<?php elseif ( $load === $slug ) : ?>
							<p class="fsc-ok">
								<?php
								/* translators: %d number of field names */
								printf( esc_html__( 'Loaded %d field names. Start typing in a box to pick one.', 'form-sync-core' ), count( $suggest ) );
								?>
							</p>
						<?php endif; ?>
						<datalist id="fsc-dl-<?php echo esc_attr( $slug ); ?>">
							<?php foreach ( $suggest as $opt ) : ?>
								<option value="<?php echo esc_attr( $opt ); ?>"></option>
							<?php endforeach; ?>
						</datalist>
						<table class="widefat fsc-map">
							<thead><tr><th><?php esc_html_e( 'Form field', 'form-sync-core' ); ?></th><th><?php esc_html_e( 'Key', 'form-sync-core' ); ?></th><th><?php echo esc_html( $d->label() ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $keys as $key => $label ) : ?>
								<tr>
									<td><?php echo esc_html( $label ); ?></td>
									<td><code><?php echo esc_html( $key ); ?></code></td>
									<td><input type="text" list="fsc-dl-<?php echo esc_attr( $slug ); ?>" name="map[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( isset( $dcfg['map'][ $key ] ) ? $dcfg['map'][ $key ] : '' ); ?>"></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<?php if ( 'webhook' === $slug && '' !== FSC_Dest_Webhook::url_from_cfg( $dcfg ) ) : ?>
							<p><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'fsc_webhook_test', 'form' => $sel ), admin_url( 'admin-post.php' ) ), 'fsc_webhook_test' ) ); ?>"><?php esc_html_e( 'Send test', 'form-sync-core' ); ?></a>
							<span class="description"><?php esc_html_e( 'Sends this form\'s fields with sample values (marked "test": true), so Zapier can learn them. Save first.', 'form-sync-core' ); ?></span></p>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
			</div>
			<?php submit_button( __( 'Save form settings', 'form-sync-core' ) ); ?>
		</form>
		<p class="description"><?php esc_html_e( 'Adding a destination only affects new submissions. Removing one marks its pending results for this form as "not applicable".', 'form-sync-core' ); ?></p>
		</div>
		<?php
	}

	public static function handle_save_form() {
		self::guard( 'fsc_save_form' );
		$sel   = isset( $_POST['form'] ) ? sanitize_text_field( wp_unslash( $_POST['form'] ) ) : '';
		$forms = self::all_forms();
		if ( ! isset( $forms[ $sel ] ) ) {
			self::back( 'fsc-forms' );
		}
		list( $source, $form_id ) = explode( ':', $sel, 2 );
		$all                      = FSC_Plugin::destinations();
		$old                      = FSC_Settings::form( $source, $form_id );

		$order = isset( $_POST['order'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['order'] ) ) : array();
		$on    = isset( $_POST['chain'] ) ? (array) wp_unslash( $_POST['chain'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$chain = array();
		foreach ( $order as $slug ) {
			if ( ! isset( $all[ $slug ] ) || in_array( $slug, $chain, true ) ) {
				continue;
			}
			// A Pro destination without a licence isn't editable here: it keeps its place in the chain.
			$is_on = $all[ $slug ]->is_locked() ? in_array( $slug, (array) $old['chain'], true ) : ! empty( $on[ $slug ] );
			if ( $is_on ) {
				$chain[] = $slug;
			}
		}
		foreach ( (array) $old['chain'] as $slug ) {
			if ( isset( $all[ $slug ] ) && $all[ $slug ]->is_locked() && ! in_array( $slug, $chain, true ) ) {
				$chain[] = $slug; // Never drop a locked destination, even if the page didn't send its row.
			}
		}

		$dest_in = isset( $_POST['dest'] ) ? (array) wp_unslash( $_POST['dest'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$map_in  = isset( $_POST['map'] ) ? (array) wp_unslash( $_POST['map'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$keys    = FSC_Plugin::instance()->adapter( $source )->field_keys( $form_id ) + FSC_Plugin::meta_field_keys();
		$clear   = isset( $_POST['dest_clear'] ) ? (array) wp_unslash( $_POST['dest_clear'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$dest    = array();
		$errors  = array();
		foreach ( $all as $slug => $d ) {
			if ( $d->is_locked() ) {
				$dest[ $slug ] = isset( $old['dest'][ $slug ] ) ? (array) $old['dest'][ $slug ] : array();
				continue;
			}
			$dcfg = array();
			foreach ( $d->form_settings_fields( $keys ) as $f ) {
				if ( 'secret_url' === $f['type'] ) {
					$prev = isset( $old['dest'][ $slug ][ $f['key'] ] ) ? (string) $old['dest'][ $slug ][ $f['key'] ] : '';
					$new  = isset( $dest_in[ $slug ][ $f['key'] ] ) ? trim( (string) $dest_in[ $slug ][ $f['key'] ] ) : '';
					if ( ! empty( $clear[ $slug ][ $f['key'] ] ) ) {
						$prev = '';
					}
					if ( '' !== $new ) {
						$valid = FSC_Dest_Webhook::validate_url( $new );
						if ( is_wp_error( $valid ) ) {
							$errors[] = $valid->get_error_message();
						} else {
							$prev = FSC_Crypto::encrypt( $valid );
						}
					}
					$dcfg[ $f['key'] ] = $prev;
					continue;
				}
				$v = isset( $dest_in[ $slug ][ $f['key'] ] ) ? sanitize_text_field( (string) $dest_in[ $slug ][ $f['key'] ] ) : '';
				if ( 'select' === $f['type'] && ! isset( $f['options'][ $v ] ) ) {
					$v = isset( $f['default'] ) ? $f['default'] : '';
				}
				if ( 'spreadsheet_id' === $f['key'] ) {
					$v = FSC_Dest_Google_Sheets::clean_spreadsheet_id( $v );
				}
				$dcfg[ $f['key'] ] = $v;
			}
			$dcfg['map'] = array();
			foreach ( array_keys( $keys ) as $k ) {
				$v = isset( $map_in[ $slug ][ $k ] ) ? sanitize_text_field( (string) $map_in[ $slug ][ $k ] ) : '';
				if ( '' !== $v ) {
					$dcfg['map'][ $k ] = $v;
				}
			}
			$dest[ $slug ] = $dcfg;
		}

		FSC_Settings::save_form(
			$source,
			$form_id,
			array(
				'chain'     => $chain,
				'dest'      => $dest,
				'form_type' => isset( $_POST['form_type'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['form_type'] ) ), 0, 80 ) : '',
			)
		);

		$removed = 0;
		foreach ( array_diff( (array) $old['chain'], $chain ) as $gone ) {
			$removed += FSC_Submission::mark_destination_removed( $source, $form_id, $gone );
		}
		// Header cache may be stale after changing the sheet.
		if ( ! empty( $dest['google_sheets']['spreadsheet_id'] ) ) {
			FSC_Dest_Google_Sheets::flush_header_cache();
		}

		$warn = $errors;
		foreach ( $chain as $slug ) {
			if ( ! $all[ $slug ]->is_locked() ) {
				$warn[] = $all[ $slug ]->config_warning( $dest[ $slug ] );
			}
		}
		$warn = array_filter( $warn );
		if ( in_array( 'webhook', $chain, true ) && empty( $dest['webhook']['url'] ) && ! $all['webhook']->is_locked() ) {
			$warn[] = __( 'Zapier / webhook: paste the webhook address for this form.', 'form-sync-core' );
		}
		if ( in_array( 'mailchimp', $chain, true ) && isset( $dest['mailchimp']['map'] ) && ! in_array( FSC_Dest_Mailchimp::EMAIL_FIELD, $dest['mailchimp']['map'], true ) && ! in_array( 'EMAIL', $dest['mailchimp']['map'], true ) ) {
			$warn[] = __( 'Mailchimp needs a field mapped to email_address.', 'form-sync-core' );
		}
		if ( in_array( 'hubspot', $chain, true ) && isset( $dest['hubspot']['map'] ) && ! in_array( 'email', $dest['hubspot']['map'], true ) ) {
			$warn[] = __( 'HubSpot: map a field to "email" so existing contacts can be updated.', 'form-sync-core' );
		}
		$msg = __( 'Form settings saved.', 'form-sync-core' );
		if ( $removed ) {
			/* translators: %d count */
			$msg .= ' ' . sprintf( __( '%d pending results were marked not applicable.', 'form-sync-core' ), $removed );
		}
		self::flash( $warn ? 'warning' : 'success', trim( $msg . ' ' . implode( ' ', $warn ) ) );
		self::back( 'fsc-forms', array( 'form' => $sel ) );
	}

	/* ---------------- Status ---------------- */

	public static function page_status() {
		global $wpdb;
		$forms  = self::all_forms();
		$s      = FSC_Settings::get();
		$stale  = (int) $s['stale_days'] * DAY_IN_SECONDS;
		$filter = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$fform  = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per    = 50;
		$t      = FSC_DB::t( 'submissions' );

		self::header( __( 'Form Sync: Status', 'form-sync-core' ) );

		// Counts per form.
		$counts = $wpdb->get_results( "SELECT source, form_id, state, COUNT(*) n, MIN(received_at) oldest FROM $t GROUP BY source, form_id, state" ); // phpcs:ignore WordPress.DB
		$by     = array();
		foreach ( $counts as $c ) {
			$by[ $c->source . ':' . $c->form_id ][ $c->state ] = $c;
		}
		echo '<h2>' . esc_html__( 'By form', 'form-sync-core' ) . '</h2>';
		if ( ! $by ) {
			echo '<p>' . esc_html__( 'No submissions yet. Connect a form under Form Sync > Forms, then submit it.', 'form-sync-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped fsc-table"><thead><tr><th>' . esc_html__( 'Form', 'form-sync-core' ) . '</th><th>' . esc_html__( 'Success', 'form-sync-core' ) . '</th><th>' . esc_html__( 'Pending', 'form-sync-core' ) . '</th><th>' . esc_html__( 'Failed', 'form-sync-core' ) . '</th><th>' . esc_html__( 'Blocked', 'form-sync-core' ) . '</th></tr></thead><tbody>';
			foreach ( $by as $key => $states ) {
				echo '<tr><td>' . esc_html( isset( $forms[ $key ] ) ? $forms[ $key ] : $key ) . '</td>';
				foreach ( array( 'success', 'pending', 'failed', 'blocked' ) as $st ) {
					$n    = isset( $states[ $st ] ) ? (int) $states[ $st ]->n : 0;
					$cls  = '';
					$note = '';
					if ( $n && in_array( $st, array( 'pending', 'failed' ), true ) ) {
						$age  = FSC_Util::age_seconds( $states[ $st ]->oldest );
						$cls  = $age > $stale ? ' class="fsc-stale"' : '';
						/* translators: %s age */
						$note = ' <span class="description">' . esc_html( sprintf( __( 'oldest %s old', 'form-sync-core' ), FSC_Util::age( $states[ $st ]->oldest ) ) ) . '</span>';
					}
					$url = add_query_arg( array( 'page' => 'fsc-status', 'state' => $st, 'form' => $key ), admin_url( 'admin.php' ) );
					echo '<td' . $cls . '><a href="' . esc_url( $url ) . '">' . (int) $n . '</a>' . $note . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		self::render_queue_box();

		// Recent submissions.
		$where = ' WHERE 1=1';
		$args  = array();
		if ( in_array( $filter, FSC_Submission::STATES, true ) ) {
			$where .= ' AND state = %s';
			$args[] = $filter;
		}
		if ( preg_match( '/^([a-z0-9_]+):([A-Za-z0-9_-]+)$/', $fform, $m ) ) {
			$where .= ' AND source = %s AND form_id = %s';
			$args[] = $m[1];
			$args[] = $m[2];
		}
		$total  = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t $where", $args ) ) : $wpdb->get_var( "SELECT COUNT(*) FROM $t $where" ) ); // phpcs:ignore WordPress.DB
		$qargs  = array_merge( $args, array( $per, ( $paged - 1 ) * $per ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, source, form_id, submission_id, received_at, state FROM $t $where ORDER BY id DESC LIMIT %d OFFSET %d", $qargs ) ); // phpcs:ignore WordPress.DB
		$dnames = array();
		foreach ( FSC_Plugin::destinations() as $slug => $d ) {
			$dnames[ $slug ] = $d->label();
		}
		?>
		<h2><?php esc_html_e( 'Recent submissions', 'form-sync-core' ); ?></h2>
		<p class="subsubsub">
			<?php
			$links = array( '' => __( 'All', 'form-sync-core' ), 'pending' => __( 'Pending', 'form-sync-core' ), 'failed' => __( 'Failed', 'form-sync-core' ), 'blocked' => __( 'Blocked', 'form-sync-core' ), 'success' => __( 'Success', 'form-sync-core' ) );
			$out   = array();
			foreach ( $links as $k => $l ) {
				$out[] = '<a href="' . esc_url( add_query_arg( array( 'page' => 'fsc-status', 'state' => $k, 'form' => $fform ), admin_url( 'admin.php' ) ) ) . '"' . ( $k === $filter ? ' class="current"' : '' ) . '>' . esc_html( $l ) . '</a>';
			}
			echo implode( ' | ', $out ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
		</p>
		<table class="widefat striped fsc-table">
			<thead><tr>
				<th><?php esc_html_e( 'Received', 'form-sync-core' ); ?></th>
				<th><?php esc_html_e( 'Form / entry', 'form-sync-core' ); ?></th>
				<th><?php esc_html_e( 'State', 'form-sync-core' ); ?></th>
				<th><?php esc_html_e( 'Destinations', 'form-sync-core' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'Nothing here.', 'form-sync-core' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $r ) : ?>
				<?php $is_stale = in_array( $r->state, array( 'pending', 'failed' ), true ) && FSC_Util::age_seconds( $r->received_at ) > $stale; ?>
				<tr<?php echo $is_stale ? ' class="fsc-stale"' : ''; ?>>
					<td><?php echo esc_html( FSC_Util::local( $r->received_at ) ); ?><br><span class="description"><?php echo esc_html( sprintf( /* translators: %s age */ __( '%s ago', 'form-sync-core' ), FSC_Util::age( $r->received_at ) ) ); ?></span></td>
					<td><?php echo esc_html( isset( $forms[ $r->source . ':' . $r->form_id ] ) ? $forms[ $r->source . ':' . $r->form_id ] : $r->form_id ); ?><br><span class="description">#<?php echo esc_html( $r->submission_id ); ?></span></td>
					<td><?php echo self::badge( $r->state ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					<td>
						<?php foreach ( FSC_Submission::statuses( $r->id ) as $st ) : ?>
							<div class="fsc-dest-line">
								<strong><?php echo esc_html( isset( $dnames[ $st->destination ] ) ? $dnames[ $st->destination ] : $st->destination ); ?></strong>
								<?php echo self::badge( $st->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span class="description">
									<?php
									/* translators: %d attempts */
									echo esc_html( sprintf( _n( '%d attempt', '%d attempts', (int) $st->attempts, 'form-sync-core' ), (int) $st->attempts ) );
									if ( 'pending' === $st->status && $st->next_attempt_at ) {
										echo ' · ' . esc_html( sprintf( /* translators: %s datetime */ __( 'next try %s', 'form-sync-core' ), FSC_Util::local( $st->next_attempt_at ) ) );
									}
									?>
								</span>
								<?php if ( $st->last_error ) : ?>
									<div class="fsc-err-msg"><?php echo esc_html( $st->last_error ); ?></div>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</td>
					<td>
						<?php if ( 'failed' === $r->state ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="fsc_retry">
								<input type="hidden" name="id" value="<?php echo esc_attr( $r->id ); ?>">
								<?php wp_nonce_field( 'fsc_retry' ); ?>
								<button class="button"><?php esc_html_e( 'Retry now', 'form-sync-core' ); ?></button>
							</form>
						<?php elseif ( 'blocked' === $r->state ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="fsc_send_anyway">
								<input type="hidden" name="id" value="<?php echo esc_attr( $r->id ); ?>">
								<?php wp_nonce_field( 'fsc_send_anyway' ); ?>
								<button class="button"><?php esc_html_e( 'Send anyway', 'form-sync-core' ); ?></button>
							</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $paged,
					'total'   => $pages,
				)
			) . '</div></div>';
		}
		echo '</div>';
	}

	private static function render_queue_box() {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$due = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT sub_id) FROM ' . FSC_DB::t( 'dest_status' ) . " WHERE status = 'pending' AND next_attempt_at <= %s", FSC_Util::now() ) );
		$q   = FSC_Scheduler::queue_counts();
		echo '<div class="fsc-card fsc-queue"><h2>' . esc_html__( 'Background queue', 'form-sync-core' ) . '</h2><p>';
		/* translators: %d count */
		echo esc_html( sprintf( _n( '%d submission is due to be sent now.', '%d submissions are due to be sent now.', $due, 'form-sync-core' ), $due ) );
		if ( null !== $q ) {
			/* translators: 1 pending jobs 2 failed jobs */
			echo ' ' . esc_html( sprintf( __( 'Form Sync jobs waiting: %1$d. Jobs that crashed in the last day: %2$d.', 'form-sync-core' ), $q['pending'], $q['failed'] ) );
		}
		echo '</p>';
		if ( null !== $q && $q['overdue'] > 0 ) {
			echo '<p class="fsc-warn" style="margin-left:0">' . esc_html__( 'Some jobs are more than 5 minutes late. Your site\'s background tasks may only run when someone visits. For reliable sending, ask your host to add a real cron job for wp-cron.php (every 1 to 5 minutes).', 'form-sync-core' ) . '</p>';
		}
		if ( $due > 0 ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			echo '<input type="hidden" name="action" value="fsc_run_now">';
			wp_nonce_field( 'fsc_run_now' );
			echo '<button class="button button-primary">' . esc_html__( 'Send due items now', 'form-sync-core' ) . '</button></form> ';
		}
		if ( null !== $q ) {
			$url = add_query_arg(
				array(
					'page' => 'action-scheduler',
					's'    => 'form-sync-core',
				),
				admin_url( 'tools.php' )
			);
			echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Show only Form Sync jobs in Scheduled Actions', 'form-sync-core' ) . '</a>';
		}
		echo '</div>';
	}

	public static function handle_run_now() {
		self::guard( 'fsc_run_now' );
		$n = FSC_Chain::run_due_now();
		/* translators: %d count */
		self::flash( 'success', sprintf( _n( 'Processed %d submission.', 'Processed %d submissions.', $n, 'form-sync-core' ), $n ) );
		self::back( 'fsc-status' );
	}

	public static function handle_send_anyway() {
		self::guard( 'fsc_send_anyway' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $id && FSC_Submission::send_anyway( $id ) ) {
			self::flash( 'success', __( 'Sending it anyway. Refresh in a minute to see the result.', 'form-sync-core' ) );
		} else {
			self::flash( 'error', __( 'Only Blocked submissions can be sent anyway.', 'form-sync-core' ) );
		}
		self::back( 'fsc-status', array( 'state' => 'blocked' ) );
	}

	public static function handle_retry() {
		self::guard( 'fsc_retry' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $id && FSC_Submission::retry_now( $id ) ) {
			self::flash( 'success', __( 'Retry queued. Refresh in a minute to see the result.', 'form-sync-core' ) );
		} else {
			self::flash( 'error', __( 'Only Failed submissions can be retried.', 'form-sync-core' ) );
		}
		self::back( 'fsc-status', array( 'state' => 'failed' ) );
	}

	/* ---------------- Send older entries ---------------- */

	public static function page_backfill() {
		$forms = self::all_forms( true );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview.
		$p       = FSC_Backfill::params_from_request( $_GET );
		$preview = isset( $_GET['preview'] ) ? FSC_Backfill::preview( $p ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$job     = FSC_Backfill::job();

		self::header( __( 'Form Sync: Send older entries', 'form-sync-core' ) );

		if ( $job ) {
			$label = isset( $forms[ $job['params']['form'] ] ) ? $forms[ $job['params']['form'] ] : $job['params']['form'];
			echo '<div class="fsc-card fsc-job">';
			if ( 'running' === $job['status'] ) {
				$done = (int) $job['queued'] + (int) $job['skipped'];
				$pct  = $job['total'] ? min( 100, round( 100 * $done / $job['total'] ) ) : 0;
				/* translators: %s form name */
				echo '<h2>' . esc_html( sprintf( __( 'Sending older entries from "%s"…', 'form-sync-core' ), $label ) ) . '</h2>';
				echo '<div class="fsc-progress"><span style="width:' . esc_attr( $pct ) . '%"></span></div>';
				/* translators: 1 queued 2 total */
				echo '<p>' . esc_html( sprintf( __( '%1$d of %2$d queued. They are sent about one every 2 seconds. This page refreshes every 10 seconds.', 'form-sync-core' ), $done, $job['total'] ) ) . '</p>';
				echo '<meta http-equiv="refresh" content="10">';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="fsc_backfill_cancel">';
				wp_nonce_field( 'fsc_backfill_cancel' );
				echo '<button class="button">' . esc_html__( 'Stop', 'form-sync-core' ) . '</button> <span class="description">' . esc_html__( 'Entries already queued will still be sent.', 'form-sync-core' ) . '</span></form>';
			} else {
				$titles = array(
					'done'      => __( 'Older entries queued', 'form-sync-core' ),
					'cancelled' => __( 'Stopped', 'form-sync-core' ),
					'failed'    => __( 'Could not finish', 'form-sync-core' ),
				);
				echo '<h2>' . esc_html( ( isset( $titles[ $job['status'] ] ) ? $titles[ $job['status'] ] : $job['status'] ) . ': ' . $label ) . '</h2>';
				/* translators: 1 queued 2 skipped */
				echo '<p>' . esc_html( sprintf( __( '%1$d entries were queued to send. %2$d were skipped (draft or could not be read).', 'form-sync-core' ), $job['queued'], $job['skipped'] ) ) . ' ';
				echo '<a href="' . esc_url( add_query_arg( array( 'page' => 'fsc-status', 'form' => $job['params']['form'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'See results on the Status screen', 'form-sync-core' ) . '</a></p>';
				if ( $job['error'] ) {
					echo '<p class="fsc-error">' . esc_html( $job['error'] ) . '</p>';
				}
			}
			echo '</div>';
		}
		?>
		<p><?php esc_html_e( 'Send entries that were saved before Form Sync was set up for a form. Each one goes to the form\'s current destinations, in order, with the usual retries. Entries already handled by Form Sync are never sent twice.', 'form-sync-core' ); ?>
		<?php
		if ( FSC_Plugin::instance()->adapter( 'divi' ) ) {
			esc_html_e( 'Divi does not save contact form entries, so its forms are not listed here.', 'form-sync-core' );
		}
		?>
		</p>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fsc-card">
			<input type="hidden" name="page" value="fsc-backfill">
			<input type="hidden" name="preview" value="1">
			<p><label><?php esc_html_e( 'Form', 'form-sync-core' ); ?><br>
				<select name="form">
					<option value=""><?php esc_html_e( 'Choose a form', 'form-sync-core' ); ?></option>
					<?php foreach ( $forms as $k => $n ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $p['form'], $k ); ?>><?php echo esc_html( $n ); ?></option>
					<?php endforeach; ?>
				</select></label></p>
			<p><label><?php esc_html_e( 'Submitted from', 'form-sync-core' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $p['from'] ); ?>"></label>
				<label><?php esc_html_e( 'to', 'form-sync-core' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $p['to'] ); ?>"></label>
				<span class="description"><?php esc_html_e( '(optional, leave empty for all)', 'form-sync-core' ); ?></span></p>
			<p><button class="button"><?php esc_html_e( 'Count older entries', 'form-sync-core' ); ?></button></p>
		</form>
		<?php
		if ( is_wp_error( $preview ) ) {
			echo '<p class="fsc-error">' . esc_html( $preview->get_error_message() ) . '</p>';
		} elseif ( $preview ) {
			$labels = array();
			foreach ( $preview['chain'] as $slug ) {
				$labels[] = FSC_Plugin::destination( $slug )->label();
			}
			?>
			<div class="fsc-card">
				<h2>
					<?php
					/* translators: %d count */
					echo esc_html( sprintf( _n( '%d older entry found', '%d older entries found', $preview['count'], 'form-sync-core' ), $preview['count'] ) );
					?>
				</h2>
				<p><?php echo esc_html__( 'They will be sent to:', 'form-sync-core' ) . ' <strong>' . esc_html( implode( ' → ', $labels ) ) . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<ul class="fsc-notes">
					<?php if ( in_array( 'google_sheets', $preview['chain'], true ) ) : ?>
						<li><?php esc_html_e( 'Google Sheets: rows are added at the bottom. If some of these are already in the sheet (for example you copied them by hand), they will appear twice.', 'form-sync-core' ); ?></li>
					<?php endif; ?>
					<?php if ( in_array( 'mailchimp', $preview['chain'], true ) ) : ?>
						<li><?php esc_html_e( 'Mailchimp: new contacts get this form\'s status setting (Pending = they get a confirmation email). Existing contacts keep their status. Only send people who agreed to hear from you.', 'form-sync-core' ); ?></li>
					<?php endif; ?>
					<?php if ( in_array( 'hubspot', $preview['chain'], true ) ) : ?>
						<li><?php esc_html_e( 'HubSpot: contacts that already exist (same email) are updated, not duplicated.', 'form-sync-core' ); ?></li>
					<?php endif; ?>
				</ul>
				<?php if ( $preview['count'] > 0 && ! FSC_Backfill::is_running() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="fsc_backfill">
						<?php wp_nonce_field( 'fsc_backfill' ); ?>
						<?php foreach ( array( 'form', 'from', 'to' ) as $k ) : ?>
							<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $p[ $k ] ); ?>">
						<?php endforeach; ?>
						<p><label><input type="checkbox" name="confirm" value="1" id="fsc-confirm"> <?php esc_html_e( 'Send these older entries to the destinations above.', 'form-sync-core' ); ?></label></p>
						<p><button class="button button-primary" id="fsc-delete" disabled><?php esc_html_e( 'Send older entries', 'form-sync-core' ); ?></button></p>
					</form>
				<?php endif; ?>
			</div>
			<?php
		}
		echo '</div>';
	}

	public static function handle_backfill() {
		self::guard( 'fsc_backfill' );
		$p = FSC_Backfill::params_from_request( $_POST );
		if ( empty( $_POST['confirm'] ) ) {
			self::flash( 'error', __( 'Please tick the confirmation box first.', 'form-sync-core' ) );
			self::back( 'fsc-backfill', array( 'form' => $p['form'], 'from' => $p['from'], 'to' => $p['to'], 'preview' => 1 ) );
		}
		$r = FSC_Backfill::start( $p );
		if ( is_wp_error( $r ) ) {
			self::flash( 'error', $r->get_error_message() );
		} else {
			self::flash( 'success', __( 'Started. Older entries are being queued in the background.', 'form-sync-core' ) );
		}
		self::back( 'fsc-backfill' );
	}

	public static function handle_backfill_cancel() {
		self::guard( 'fsc_backfill_cancel' );
		FSC_Backfill::cancel();
		self::back( 'fsc-backfill' );
	}

	/* ---------------- Purge ---------------- */

	public static function page_purge() {
		$forms = self::all_forms();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview.
		$p       = FSC_Purge::params_from_request( $_GET );
		$preview = isset( $_GET['preview'] ) ? FSC_Purge::preview( $p ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$job_id  = isset( $_GET['job'] ) ? absint( $_GET['job'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$job     = $job_id ? FSC_Purge::get_job( $job_id ) : null;

		self::header( __( 'Form Sync: Purge', 'form-sync-core' ) );

		if ( $job ) {
			self::render_job( $job );
		}
		?>
		<p><?php esc_html_e( 'Delete submissions that were delivered to every destination. Pending and Failed submissions are always kept. Nothing is ever deleted automatically.', 'form-sync-core' ); ?></p>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fsc-card">
			<input type="hidden" name="page" value="fsc-purge">
			<input type="hidden" name="preview" value="1">
			<p><label><?php esc_html_e( 'Form', 'form-sync-core' ); ?><br>
				<select name="form">
					<option value=""><?php esc_html_e( 'All forms', 'form-sync-core' ); ?></option>
					<?php foreach ( $forms as $k => $n ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $p['form'], $k ); ?>><?php echo esc_html( $n ); ?></option>
					<?php endforeach; ?>
				</select></label></p>
			<p><label><?php esc_html_e( 'Received from', 'form-sync-core' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $p['from'] ); ?>"></label>
				<label><?php esc_html_e( 'to', 'form-sync-core' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $p['to'] ); ?>"></label>
				<span class="description"><?php esc_html_e( '(optional)', 'form-sync-core' ); ?></span></p>
			<p><label><input type="checkbox" name="blocked" value="1" <?php checked( $p['blocked'] ); ?>> <?php esc_html_e( 'Also delete Blocked submissions (failed the email check, never sent anywhere)', 'form-sync-core' ); ?></label></p>
			<p><label><input type="checkbox" name="preinstall" value="1" <?php checked( $p['preinstall'] ); ?>> <?php esc_html_e( 'Also delete entries from before this plugin was installed (they were never synced), older than:', 'form-sync-core' ); ?></label>
				<input type="date" name="preinstall_before" value="<?php echo esc_attr( $p['preinstall_before'] ); ?>"></p>
			<p><button class="button"><?php esc_html_e( 'Show what would be deleted', 'form-sync-core' ); ?></button></p>
		</form>

		<?php if ( $preview ) : ?>
			<?php $total = $preview['delete'] + $preview['preinstall'] + ( $p['blocked'] ? $preview['blocked'] : 0 ); ?>
			<div class="fsc-card">
				<h2><?php esc_html_e( 'Summary', 'form-sync-core' ); ?></h2>
				<ul class="fsc-summary">
					<li><strong><?php echo (int) $preview['delete']; ?></strong> <?php esc_html_e( 'Success submissions will be deleted', 'form-sync-core' ); ?></li>
					<?php if ( $p['preinstall'] ) : ?>
						<li><strong><?php echo (int) $preview['preinstall']; ?></strong> <?php esc_html_e( 'pre-install entries will be deleted', 'form-sync-core' ); ?>
						<?php if ( '' === $p['preinstall_before'] ) : ?><span class="fsc-warn"><?php esc_html_e( 'Pick a date to include pre-install entries.', 'form-sync-core' ); ?></span><?php endif; ?></li>
					<?php endif; ?>
					<li><strong><?php echo (int) $preview['pending']; ?></strong> <?php esc_html_e( 'Pending submissions will be kept', 'form-sync-core' ); ?></li>
					<li><strong><?php echo (int) $preview['failed']; ?></strong> <?php esc_html_e( 'Failed submissions will be kept', 'form-sync-core' ); ?></li>
					<li><strong><?php echo (int) $preview['blocked']; ?></strong> <?php echo $p['blocked'] ? esc_html__( 'Blocked submissions will be deleted', 'form-sync-core' ) : esc_html__( 'Blocked submissions will be kept', 'form-sync-core' ); ?></li>
				</ul>
				<?php if ( $total > 0 ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="fsc-purge-form">
						<input type="hidden" name="action" value="fsc_purge">
						<?php wp_nonce_field( 'fsc_purge' ); ?>
						<?php foreach ( array( 'form', 'from', 'to', 'preinstall_before' ) as $k ) : ?>
							<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $p[ $k ] ); ?>">
						<?php endforeach; ?>
						<?php if ( $p['preinstall'] ) : ?>
							<input type="hidden" name="preinstall" value="1">
						<?php endif; ?>
						<?php if ( $p['blocked'] ) : ?>
							<input type="hidden" name="blocked" value="1">
						<?php endif; ?>
						<p><label><input type="checkbox" name="confirm" value="1" id="fsc-confirm"> <?php esc_html_e( 'I have checked that these submissions exist in my destinations. I understand that once deleted here, there is no record of them on this site.', 'form-sync-core' ); ?></label></p>
						<p class="description"><?php esc_html_e( 'After deleting, the tables are optimized. This may take a moment on large tables.', 'form-sync-core' ); ?></p>
						<p><button class="button button-primary button-danger" id="fsc-delete" disabled><?php esc_html_e( 'Delete', 'form-sync-core' ); ?></button></p>
					</form>
				<?php else : ?>
					<p><?php esc_html_e( 'Nothing to delete for this selection.', 'form-sync-core' ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Purge history', 'form-sync-core' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Counts only. No personal data is kept here.', 'form-sync-core' ); ?></p>
		<table class="widefat striped fsc-table">
			<thead><tr><th><?php esc_html_e( 'Date', 'form-sync-core' ); ?></th><th><?php esc_html_e( 'Result', 'form-sync-core' ); ?></th><th><?php esc_html_e( 'Deleted', 'form-sync-core' ); ?></th><th><?php esc_html_e( 'Kept pending', 'form-sync-core' ); ?></th><th><?php esc_html_e( 'Kept failed', 'form-sync-core' ); ?></th><th><?php esc_html_e( 'Forms', 'form-sync-core' ); ?></th><th><?php esc_html_e( 'Table size before → after', 'form-sync-core' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( FSC_Purge::recent() as $j ) : ?>
				<tr>
					<td><?php echo esc_html( FSC_Util::local( $j->created_at ) ); ?></td>
					<td><?php echo esc_html( 'failed' === $j->status ? __( 'Stopped: ', 'form-sync-core' ) . $j->failed_step : $j->status ); ?></td>
					<td><?php echo (int) $j->deleted; ?><?php echo $j->deleted_preinstall ? ' + ' . (int) $j->deleted_preinstall . ' ' . esc_html__( 'pre-install', 'form-sync-core' ) : ''; ?></td>
					<td><?php echo (int) $j->kept_pending; ?></td>
					<td><?php echo (int) $j->kept_failed; ?></td>
					<td><?php echo esc_html( str_replace( ',', ', ', (string) $j->form_ids ) ); ?></td>
					<td><?php echo esc_html( ( null !== $j->size_before ? size_format( $j->size_before ) : '?' ) . ' → ' . ( null !== $j->size_after ? size_format( $j->size_after ) : '…' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	private static function render_job( $job ) {
		$done = (int) $job->deleted + (int) $job->deleted_preinstall;
		echo '<div class="fsc-card fsc-job">';
		if ( 'running' === $job->status ) {
			$pct = $job->total_to_delete ? min( 100, round( 100 * $done / $job->total_to_delete ) ) : 0;
			echo '<h2>' . esc_html__( 'Purge running in the background…', 'form-sync-core' ) . '</h2>';
			echo '<div class="fsc-progress"><span style="width:' . esc_attr( $pct ) . '%"></span></div>';
			/* translators: 1 done 2 total */
			echo '<p>' . esc_html( sprintf( __( '%1$d of %2$d deleted. This page refreshes every 5 seconds.', 'form-sync-core' ), $done, $job->total_to_delete ) ) . '</p>';
			echo '<meta http-equiv="refresh" content="5">';
		} elseif ( 'done' === $job->status ) {
			echo '<h2>' . esc_html__( 'Purge complete', 'form-sync-core' ) . '</h2><ul class="fsc-summary">';
			echo '<li><strong>' . (int) $job->deleted . '</strong> ' . esc_html__( 'Success submissions deleted', 'form-sync-core' ) . '</li>';
			if ( $job->deleted_preinstall ) {
				echo '<li><strong>' . (int) $job->deleted_preinstall . '</strong> ' . esc_html__( 'pre-install entries deleted', 'form-sync-core' ) . '</li>';
			}
			echo '<li><strong>' . (int) $job->kept_pending . '</strong> ' . esc_html__( 'Pending kept', 'form-sync-core' ) . '</li>';
			echo '<li><strong>' . (int) $job->kept_failed . '</strong> ' . esc_html__( 'Failed kept', 'form-sync-core' ) . '</li>';
			echo '<li>' . esc_html__( 'Tables optimized. Size:', 'form-sync-core' ) . ' ' . esc_html( ( null !== $job->size_before ? size_format( $job->size_before ) : '?' ) . ' → ' . ( null !== $job->size_after ? size_format( $job->size_after ) : '?' ) ) . '</li>';
			echo '</ul>';
		} else {
			echo '<h2 class="fsc-error">' . esc_html__( 'Purge stopped', 'form-sync-core' ) . '</h2>';
			echo '<p>' . esc_html( $job->failed_step ) . '</p>';
			/* translators: %d count */
			echo '<p>' . esc_html( sprintf( __( '%d were deleted before it stopped. Later steps were not run.', 'form-sync-core' ), $done ) ) . '</p>';
		}
		echo '</div>';
	}

	public static function handle_purge() {
		self::guard( 'fsc_purge' );
		if ( empty( $_POST['confirm'] ) ) {
			self::flash( 'error', __( 'Please tick the confirmation box first.', 'form-sync-core' ) );
			self::back( 'fsc-purge' );
		}
		$p      = FSC_Purge::params_from_request( $_POST );
		$job_id = FSC_Purge::start( $p );
		self::back( 'fsc-purge', array( 'job' => $job_id ) );
	}

	/* ---------------- Pro licence and requests ---------------- */

	public static function page_licence() {
		$st  = FSC_License::state();
		$pro = FSC_License::is_pro();
		self::header( __( 'Form Sync Pro', 'form-sync-core' ) );
		?>
		<div class="fsc-card">
			<h2><?php esc_html_e( 'Free and Pro', 'form-sync-core' ); ?></h2>
			<p><?php esc_html_e( 'Form Sync is free with Google Sheets. Form Sync Pro adds Mailchimp, HubSpot and Zapier / webhooks (which also work with Make and n8n), and you can ask us to build another connection for you. It also lets AI assistants such as Claude and ChatGPT check your forms.', 'form-sync-core' ); ?></p>
			<?php if ( $pro ) : ?>
				<p class="fsc-ok"><strong><?php esc_html_e( 'Form Sync Pro is active on this site.', 'form-sync-core' ); ?></strong>
				<?php
				if ( FSC_License::expires() ) {
					$until = wp_date( get_option( 'date_format' ), FSC_License::expires() );
					if ( FSC_License::is_trial() ) {
						/* translators: %s: date */
						echo esc_html( ' ' . sprintf( __( 'Free trial until %s. Nothing is charged; buy a plan with the same email address and this key keeps working.', 'form-sync-core' ), $until ) );
						echo ' <a href="' . esc_url( FSC_License::store_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'See the plans', 'form-sync-core' ) . '</a>';
					} else {
						/* translators: %s: date */
						echo esc_html( ' ' . sprintf( __( 'Paid until %s.', 'form-sync-core' ), $until ) );
					}
				}
				?>
				</p>
			<?php else : ?>
				<?php $try = FSC_License::trial_offer(); ?>
				<?php if ( $try ) : ?>
					<p><a class="button button-primary" href="<?php echo esc_url( $try['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( /* translators: %d: days */ __( 'Try Pro free for %d days, no card needed', 'form-sync-core' ), $try['days'] ) ); ?></a></p>
					<p class="description"><?php esc_html_e( 'The button opens our store, where you get a free account and your trial key. Paste the key below. When the trial ends you are back on the free version, and your Pro settings stay saved.', 'form-sync-core' ); ?></p>
				<?php endif; ?>
				<p><a class="button<?php echo $try ? '' : ' button-primary'; ?>" href="<?php echo esc_url( FSC_License::store_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get Form Sync Pro', 'form-sync-core' ); ?></a></p>
			<?php endif; ?>
		</div>

		<div class="fsc-card">
			<h2><?php esc_html_e( 'Licence key', 'form-sync-core' ); ?></h2>
			<?php if ( '' !== FSC_License::key() ) : ?>
				<?php $key = FSC_License::key(); ?>
				<p><?php esc_html_e( 'Key:', 'form-sync-core' ); ?> <code><?php echo esc_html( substr( $key, 0, 4 ) . str_repeat( '•', 12 ) . substr( $key, -5 ) ); ?></code>
				<?php if ( ! $pro ) : ?>
					<br><span class="fsc-error">
					<?php
					echo esc_html( ! empty( $st['message'] ) ? $st['message'] : __( 'This licence is not active. Renew it on the store, or enter another key.', 'form-sync-core' ) );
					?>
					</span>
					<a href="<?php echo esc_url( FSC_License::store_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( isset( $st['status'] ) && 'trial_ended' === $st['status'] ? __( 'See the plans', 'form-sync-core' ) : __( 'Renew', 'form-sync-core' ) ); ?></a>
				<?php endif; ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="fsc_licence">
					<input type="hidden" name="do" value="check">
					<?php wp_nonce_field( 'fsc_licence' ); ?>
					<p><?php submit_button( __( 'Check the licence again', 'form-sync-core' ), 'secondary', 'submit', false ); ?></p>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="fsc_licence">
					<input type="hidden" name="do" value="remove">
					<?php wp_nonce_field( 'fsc_licence' ); ?>
					<?php submit_button( __( 'Remove the key from this site', 'form-sync-core' ), 'secondary', 'submit', false ); ?>
					<p class="description"><?php esc_html_e( 'Frees this site on your licence so you can use it elsewhere. Your Pro settings stay saved here.', 'form-sync-core' ); ?></p>
				</form>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="fsc_licence">
					<input type="hidden" name="do" value="add">
					<?php wp_nonce_field( 'fsc_licence' ); ?>
					<p><input type="text" name="key" class="regular-text code" autocomplete="off" placeholder="FSC-XXXXX-XXXXX-XXXXX-XXXXX">
					<?php submit_button( __( 'Activate', 'form-sync-core' ), 'primary', 'submit', false ); ?></p>
					<p class="description"><?php esc_html_e( 'You find your key in My Account → My plugins on the store.', 'form-sync-core' ); ?></p>
				</form>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Privacy: once a day this site asks the store for updates and (with a key) checks the licence. It sends only the plugin version, this site\'s address and the key.', 'form-sync-core' ); ?></p>
		</div>

		<div class="fsc-card" id="fsc-assistant">
			<h2><?php esc_html_e( 'AI assistant', 'form-sync-core' ); ?> <span class="fsc-pro-badge">PRO</span></h2>
			<p><?php esc_html_e( 'Ask Claude, ChatGPT or another AI assistant "Did any form submissions fail this week?" or "Send the failed ones again".', 'form-sync-core' ); ?></p>
			<?php if ( $pro ) : ?>
				<ol>
					<li><?php esc_html_e( 'In Plugins → Add Plugin, search for "WPVibe", then install and activate it. It is made by another company and has its own account, with a free plan.', 'form-sync-core' ); ?></li>
					<li><?php esc_html_e( 'Open the WPVibe menu and follow its steps to connect this website and your AI assistant.', 'form-sync-core' ); ?></li>
					<li><?php esc_html_e( 'Start a new chat and ask. There is nothing to set up in Form Sync.', 'form-sync-core' ); ?></li>
				</ol>
				<p class="description"><?php esc_html_e( 'The assistant sees counts, form names and error messages, not what visitors typed. Before it sends anything, it has to show you what and ask.', 'form-sync-core' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="fsc-card fsc-request" id="fsc-request">
			<h2><?php esc_html_e( 'Request a connection', 'form-sync-core' ); ?> <span class="fsc-pro-badge">PRO</span></h2>
			<?php if ( $pro ) : ?>
				<p><?php esc_html_e( 'Need Form Sync to send to another service (a CRM, an email tool, your own system)? Tell us which one and what should happen, and we will build it for you.', 'form-sync-core' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="fsc_request">
					<?php wp_nonce_field( 'fsc_request' ); ?>
					<p><label><?php esc_html_e( 'Service', 'form-sync-core' ); ?><br><input type="text" name="service" class="regular-text" maxlength="80" required placeholder="<?php esc_attr_e( 'e.g. Pipedrive', 'form-sync-core' ); ?>"></label></p>
					<p><label><?php esc_html_e( 'What should happen?', 'form-sync-core' ); ?><br><textarea name="message" rows="5" maxlength="3000" required></textarea></label></p>
					<p><label><?php esc_html_e( 'Reply to', 'form-sync-core' ); ?><br><input type="email" name="email" class="regular-text" required value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>"></label></p>
					<?php submit_button( __( 'Send request', 'form-sync-core' ), 'primary', 'submit', false ); ?>
					<p class="description"><?php esc_html_e( 'Sent through the store with your licence. Only what you typed here, the site address and your licence are included.', 'form-sync-core' ); ?></p>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'With Form Sync Pro you can ask us to build a connection to another service, and we build it for you.', 'form-sync-core' ); ?></p>
			<?php endif; ?>
		</div>
		</div>
		<?php
	}

	public static function handle_licence() {
		self::guard( 'fsc_licence' );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'check' === $do ) {
			FSC_License::check();
			FSC_License::refresh_updates();
			self::flash( FSC_License::is_pro() ? 'success' : 'error', FSC_License::is_pro() ? __( 'Form Sync Pro is active on this site.', 'form-sync-core' ) : __( 'The store says this licence is not active.', 'form-sync-core' ) );
		} elseif ( 'remove' === $do ) {
			FSC_License::deactivate();
			self::flash( 'success', __( 'The key was removed from this site. Your Pro settings are kept.', 'form-sync-core' ) );
		} else {
			$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
			$r   = FSC_License::activate( $key );
			self::flash( $r['success'] ? 'success' : 'error', $r['message'] );
		}
		self::back( 'fsc-licence' );
	}

	public static function handle_request() {
		self::guard( 'fsc_request' );
		$service = isset( $_POST['service'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['service'] ) ), 0, 80 ) : '';
		$message = isset( $_POST['message'] ) ? substr( sanitize_textarea_field( wp_unslash( $_POST['message'] ) ), 0, 3000 ) : '';
		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( '' === trim( $service ) || '' === trim( $message ) || ! is_email( $email ) ) {
			self::flash( 'error', __( 'Please fill in the service, what should happen and a valid email address.', 'form-sync-core' ) );
			self::back( 'fsc-licence' );
		}
		/* translators: %s: service name */
		$r = FSC_License::request( $email, sprintf( __( 'Connection request: %s', 'form-sync-core' ), $service ), $message . "\n\n" . sprintf( 'Form Sync %s, WordPress %s', FSC_VERSION, get_bloginfo( 'version' ) ) );
		self::flash( $r['success'] ? 'success' : 'error', $r['message'] );
		self::back( 'fsc-licence' );
	}

	public static function handle_webhook_secret() {
		self::guard( 'fsc_webhook_secret' );
		if ( FSC_License::is_pro() ) {
			FSC_Dest_Webhook::regenerate_secret();
			self::flash( 'success', __( 'A new signing secret was made. Update it in any receiver that checks signatures.', 'form-sync-core' ) );
		}
		self::back( 'fsc-settings' );
	}

	public static function handle_webhook_test() {
		self::guard( 'fsc_webhook_test' );
		$sel   = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : '';
		$forms = self::all_forms();
		$d     = FSC_Plugin::destination( 'webhook' );
		if ( ! isset( $forms[ $sel ] ) || ! $d || $d->is_locked() ) {
			self::back( 'fsc-forms' );
		}
		list( $source, $form_id ) = explode( ':', $sel, 2 );
		$cfg                      = FSC_Settings::form( $source, $form_id );
		$dcfg                     = isset( $cfg['dest']['webhook'] ) ? (array) $cfg['dest']['webhook'] : array();
		$url                      = FSC_Dest_Webhook::url_from_cfg( $dcfg );
		if ( '' === $url ) {
			self::flash( 'error', __( 'Paste the webhook address and save first.', 'form-sync-core' ) );
		} else {
			$r = $d->post( $url, FSC_Dest_Webhook::sample( $source, $form_id ), $dcfg, true );
			self::flash( $r->ok ? 'success' : 'error', $d->label() . ': ' . ( $r->ok ? __( 'Test sent.', 'form-sync-core' ) . ' ' . $r->message : $r->message ) );
		}
		self::back( 'fsc-forms', array( 'form' => $sel ) );
	}
}
