<?php
/**
 * Admin pages and form handlers.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Status page with one tab per cache: Network Admin > Settings on Multisite, Tools on a single site (read-only per site on Multisite).
 */
final class ELOOC_Admin {

	/**
	 * Page slug.
	 */
	private const SLUG = 'elooc-cache-status';

	/**
	 * Tabs: OPcache first, then one per object cache backend.
	 */
	private const TABS = array( 'opcache', 'redis', 'memcached', 'apcu', 'file' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'network_admin_menu', array( __CLASS__, 'register_network_menu' ) );
		add_action( 'admin_post_elooc_action', array( __CLASS__, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		// After the menus exist, so core can report the real screen IDs, whatever the language.
		add_action( 'admin_menu', array( __CLASS__, 'register_donate_notice' ), 99 );
		add_action( 'network_admin_menu', array( __CLASS__, 'register_donate_notice' ), 99 );
	}

	/**
	 * Show the donate notice on the plugin page, under Tools or in Network Admin.
	 *
	 * @return void
	 */
	public static function register_donate_notice(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		new ELOOC_Donate_Notice(
			ELOOC_FILE,
			array(
				get_plugin_page_hookname( self::SLUG, 'tools.php' ),
				get_plugin_page_hookname( self::SLUG, 'settings.php' ),
			)
		);
	}

	/**
	 * State of the drop-in file, read once per request.
	 *
	 * @var string|null
	 */
	private static ?string $dropin_state = null;

	/**
	 * State of wp-content/object-cache.php: none, ours or foreign.
	 *
	 * @return string
	 */
	private static function dropin_state(): string {
		if ( null === self::$dropin_state ) {
			self::$dropin_state = ELOOC_Dropin::state();
		}
		return self::$dropin_state;
	}

	/**
	 * Add the page under Tools (read-only on Multisite).
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_management_page(
			__( 'EffortLess Opcode and Object Cache', 'effortless-opcode-and-object-cache' ),
			__( 'Opcode and Object Cache', 'effortless-opcode-and-object-cache' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Add the page under Network Admin > Settings.
	 *
	 * @return void
	 */
	public static function register_network_menu(): void {
		add_submenu_page(
			'settings.php',
			__( 'EffortLess Opcode and Object Cache', 'effortless-opcode-and-object-cache' ),
			__( 'Opcode and Object Cache', 'effortless-opcode-and-object-cache' ),
			'manage_network_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Load the stylesheet on our page.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'elooc-admin', plugins_url( 'assets/css/admin.css', ELOOC_FILE ), array(), ELOOC_VERSION );
	}

	/**
	 * Whether the current user may change things (not just look).
	 *
	 * @return bool
	 */
	private static function can_manage(): bool {
		return current_user_can( ELOOC_Dropin::capability() );
	}

	/**
	 * URL of the page where the settings are managed.
	 *
	 * @param string $tab Tab name.
	 * @return string
	 */
	private static function manage_url( string $tab = 'opcache' ): string {
		$args = array(
			'page' => self::SLUG,
			'tab'  => $tab,
		);
		return add_query_arg( $args, is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'tools.php' ) );
	}

	/**
	 * Names of the tabs.
	 *
	 * @return array<string,string>
	 */
	private static function tab_labels(): array {
		return array(
			'opcache'   => __( 'OPcache', 'effortless-opcode-and-object-cache' ),
			'redis'     => 'Redis',
			'memcached' => 'Memcached',
			'apcu'      => 'APCu',
			'file'      => __( 'Files', 'effortless-opcode-and-object-cache' ),
		);
	}

	/**
	 * Keep a message for the next page load of this user.
	 *
	 * @param string $type    success or error.
	 * @param string $message Text.
	 * @return void
	 */
	private static function flash( string $type, string $message ): void {
		// User meta, not a transient: transients live in the object cache once one is active, and these
		// actions install, remove or re-key it.
		update_user_meta( get_current_user_id(), 'elooc_flash', array( $type, $message ) );
	}

	/**
	 * Take the stored message, if any.
	 *
	 * @return array{0:string,1:string}|null
	 */
	private static function take_flash(): ?array {
		$value = get_user_meta( get_current_user_id(), 'elooc_flash', true );
		if ( ! is_array( $value ) || 2 !== count( $value ) ) {
			return null;
		}
		delete_user_meta( get_current_user_id(), 'elooc_flash' );
		return array( (string) $value[0], (string) $value[1] );
	}

	/**
	 * Status badge.
	 *
	 * @param string $css_class CSS class: elooc-ok, elooc-bad, elooc-warn or elooc-off.
	 * @param string $text      Label.
	 * @return void
	 */
	private static function badge( string $css_class, string $text ): void {
		printf( '<span class="elooc-status %s">%s</span>', esc_attr( $css_class ), esc_html( $text ) );
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) && ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'effortless-opcode-and-object-cache' ) );
		}

		// The tab only selects what is shown.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'opcache';
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'opcache';

		$manage = self::can_manage() && ( ! is_multisite() || is_network_admin() );
		$flash  = self::take_flash();
		$labels = self::tab_labels();
		?>
		<div class="wrap elooc-wrap">
			<h1><?php esc_html_e( 'EffortLess Opcode and Object Cache', 'effortless-opcode-and-object-cache' ); ?></h1>
			<?php if ( $flash ) : ?>
				<div class="notice notice-<?php echo 'success' === $flash[0] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $flash[1] ); ?></p></div>
			<?php endif; ?>
			<?php if ( is_multisite() && ! $manage ) : ?>
				<div class="notice notice-info inline"><p>
					<?php esc_html_e( 'This page is read-only here: the caches are shared by the whole network.', 'effortless-opcode-and-object-cache' ); ?>
					<?php if ( self::can_manage() ) : ?>
						<a href="<?php echo esc_url( self::manage_url( $tab ) ); ?>"><?php esc_html_e( 'Manage them in Network Admin.', 'effortless-opcode-and-object-cache' ); ?></a>
					<?php endif; ?>
				</p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Caches', 'effortless-opcode-and-object-cache' ); ?>">
				<?php foreach ( $labels as $slug => $label ) : ?>
					<a class="nav-tab<?php echo $slug === $tab ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', $slug ) ); ?>" <?php echo $slug === $tab ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
						<?php self::tab_dot( $slug ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'opcache' === $tab ) {
				self::render_opcache( ELOOC_Status::opcache(), $manage );
			} else {
				self::render_backend( $tab, $manage );
			}
			?>
		</div>
		<?php
	}

	/**
	 * A small marker on a tab when that cache is active.
	 *
	 * @param string $slug Tab name.
	 * @return void
	 */
	private static function tab_dot( string $slug ): void {
		$active = 'opcache' === $slug ? ELOOC_Status::opcache()['enabled'] : self::backend_active( $slug );
		if ( $active ) {
			echo '<span class="elooc-dot" title="' . esc_attr__( 'Active', 'effortless-opcode-and-object-cache' ) . '"></span>';
		}
	}

	/**
	 * Whether the installed drop-in is ours and uses this backend.
	 *
	 * @param string $backend Backend name.
	 * @return bool
	 */
	private static function backend_active( string $backend ): bool {
		return 'ours' === self::dropin_state() && ELOOC_Config::get()['installed'] === $backend;
	}

	/**
	 * A form that carries the nonce, action and tab.
	 *
	 * @param string $tab Tab to return to.
	 * @return void
	 */
	private static function form_open( string $tab ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="elooc_action">
			<input type="hidden" name="elooc_tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php wp_nonce_field( 'elooc_action', 'elooc_nonce' ); ?>
		<?php
	}

	/**
	 * A submit button.
	 *
	 * @param string $action    Action name.
	 * @param string $label     Label.
	 * @param string $css_class Button classes.
	 * @return void
	 */
	private static function button( string $action, string $label, string $css_class = 'button' ): void {
		printf(
			'<button type="submit" class="%1$s" name="elooc_do" value="%2$s">%3$s</button> ',
			esc_attr( $css_class ),
			esc_attr( $action ),
			esc_html( $label )
		);
	}

	/**
	 * OPcache tab.
	 *
	 * @param array $opcache Status.
	 * @param bool  $manage  Whether the user may change things.
	 * @return void
	 */
	private static function render_opcache( array $opcache, bool $manage ): void {
		$ini_value = ELOOC_User_Ini::block_value();
		?>
		<div class="elooc-card">
			<h2><?php esc_html_e( 'PHP OPcache', 'effortless-opcode-and-object-cache' ); ?></h2>
			<p>
				<?php
				if ( $opcache['enabled'] ) {
					self::badge( 'elooc-ok', __( 'Active', 'effortless-opcode-and-object-cache' ) );
				} elseif ( $opcache['loaded'] ) {
					self::badge( 'elooc-bad', __( 'Installed but switched off', 'effortless-opcode-and-object-cache' ) );
				} else {
					self::badge( 'elooc-off', __( 'Not installed', 'effortless-opcode-and-object-cache' ) );
				}
				?>
			</p>
			<p><?php esc_html_e( 'OPcache keeps compiled PHP code in memory so WordPress does not recompile every file on each request. It is a setting of the PHP installation: a plugin can only switch it off, and only when the extension is installed and the host reads .user.ini files.', 'effortless-opcode-and-object-cache' ); ?></p>

			<table class="elooc-table">
				<?php foreach ( $opcache['ini'] as $name => $value ) : ?>
					<tr><th scope="row"><code><?php echo esc_html( $name ); ?></code></th><td><?php echo esc_html( '' === $value ? '-' : $value ); ?></td></tr>
				<?php endforeach; ?>
				<tr><th scope="row"><?php esc_html_e( 'PHP', 'effortless-opcode-and-object-cache' ); ?></th><td><?php echo esc_html( PHP_VERSION . ' (' . PHP_SAPI . ')' ); ?></td></tr>
				<?php if ( $opcache['stats'] ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Memory used / free', 'effortless-opcode-and-object-cache' ); ?></th><td><?php echo esc_html( size_format( $opcache['stats']['used_memory'], 1 ) . ' / ' . size_format( $opcache['stats']['free_memory'], 1 ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Cached scripts', 'effortless-opcode-and-object-cache' ); ?></th><td><?php echo esc_html( number_format_i18n( $opcache['stats']['cached_scripts'] ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Hit rate', 'effortless-opcode-and-object-cache' ); ?></th><td><?php echo esc_html( number_format_i18n( $opcache['stats']['hit_rate'], 1 ) . ' %' ); ?></td></tr>
				<?php endif; ?>
			</table>

			<?php if ( ! empty( $opcache['stats']['full'] ) ) : ?>
				<p><?php self::badge( 'elooc-warn', __( 'The cache is full: raise opcache.memory_consumption or opcache.max_accelerated_files.', 'effortless-opcode-and-object-cache' ) ); ?></p>
			<?php endif; ?>

			<?php if ( ! $opcache['loaded'] ) : ?>
				<h3><?php esc_html_e( 'How to install it', 'effortless-opcode-and-object-cache' ); ?></h3>
				<p><?php esc_html_e( 'The OPcache extension is not loaded, and a plugin cannot load it. Ask the host to enable it (most control panels have an "OPcache" or "PHP extensions" switch), or on your own server install the PHP package that provides it and add this to php.ini:', 'effortless-opcode-and-object-cache' ); ?></p>
				<pre class="elooc-code">zend_extension=opcache
opcache.enable=1</pre>
				<p><?php esc_html_e( 'Once the extension is loaded, its status and the button to switch it off appear here.', 'effortless-opcode-and-object-cache' ); ?></p>
			<?php else : ?>
				<h3><?php esc_html_e( 'Switch on or off', 'effortless-opcode-and-object-cache' ); ?></h3>
				<?php if ( ! ELOOC_User_Ini::supported() ) : ?>
					<p><?php esc_html_e( 'This PHP does not read .user.ini files (it is not running as CGI or FastCGI/FPM), so opcache.enable has to be changed in php.ini or at the host.', 'effortless-opcode-and-object-cache' ); ?></p>
				<?php else : ?>
					<p>
						<?php
						/* translators: %s: path of the .user.ini file. */
						echo esc_html( sprintf( __( 'The button writes opcache.enable=0 to %s, between marker lines, and leaves the rest of that file as it is. PHP rereads the file about every five minutes (user_ini.cache_ttl), so reload this page afterwards. Hosts can lock the setting, in which case nothing changes.', 'effortless-opcode-and-object-cache' ), ELOOC_User_Ini::path() ) );
						?>
					</p>
					<p><?php esc_html_e( 'A .user.ini file can only switch OPcache off. PHP does not allow it to be switched on after the server started with it off, so if OPcache is switched off, turn it on in php.ini or at the host, then remove the plugin\'s line here.', 'effortless-opcode-and-object-cache' ); ?></p>
					<?php if ( null !== $ini_value ) : ?>
						<p>
							<?php
							echo esc_html(
								'1' === $ini_value
									? __( 'The plugin\'s line in .user.ini sets opcache.enable=1. It has no effect that php.ini does not already have; it can be removed.', 'effortless-opcode-and-object-cache' )
									: __( 'The plugin\'s line in .user.ini switches OPcache off.', 'effortless-opcode-and-object-cache' )
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( $manage ) : ?>
						<?php self::form_open( 'opcache' ); ?>
							<?php
							if ( '0' !== $ini_value ) {
								self::button( 'opcache_off', __( 'Deactivate OPcache', 'effortless-opcode-and-object-cache' ) );
							}
							if ( null !== $ini_value ) {
								self::button( 'opcache_remove', __( 'Remove the plugin\'s line', 'effortless-opcode-and-object-cache' ) );
							}
							?>
						</form>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One object cache backend tab: status, settings and the activate/deactivate buttons.
	 *
	 * @param string $backend redis, memcached, apcu or file.
	 * @param bool   $manage  Whether the user may change things.
	 * @return void
	 */
	private static function render_backend( string $backend, bool $manage ): void {
		$labels    = self::tab_labels();
		$settings  = ELOOC_Config::get();
		$state     = self::dropin_state();
		$installed = ELOOC_Tester::extension_loaded( $backend );
		$active    = self::backend_active( $backend );
		$other     = 'ours' === $state && '' !== (string) $settings['installed'] && $settings['installed'] !== $backend ? (string) $settings['installed'] : '';
		global $wp_object_cache;
		$info = is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'elooc_info' ) ? $wp_object_cache->elooc_info() : array();
		?>
		<div class="elooc-card">
			<h2>
				<?php
				/* translators: %s: backend name. */
				echo esc_html( sprintf( __( 'Persistent object cache: %s', 'effortless-opcode-and-object-cache' ), $labels[ $backend ] ) );
				?>
			</h2>
			<p>
				<?php
				if ( ! $installed ) {
					self::badge( 'elooc-off', __( 'Not installed', 'effortless-opcode-and-object-cache' ) );
				} elseif ( $active && $info && empty( $info['connected'] ) ) {
					self::badge( 'elooc-bad', __( 'Active, but the cache server is not reachable', 'effortless-opcode-and-object-cache' ) );
				} elseif ( $active ) {
					self::badge( 'elooc-ok', __( 'Active', 'effortless-opcode-and-object-cache' ) );
				} else {
					self::badge( 'elooc-warn', __( 'Installed, not active', 'effortless-opcode-and-object-cache' ) );
				}
				?>
			</p>
			<p><?php esc_html_e( 'A persistent object cache keeps results of database queries between page loads. WordPress core only caches within one request. The plugin writes a drop-in file, wp-content/object-cache.php; only one backend can be active at a time. If the cache server stops answering, WordPress carries on without persistence.', 'effortless-opcode-and-object-cache' ); ?></p>

			<?php if ( 'foreign' === $state ) : ?>
				<p><?php self::badge( 'elooc-warn', __( 'Another plugin or the host has installed wp-content/object-cache.php. This plugin will not replace it; remove that file first to use this one.', 'effortless-opcode-and-object-cache' ) ); ?></p>
			<?php elseif ( '' !== $other ) : ?>
				<p>
					<?php
					/* translators: %s: name of the backend that is active. */
					echo esc_html( sprintf( __( '%s is currently active. Activating this one switches to it.', 'effortless-opcode-and-object-cache' ), $labels[ $other ] ?? $other ) );
					?>
				</p>
			<?php endif; ?>

			<?php if ( ! $installed ) : ?>
				<p>
					<?php
					/* translators: %s: backend name. */
					echo esc_html( sprintf( __( 'The PHP extension for %s is not loaded on this server, so it cannot be used. Ask the host to enable it, or use another tab.', 'effortless-opcode-and-object-cache' ), $labels[ $backend ] ) );
					?>
				</p>
				<?php if ( $active && $manage ) : ?>
					<p><?php esc_html_e( 'The drop-in for this cache is still installed, so WordPress runs without persistence. Deactivate it to remove the file.', 'effortless-opcode-and-object-cache' ); ?></p>
					<?php self::form_open( $backend ); ?>
						<input type="hidden" name="elooc_backend" value="<?php echo esc_attr( $backend ); ?>">
						<?php self::button( 'deactivate', __( 'Deactivate', 'effortless-opcode-and-object-cache' ) ); ?>
					</form>
				<?php endif; ?>
			<?php else : ?>
				<?php if ( $active && $info ) : ?>
					<table class="elooc-table">
						<?php if ( ! empty( $info['error'] ) ) : ?>
							<tr><th scope="row"><?php esc_html_e( 'Last error', 'effortless-opcode-and-object-cache' ); ?></th><td><?php echo esc_html( $info['error'] ); ?></td></tr>
						<?php endif; ?>
						<tr><th scope="row"><?php esc_html_e( 'This request', 'effortless-opcode-and-object-cache' ); ?></th><td>
							<?php
							/* translators: 1: cache hits, 2: cache misses. */
							echo esc_html( sprintf( __( '%1$d hits, %2$d misses', 'effortless-opcode-and-object-cache' ), (int) $info['hits'], (int) $info['misses'] ) );
							?>
						</td></tr>
					</table>
				<?php endif; ?>

				<?php if ( $manage ) : ?>
					<?php self::render_backend_form( $backend, $settings, $active, 'foreign' === $state ); ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Settings fields and buttons of a backend tab.
	 *
	 * @param string $backend   redis, memcached, apcu or file.
	 * @param array  $settings  Settings.
	 * @param bool   $active    Whether this backend is the active one.
	 * @param bool   $foreign   Whether a foreign drop-in blocks installing.
	 * @return void
	 */
	private static function render_backend_form( string $backend, array $settings, bool $active, bool $foreign ): void {
		self::form_open( $backend );
		?>
			<input type="hidden" name="elooc_backend" value="<?php echo esc_attr( $backend ); ?>">
			<table class="form-table" role="presentation">
				<?php if ( 'redis' === $backend ) : ?>
					<tr>
						<th scope="row"><label for="elooc_redis_host"><?php esc_html_e( 'Host and port', 'effortless-opcode-and-object-cache' ); ?></label></th>
						<td>
							<input class="regular-text" type="text" id="elooc_redis_host" name="elooc_settings[redis_host]" value="<?php echo esc_attr( $settings['redis_host'] ); ?>">
							<input class="small-text" type="number" min="0" max="65535" name="elooc_settings[redis_port]" value="<?php echo esc_attr( (string) $settings['redis_port'] ); ?>" aria-label="<?php esc_attr_e( 'Port', 'effortless-opcode-and-object-cache' ); ?>">
							<p class="description"><?php esc_html_e( 'A host name, an address, tls://host, or the path of a Unix socket (then the port is ignored).', 'effortless-opcode-and-object-cache' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="elooc_redis_db"><?php esc_html_e( 'Database', 'effortless-opcode-and-object-cache' ); ?></label></th>
						<td><input class="small-text" type="number" min="0" max="255" id="elooc_redis_db" name="elooc_settings[redis_db]" value="<?php echo esc_attr( (string) $settings['redis_db'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="elooc_redis_password"><?php esc_html_e( 'Password', 'effortless-opcode-and-object-cache' ); ?></label></th>
						<td>
							<input class="regular-text" type="password" id="elooc_redis_password" name="elooc_settings[redis_password]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' === (string) $settings['redis_password'] ? '' : __( '(unchanged)', 'effortless-opcode-and-object-cache' ) ); ?>">
							<label><input type="checkbox" name="elooc_settings[redis_password_clear]" value="1"> <?php esc_html_e( 'Remove the stored password', 'effortless-opcode-and-object-cache' ); ?></label>
							<p class="description"><?php esc_html_e( 'The password is stored in the plugin settings and written into wp-content/object-cache.php, which must load before the database.', 'effortless-opcode-and-object-cache' ); ?></p>
						</td>
					</tr>
				<?php elseif ( 'memcached' === $backend ) : ?>
					<tr>
						<th scope="row"><label for="elooc_memcached_host"><?php esc_html_e( 'Host and port', 'effortless-opcode-and-object-cache' ); ?></label></th>
						<td>
							<input class="regular-text" type="text" id="elooc_memcached_host" name="elooc_settings[memcached_host]" value="<?php echo esc_attr( $settings['memcached_host'] ); ?>">
							<input class="small-text" type="number" min="1" max="65535" name="elooc_settings[memcached_port]" value="<?php echo esc_attr( (string) $settings['memcached_port'] ); ?>" aria-label="<?php esc_attr_e( 'Port', 'effortless-opcode-and-object-cache' ); ?>">
						</td>
					</tr>
				<?php elseif ( 'apcu' === $backend ) : ?>
					<tr><td colspan="2"><p class="description"><?php esc_html_e( 'APCu lives in the memory of one web server pool and is not shared between servers. It has no settings. WP-CLI and other command line runs use separate APCu memory; when they change content, the cache is flushed on the next web request.', 'effortless-opcode-and-object-cache' ); ?></p></td></tr>
				<?php else : ?>
					<tr><td colspan="2"><p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: cache folder. */
								__( 'Entries are stored as files in %s. That is slower than memory and mainly helps when database queries are slow, but it needs no PHP extension and satisfies the persistent object cache check.', 'effortless-opcode-and-object-cache' ),
								'wp-content/cache/elooc-…'
							)
						);
						?>
					</p></td></tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><label for="elooc_ttl_days"><?php esc_html_e( 'Maximum age of an entry (days)', 'effortless-opcode-and-object-cache' ); ?></label></th>
					<td>
						<input class="small-text" type="number" min="1" max="30" id="elooc_ttl_days" name="elooc_settings[ttl_days]" value="<?php echo esc_attr( (string) $settings['ttl_days'] ); ?>">
						<p class="description"><?php esc_html_e( 'Entries saved without their own expiry are dropped after this long, so old data does not stay for ever. 1 to 30. Shared by all backends.', 'effortless-opcode-and-object-cache' ); ?></p>
					</td>
				</tr>
			</table>
			<p>
				<?php
				if ( ! $foreign ) {
					self::button(
						'activate',
						$active ? __( 'Save and update', 'effortless-opcode-and-object-cache' ) : __( 'Activate', 'effortless-opcode-and-object-cache' ),
						'button button-primary'
					);
				}
				self::button( 'test', __( 'Save and test the connection', 'effortless-opcode-and-object-cache' ) );
				if ( $active ) {
					self::button( 'flush', __( 'Flush the cache', 'effortless-opcode-and-object-cache' ) );
					self::button( 'deactivate', __( 'Deactivate', 'effortless-opcode-and-object-cache' ) );
				}
				?>
			</p>
		</form>
		<?php
	}

	/**
	 * Handle a button press.
	 *
	 * @return void
	 */
	public static function handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method || ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'effortless-opcode-and-object-cache' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'elooc_action', 'elooc_nonce' );
		self::$dropin_state = null;

		$do      = isset( $_POST['elooc_do'] ) && is_string( $_POST['elooc_do'] ) ? sanitize_key( wp_unslash( $_POST['elooc_do'] ) ) : '';
		$tab     = isset( $_POST['elooc_tab'] ) && is_string( $_POST['elooc_tab'] ) ? sanitize_key( wp_unslash( $_POST['elooc_tab'] ) ) : 'opcache';
		$tab     = in_array( $tab, self::TABS, true ) ? $tab : 'opcache';
		$backend = isset( $_POST['elooc_backend'] ) && is_string( $_POST['elooc_backend'] ) ? sanitize_key( wp_unslash( $_POST['elooc_backend'] ) ) : '';

		// ELOOC_Config::sanitize() checks the values again and keeps the stored ones for fields that are not sent.
		$has_form = isset( $_POST['elooc_settings'] ) && is_array( $_POST['elooc_settings'] );
		$form     = array();
		foreach ( array( 'redis_host', 'memcached_host' ) as $field ) {
			if ( $has_form && isset( $_POST['elooc_settings'][ $field ] ) && is_string( $_POST['elooc_settings'][ $field ] ) ) {
				$form[ $field ] = sanitize_text_field( wp_unslash( $_POST['elooc_settings'][ $field ] ) );
			}
		}
		foreach ( array( 'redis_port', 'redis_db', 'memcached_port', 'ttl_days' ) as $field ) {
			if ( $has_form && isset( $_POST['elooc_settings'][ $field ] ) && is_string( $_POST['elooc_settings'][ $field ] ) ) {
				$form[ $field ] = (string) absint( wp_unslash( $_POST['elooc_settings'][ $field ] ) );
			}
		}
		if ( $has_form && ! empty( $_POST['elooc_settings']['redis_password_clear'] ) ) {
			$form['redis_password_clear'] = '1';
		} elseif ( $has_form && isset( $_POST['elooc_settings']['redis_password'] ) && is_string( $_POST['elooc_settings']['redis_password'] ) ) {
			$form['redis_password'] = wp_unslash( $_POST['elooc_settings']['redis_password'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A password must be kept byte for byte; any cleaning would change it.
		}

		$backend_actions = array( 'activate', 'deactivate', 'test', 'flush' );
		if ( in_array( $do, $backend_actions, true ) && ! in_array( $backend, array( 'redis', 'memcached', 'apcu', 'file' ), true ) ) {
			self::flash( 'error', __( 'Unknown cache.', 'effortless-opcode-and-object-cache' ) );
			self::finish( $tab );
		}

		// The submitted settings are only tried here; they are stored once the server has answered.
		$settings = in_array( $do, array( 'activate', 'test' ), true ) ? ELOOC_Config::sanitize( $form ) : ELOOC_Config::get();
		$names    = self::tab_labels();

		switch ( $do ) {
			case 'activate':
				if ( ! ELOOC_Tester::extension_loaded( $backend ) ) {
					/* translators: %s: backend name. */
					self::flash( 'error', sprintf( __( 'The PHP extension for %s is not loaded, so it cannot be activated.', 'effortless-opcode-and-object-cache' ), $names[ $backend ] ) );
					break;
				}
				$settings['backend'] = $backend;
				$result              = ELOOC_Dropin::install( $settings );
				if ( is_wp_error( $result ) ) {
					self::flash( 'error', $result->get_error_message() );
				} else {
					/* translators: %s: backend name. */
					self::flash( 'success', sprintf( __( '%s is active. It takes effect on the next page load.', 'effortless-opcode-and-object-cache' ), $names[ $result ] ?? $result ) );
				}
				break;

			case 'deactivate':
				if ( ! self::backend_active( $backend ) ) {
					self::flash( 'error', __( 'This cache is not the active one.', 'effortless-opcode-and-object-cache' ) );
					break;
				}
				$result = ELOOC_Dropin::remove();
				self::flash( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'The object cache was deactivated and the drop-in removed.', 'effortless-opcode-and-object-cache' ) );
				break;

			case 'test':
				$result = ELOOC_Tester::test( $backend, $settings );
				if ( true === $result ) {
					ELOOC_Config::update( $settings );
					/* translators: %s: backend name. */
					self::flash( 'success', sprintf( __( '%s works: a test value was stored and read back. The settings were saved.', 'effortless-opcode-and-object-cache' ), $names[ $backend ] ) );
				} else {
					self::flash( 'error', $result . ' ' . __( 'The settings were not saved.', 'effortless-opcode-and-object-cache' ) );
				}
				break;

			case 'flush':
				if ( self::backend_active( $backend ) ) {
					if ( wp_cache_flush() ) {
						self::flash( 'success', __( 'The object cache was flushed.', 'effortless-opcode-and-object-cache' ) );
					} else {
						self::flash( 'error', __( 'The cache server did not accept the flush. It is flushed on the next request that reaches the server.', 'effortless-opcode-and-object-cache' ) );
					}
				} else {
					self::flash( 'error', __( 'This cache is not the active one.', 'effortless-opcode-and-object-cache' ) );
				}
				break;

			case 'opcache_off':
				if ( ! ELOOC_Status::opcache()['loaded'] ) {
					self::flash( 'error', __( 'The OPcache extension is not loaded, so it cannot be switched.', 'effortless-opcode-and-object-cache' ) );
					break;
				}
				$result = ELOOC_User_Ini::add( false );
				self::flash( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'The line was written to .user.ini. PHP rereads the file about every five minutes; reload this page then.', 'effortless-opcode-and-object-cache' ) );
				break;

			case 'opcache_remove':
				$result = ELOOC_User_Ini::remove();
				self::flash( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'The line was removed from .user.ini.', 'effortless-opcode-and-object-cache' ) );
				break;

			default:
				self::flash( 'error', __( 'Unknown action.', 'effortless-opcode-and-object-cache' ) );
		}

		self::finish( $tab );
	}

	/**
	 * Redirect back to the tab.
	 *
	 * @param string $tab Tab name.
	 * @return void
	 */
	private static function finish( string $tab ): void {
		wp_safe_redirect(
			is_multisite() ? self::manage_url( $tab ) : add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}
}
