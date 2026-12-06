<?php
/**
 * Tools > Monomi: list (by score), details, re-analyze, template overrides, settings.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Admin;

use MT8\Monomi\Analyzer;
use MT8\Monomi\Evidence\Code_Differ;
use MT8\Monomi\Evidence\Forum_Monitor;
use MT8\Monomi\Evidence\Template_Checker;
use MT8\Monomi\Evidence\Usage_Scanner;
use MT8\Monomi\Plugin;
use MT8\Monomi\Rule_Scorer;
use MT8\Monomi\Score_Composer;
use MT8\Monomi\Store;
use const MT8\Monomi\PLUGIN_FILE;
use const MT8\Monomi\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page.
 */
class Admin_Page {

	const SLUG = 'monomi';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the Tools submenu.
	 *
	 * @return void
	 */
	public static function menu() {
		if ( ! Plugin::current_user_can_use() ) {
			return;
		}
		add_management_page(
			__( 'Monomi', 'monomi' ),
			__( 'Monomi', 'monomi' ),
			'update_plugins',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * URL of the page.
	 *
	 * @param string $anchor Optional anchor (slug).
	 * @return string
	 */
	public static function url( $anchor = '' ) {
		$url = admin_url( 'tools.php?page=' . self::SLUG );
		return $anchor ? $url . '#monomi-' . rawurlencode( $anchor ) : $url;
	}

	/**
	 * URL of the template overrides tab.
	 *
	 * @return string
	 */
	public static function templates_url() {
		return admin_url( 'tools.php?page=' . self::SLUG . '&tab=templates' );
	}

	/**
	 * URL of the settings tab.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'tools.php?page=' . self::SLUG . '&tab=settings' );
	}

	/**
	 * Registers settings (Settings API; nonce and capability handled by options.php).
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting(
			'monomi_settings_group',
			Store::OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Store::class, 'sanitize_settings' ),
				'default'           => Store::DEFAULT_SETTINGS,
			)
		);
		add_filter(
			'option_page_capability_monomi_settings_group',
			static function () {
				return 'update_plugins';
			}
		);
	}

	/**
	 * Enqueues assets on the plugin's screens.
	 *
	 * @param string $hook_suffix Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ) {
		$screens = array( 'tools_page_' . self::SLUG, 'plugins.php', 'update-core.php' );
		if ( ! in_array( $hook_suffix, $screens, true ) || ! Plugin::current_user_can_use() ) {
			return;
		}
		$base = plugin_dir_url( PLUGIN_FILE );
		wp_enqueue_style( 'monomi-admin', $base . 'assets/admin.css', array(), VERSION );
		wp_enqueue_script( 'monomi-admin', $base . 'assets/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), VERSION, true );
		wp_set_script_translations( 'monomi-admin', 'monomi' );

		$data = array(
			'screen'  => $hook_suffix,
			'pageUrl' => self::url(),
			'badges'  => array(),
		);
		if ( 'update-core.php' === $hook_suffix ) {
			foreach ( Plugin::analyzer()->list_scores() as $row ) {
				$data['badges'][ $row['file'] ] = array(
					'slug' => $row['slug'],
					'html' => self::badge( $row['result'], $row['slug'] ),
				);
			}
		}
		wp_add_inline_script( 'monomi-admin', 'window.monomiAdmin = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Badge HTML for a result (or an "Analyze" button).
	 *
	 * @param array|null $result  Result.
	 * @param string     $slug    Slug.
	 * @param bool       $compact True on the Plugins and Updates screens (note and "Details" link inline);
	 *                            false in Monomi's own list (note on its own line, no link).
	 * @return string
	 */
	public static function badge( $result, $slug, $compact = true ) {
		if ( ! $result ) {
			return sprintf(
				'<button type="button" class="button button-small monomi-analyze" data-slug="%1$s">%2$s</button>',
				esc_attr( $slug ),
				esc_html__( 'Analyze update risk', 'monomi' )
			);
		}
		$levels = Score_Composer::level_labels();
		$level  = isset( $levels[ $result['level'] ] ) ? $levels[ $result['level'] ] : $result['level'];
		$note   = self::evidence_note( $result );
		$label  = 'blocker' === $result['level']
			/* translators: %s: level label. */
			? sprintf( __( 'Risk: %s', 'monomi' ), $level )
			/* translators: 1: level label, 2: score. */
			: sprintf( __( 'Risk: %1$s (%2$d)', 'monomi' ), $level, (int) $result['score'] );

		$html = sprintf(
			'<span class="monomi-badge monomi-level-%1$s">%2$s</span>',
			esc_attr( $result['level'] ),
			esc_html( $label )
		);
		if ( 'security' === $result['urgency'] ) {
			$html .= ' <span class="monomi-badge monomi-urgent">' . esc_html__( 'Security fix', 'monomi' ) . '</span>';
		}
		$sep = $compact ? ' ' : '<br />';
		if ( Analyzer::is_partial( $result ) ) {
			$html .= $sep . '<span class="monomi-collecting">' . esc_html__( 'Collecting evidence…', 'monomi' ) . '</span>';
		} elseif ( '' !== $note ) {
			$html .= $sep . '<span class="monomi-note">' . esc_html( $note ) . '</span>';
		}
		if ( $compact ) {
			$html .= sprintf( ' <a href="%1$s">%2$s</a>', esc_url( self::url( $slug ) ), esc_html__( 'Details', 'monomi' ) );
		}
		return $html;
	}

	/**
	 * Short note about the evidence (plugin rows), e.g. "3 template overrides become outdated".
	 *
	 * @param array $result Result.
	 * @return string
	 */
	public static function evidence_note( array $result ) {
		$code = self::code_note( $result );
		if ( '' !== $code ) {
			return $code;
		}
		$forum = self::forum_note( $result );
		if ( '' !== $forum && empty( $result['evidence']['templates']['counts']['outdated_after_update'] ) ) {
			return $forum;
		}
		if ( empty( $result['evidence']['templates']['counts'] ) ) {
			return '';
		}
		$c = $result['evidence']['templates']['counts'];
		if ( $c['outdated_after_update'] > 0 ) {
			/* translators: %d: number of template files. */
			return sprintf( _n( '%d template override becomes outdated.', '%d template overrides become outdated.', $c['outdated_after_update'], 'monomi' ), $c['outdated_after_update'] );
		}
		if ( $c['already_outdated'] > 0 ) {
			/* translators: %d: number of template files. */
			return sprintf( _n( '%d template override is already outdated.', '%d template overrides are already outdated.', $c['already_outdated'], 'monomi' ), $c['already_outdated'] );
		}
		if ( $c['source_changed'] + $c['source_removed'] > 0 ) {
			/* translators: %d: number of template files. */
			return sprintf( _n( '%d overridden template changes.', '%d overridden templates change.', $c['source_changed'] + $c['source_removed'], 'monomi' ), $c['source_changed'] + $c['source_removed'] );
		}
		return '';
	}

	/**
	 * Short note about the forum evidence (only when it added points).
	 *
	 * @param array $result Result.
	 * @return string
	 */
	public static function forum_note( array $result ) {
		if ( empty( $result['evidence']['forum']['status'] ) || 'complete' !== $result['evidence']['forum']['status'] ) {
			return '';
		}
		foreach ( $result['rule_signals'] as $signal ) {
			if ( isset( $signal['id'] ) && 'forum_regressions' === $signal['id'] ) {
				$count = (int) $result['evidence']['forum']['bugs_after'];
				/* translators: %d: number of forum topics. */
				return sprintf( _n( '%d bug report in the forum since the release.', '%d bug reports in the forum since the release.', $count, 'monomi' ), $count );
			}
		}
		return '';
	}

	/**
	 * Short note about the code evidence, e.g. "2 removed functions are used by the theme, other plugins or mu-plugins."
	 *
	 * @param array $result Result.
	 * @return string
	 */
	public static function code_note( array $result ) {
		if ( empty( $result['evidence']['code']['signals'] ) ) {
			return '';
		}
		$s = $result['evidence']['code']['signals'];
		if ( $s['removed_used'] > 0 ) {
			/* translators: %d: number of functions, classes, methods or constants. */
			return sprintf( _n( '%d removed function or class is used by the theme, another plugin or a mu-plugin.', '%d removed functions or classes are used by the theme, other plugins or mu-plugins.', $s['removed_used'], 'monomi' ), $s['removed_used'] );
		}
		$other = $s['removed_used_guarded'] + $s['signature_used'] + $s['hook_removed_used'] + $s['block_removed_used'] + $s['handle_removed_used'];
		if ( $other > 0 ) {
			/* translators: %d: number of names. */
			return sprintf( _n( '%d removed or changed name is used on this site.', '%d removed or changed names are used on this site.', $other, 'monomi' ), $other );
		}
		return '';
	}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! Plugin::current_user_can_use() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'monomi' ) );
		}
		$tabs = array(
			'updates'   => array( self::url(), __( 'Updates', 'monomi' ) ),
			'templates' => array( self::templates_url(), __( 'Template overrides', 'monomi' ) ),
			'settings'  => array( self::settings_url(), __( 'Settings', 'monomi' ) ),
		);
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'updates'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch only.
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'updates';
		}
		?>
		<div class="wrap monomi-wrap">
			<h1><?php esc_html_e( 'Monomi', 'monomi' ); ?></h1>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Monomi screens', 'monomi' ); ?>">
				<?php foreach ( $tabs as $key => $item ) : ?>
					<a href="<?php echo esc_url( $item[0] ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $item[1] ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( 'templates' === $tab ) {
				self::render_templates_tab();
			} elseif ( 'settings' === $tab ) {
				self::render_settings_tab();
			} else {
				self::render_updates_tab();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders the updates tab (list of pending updates by score).
	 *
	 * @return void
	 */
	private static function render_updates_tab() {
		$analyzer     = Plugin::analyzer();
		$rows         = $analyzer->list_scores();
		$ai_available = $analyzer->ai_available();
		$stale        = 0;
		foreach ( $rows as $row ) {
			if ( $row['result'] && $row['stale'] ) {
				++$stale;
			}
		}
		?>
			<p class="monomi-disclaimer"><?php esc_html_e( 'Scores are triage hints, not predictions. They do not guarantee that an update is safe. Always take a backup before updating.', 'monomi' ); ?></p>

			<?php if ( ! $ai_available ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php esc_html_e( 'AI analysis is not available: no AI provider is configured. Rule-based scores are shown.', 'monomi' ); ?>
						<?php if ( current_user_can( 'manage_options' ) ) : ?>
							<a href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Settings > Connectors', 'monomi' ); ?></a>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $stale ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php
						/* translators: %d: number of plugins. */
						echo esc_html( sprintf( _n( '%d result was analyzed before the theme, plugins, WordPress or PHP changed. Re-analyze it for an up-to-date score.', '%d results were analyzed before the theme, plugins, WordPress or PHP changed. Re-analyze them for up-to-date scores.', $stale, 'monomi' ), $stale ) );
						?>
					</p>
				</div>
			<?php endif; ?>

			<div class="monomi-heading">
				<h2><?php esc_html_e( 'Pending plugin updates', 'monomi' ); ?></h2>
				<?php if ( $rows ) : ?>
					<button type="button" class="button button-primary monomi-analyze-all"><?php esc_html_e( 'Analyze all', 'monomi' ); ?></button>
					<span class="monomi-progress" aria-live="polite"></span>
				<?php endif; ?>
			</div>
			<?php if ( $rows && $ai_available ) : ?>
				<p class="description monomi-ai-note">
					<?php
					printf(
						/* translators: %s: link to the Settings tab. */
						esc_html__( 'Analyzing sends the plugin name, versions and changelog, and (if turned on) your active plugins, outdated template overrides, the code diff and forum report titles to the AI provider in Settings > Connectors. You can change what is sent in %s.', 'monomi' ),
						'<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'monomi' ) . '</a>'
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'There are no pending plugin updates.', 'monomi' ); ?></p>
			<?php else : ?>
				<table class="widefat monomi-table">
					<thead>
						<tr>
							<th scope="col" class="monomi-col-plugin"><?php esc_html_e( 'Plugin', 'monomi' ); ?></th>
							<th scope="col" class="monomi-col-risk"><?php esc_html_e( 'Risk', 'monomi' ); ?></th>
							<th scope="col" class="monomi-col-action"><?php esc_html_e( 'Recommended action', 'monomi' ); ?></th>
							<th scope="col" class="monomi-col-confidence"><?php esc_html_e( 'Confidence', 'monomi' ); ?></th>
							<th scope="col" class="monomi-col-actions"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'monomi' ); ?></span></th>
						</tr>
					</thead>
					<?php foreach ( $rows as $row ) : ?>
						<?php self::render_row( $row ); ?>
					<?php endforeach; ?>
				</table>
			<?php endif; ?>
		<?php
	}

	/**
	 * Renders the settings tab.
	 *
	 * @return void
	 */
	private static function render_settings_tab() {
		$settings = Plugin::analyzer()->store()->settings();
		$name     = Store::OPTION_SETTINGS;
		settings_errors();
		?>
			<form method="post" action="options.php">
				<?php settings_fields( 'monomi_settings_group' ); ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[_form]" value="1" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic analysis', 'monomi' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Automatic analysis', 'monomi' ); ?></legend>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_analyze]" value="1" <?php checked( ! empty( $settings['auto_analyze'] ) ); ?> />
									<?php esc_html_e( 'Analyze new updates automatically with WP-Cron (uses your AI provider; may incur cost).', 'monomi' ); ?>
								</label>
								<p class="monomi-inline-fields">
									<label for="monomi-per-run"><?php esc_html_e( 'Limit per run', 'monomi' ); ?></label>
									<input id="monomi-per-run" type="number" min="1" max="20" class="small-text" name="<?php echo esc_attr( $name ); ?>[auto_per_run]" value="<?php echo esc_attr( (string) $settings['auto_per_run'] ); ?>" />
									<label for="monomi-per-day"><?php esc_html_e( 'Limit per day', 'monomi' ); ?></label>
									<input id="monomi-per-day" type="number" min="1" max="200" class="small-text" name="<?php echo esc_attr( $name ); ?>[auto_per_day]" value="<?php echo esc_attr( (string) $settings['auto_per_day'] ); ?>" />
								</p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Evidence from this site', 'monomi' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Evidence from this site', 'monomi' ); ?></legend>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[check_templates]" value="1" <?php checked( ! empty( $settings['check_templates'] ) ); ?> />
									<?php esc_html_e( 'Check theme template overrides against the new version\'s templates.', 'monomi' ); ?>
								</label>
								<br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[check_code]" value="1" <?php checked( ! empty( $settings['check_code'] ) ); ?> />
									<?php esc_html_e( 'Compare the code with the new version, and find where the theme, other plugins and mu-plugins use what it removes or changes.', 'monomi' ); ?>
								</label>
								<br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[check_forum]" value="1" <?php checked( ! empty( $settings['check_forum'] ) ); ?> />
									<?php esc_html_e( 'Count bug reports in the plugin\'s WordPress.org support forum since the new version was released.', 'monomi' ); ?>
								</label>
								<p class="monomi-inline-fields">
									<label for="monomi-max-package"><?php esc_html_e( 'Largest zip to download', 'monomi' ); ?></label>
									<input id="monomi-max-package" type="number" min="1" max="512" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_package_mb]" value="<?php echo esc_attr( (string) $settings['max_package_mb'] ); ?>" aria-describedby="monomi-max-package-description" /> <span class="monomi-unit">MB</span>
								</p>
								<p class="description" id="monomi-max-package-description"><?php esc_html_e( 'Larger packages are not compared (WooCommerce is about 17 MB).', 'monomi' ); ?></p>
								<details class="monomi-more">
									<summary><?php esc_html_e( 'What is downloaded, and from where', 'monomi' ); ?></summary>
									<p class="description"><strong><?php esc_html_e( 'Template overrides', 'monomi' ); ?>:</strong> <?php esc_html_e( 'Downloads the new version\'s file checksums from downloads.wordpress.org and, only for templates your theme overrides, the template files from plugins.svn.wordpress.org. Only the plugin slug, version and file path are sent (in the URL). Plugins not on WordPress.org are compared with the installed templates only.', 'monomi' ); ?></p>
									<p class="description"><strong><?php esc_html_e( 'Code diff', 'monomi' ); ?>:</strong> <?php esc_html_e( 'Only when you run an analysis (button, WP-CLI, Abilities), never in the automatic analysis. Downloads the new version\'s zip from downloads.wordpress.org (slug and version in the URL) to a temporary file, reads it as text without extracting or running it, and deletes it right away. Plugins not on WordPress.org are not downloaded.', 'monomi' ); ?></p>
									<p class="description"><strong><?php esc_html_e( 'Support forum', 'monomi' ); ?>:</strong> <?php esc_html_e( 'Reads the forum\'s RSS feed on wordpress.org (only the plugin slug is sent, in the URL), at most once every 6 hours per plugin, also in the automatic analysis. The feed holds only the newest 30 topics, so Monomi keeps the dates of topics it has seen (60 days). Only the English forum is read.', 'monomi' ); ?></p>
								</details>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Data sent to AI', 'monomi' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Data sent to AI', 'monomi' ); ?></legend>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[send_active_plugins]" value="1" <?php checked( ! empty( $settings['send_active_plugins'] ) ); ?> />
									<?php esc_html_e( 'Include the list of active plugins (slug and version) to detect conflicts.', 'monomi' ); ?>
								</label>
								<br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[ai_send_templates]" value="1" <?php checked( ! empty( $settings['ai_send_templates'] ) ); ?> />
									<?php esc_html_e( 'Include template overrides that are or become outdated (paths in the theme and versions only).', 'monomi' ); ?>
								</label>
								<br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[ai_send_code]" value="1" <?php checked( ! empty( $settings['ai_send_code'] ) ); ?> />
									<?php esc_html_e( 'Include the code diff: removed or changed names, and where they are used (component slug, relative path and line only; never code).', 'monomi' ); ?>
								</label>
								<br />
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[ai_send_forum]" value="1" <?php checked( ! empty( $settings['ai_send_forum'] ) ); ?> />
									<?php esc_html_e( 'Include support forum reports: counts, and the titles and dates of up to 15 bug-like topics since the release (never their text or authors).', 'monomi' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Always sent: plugin name, slug, versions, changelog, WordPress and PHP versions, active theme name. Never sent: site URL, users, content, option values, theme or plugin code.', 'monomi' ); ?></p>
							</fieldset>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		<?php
	}

	/**
	 * Renders the template overrides tab (no update needed; local comparison).
	 *
	 * @return void
	 */
	private static function render_templates_tab() {
		$rows = Plugin::analyzer()->template_overrides();
		?>
		<p><?php esc_html_e( 'Theme copies of plugin templates, compared with the templates of the installed plugin version. To see which overrides a pending update makes outdated, analyze the update.', 'monomi' ); ?></p>
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'The active theme does not override templates of any active plugin that Monomi knows.', 'monomi' ); ?></p>
			<?php
			return;
		endif;
		foreach ( $rows as $row ) :
			?>
			<h2><?php echo esc_html( $row['name'] . ' ' . $row['version'] ); ?></h2>
			<?php if ( $row['new_version'] ) : ?>
				<p>
					<?php
					/* translators: %s: new version. */
					printf( esc_html__( 'Update to %s is available.', 'monomi' ), esc_html( $row['new_version'] ) );
					?>
					<a href="<?php echo esc_url( self::url( $row['slug'] ) ); ?>"><?php esc_html_e( 'Analyze the update', 'monomi' ); ?></a>
				</p>
			<?php endif; ?>
			<?php self::render_template_table( $row['items'], false ); ?>
			<?php
		endforeach;
	}

	/**
	 * Table of template overrides.
	 *
	 * @param array[] $items    Items.
	 * @param bool    $with_new Whether to show the new version column.
	 * @return void
	 */
	private static function render_template_table( array $items, $with_new ) {
		$labels = self::template_status_labels();
		$roles  = array(
			'child'  => __( 'Child theme', 'monomi' ),
			'parent' => __( 'Parent theme', 'monomi' ),
		);
		?>
		<div class="monomi-scroll">
		<table class="widefat striped monomi-templates">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'File in the theme', 'monomi' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Override version', 'monomi' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Installed template', 'monomi' ); ?></th>
					<?php if ( $with_new ) : ?>
						<th scope="col"><?php esc_html_e( 'After the update', 'monomi' ); ?></th>
					<?php endif; ?>
					<th scope="col"><?php esc_html_e( 'Result', 'monomi' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<tr class="monomi-template-<?php echo esc_attr( $item['status'] ); ?>">
						<td><code><?php echo esc_html( $item['path'] ); ?></code><br /><span class="description"><?php echo esc_html( isset( $roles[ $item['theme'] ] ) ? $roles[ $item['theme'] ] : $item['theme'] ); ?></span></td>
						<td><?php echo esc_html( '' !== $item['override_version'] ? $item['override_version'] : '—' ); ?></td>
						<td><?php echo esc_html( '' !== $item['current_version'] ? $item['current_version'] : '—' ); ?></td>
						<?php if ( $with_new ) : ?>
							<td>
								<?php
								if ( Template_Checker::NEW_REMOVED === $item['new_state'] ) {
									esc_html_e( 'Removed', 'monomi' );
								} elseif ( Template_Checker::NEW_UNAVAILABLE === $item['new_state'] ) {
									esc_html_e( 'Could not be checked', 'monomi' );
								} elseif ( null === $item['new_state'] ) {
									echo '—';
								} elseif ( '' !== $item['new_version'] ) {
									echo esc_html( $item['new_version'] );
								} else {
									echo esc_html( Template_Checker::NEW_CHANGED === $item['new_state'] ? __( 'Changed', 'monomi' ) : __( 'Unchanged', 'monomi' ) );
								}
								?>
							</td>
						<?php endif; ?>
						<td><?php echo esc_html( isset( $labels[ $item['status'] ] ) ? $labels[ $item['status'] ] : $item['status'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Labels for template statuses.
	 *
	 * @return array<string, string>
	 */
	public static function template_status_labels() {
		return array(
			Template_Checker::OUTDATED_AFTER_UPDATE => __( 'Becomes outdated with this update', 'monomi' ),
			Template_Checker::ALREADY_OUTDATED      => __( 'Already outdated', 'monomi' ),
			Template_Checker::SOURCE_CHANGED        => __( 'Original changes (no version tag)', 'monomi' ),
			Template_Checker::SOURCE_REMOVED        => __( 'Original removed in the new version', 'monomi' ),
			Template_Checker::OK                    => __( 'Up to date', 'monomi' ),
			Template_Checker::UNVERSIONED           => __( 'No version tag', 'monomi' ),
		);
	}

	/**
	 * Renders the template evidence section of the details.
	 *
	 * @param array $r Result.
	 * @return void
	 */
	private static function render_template_evidence( array $r ) {
		if ( empty( $r['evidence']['templates'] ) ) {
			return;
		}
		$t = $r['evidence']['templates'];
		?>
		<?php if ( 'pending' === $t['status'] ) : ?>
			<p class="description"><?php esc_html_e( 'Being checked…', 'monomi' ); ?></p>
		<?php elseif ( 'complete' !== $t['status'] ) : ?>
			<p class="description">
				<?php
				/* translators: %s: reason. */
				printf( esc_html__( 'Could not be checked (%s).', 'monomi' ), esc_html( isset( $t['reason'] ) ? $t['reason'] : $t['status'] ) );
				?>
			</p>
		<?php else : ?>
			<?php
			self::render_facts(
				array(
					__( 'Theme', 'monomi' )                => $t['theme'],
					__( 'Overridden templates', 'monomi' ) => number_format_i18n( (int) $t['counts']['total'] ),
					__( 'Checked', 'monomi' )              => self::date_time( $t['checked_at'] ),
				)
			);
			?>
			<?php if ( 'unavailable' === $t['compare_new'] ) : ?>
				<p class="description">
					<?php
					/* translators: %s: reason. */
					printf( esc_html__( 'The new version\'s templates could not be compared (%s); only the installed templates were compared.', 'monomi' ), esc_html( $t['compare_reason'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $t['items'] ) : ?>
				<?php self::render_template_table( $t['items'], true ); ?>
			<?php endif; ?>
		<?php endif; ?>
		<?php
	}

	/**
	 * Date and time in the site's format.
	 *
	 * @param int|string $timestamp Unix timestamp.
	 * @return string
	 */
	private static function date_time( $timestamp ) {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
	}

	/**
	 * A short list of facts (label: value), one per line.
	 *
	 * @param array<string, string> $facts Label => value (plain text).
	 * @return void
	 */
	private static function render_facts( array $facts ) {
		?>
		<dl class="monomi-facts">
			<?php foreach ( $facts as $label => $value ) : ?>
				<?php
				if ( '' === (string) $value ) {
					continue;
				}
				?>
				<dt><?php echo esc_html( $label ); ?></dt>
				<dd><?php echo esc_html( $value ); ?></dd>
			<?php endforeach; ?>
		</dl>
		<?php
	}

	/**
	 * Renders one row and its details (one tbody per plugin).
	 *
	 * @param array $row Row from Analyzer::list_scores().
	 * @return void
	 */
	private static function render_row( array $row ) {
		$r           = $row['result'];
		$actions     = Score_Composer::action_labels();
		$confidences = Score_Composer::confidence_labels();
		?>
		<tbody id="monomi-<?php echo esc_attr( $row['slug'] ); ?>" class="monomi-plugin">
			<tr>
				<td class="monomi-col-plugin">
					<strong><?php echo esc_html( $row['name'] ); ?></strong>
					<span class="monomi-version"><?php echo esc_html( $row['current_version'] . ' → ' . $row['new_version'] ); ?></span>
				</td>
				<td class="monomi-col-risk">
					<?php echo self::badge( $r, $row['slug'], false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge(). ?>
					<?php if ( ! empty( $row['job'] ) ) : ?>
						<span class="monomi-job" data-monomi-job="<?php echo esc_attr( $row['job']['id'] ); ?>" aria-live="polite"></span>
					<?php endif; ?>
				</td>
				<td class="monomi-col-action" data-label="<?php esc_attr_e( 'Recommended action', 'monomi' ); ?>">
					<?php if ( $r ) : ?>
						<strong class="monomi-action monomi-action-<?php echo esc_attr( $r['recommendation'] ); ?>"><?php echo esc_html( isset( $actions[ $r['recommendation'] ] ) ? $actions[ $r['recommendation'] ] : $r['recommendation'] ); ?></strong>
					<?php else : ?>
						<span aria-hidden="true">—</span><span class="screen-reader-text"><?php esc_html_e( 'Not analyzed yet', 'monomi' ); ?></span>
					<?php endif; ?>
				</td>
				<td class="monomi-col-confidence" data-label="<?php esc_attr_e( 'Confidence', 'monomi' ); ?>">
					<?php if ( $r ) : ?>
						<?php echo esc_html( isset( $confidences[ $r['confidence'] ] ) ? $confidences[ $r['confidence'] ] : $r['confidence'] ); ?>
					<?php else : ?>
						<span aria-hidden="true">—</span>
					<?php endif; ?>
				</td>
				<td class="monomi-col-actions">
					<?php if ( $r ) : ?>
						<button type="button" class="button button-small monomi-analyze" data-slug="<?php echo esc_attr( $row['slug'] ); ?>" data-force="1">
							<?php esc_html_e( 'Re-analyze', 'monomi' ); ?>
							<span class="screen-reader-text"><?php echo esc_html( $row['name'] ); ?></span>
						</button>
					<?php endif; ?>
				</td>
			</tr>
			<?php if ( $r ) : ?>
				<tr class="monomi-details-row">
					<td colspan="5"><?php self::render_details( $r ); ?></td>
				</tr>
			<?php endif; ?>
		</tbody>
		<?php
	}

	/**
	 * Renders the details: the AI's reading, the score breakdown, then each kind of evidence with its points.
	 *
	 * @param array $r Result.
	 * @return void
	 */
	private static function render_details( array $r ) {
		$ai_ok = Score_Composer::AI_OK === $r['ai_status'] && ! empty( $r['ai'] );
		?>
		<details class="monomi-details">
			<summary><?php esc_html_e( 'Reasons and evidence', 'monomi' ); ?></summary>

			<div class="monomi-details-body">
				<?php self::render_overview( $r ); ?>

				<?php if ( $ai_ok ) : ?>
					<?php self::render_ai( $r ); ?>
				<?php endif; ?>

				<section class="monomi-section">
					<h3><?php esc_html_e( 'Size of the update and this site', 'monomi' ); ?></h3>
					<ul class="monomi-signals">
						<?php foreach ( $r['rule_signals'] as $signal ) : ?>
							<?php
							if ( isset( $signal['source'] ) && 'update' !== $signal['source'] ) {
								continue;
							}
							?>
							<li>
								<?php self::render_points( $signal ); ?>
								<?php echo esc_html( isset( $signal['args'] ) ? Rule_Scorer::message( $signal['id'], (array) $signal['args'] ) : $signal['message'] ); ?>
							</li>
						<?php endforeach; ?>
						<?php if ( ! empty( $r['changelog_truncated'] ) ) : ?>
							<li><?php esc_html_e( 'The changelog was long and was shortened before analysis.', 'monomi' ); ?></li>
						<?php endif; ?>
					</ul>
				</section>

				<?php
				self::render_evidence_section( $r, 'templates', __( 'Template overrides', 'monomi' ) );
				self::render_evidence_section( $r, 'code', __( 'Code diff and usages', 'monomi' ) );
				self::render_evidence_section( $r, 'forum', __( 'Support forum (WordPress.org)', 'monomi' ) );
				?>

				<?php if ( ! $ai_ok ) : ?>
					<?php self::render_ai( $r ); ?>
				<?php endif; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Top of the details: how the score is made (score, rules, AI, date), then the rule points of each kind.
	 *
	 * @param array $r Result.
	 * @return void
	 */
	private static function render_overview( array $r ) {
		?>
		<div class="monomi-overview">
			<dl class="monomi-score">
				<div>
					<dt><?php esc_html_e( 'Score', 'monomi' ); ?></dt>
					<dd><?php echo esc_html( (string) (int) $r['score'] ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Rules', 'monomi' ); ?></dt>
					<dd><?php echo esc_html( (string) (int) $r['rule_score'] ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'AI adjustment', 'monomi' ); ?></dt>
					<dd><?php echo esc_html( sprintf( '%+d', (int) $r['ai_adjustment'] ) ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Analyzed', 'monomi' ); ?></dt>
					<dd class="monomi-score-date"><?php echo esc_html( self::date_time( $r['analyzed_at'] ) ); ?></dd>
				</div>
			</dl>
			<?php self::render_rule_groups( $r ); ?>
		</div>
		<?php
	}

	/**
	 * Points of one rule signal.
	 *
	 * @param array $signal Signal.
	 * @return void
	 */
	private static function render_points( array $signal ) {
		if ( empty( $signal['points'] ) ) {
			return;
		}
		$points = (int) $signal['points'];
		printf(
			'<span class="monomi-points %1$s">%2$s</span>',
			$points > 0 ? 'monomi-points-up' : 'monomi-points-down',
			esc_html( sprintf( '%+d', $points ) )
		);
	}

	/**
	 * The AI section of the details.
	 *
	 * @param array $r Result.
	 * @return void
	 */
	private static function render_ai( array $r ) {
		$area_labels = self::area_labels();
		?>
		<section class="monomi-section">
			<h3><?php esc_html_e( 'AI analysis', 'monomi' ); ?></h3>
			<?php if ( Score_Composer::AI_OK === $r['ai_status'] && ! empty( $r['ai'] ) ) : ?>
				<?php $ai = $r['ai']; ?>
				<?php if ( '' !== $ai['summary'] ) : ?>
					<p><?php echo esc_html( $ai['summary'] ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $ai['recommendation'] ) : ?>
					<p><strong><?php esc_html_e( 'AI recommendation:', 'monomi' ); ?></strong> <?php echo esc_html( $ai['recommendation'] ); ?></p>
				<?php endif; ?>
				<?php if ( $ai['db_migration'] ) : ?>
					<p><?php esc_html_e( 'This update may migrate the database. Take a backup first.', 'monomi' ); ?></p>
				<?php endif; ?>
				<?php if ( $ai['breaking_changes'] ) : ?>
					<h4><?php esc_html_e( 'Possible breaking changes', 'monomi' ); ?></h4>
					<ul class="monomi-signals">
						<?php foreach ( $ai['breaking_changes'] as $change ) : ?>
							<li><?php echo esc_html( $change['summary'] ); ?>
							<?php
							if ( '' !== $change['evidence'] ) :
								?>
								<br /><q class="description"><?php echo esc_html( $change['evidence'] ); ?></q><?php endif; ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $ai['conflicts_with_installed'] ) : ?>
					<h4><?php esc_html_e( 'Possible conflicts with active plugins', 'monomi' ); ?></h4>
					<ul class="monomi-signals">
						<?php foreach ( $ai['conflicts_with_installed'] as $conflict ) : ?>
							<li><code><?php echo esc_html( $conflict['slug'] ); ?></code> — <?php echo esc_html( $conflict['reason'] ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $ai['affected_areas'] ) : ?>
					<p>
						<strong><?php esc_html_e( 'Affected areas:', 'monomi' ); ?></strong>
						<?php
						echo esc_html(
							implode(
								', ',
								array_map(
									static function ( $area ) use ( $area_labels ) {
										return isset( $area_labels[ $area ] ) ? $area_labels[ $area ] : $area;
									},
									$ai['affected_areas']
								)
							)
						);
						?>
					</p>
				<?php endif; ?>
				<?php if ( ! empty( $r['ai_held'] ) ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %+d: the AI's correction (−20 to −1), such as −10. */
							esc_html__( 'The AI\'s correction of %+d was not applied: evidence from this site (template overrides or the code diff) shows a risk.', 'monomi' ),
							(int) $r['ai_suggested']
						);
						?>
					</p>
				<?php elseif ( isset( $r['ai_suggested'] ) && (int) $r['ai_suggested'] !== (int) $r['ai_adjustment'] ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: 1: points added to the score, such as +8, 2: the AI's correction (−20 to +30), such as +20. */
							esc_html__( 'Added to the score: %1$+d (the AI\'s correction of %2$+d, scaled to the room left).', 'monomi' ),
							(int) $r['ai_adjustment'],
							(int) $r['ai_suggested']
						);
						?>
					</p>
				<?php endif; ?>
			<?php elseif ( Score_Composer::AI_ERROR === $r['ai_status'] ) : ?>
				<p class="description">
					<?php
					/* translators: %s: error message. */
					printf( esc_html__( 'AI analysis failed; rule-based score shown. (%s)', 'monomi' ), esc_html( (string) $r['ai_error'] ) );
					?>
				</p>
			<?php elseif ( Score_Composer::AI_PENDING === $r['ai_status'] ) : ?>
				<p class="description"><?php esc_html_e( 'Runs after the evidence is collected.', 'monomi' ); ?></p>
			<?php elseif ( Score_Composer::AI_NOT_CONFIGURED === $r['ai_status'] ) : ?>
				<p class="description"><?php esc_html_e( 'Not run: no AI provider is configured (Settings > Connectors).', 'monomi' ); ?></p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'Not run (rule-based analysis only).', 'monomi' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Rule-based reasons from one kind of evidence (shown under that evidence's heading).
	 *
	 * @param array  $r      Result.
	 * @param string $source Evidence kind.
	 * @return void
	 */
	private static function render_evidence_signals( array $r, $source ) {
		$signals = array();
		foreach ( $r['rule_signals'] as $signal ) {
			if ( isset( $signal['source'] ) && $source === $signal['source'] ) {
				$signals[] = $signal;
			}
		}
		if ( ! $signals ) {
			return;
		}
		?>
		<ul class="monomi-signals">
			<?php foreach ( $signals as $signal ) : ?>
				<li>
					<?php self::render_points( $signal ); ?>
					<?php echo esc_html( Rule_Scorer::message( $signal['id'], (array) $signal['args'] ) ); ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * One kind of evidence: its heading, the points it added, then what was found.
	 *
	 * @param array  $r     Result.
	 * @param string $kind  Evidence kind (templates, code, forum).
	 * @param string $title Heading.
	 * @return void
	 */
	private static function render_evidence_section( array $r, $kind, $title ) {
		$signals = self::has_signals( $r, $kind );
		if ( empty( $r['evidence'][ $kind ] ) && ! $signals ) {
			return;
		}
		// A theme that overrides no template of this plugin: nothing to show.
		if ( 'templates' === $kind && ! $signals && isset( $r['evidence']['templates']['counts']['total'] ) && 0 === (int) $r['evidence']['templates']['counts']['total'] ) {
			return;
		}
		?>
		<section class="monomi-section">
			<h3><?php echo esc_html( $title ); ?></h3>
			<?php
			self::render_evidence_signals( $r, $kind );
			if ( 'templates' === $kind ) {
				self::render_template_evidence( $r );
			} elseif ( 'code' === $kind ) {
				self::render_code_evidence( $r );
			} else {
				self::render_forum_evidence( $r );
			}
			?>
		</section>
		<?php
	}

	/**
	 * Whether a result has rule signals from one kind of evidence.
	 *
	 * @param array  $r      Result.
	 * @param string $source Evidence kind.
	 * @return bool
	 */
	private static function has_signals( array $r, $source ) {
		foreach ( $r['rule_signals'] as $signal ) {
			if ( isset( $signal['source'] ) && $source === $signal['source'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Explains how the rule score is put together from the points of each kind.
	 *
	 * @param array $r Result.
	 * @return void
	 */
	private static function render_rule_groups( array $r ) {
		if ( empty( $r['rule_groups'] ) || ! is_array( $r['rule_groups'] ) ) {
			return;
		}
		$labels = array(
			'change'    => __( 'size of the update', 'monomi' ),
			'site'      => __( 'this site', 'monomi' ),
			'templates' => __( 'template overrides', 'monomi' ),
			'code'      => __( 'code diff', 'monomi' ),
			'forum'     => __( 'support forum', 'monomi' ),
			'negative'  => __( 'evidence of safety', 'monomi' ),
		);
		$parts  = array();
		foreach ( $labels as $group => $label ) {
			if ( ! empty( $r['rule_groups'][ $group ] ) ) {
				$parts[ $label ] = (int) $r['rule_groups'][ $group ];
			}
		}
		if ( ! $parts ) {
			return;
		}
		?>
		<p class="monomi-groups-title"><?php esc_html_e( 'Rule points of each kind', 'monomi' ); ?></p>
		<ul class="monomi-chips">
			<?php foreach ( $parts as $label => $points ) : ?>
				<li><?php echo esc_html( $label ); ?> <strong><?php echo esc_html( (string) $points ); ?></strong></li>
			<?php endforeach; ?>
		</ul>
		<p class="description"><?php esc_html_e( 'Points add up within a kind; the kinds are combined so that each one closes part of the distance left to 100.', 'monomi' ); ?></p>
		<?php
	}

	/**
	 * Renders the "support forum" section of the details.
	 *
	 * @param array $r Result.
	 * @return void
	 */
	private static function render_forum_evidence( array $r ) {
		if ( empty( $r['evidence']['forum'] ) ) {
			return;
		}
		$f      = $r['evidence']['forum'];
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<?php if ( 'pending' === $f['status'] ) : ?>
			<p class="description"><?php esc_html_e( 'Being checked…', 'monomi' ); ?></p>
			<?php
			return;
		elseif ( 'complete' !== $f['status'] ) :
			?>
			<p class="description">
				<?php
				/* translators: %s: reason. */
				printf( esc_html__( 'Not checked (%s).', 'monomi' ), esc_html( isset( $f['reason'] ) ? $f['reason'] : $f['status'] ) );
				if ( isset( $f['threads'] ) && null !== $f['threads'] ) {
					echo ' ';
					/* translators: 1: number of support threads, 2: number resolved. */
					printf( esc_html__( 'Support threads in the last two months: %1$d (%2$d resolved).', 'monomi' ), (int) $f['threads'], (int) $f['resolved'] );
				}
				?>
			</p>
			<?php
			return;
		endif;
		?>
		<?php
		/* translators: %s: human time difference. */
		$read = sprintf( __( '%s ago', 'monomi' ), human_time_diff( (int) $f['fetched_at'] ) );
		self::render_facts(
			array(
				__( 'Released', 'monomi' )           => self::date_time( $f['released_at'] ),
				__( 'Topics seen since', 'monomi' )  => self::date_time( $f['covered_since'] ),
				__( 'Forum read', 'monomi' )         => $read,
				/* translators: 1: new topics, 2: topics that look like bug reports. */
				__( 'Since the release', 'monomi' )  => sprintf( __( '%1$d new topics, %2$d look like bug reports', 'monomi' ), (int) $f['topics_after'], (int) $f['bugs_after'] ),
				/* translators: 1: topics, 2: days. */
				__( 'Before the release', 'monomi' ) => sprintf( __( '%1$d topics in %2$s days', 'monomi' ), (int) $f['topics_before'], number_format_i18n( (float) $f['days_before'], 1 ) ),
				/* translators: 1: number of support threads, 2: number resolved. */
				__( 'Support threads (last two months)', 'monomi' ) => isset( $f['threads'] ) && null !== $f['threads'] ? sprintf( __( '%1$d (%2$d resolved)', 'monomi' ), (int) $f['threads'], (int) $f['resolved'] ) : '',
			)
		);
		?>
		<?php if ( 'detected' === $f['release_source'] ) : ?>
			<p class="description"><?php esc_html_e( 'The release date is not known; it is counted from when Monomi first saw the update.', 'monomi' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $f['after_covered'] ) : ?>
			<p class="description"><?php esc_html_e( 'The forum feed does not reach back to the release, so earlier reports are missing.', 'monomi' ); ?></p>
		<?php endif; ?>
		<?php if ( $f['items'] ) : ?>
			<p class="description"><?php esc_html_e( 'Titles are written by forum users and shown as is; Monomi does not check them.', 'monomi' ); ?></p>
			<ul class="monomi-forum">
				<?php foreach ( $f['items'] as $item ) : ?>
					<li>
						<?php echo esc_html( wp_date( get_option( 'date_format' ), (int) $item['date'] ) ); ?> —
						<?php if ( '' !== $item['url'] && 0 === strpos( $item['url'], Forum_Monitor::TOPIC_URL ) ) : ?>
							<a href="<?php echo esc_url( $item['url'] ); ?>" target="_blank" rel="noopener noreferrer nofollow"><?php echo esc_html( '' !== $item['title'] ? $item['title'] : $item['url'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $item['title'] ); ?>
						<?php endif; ?>
						<?php if ( $item['mentions'] ) : ?>
							<span class="description">
								<?php
								/* translators: %s: comma-separated slugs. */
								printf( esc_html__( '(names %s, active on this site)', 'monomi' ), esc_html( implode( ', ', $item['mentions'] ) ) );
								?>
							</span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders the "code diff and usages" section of the details.
	 *
	 * @param array $r Result.
	 * @return void
	 */
	private static function render_code_evidence( array $r ) {
		if ( empty( $r['evidence']['code'] ) ) {
			return;
		}
		$c      = $r['evidence']['code'];
		$kinds  = self::code_kind_labels();
		$usages = self::code_usage_labels();
		?>
		<?php if ( 'pending' === $c['status'] ) : ?>
			<p class="description"><?php esc_html_e( 'Being checked…', 'monomi' ); ?></p>
			<?php
			return;
		elseif ( 'complete' !== $c['status'] ) :
			?>
			<p class="description">
				<?php
				/* translators: %s: reason. */
				printf( esc_html__( 'Not compared (%s).', 'monomi' ), esc_html( isset( $c['reason'] ) ? $c['reason'] : $c['status'] ) );
				?>
			</p>
			<?php
			return;
		endif;
		?>
		<?php
		self::render_facts(
			array(
				__( 'Versions compared', 'monomi' ) => $c['from'] . ' → ' . $c['to'],
				/* translators: 1: changed files, 2: added files, 3: removed files. */
				__( 'PHP files', 'monomi' )         => sprintf( __( '%1$d changed, %2$d added, %3$d removed', 'monomi' ), (int) $c['files']['changed'], (int) $c['files']['added'], (int) $c['files']['removed'] ),
				/* translators: 1: number of files, 2: number of components. */
				__( 'Searched', 'monomi' )          => sprintf( __( '%1$d files in %2$d components (theme, other plugins, mu-plugins)', 'monomi' ), (int) $c['scanned']['files'], (int) $c['scanned']['components'] ),
				__( 'Checked', 'monomi' )           => self::date_time( $c['checked_at'] ),
			)
		);
		?>
		<?php if ( $c['local_modified'] > 0 ) : ?>
			<p class="description">
				<?php
				/* translators: %d: number of files. */
				printf( esc_html( _n( '%d installed file differs from the released version (edited locally); the installed code was compared.', '%d installed files differ from the released version (edited locally); the installed code was compared.', (int) $c['local_modified'], 'monomi' ) ), (int) $c['local_modified'] );
				?>
			</p>
		<?php endif; ?>
		<?php
		$counts = array();
		foreach ( $c['counts'] as $kind => $count ) {
			if ( $count > 0 ) {
				$counts[ isset( $kinds[ $kind ] ) ? $kinds[ $kind ] : $kind ] = (int) $count;
			}
		}
		?>
		<?php if ( $counts ) : ?>
			<p class="monomi-groups-title"><?php esc_html_e( 'Removed or changed in the new version', 'monomi' ); ?></p>
			<ul class="monomi-chips">
				<?php foreach ( $counts as $label => $count ) : ?>
					<li><?php echo esc_html( $label ); ?> <strong><?php echo esc_html( number_format_i18n( $count ) ); ?></strong></li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p><?php esc_html_e( 'Nothing removed or changed that Monomi checks.', 'monomi' ); ?></p>
		<?php endif; ?>
		<?php if ( ! empty( $c['foreign_hooks'] ) ) : ?>
			<?php
			$foreign = array();
			foreach ( $c['foreign_hooks'] as $hook ) {
				$foreign[] = $hook['name'] . ' (' . ( 'core' === $hook['by'] ? __( 'WordPress core', 'monomi' ) : $hook['by'] ) . ')';
			}
			?>
			<p class="description">
				<?php
				/* translators: %s: comma-separated hook names, each followed by who still fires it. */
				printf( esc_html__( 'Not counted as removed: hooks this plugin no longer fires but WordPress core or another plugin still fires: %s.', 'monomi' ), esc_html( implode( wp_get_list_item_separator(), $foreign ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php if ( $c['usages'] || $c['posts'] ) : ?>
			<?php $places = count( $c['usages'] ) + count( $c['posts'] ); ?>
			<details class="monomi-more"<?php echo $places <= 10 ? ' open' : ''; ?>>
			<summary>
				<?php
				/* translators: %d: number of places. */
				echo esc_html( sprintf( _n( 'Where it is used on this site (%d)', 'Where they are used on this site (%d)', $places, 'monomi' ), $places ) );
				?>
			</summary>
			<div class="monomi-scroll">
			<table class="widefat striped monomi-code">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Name', 'monomi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Change', 'monomi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Used by', 'monomi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'File:line', 'monomi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Note', 'monomi' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $c['usages'] as $usage ) : ?>
						<tr class="monomi-usage-<?php echo esc_attr( $usage['signal'] ); ?>">
							<td><code><?php echo esc_html( $usage['name'] ); ?></code></td>
							<td><?php echo esc_html( isset( $kinds[ $usage['kind'] ] ) ? $kinds[ $usage['kind'] ] : $usage['kind'] ); ?></td>
							<td><?php echo esc_html( $usage['component_type'] . ': ' . $usage['component'] ); ?></td>
							<td><code><?php echo esc_html( $usage['path'] . ':' . $usage['line'] ); ?></code></td>
							<td>
								<?php
								$notes = array( isset( $usages[ $usage['usage'] ] ) ? $usages[ $usage['usage'] ] : $usage['usage'] );
								if ( $usage['guarded'] ) {
									$notes[] = __( 'behind an existence check', 'monomi' );
								}
								if ( 'possible' === $usage['signal'] ) {
									$notes[] = __( 'not verified', 'monomi' );
								}
								echo esc_html( implode( ', ', $notes ) );
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					<?php foreach ( $c['posts'] as $post ) : ?>
						<tr>
							<td><code><?php echo esc_html( $post['name'] ); ?></code></td>
							<td><?php echo esc_html( isset( $kinds[ $post['kind'] ] ) ? $kinds[ $post['kind'] ] : $post['kind'] ); ?></td>
							<td><?php esc_html_e( 'Published posts', 'monomi' ); ?></td>
							<td>
								<?php
								/* translators: %d: number of posts (counted up to 100). */
								echo esc_html( sprintf( _n( '%d post', '%d posts', (int) $post['count'], 'monomi' ), (int) $post['count'] ) );
								?>
							</td>
							<td></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<?php if ( $c['usage_total'] > count( $c['usages'] ) ) : ?>
				<p class="description">
					<?php
					/* translators: 1: shown, 2: total. */
					printf( esc_html__( 'Showing %1$d of %2$d usages. See all with: wp monomi diff', 'monomi' ), count( $c['usages'] ), (int) $c['usage_total'] );
					?>
				</p>
			<?php endif; ?>
			</details>
		<?php elseif ( $c['item_total'] > 0 ) : ?>
			<p><?php esc_html_e( 'No use of the removed or changed names was found in the theme, other active plugins or mu-plugins. Dynamic calls cannot be traced, so this does not prove the update is safe.', 'monomi' ); ?></p>
		<?php endif; ?>
		<?php if ( $c['items'] && $c['item_total'] > 0 ) : ?>
			<details class="monomi-more">
				<summary>
					<?php
					/* translators: %d: number of changes. */
					echo esc_html( sprintf( _n( '%d removed or changed name', '%d removed or changed names', (int) $c['item_total'], 'monomi' ), (int) $c['item_total'] ) );
					?>
				</summary>
				<ul class="monomi-signals">
					<?php foreach ( $c['items'] as $item ) : ?>
						<li><code><?php echo esc_html( $item['name'] ); ?></code> — <?php echo esc_html( isset( $kinds[ $item['kind'] ] ) ? $kinds[ $item['kind'] ] : $item['kind'] ); ?> <span class="description">(<?php echo esc_html( $item['file'] . ':' . $item['line'] ); ?>)</span></li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
		<?php
	}

	/**
	 * Labels for code change kinds.
	 *
	 * @return array<string, string>
	 */
	public static function code_kind_labels() {
		return array(
			Code_Differ::FUNCTION_REMOVED        => __( 'Function removed', 'monomi' ),
			Code_Differ::CLASS_REMOVED           => __( 'Class removed', 'monomi' ),
			Code_Differ::METHOD_REMOVED          => __( 'Method removed', 'monomi' ),
			Code_Differ::CONSTANT_REMOVED        => __( 'Constant removed', 'monomi' ),
			Code_Differ::SIGNATURE_TIGHTENED     => __( 'More required arguments', 'monomi' ),
			Code_Differ::HOOK_REMOVED            => __( 'Hook no longer fired', 'monomi' ),
			Code_Differ::DEPRECATED_ADDED        => __( 'Newly deprecated', 'monomi' ),
			Code_Differ::BLOCK_REMOVED           => __( 'Block removed', 'monomi' ),
			Code_Differ::BLOCK_ATTRIBUTE_REMOVED => __( 'Block attribute removed', 'monomi' ),
			Code_Differ::SHORTCODE_REMOVED       => __( 'Shortcode removed', 'monomi' ),
			Code_Differ::HANDLE_REMOVED          => __( 'Script/style handle removed', 'monomi' ),
			Code_Differ::REST_ROUTE_REMOVED      => __( 'REST route removed', 'monomi' ),
		);
	}

	/**
	 * Labels for how a usage was found.
	 *
	 * @return array<string, string>
	 */
	public static function code_usage_labels() {
		return array(
			Usage_Scanner::USE_CALL         => __( 'call', 'monomi' ),
			Usage_Scanner::USE_CALLBACK     => __( 'callback by name', 'monomi' ),
			Usage_Scanner::USE_NEW          => __( 'new', 'monomi' ),
			Usage_Scanner::USE_STATIC       => __( 'static access', 'monomi' ),
			Usage_Scanner::USE_EXTENDS      => __( 'extends', 'monomi' ),
			Usage_Scanner::USE_IMPLEMENTS   => __( 'implements', 'monomi' ),
			Usage_Scanner::USE_INSTANCEOF   => __( 'instanceof', 'monomi' ),
			Usage_Scanner::USE_CONSTANT     => __( 'constant', 'monomi' ),
			Usage_Scanner::USE_HOOK         => __( 'hooked', 'monomi' ),
			Usage_Scanner::USE_HANDLE       => __( 'dependency or enqueue', 'monomi' ),
			Usage_Scanner::USE_BLOCK        => __( 'block markup', 'monomi' ),
			Usage_Scanner::USE_SHORTCODE    => __( 'shortcode', 'monomi' ),
			Usage_Scanner::USE_ROUTE        => __( 'REST URL', 'monomi' ),
			Usage_Scanner::USE_METHOD_MAYBE => __( 'method of an object', 'monomi' ),
		);
	}

	/**
	 * Labels for affected areas.
	 *
	 * @return array<string, string>
	 */
	public static function area_labels() {
		return array(
			'frontend_display' => __( 'Front-end display', 'monomi' ),
			'admin'            => __( 'Admin screens', 'monomi' ),
			'checkout'         => __( 'Checkout', 'monomi' ),
			'forms'            => __( 'Forms', 'monomi' ),
			'performance'      => __( 'Performance', 'monomi' ),
			'db_migration'     => __( 'Database migration', 'monomi' ),
			'api'              => __( 'API / integrations', 'monomi' ),
		);
	}
}
