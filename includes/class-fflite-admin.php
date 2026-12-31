<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings → FastFront Lite screen, the admin bar "Clear cache" link and plugin row links.
 */
class FFLite_Admin {

	const SLUG = 'fastfront-lite';

	/** Where "Leave a review" goes. */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/fastfront-lite/reviews/#new-post';

	/** Option holding the review request state: a gain array while it waits, 'done' once answered. */
	const REVIEW_OPTION = 'fflite_review';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FFLITE_FILE ), array( __CLASS__, 'action_links' ) );
		if ( fflite_pro_active() ) {
			return;
		}
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'admin_post_fflite_clear', array( __CLASS__, 'handle_clear' ) );
		add_action( 'admin_post_fflite_dropin', array( __CLASS__, 'handle_dropin' ) );
		add_action( 'admin_post_fflite_review', array( __CLASS__, 'handle_review' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function url( $tab = '' ) {
		return add_query_arg( array_filter( array( 'page' => self::SLUG, 'tab' => $tab ) ), admin_url( 'options-general.php' ) );
	}

	public static function pro_url( $campaign = 'plugin' ) {
		return 'https://fastfrontwp.com/?utm_source=fastfront-lite&utm_medium=plugin&utm_campaign=' . rawurlencode( $campaign ) . '#pricing';
	}

	/**
	 * Link to the speed check on fastfrontwp.com for this site: it measures the live site's PageSpeed
	 * score next to an optimized copy made by FastFront Pro. Opens only when the user clicks it;
	 * the plugin itself sends nothing. Empty for sites the public internet can't reach.
	 */
	public static function score_url( $campaign = 'plugin' ) {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $host || 'localhost' === $host || preg_match( '#\.(local|localhost|test|invalid|example)$#', $host ) ) {
			return '';
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return '';
		}
		return 'https://fastfrontwp.com/?site=' . rawurlencode( $host ) . '&utm_source=fastfront-lite&utm_medium=plugin&utm_campaign=' . rawurlencode( $campaign ) . '#check';
	}

	/** The "see your score with Pro" button, or nothing for a site that isn't public. */
	public static function score_button( $campaign, $class = 'button fflite-btn-pro' ) {
		$url = self::score_url( $campaign );
		if ( '' === $url ) {
			return '';
		}
		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'See your score with Pro', 'fastfront-lite' ) . '</a>';
	}

	public static function menu() {
		add_options_page( __( 'FastFront Lite', 'fastfront-lite' ), __( 'FastFront Lite', 'fastfront-lite' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function admin_init() {
		register_setting( 'fflite', FFLite_Settings::OPTION, array( 'sanitize_callback' => array( 'FFLite_Settings', 'sanitize' ) ) );

		if ( fflite_pro_active() ) {
			return;
		}

		if ( get_transient( 'fflite_activated' ) && current_user_can( 'manage_options' ) && ! wp_doing_ajax() && ! isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			delete_transient( 'fflite_activated' );
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function action_links( $links ) {
		if ( ! fflite_pro_active() ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'fastfront-lite' ) . '</a>' );
			$links[] = '<a href="' . esc_url( self::pro_url( 'plugins-list' ) ) . '" target="_blank" rel="noopener" style="font-weight:600">' . esc_html__( 'Get FastFront Pro', 'fastfront-lite' ) . '</a>';
		}
		return $links;
	}

	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( fflite_pro_active() && $screen && in_array( $screen->id, array( 'plugins', 'settings_page_' . self::SLUG ), true ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'The full FastFront plugin is active, so FastFront Lite has switched itself off and removed its cache files. You can deactivate and delete FastFront Lite.', 'fastfront-lite' ) . '</p></div>';
		}
		if ( ! fflite_pro_active() && $screen && in_array( $screen->id, array( 'dashboard', 'plugins', 'settings_page_' . self::SLUG ), true ) ) {
			self::review_notice();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Review request: asked once, after the first clear speed gain       */
	/* ------------------------------------------------------------------ */

	/** Called after each speed check: remembers the first time the cache made a page at least twice as fast. */
	public static function note_gain( $result ) {
		if ( false !== get_option( self::REVIEW_OPTION ) || null === $result['cached_ms'] ) {
			return;
		}
		$fresh  = (int) $result['fresh_ms'];
		$cached = max( 1, (int) $result['cached_ms'] );
		if ( $fresh >= 2 * $cached && $fresh - $cached >= 100 ) {
			update_option( self::REVIEW_OPTION, array( 'fresh' => $fresh, 'cached' => $cached ), false );
		}
	}

	private static function review_notice() {
		$gain = get_option( self::REVIEW_OPTION );
		if ( ! is_array( $gain ) ) {
			return;
		}
		$link = static function ( $answer ) {
			return wp_nonce_url( admin_url( 'admin-post.php?action=fflite_review&answer=' . $answer ), 'fflite_review' );
		};
		?>
		<div class="notice notice-success fflite-review">
			<p>
				<?php
				/* translators: 1: server time without cache, 2: server time with cache, both in milliseconds */
				echo esc_html( sprintf( __( 'FastFront Lite at work: your page left the server in %2$s ms instead of %1$s ms. If it helped, a short review on WordPress.org helps other site owners find it.', 'fastfront-lite' ), number_format_i18n( $gain['fresh'] ), number_format_i18n( $gain['cached'] ) ) );
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $link( 'yes' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Leave a review', 'fastfront-lite' ); ?></a>
				<a class="button" href="<?php echo esc_url( $link( 'no' ) ); ?>"><?php esc_html_e( 'No thanks', 'fastfront-lite' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** Either answer ends the request for good; "yes" then opens the review form. */
	public static function handle_review() {
		check_admin_referer( 'fflite_review' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fastfront-lite' ) );
		}
		update_option( self::REVIEW_OPTION, 'done', false );
		if ( isset( $_GET['answer'] ) && 'yes' === sanitize_key( wp_unslash( $_GET['answer'] ) ) ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) {
					$hosts[] = 'wordpress.org';
					return $hosts;
				}
			);
			wp_safe_redirect( self::REVIEW_URL );
			exit;
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : self::url() );
		exit;
	}

	public static function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'fflite-admin', FFLITE_URL . 'assets/admin.css', array(), FFLITE_VERSION );
		wp_enqueue_script( 'fflite-admin', FFLITE_URL . 'assets/admin.js', array(), FFLITE_VERSION, true );
		wp_localize_script(
			'fflite-admin',
			'ffliteCheck',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'fflite_check' ),
				'running' => __( 'Checking… this takes up to a minute.', 'fastfront-lite' ),
				'failed'  => __( 'The check could not finish. Try again.', 'fastfront-lite' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Clear cache                                                        */
	/* ------------------------------------------------------------------ */

	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) || ! FFLite_Cache::enabled() ) {
			return;
		}
		$bar->add_node( array( 'id' => 'fflite', 'title' => esc_html__( 'FastFront Lite', 'fastfront-lite' ), 'href' => self::url() ) );
		$bar->add_node(
			array(
				'parent' => 'fflite',
				'id'     => 'fflite-clear',
				'title'  => esc_html__( 'Clear cache', 'fastfront-lite' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=fflite_clear' ), 'fflite_clear' ),
			)
		);
	}

	public static function handle_clear() {
		check_admin_referer( 'fflite_clear' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fastfront-lite' ) );
		}
		FFLite_Cache::purge_all();
		$back = wp_get_referer();
		$back = $back ? $back : self::url();
		wp_safe_redirect( add_query_arg( 'fflite_cleared', 1, $back ) );
		exit;
	}

	public static function handle_dropin() {
		check_admin_referer( 'fflite_dropin' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fastfront-lite' ) );
		}
		$result = FFLite_Cache::install_dropin();
		update_option( 'fflite_dropin_error', is_wp_error( $result ) ? $result->get_error_message() : '', false );
		wp_safe_redirect( self::url() );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Screen                                                             */
	/* ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( fflite_pro_active() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'FastFront Lite', 'fastfront-lite' ) . '</h1></div>';
			return;
		}
		$tabs = array(
			''      => __( 'Dashboard', 'fastfront-lite' ),
			'check' => __( 'Speed check', 'fastfront-lite' ),
			'settings' => __( 'Settings', 'fastfront-lite' ),
			'pro'   => __( 'Get Pro', 'fastfront-lite' ),
		);
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $tabs[ $tab ] ) ? $tab : '';
		?>
		<div class="wrap fflite">
			<h1 class="fflite-title"><span class="fflite-mark" aria-hidden="true"></span><?php esc_html_e( 'FastFront Lite', 'fastfront-lite' ); ?></h1>
			<?php if ( isset( $_GET['fflite_cleared'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Cache cleared. Pages are stored again as visitors open them.', 'fastfront-lite' ); ?></p></div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?><?php echo 'pro' === $key ? ' fflite-tab-pro' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="fflite-body">
				<?php
				switch ( $tab ) {
					case 'check':
						self::tab_check();
						break;
					case 'settings':
						self::tab_settings();
						break;
					case 'pro':
						self::tab_pro();
						break;
					default:
						self::tab_dashboard();
				}
				?>
			</div>
		</div>
		<?php
	}

	private static function tab_dashboard() {
		$conflict = FFLite_Cache::conflict();
		$delivery = FFLite_Cache::delivery();
		$stats    = FFLite_Cache::stats();
		$error    = (string) get_option( 'fflite_dropin_error', '' );
		$labels   = array(
			'early'  => __( 'On: pages are sent before WordPress loads', 'fastfront-lite' ),
			'plugin' => __( 'On: pages are sent as soon as FastFront Lite loads', 'fastfront-lite' ),
			'off'    => __( 'Off', 'fastfront-lite' ),
		);
		?>
		<?php if ( $conflict ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				/* translators: %s: name of another caching plugin */
				echo esc_html( sprintf( __( '%s is active, so FastFront Lite leaves page caching to it. Lazy-loading and the other tweaks still work. Run only one page cache at a time.', 'fastfront-lite' ), $conflict ) );
				?>
			</p></div>
		<?php endif; ?>
		<div class="fflite-grid">
			<div class="fflite-card">
				<h2><?php esc_html_e( 'Page cache', 'fastfront-lite' ); ?></h2>
				<p class="fflite-status fflite-status-<?php echo esc_attr( $delivery ); ?>"><?php echo esc_html( $labels[ $delivery ] ); ?></p>
				<p>
					<?php
					/* translators: 1: number of pages, 2: size such as "1.2 MB" */
					echo esc_html( sprintf( _n( '%1$s page stored (%2$s)', '%1$s pages stored (%2$s)', $stats['pages'], 'fastfront-lite' ), number_format_i18n( $stats['pages'] ), size_format( $stats['bytes'] ? $stats['bytes'] : 0 ) ) );
					?>
				</p>
				<?php if ( 'plugin' === $delivery ) : ?>
					<p class="description"><?php echo esc_html( $error ? $error : __( 'Pages can be sent even earlier with the advanced-cache.php drop-in.', 'fastfront-lite' ) ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'fflite_dropin' ); ?>
						<input type="hidden" name="action" value="fflite_dropin">
						<?php submit_button( __( 'Turn on early delivery', 'fastfront-lite' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
				<?php if ( 'off' !== $delivery ) : ?>
					<p><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fflite_clear' ), 'fflite_clear' ) ); ?>"><?php esc_html_e( 'Clear cache', 'fastfront-lite' ); ?></a></p>
				<?php endif; ?>
			</div>
			<div class="fflite-card">
				<h2><?php esc_html_e( 'What FastFront Lite does', 'fastfront-lite' ); ?></h2>
				<ul class="fflite-list">
					<li><?php esc_html_e( 'Stores each page once and sends the stored copy to visitors, pre-compressed.', 'fastfront-lite' ); ?></li>
					<li><?php esc_html_e( 'Clears stored pages when you publish, edit or delete content.', 'fastfront-lite' ); ?></li>
					<li><?php esc_html_e( 'Lazy-loads images and videos below the first screen, and loads the main image first.', 'fastfront-lite' ); ?></li>
					<li><?php esc_html_e( 'Removes the emoji script WordPress adds to every page.', 'fastfront-lite' ); ?></li>
				</ul>
				<p><a href="<?php echo esc_url( self::url( 'check' ) ); ?>"><?php esc_html_e( 'Run a speed check →', 'fastfront-lite' ); ?></a></p>
			</div>
			<?php self::pro_card(); ?>
		</div>
		<?php
	}

	private static function pro_card() {
		?>
		<div class="fflite-card fflite-card-pro">
			<h2><?php esc_html_e( 'Want a much lighter site?', 'fastfront-lite' ); ?></h2>
			<p><?php esc_html_e( 'Caching makes pages arrive faster. FastFront Pro also makes them lighter: it removes unused CSS, delays scripts until they are needed, converts images to WebP and AVIF, and on Elementor pages replaces jQuery and Elementor\'s frontend scripts with a tiny runtime. All on your own server.', 'fastfront-lite' ); ?></p>
			<p>
				<?php echo self::score_button( 'dashboard' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in score_button() ?>
				<a class="button" href="<?php echo esc_url( self::url( 'pro' ) ); ?>"><?php esc_html_e( 'Compare Lite and Pro', 'fastfront-lite' ); ?></a>
			</p>
		</div>
		<?php
	}

	private static function tab_settings() {
		$s = FFLite_Settings::all();
		$o = FFLite_Settings::OPTION;
		?>
		<form method="post" action="options.php" class="fflite-card fflite-form">
			<?php settings_fields( 'fflite' ); ?>
			<h2><?php esc_html_e( 'Page cache', 'fastfront-lite' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Cache pages', 'fastfront-lite' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[cache]" value="1" <?php checked( $s['cache'] ); ?>> <?php esc_html_e( 'Store pages for visitors who are not logged in', 'fastfront-lite' ); ?></label>
					<p class="description"><?php esc_html_e( 'Logged-in users, visitors with items in a WooCommerce cart, cart, checkout and account pages are never cached.', 'fastfront-lite' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="fflite-lifespan"><?php esc_html_e( 'Keep pages for', 'fastfront-lite' ); ?></label></th>
					<td><input id="fflite-lifespan" type="number" min="1" max="168" class="small-text" name="<?php echo esc_attr( $o ); ?>[lifespan]" value="<?php echo esc_attr( $s['lifespan'] ); ?>"> <?php esc_html_e( 'hours', 'fastfront-lite' ); ?>
					<p class="description"><?php esc_html_e( 'Pages are rebuilt after this time. 10 hours keeps forms and security tokens on cached pages working.', 'fastfront-lite' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="fflite-exclude"><?php esc_html_e( 'Never cache', 'fastfront-lite' ); ?></label></th>
					<td><textarea id="fflite-exclude" class="large-text code" rows="4" name="<?php echo esc_attr( $o ); ?>[exclude_paths]" placeholder="/members/"><?php echo esc_textarea( $s['exclude_paths'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One path per line. A path also covers the pages below it.', 'fastfront-lite' ); ?></p></td>
				</tr>
			</table>
			<h2><?php esc_html_e( 'Images and scripts', 'fastfront-lite' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Lazy-loading', 'fastfront-lite' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[lazy]" value="1" <?php checked( $s['lazy'] ); ?>> <?php esc_html_e( 'Lazy-load images and iframes that don\'t have it yet', 'fastfront-lite' ); ?></label>
					<p class="description"><?php esc_html_e( 'The first two images are always loaded right away. Add the class "no-lazy" to an image to skip it.', 'fastfront-lite' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Main image first', 'fastfront-lite' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[lcp]" value="1" <?php checked( $s['lcp'] ); ?>> <?php esc_html_e( 'Load the large image near the top of each page with high priority', 'fastfront-lite' ); ?></label>
					<p class="description"><?php esc_html_e( 'Helps Largest Contentful Paint (LCP), one of Google\'s Core Web Vitals.', 'fastfront-lite' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Emoji script', 'fastfront-lite' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[emoji]" value="1" <?php checked( $s['emoji'] ); ?>> <?php esc_html_e( 'Remove the emoji script (browsers show emoji on their own)', 'fastfront-lite' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Embed script', 'fastfront-lite' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[embeds]" value="1" <?php checked( $s['embeds'] ); ?>> <?php esc_html_e( 'Remove the script that lets other sites embed your posts', 'fastfront-lite' ); ?></label></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save changes', 'fastfront-lite' ) ); ?>
			<p class="description"><?php esc_html_e( 'Saving clears the cache so every page picks up the new settings.', 'fastfront-lite' ); ?></p>
		</form>
		<?php
	}

	private static function tab_check() {
		$last = get_option( FFLite_Check::OPTION );
		?>
		<div class="fflite-card">
			<h2><?php esc_html_e( 'Speed check', 'fastfront-lite' ); ?></h2>
			<p><?php esc_html_e( 'Loads a page from your own server, with and without the page cache, and lists what slows it down. Nothing is sent to an outside service.', 'fastfront-lite' ); ?></p>
			<form id="fflite-check-form" class="fflite-check-form">
				<label for="fflite-check-url" class="screen-reader-text"><?php esc_html_e( 'Page to check', 'fastfront-lite' ); ?></label>
				<input id="fflite-check-url" type="url" class="regular-text" value="<?php echo esc_attr( is_array( $last ) ? $last['url'] : home_url( '/' ) ); ?>">
				<?php submit_button( __( 'Check this page', 'fastfront-lite' ), 'primary', 'fflite-check-run', false ); ?>
			</form>
			<div id="fflite-check-out" aria-live="polite"><?php echo is_array( $last ) ? wp_kses_post( self::check_report( $last ) ) : ''; ?></div>
		</div>
		<?php
	}

	/** HTML for a speed check result (also returned by the AJAX call). */
	public static function check_report( $r ) {
		$p     = $r['page'];
		$rows  = array();
		$pro   = '<span class="fflite-pro-tag">' . esc_html__( 'Pro fixes this', 'fastfront-lite' ) . '</span>';
		$ms    = static function ( $v ) {
			/* translators: %s: number of milliseconds */
			return sprintf( __( '%s ms', 'fastfront-lite' ), number_format_i18n( $v ) );
		};

		$out  = '<div class="fflite-metrics">';
		$out .= '<div class="fflite-metric"><span>' . esc_html__( 'Server time without cache', 'fastfront-lite' ) . '</span><strong>' . esc_html( $ms( $r['fresh_ms'] ) ) . '</strong></div>';
		$out .= '<div class="fflite-metric"><span>' . esc_html__( 'Server time with FastFront Lite', 'fastfront-lite' ) . '</span><strong>' . esc_html( null === $r['cached_ms'] ? '—' : $ms( $r['cached_ms'] ) ) . '</strong></div>';
		$out .= '<div class="fflite-metric"><span>' . esc_html__( 'Page size (compressed)', 'fastfront-lite' ) . '</span><strong>' . esc_html( size_format( $p['gzip_bytes'] ? $p['gzip_bytes'] : $p['bytes'], 1 ) ) . '</strong></div>';
		$out .= '</div>';

		if ( null === $r['cached_ms'] ) {
			$rows[] = array( 'warn', 'off' === $r['cache'] ? __( 'The page cache is off, so every visitor waits for WordPress to build the page.', 'fastfront-lite' ) : __( 'This page was not stored by the cache (it may be excluded or set a cookie).', 'fastfront-lite' ), '' );
		} else {
			$rows[] = array( 'good', __( 'The page cache works: visitors get a stored copy.', 'fastfront-lite' ), '' );
		}
		if ( $p['builder'] ) {
			/* translators: %s: page builder name such as Elementor */
			$rows[] = array( 'info', sprintf( __( 'Built with %s.', 'fastfront-lite' ), $p['builder'] ), '' );
		}
		if ( $p['css_files'] > 4 ) {
			/* translators: %d: number of files */
			$rows[] = array( 'warn', sprintf( __( '%d stylesheet files block the page from showing until they load. Most of their CSS is not used on this page.', 'fastfront-lite' ), $p['css_files'] ), $pro );
		}
		if ( $p['js_files'] > 6 ) {
			/* translators: %d: number of files */
			$rows[] = array( 'warn', sprintf( __( '%d script files load with the page. Most could wait until a visitor interacts.', 'fastfront-lite' ), $p['js_files'] ), $pro );
		}
		if ( $p['jquery'] && 'Elementor' === $p['builder'] ) {
			$rows[] = array( 'warn', __( 'jQuery and Elementor\'s frontend scripts load on this page. FastFront Pro\'s lean mode replaces them with a tiny runtime.', 'fastfront-lite' ), $pro );
		} elseif ( $p['jquery'] ) {
			$rows[] = array( 'info', __( 'jQuery loads on this page.', 'fastfront-lite' ), '' );
		}
		if ( $p['old_format'] > 0 ) {
			/* translators: %d: number of images */
			$rows[] = array( 'warn', sprintf( _n( '%d image is JPEG or PNG. WebP or AVIF would be much smaller.', '%d images are JPEG or PNG. WebP or AVIF would be much smaller.', $p['old_format'], 'fastfront-lite' ), $p['old_format'] ), $pro );
		}
		if ( $p['no_size'] > 0 ) {
			/* translators: %d: number of images */
			$rows[] = array( 'warn', sprintf( _n( '%d image has no width or height, which can make the page jump while it loads.', '%d images have no width or height, which can make the page jump while it loads.', $p['no_size'], 'fastfront-lite' ), $p['no_size'] ), $pro );
		}
		if ( $p['google_fonts'] ) {
			$rows[] = array( 'warn', __( 'Fonts load from Google\'s servers, which adds connections before text appears.', 'fastfront-lite' ), $pro );
		}
		if ( count( $rows ) < 4 ) {
			$rows[] = array( 'good', __( 'No other common problems found.', 'fastfront-lite' ), '' );
		}

		$out .= '<ul class="fflite-findings">';
		foreach ( $rows as $row ) {
			$out .= '<li class="fflite-' . esc_attr( $row[0] ) . '"><span>' . esc_html( $row[1] ) . '</span>' . $row[2] . '</li>';
		}
		$out .= '</ul>';
		/* translators: 1: page URL, 2: date and time */
		$out .= '<p class="description">' . esc_html( sprintf( __( 'Checked %1$s on %2$s. Server times are measured from your own server, without network time.', 'fastfront-lite' ), $r['url'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $r['time'] ) ) ) . '</p>';
		if ( false !== strpos( implode( '', array_column( $rows, 2 ) ), 'fflite-pro-tag' ) ) {
			$score = self::score_button( 'speed-check' );
			$out  .= '<div class="fflite-score">';
			if ( '' !== $score ) {
				$out .= '<p>' . esc_html__( 'How much would Pro change? The check on fastfrontwp.com measures your mobile PageSpeed score today and the score of a copy of your homepage optimized by FastFront Pro, side by side. It opens in a new tab and takes about a minute.', 'fastfront-lite' ) . '</p>';
			}
			$out .= '<p>' . $score . ' <a class="button" href="' . esc_url( self::pro_url( 'speed-check' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Pro plans', 'fastfront-lite' ) . '</a></p>';
			$out .= '</div>';
		}
		return $out;
	}

	private static function tab_pro() {
		$yes  = '<span class="fflite-yes" aria-label="' . esc_attr__( 'Included', 'fastfront-lite' ) . '">✓</span>';
		$no   = '<span class="fflite-no" aria-label="' . esc_attr__( 'Not included', 'fastfront-lite' ) . '">—</span>';
		$rows = array(
			array( __( 'Page cache with pre-compressed pages', 'fastfront-lite' ), true ),
			array( __( 'Automatic cache clearing when content changes', 'fastfront-lite' ), true ),
			array( __( 'Lazy-loading for images and iframes', 'fastfront-lite' ), true ),
			array( __( 'Main image loads first', 'fastfront-lite' ), true ),
			array( __( 'Speed check on your own server', 'fastfront-lite' ), true ),
			array( __( 'Remove unused CSS, worked out on your server', 'fastfront-lite' ), false ),
			array( __( 'Delay scripts until a visitor interacts', 'fastfront-lite' ), false ),
			array( __( 'Elementor lean mode: a tiny runtime instead of jQuery and Elementor\'s frontend scripts', 'fastfront-lite' ), false ),
			array( __( 'WebP and AVIF images made on your server, sized per device', 'fastfront-lite' ), false ),
			array( __( 'Google Fonts hosted on your own site', 'fastfront-lite' ), false ),
			array( __( 'Prepare every page in advance with one click', 'fastfront-lite' ), false ),
			array( __( 'Pages sent directly by Apache or LiteSpeed (PHP never runs)', 'fastfront-lite' ), false ),
			array( __( 'Real-visitor Core Web Vitals inside WordPress', 'fastfront-lite' ), false ),
			array( __( 'Before and after mobile speed test in your browser', 'fastfront-lite' ), false ),
			array( __( 'Email support', 'fastfront-lite' ), false ),
		);
		?>
		<div class="fflite-card fflite-pro">
			<h2><?php esc_html_e( 'FastFront Lite and FastFront Pro', 'fastfront-lite' ); ?></h2>
			<p><?php esc_html_e( 'FastFront Pro does everything on your own server, like Lite, and goes much deeper on page-builder sites. Installing Pro replaces Lite automatically; your site keeps working the whole time.', 'fastfront-lite' ); ?></p>
			<table class="widefat striped fflite-compare">
				<thead><tr><th><?php esc_html_e( 'Feature', 'fastfront-lite' ); ?></th><th><?php esc_html_e( 'Lite', 'fastfront-lite' ); ?></th><th><?php esc_html_e( 'Pro', 'fastfront-lite' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr><td><?php echo esc_html( $row[0] ); ?></td><td><?php echo $row[1] ? $yes : $no; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above with escaping ?></td><td><?php echo $yes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="fflite-pro-cta">
				<?php echo self::score_button( 'compare', 'button button-hero fflite-btn-pro' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in score_button() ?>
				<a class="button button-hero" href="<?php echo esc_url( self::pro_url( 'compare' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See Pro plans', 'fastfront-lite' ); ?></a>
				<span class="description"><?php esc_html_e( 'Yearly or one-time lifetime licenses. 14-day money-back guarantee.', 'fastfront-lite' ); ?></span>
			</p>
		</div>
		<?php
	}
}
