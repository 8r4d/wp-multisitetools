<?php
/**
 * Import from server: installs plugins and themes, and adds media, from files
 * put in a folder on the server by FTP or SFTP, so large files don't have to
 * pass through PHP's upload size limits.
 *
 * Files still go through WordPress's normal checks: plugins and themes are
 * installed by the core upgrader, and media is added with
 * media_handle_sideload(), so the site's allowed file types and storage quota
 * still apply. Only the per-file upload size limit is skipped, since the file
 * is already on the server.
 *
 * Files are copied, not moved, so the same file can be imported on several
 * sites, unless "Delete after importing" is ticked.
 */

defined( 'ABSPATH' ) || exit;

class MST_Server_Imports {

	const PAGE          = 'mst-server-imports';
	const PLUGINS_PAGE  = 'mst-plugins-from-server';
	const THEMES_PAGE   = 'mst-themes-from-server';
	const MEDIA_PAGE    = 'mst-media-from-server';
	const SAVE_ACTION   = 'mst_save_server_imports';
	const MEDIA_ACTION  = 'mst_import_media';
	const DIR_OPTION    = 'mst_server_imports_dir';
	const ACCESS_OPTION = 'mst_server_imports_media_access';

	/**
	 * Default folder, relative to wp-content.
	 */
	const DEFAULT_DIR = 'server-imports';

	/**
	 * Most files listed, and how deep into subfolders.
	 */
	const MAX_FILES = 500;
	const MAX_DEPTH = 5;

	/**
	 * Per-user transient prefix holding the last media import's results.
	 */
	const RESULTS_KEY = 'mst_server_import_';

	/**
	 * Per-user site transient prefix holding a rejected folder's error.
	 */
	const ERROR_KEY = 'mst_server_imports_error_';

	public static function label() {
		return __( 'Import from server', 'multisite-tools' );
	}

	public static function description() {
		return __( 'Install plugins and themes, and add media, from files uploaded by FTP to a folder on the server, so they aren\'t limited by the upload size. Adds Install from Server to Network Admin › Plugins and Themes, and Import from Server to each site\'s Media menu. Choose the folder under Network Admin › Settings › Server Imports.', 'multisite-tools' );
	}

	public static function category() {
		return 'network';
	}

	public static function default_enabled() {
		return false;
	}

	public function register() {
		if ( is_network_admin() ) {
			add_action( 'network_admin_menu', array( $this, 'add_network_pages' ) );
			add_action( 'network_admin_edit_' . self::SAVE_ACTION, array( $this, 'save' ) );
			return;
		}

		if ( is_admin() && ! is_user_admin() ) {
			add_action( 'admin_menu', array( $this, 'add_media_page' ) );
			add_action( 'admin_post_' . self::MEDIA_ACTION, array( $this, 'import_media' ) );
		}
	}

	/* Folder -------------------------------------------------------------- */

	/**
	 * @return string The configured folder, or the default, without a trailing slash.
	 */
	private static function configured_dir() {
		$dir = (string) get_site_option( self::DIR_OPTION, '' );
		return untrailingslashit( wp_normalize_path( '' !== $dir ? $dir : WP_CONTENT_DIR . '/' . self::DEFAULT_DIR ) );
	}

	/**
	 * The folder, created and protected if need be.
	 *
	 * @param string $dir Folder to check; defaults to the configured one.
	 * @return string|WP_Error Real path, without a trailing slash.
	 */
	private static function dir( $dir = '' ) {
		$dir = '' !== $dir ? $dir : self::configured_dir();

		if ( ! path_is_absolute( $dir ) ) {
			return new WP_Error( 'relative', __( 'The server folder must be a full path, starting from the server\'s root.', 'multisite-tools' ) );
		}

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			/* translators: %s: folder path */
			return new WP_Error( 'create', sprintf( __( 'The server folder %s doesn\'t exist and couldn\'t be created. Create it by FTP, or choose another folder.', 'multisite-tools' ), $dir ) );
		}

		$real = realpath( $dir );

		if ( ! $real || ! is_readable( $real ) ) {
			/* translators: %s: folder path */
			return new WP_Error( 'unreadable', sprintf( __( 'WordPress can\'t read the server folder %s. Check its permissions.', 'multisite-tools' ), $dir ) );
		}

		$real = untrailingslashit( wp_normalize_path( $real ) );

		// Never WordPress itself or a folder holding it, which would expose
		// wp-config.php, nor a folder WordPress manages.
		$reserved = array( WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root() );
		$reserved = array_map(
			function ( $path ) {
				return untrailingslashit( wp_normalize_path( (string) realpath( $path ) ) );
			},
			$reserved
		);

		if ( 0 === strpos( trailingslashit( wp_normalize_path( ABSPATH ) ), trailingslashit( $real ) ) || in_array( $real, $reserved, true ) ) {
			/* translators: %s: folder path */
			return new WP_Error( 'reserved', sprintf( __( '%s holds WordPress\'s own files, so it can\'t be used as the server folder. Use a folder of its own, e.g. wp-content/server-imports.', 'multisite-tools' ), $real ) );
		}

		self::protect( $real );

		return $real;
	}

	/**
	 * Stops the web server listing or serving the folder, in case it's inside
	 * the web root. Only Apache reads .htaccess; nginx needs a rule of its own.
	 *
	 * @param string $dir
	 */
	private static function protect( $dir ) {
		if ( ! wp_is_writable( $dir ) ) {
			return;
		}

		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * @param string $dir Real path.
	 * @return bool Whether the folder is under the WordPress or wp-content
	 *              folder, so probably reachable from the web.
	 */
	private static function in_web_root( $dir ) {
		foreach ( array( ABSPATH, WP_CONTENT_DIR ) as $root ) {
			if ( 0 === strpos( trailingslashit( $dir ), trailingslashit( wp_normalize_path( (string) realpath( $root ) ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Files in the folder and its subfolders, newest first. Hidden files and
	 * folders, and the folder's own index.php, are left out.
	 *
	 * @param string $dir Real path from dir().
	 * @return array<string, array{path: string, size: int, time: int}> Keyed by path relative to the folder.
	 */
	private static function files( $dir ) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				function ( $file ) {
					return '.' !== $file->getFilename()[0];
				}
			),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);
		$iterator->setMaxDepth( self::MAX_DEPTH );

		$files = array();
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() || ! $file->isReadable() ) {
				continue;
			}

			$path = wp_normalize_path( $file->getPathname() );
			$real = wp_normalize_path( (string) $file->getRealPath() );

			// A symlink pointing outside the folder.
			if ( 0 !== strpos( $real, trailingslashit( $dir ) ) ) {
				continue;
			}

			$relative = substr( $path, strlen( $dir ) + 1 );
			if ( 'index.php' === $relative ) {
				continue;
			}

			$files[ $relative ] = array(
				'path' => $real,
				'size' => (int) $file->getSize(),
				'time' => (int) $file->getMTime(),
			);
		}

		uasort(
			$files,
			function ( $a, $b ) {
				return $b['time'] <=> $a['time'];
			}
		);

		return array_slice( $files, 0, self::MAX_FILES, true );
	}

	/**
	 * @param array[]  $files From files().
	 * @param string[] $extensions Lowercase, without the dot.
	 * @return array[]
	 */
	private static function with_extensions( $files, $extensions ) {
		return array_filter(
			$files,
			function ( $relative ) use ( $extensions ) {
				return in_array( strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) ), $extensions, true );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Removes an imported file, then any subfolders it leaves empty.
	 *
	 * @param string $dir      Real path from dir().
	 * @param string $relative
	 */
	private static function delete_file( $dir, $relative ) {
		wp_delete_file( $dir . '/' . $relative );

		$folder = dirname( $relative );
		while ( '.' !== $folder && '' !== $folder ) {
			if ( ! @rmdir( $dir . '/' . $folder ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- fails when not empty, which is fine.
				break;
			}
			$folder = dirname( $folder );
		}
	}

	/**
	 * @param string $message
	 */
	private static function print_error( $message ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
	}

	/* Network Admin › Settings › Server Imports ---------------------------- */

	public function add_network_pages() {
		add_submenu_page(
			'settings.php',
			__( 'Server Imports', 'multisite-tools' ),
			__( 'Server Imports', 'multisite-tools' ),
			'manage_network_options',
			self::PAGE,
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'plugins.php',
			__( 'Install Plugins from Server', 'multisite-tools' ),
			__( 'Install from Server', 'multisite-tools' ),
			'install_plugins',
			self::PLUGINS_PAGE,
			array( $this, 'render_plugins_page' )
		);

		add_submenu_page(
			'themes.php',
			__( 'Install Themes from Server', 'multisite-tools' ),
			__( 'Install from Server', 'multisite-tools' ),
			'install_themes',
			self::THEMES_PAGE,
			array( $this, 'render_themes_page' )
		);
	}

	public function render_settings_page() {
		$updated = isset( $_GET['updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error   = (string) get_site_transient( self::ERROR_KEY . get_current_user_id() );
		$saved  = (string) get_site_option( self::DIR_OPTION, '' );
		$dir    = self::dir();
		$access = get_site_option( self::ACCESS_OPTION, 'super_admins' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Server Imports', 'multisite-tools' ); ?></h1>

			<?php if ( '' !== $error ) : ?>
				<?php delete_site_transient( self::ERROR_KEY . get_current_user_id() ); ?>
				<?php self::print_error( $error ); ?>
			<?php elseif ( $updated ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'multisite-tools' ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_wp_error( $dir ) ) : ?>
				<?php self::print_error( $dir->get_error_message() ); ?>
			<?php endif; ?>

			<p><?php esc_html_e( 'Upload files to the server folder by FTP or SFTP, then import them from WordPress. They aren\'t limited by the upload size, but media must still be an allowed file type and fit in the site\'s storage space.', 'multisite-tools' ); ?></p>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'Plugin and theme .zip files: Network Admin › Plugins › Install from Server and Network Admin › Themes › Install from Server.', 'multisite-tools' ); ?></li>
				<li><?php esc_html_e( 'Media: Media › Import from Server on each site.', 'multisite-tools' ); ?></li>
			</ul>

			<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . self::SAVE_ACTION ) ); ?>">
				<?php wp_nonce_field( self::SAVE_ACTION ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mst-server-imports-dir"><?php esc_html_e( 'Server folder', 'multisite-tools' ); ?></label></th>
						<td>
							<input type="text" id="mst-server-imports-dir" name="mst_server_imports_dir" value="<?php echo esc_attr( $saved ); ?>" placeholder="<?php echo esc_attr( wp_normalize_path( WP_CONTENT_DIR . '/' . self::DEFAULT_DIR ) ); ?>" class="large-text code" />
							<p class="description"><?php esc_html_e( 'The full path on the server. Leave empty to use the folder shown, inside wp-content. It\'s created if it doesn\'t exist. A folder outside the web root is safest, if your FTP account can reach one.', 'multisite-tools' ); ?></p>
							<?php if ( ! is_wp_error( $dir ) ) : ?>
								<p>
									<?php
									printf(
										/* translators: %s: folder path */
										esc_html__( 'Upload files to: %s', 'multisite-tools' ),
										'<code>' . esc_html( $dir ) . '</code>'
									);
									?>
								</p>
								<?php if ( ! wp_is_writable( $dir ) ) : ?>
									<p class="description"><?php esc_html_e( 'WordPress can\'t write to this folder, so "Delete after importing" won\'t be able to remove files. Importing still works.', 'multisite-tools' ); ?></p>
								<?php endif; ?>
								<?php if ( self::in_web_root( $dir ) ) : ?>
									<p class="description"><?php esc_html_e( 'This folder is inside the web root. On Apache, the .htaccess file added to it stops its files being downloaded. On nginx, add a rule denying access to it, or use a folder outside the web root.', 'multisite-tools' ); ?></p>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can import media', 'multisite-tools' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Who can import media', 'multisite-tools' ); ?></legend>
								<label style="display: block; margin-bottom: 6px;">
									<input type="radio" name="mst_server_imports_access" value="super_admins" <?php checked( 'uploaders' !== $access ); ?> />
									<?php esc_html_e( 'Super admins only', 'multisite-tools' ); ?>
								</label>
								<label style="display: block;">
									<input type="radio" name="mst_server_imports_access" value="uploaders" <?php checked( 'uploaders', $access ); ?> />
									<?php esc_html_e( 'Anyone who can upload files on the site', 'multisite-tools' ); ?>
								</label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'The folder is shared by every site, so with the second option, authors on any site can see and import everything in it. Only super admins can install plugins and themes.', 'multisite-tools' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public function save() {
		check_admin_referer( self::SAVE_ACTION );

		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'multisite-tools' ), 403 );
		}

		$url    = network_admin_url( 'settings.php?page=' . self::PAGE );
		$dir    = untrailingslashit( wp_normalize_path( trim( sanitize_text_field( wp_unslash( $_POST['mst_server_imports_dir'] ?? '' ) ) ) ) );
		$access = 'uploaders' === ( $_POST['mst_server_imports_access'] ?? '' ) ? 'uploaders' : 'super_admins';

		update_site_option( self::ACCESS_OPTION, $access );

		if ( '' !== $dir ) {
			$checked = self::dir( $dir );

			if ( is_wp_error( $checked ) ) {
				set_site_transient( self::ERROR_KEY . get_current_user_id(), $checked->get_error_message(), MINUTE_IN_SECONDS );
				wp_safe_redirect( $url );
				exit;
			}
		}

		update_site_option( self::DIR_OPTION, $dir );

		wp_safe_redirect( add_query_arg( 'updated', 'true', $url ) );
		exit;
	}

	/* Network Admin › Plugins / Themes › Install from Server ---------------- */

	public function render_plugins_page() {
		$this->render_package_page( 'plugin' );
	}

	public function render_themes_page() {
		$this->render_package_page( 'theme' );
	}

	/**
	 * Lists the folder's .zip files, or installs one if asked. The install
	 * runs here rather than in a redirecting handler because the upgrader
	 * prints its progress, and may ask for FTP details, as it goes.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 */
	private function render_package_page( $type ) {
		$page = 'plugin' === $type ? self::PLUGINS_PAGE : self::THEMES_PAGE;
		$url  = network_admin_url( ( 'plugin' === $type ? 'plugins.php' : 'themes.php' ) . '?page=' . $page );
		$dir  = self::dir();

		// From $_REQUEST, since the upgrader's FTP form posts back to the page URL with these in its query string.
		if ( isset( $_REQUEST['mst_file'] ) && ! is_wp_error( $dir ) ) {
			check_admin_referer( 'mst_install_' . $type );

			$this->install_package(
				$type,
				$dir,
				(string) wp_unslash( $_REQUEST['mst_file'] ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- must match a listed file exactly.
				! empty( $_REQUEST['mst_replace'] ),
				! empty( $_REQUEST['mst_delete'] ),
				$url
			);
			return;
		}

		$files = is_wp_error( $dir ) ? array() : self::with_extensions( self::files( $dir ), array( 'zip' ) );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( 'plugin' === $type ? __( 'Install Plugins from Server', 'multisite-tools' ) : __( 'Install Themes from Server', 'multisite-tools' ) ); ?></h1>

			<?php if ( is_wp_error( $dir ) ) : ?>
				<?php self::print_error( $dir->get_error_message() ); ?>
				<p><a href="<?php echo esc_url( network_admin_url( 'settings.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Choose the server folder', 'multisite-tools' ); ?></a></p>
			</div>
				<?php
				return;
			endif;
			?>

			<p>
				<?php
				printf(
					/* translators: %s: folder path */
					esc_html__( 'Upload .zip files to %s by FTP or SFTP, then install them here.', 'multisite-tools' ),
					'<code>' . esc_html( $dir ) . '</code>'
				);
				?>
				<a href="<?php echo esc_url( network_admin_url( 'settings.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Change folder', 'multisite-tools' ); ?></a>
			</p>

			<?php if ( ! $files ) : ?>
				<p><em><?php esc_html_e( 'There are no .zip files in the folder yet. Upload one, then reload this page.', 'multisite-tools' ); ?></em></p>
			</div>
				<?php
				return;
			endif;
			?>

			<form method="post" action="<?php echo esc_url( $url ); ?>">
				<?php wp_nonce_field( 'mst_install_' . $type ); ?>

				<p>
					<label>
						<input type="checkbox" name="mst_replace" value="1" />
						<?php echo esc_html( 'plugin' === $type ? __( 'Replace the installed one if it\'s already installed (to update it)', 'multisite-tools' ) : __( 'Replace the installed one if it\'s already installed (to update it)', 'multisite-tools' ) ); ?>
					</label>
					<br>
					<label>
						<input type="checkbox" name="mst_delete" value="1" />
						<?php esc_html_e( 'Delete the .zip file from the server folder after installing', 'multisite-tools' ); ?>
					</label>
				</p>

				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'File', 'multisite-tools' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Size', 'multisite-tools' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Uploaded', 'multisite-tools' ); ?></th>
							<td></td>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $files as $relative => $file ) : ?>
							<tr>
								<td><code><?php echo esc_html( $relative ); ?></code></td>
								<td><?php echo esc_html( size_format( $file['size'] ) ); ?></td>
								<td><?php echo esc_html( $this->format_time( $file['time'] ) ); ?></td>
								<td style="text-align: right;">
									<button type="submit" name="mst_file" value="<?php echo esc_attr( $relative ); ?>" class="button"><?php esc_html_e( 'Install', 'multisite-tools' ); ?></button>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</form>
		</div>
		<?php
	}

	/**
	 * @param string $type     'plugin' or 'theme'.
	 * @param string $dir      Real path from dir().
	 * @param string $relative
	 * @param bool   $replace  Overwrite an installed copy.
	 * @param bool   $delete   Delete the .zip once installed.
	 * @param string $back     The page's URL.
	 */
	private function install_package( $type, $dir, $relative, $replace, $delete, $back ) {
		if ( ! current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to install files on this network.', 'multisite-tools' ), 403 );
		}

		$files = self::with_extensions( self::files( $dir ), array( 'zip' ) );

		if ( ! isset( $files[ $relative ] ) ) {
			echo '<div class="wrap">';
			self::print_error( __( 'That file is no longer in the server folder.', 'multisite-tools' ) );
			echo '<p><a href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the file list', 'multisite-tools' ) . '</a></p></div>';
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$skin_args = array(
			/* translators: %s: file name */
			'title' => sprintf( __( 'Installing from %s', 'multisite-tools' ), $relative ),
			'url'   => add_query_arg(
				array(
					'mst_file'    => rawurlencode( $relative ),
					'mst_replace' => (int) $replace,
					'mst_delete'  => (int) $delete,
				),
				$back
			),
			'nonce' => 'mst_install_' . $type,
			'type'  => 'web',
		);

		if ( 'plugin' === $type ) {
			$upgrader = new Plugin_Upgrader( new Plugin_Installer_Skin( $skin_args ) );
		} else {
			$upgrader = new Theme_Upgrader( new Theme_Installer_Skin( $skin_args ) );
		}

		// A local path, so the upgrader unpacks it in place and leaves it there.
		$result = $upgrader->install( $files[ $relative ]['path'], array( 'overwrite_package' => $replace ) );

		echo '<div class="wrap">';

		if ( true === $result && $delete ) {
			self::delete_file( $dir, $relative );
			echo '<p>' . esc_html__( 'The .zip file was deleted from the server folder.', 'multisite-tools' ) . '</p>';
		} elseif ( is_wp_error( $result ) && 'folder_exists' === $result->get_error_code() ) {
			echo '<p>' . esc_html__( 'To update the installed copy, go back and tick "Replace the installed one if it\'s already installed".', 'multisite-tools' ) . '</p>';
		}

		echo '<p><a href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the file list', 'multisite-tools' ) . '</a></p></div>';
	}

	/* Media › Import from Server -------------------------------------------- */

	/**
	 * @return string Capability needed to import media.
	 */
	private function media_cap() {
		return 'uploaders' === get_site_option( self::ACCESS_OPTION, 'super_admins' ) ? 'upload_files' : 'manage_network';
	}

	public function add_media_page() {
		add_media_page(
			__( 'Import Media from Server', 'multisite-tools' ),
			__( 'Import from Server', 'multisite-tools' ),
			$this->media_cap(),
			self::MEDIA_PAGE,
			array( $this, 'render_media_page' )
		);
	}

	public function render_media_page() {
		$dir     = self::dir();
		$results = get_transient( self::RESULTS_KEY . get_current_user_id() );

		if ( false !== $results ) {
			delete_transient( self::RESULTS_KEY . get_current_user_id() );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Import Media from Server', 'multisite-tools' ); ?></h1>

			<?php
			if ( is_array( $results ) ) {
				$this->render_results( $results );
			}

			if ( is_wp_error( $dir ) ) {
				self::print_error( current_user_can( 'manage_network_options' ) ? $dir->get_error_message() : __( 'The server folder isn\'t set up correctly. Ask a network administrator to check it.', 'multisite-tools' ) );
				echo '</div>';
				return;
			}

			$all     = self::files( $dir );
			$files   = $this->media_files( $all );
			$skipped = count( $all ) - count( $files );
			?>

			<p>
				<?php
				if ( current_user_can( 'manage_network_options' ) ) {
					printf(
						/* translators: %s: folder path */
						esc_html__( 'Upload files to %s by FTP or SFTP, then add them to this site\'s Media Library here. The folder is shared by every site, and files are copied, so the same file can be imported on several sites.', 'multisite-tools' ),
						'<code>' . esc_html( $dir ) . '</code>'
					);
				} else {
					esc_html_e( 'Files uploaded to the network\'s server folder are listed here, to add to this site\'s Media Library. The folder is shared by every site, and files are copied, so the same file can be imported on several sites.', 'multisite-tools' );
				}
				?>
			</p>

			<?php if ( $skipped ) : ?>
				<p class="description">
					<?php
					/* translators: %s: number of files */
					echo esc_html( sprintf( _n( '%s file isn\'t shown because its type isn\'t allowed in the Media Library.', '%s files aren\'t shown because their type isn\'t allowed in the Media Library.', $skipped, 'multisite-tools' ), number_format_i18n( $skipped ) ) );
					?>
				</p>
			<?php endif; ?>

			<?php if ( ! $files ) : ?>
				<p><em><?php esc_html_e( 'There are no media files in the folder yet. Upload some, then reload this page.', 'multisite-tools' ); ?></em></p>
			</div>
				<?php
				return;
			endif;
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::MEDIA_ACTION ); ?>" />
				<?php wp_nonce_field( self::MEDIA_ACTION ); ?>

				<table class="widefat striped">
					<thead>
						<tr>
							<td class="check-column"><input type="checkbox" id="mst-select-all" aria-label="<?php esc_attr_e( 'Select all', 'multisite-tools' ); ?>" onclick="document.querySelectorAll( '.mst-media-file' ).forEach( function ( box ) { box.checked = this.checked; }, this );" /></td>
							<th scope="col"><?php esc_html_e( 'File', 'multisite-tools' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Size', 'multisite-tools' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Uploaded', 'multisite-tools' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $files as $relative => $file ) : ?>
							<tr>
								<th scope="row" class="check-column">
									<input type="checkbox" class="mst-media-file" id="mst-file-<?php echo esc_attr( md5( $relative ) ); ?>" name="mst_files[]" value="<?php echo esc_attr( $relative ); ?>" />
								</th>
								<td><label for="mst-file-<?php echo esc_attr( md5( $relative ) ); ?>"><code><?php echo esc_html( $relative ); ?></code></label></td>
								<td><?php echo esc_html( size_format( $file['size'] ) ); ?></td>
								<td><?php echo esc_html( $this->format_time( $file['time'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<p>
					<label>
						<input type="checkbox" name="mst_delete" value="1" />
						<?php esc_html_e( 'Delete the files from the server folder after importing', 'multisite-tools' ); ?>
					</label>
				</p>

				<?php submit_button( __( 'Import selected files', 'multisite-tools' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * @param array[] $files From files().
	 * @return array[] Those whose type the current user may upload on this site.
	 */
	private function media_files( $files ) {
		return array_filter(
			$files,
			function ( $relative ) {
				return (bool) wp_check_filetype( wp_basename( $relative ) )['type'];
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	public function import_media() {
		check_admin_referer( self::MEDIA_ACTION );

		if ( ! current_user_can( $this->media_cap() ) || ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to import media on this site.', 'multisite-tools' ), 403 );
		}

		$back = admin_url( 'upload.php?page=' . self::MEDIA_PAGE );
		$dir  = self::dir();

		if ( is_wp_error( $dir ) ) {
			wp_safe_redirect( $back );
			exit;
		}

		$files    = $this->media_files( self::files( $dir ) );
		// Not sanitized, since each must match a listed file exactly.
		$selected = array_map( 'strval', (array) wp_unslash( $_POST['mst_files'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$delete   = ! empty( $_POST['mst_delete'] );
		$results  = array();

		foreach ( array_unique( $selected ) as $relative ) {
			if ( ! isset( $files[ $relative ] ) ) {
				$results[] = array(
					'file'  => $relative,
					'error' => __( 'It\'s no longer in the server folder.', 'multisite-tools' ),
				);
				continue;
			}

			$id = $this->sideload( $files[ $relative ] );

			if ( is_wp_error( $id ) ) {
				$results[] = array(
					'file'  => $relative,
					'error' => $id->get_error_message(),
				);
				continue;
			}

			if ( $delete ) {
				self::delete_file( $dir, $relative );
			}

			$results[] = array(
				'file' => $relative,
				'id'   => $id,
			);
		}

		set_transient( self::RESULTS_KEY . get_current_user_id(), $results, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Adds a copy of the file to the Media Library, with the same checks as
	 * an upload apart from its size.
	 *
	 * @param array $file From files().
	 * @return int|WP_Error Attachment ID.
	 */
	private function sideload( $file ) {
		if ( ! get_site_option( 'upload_space_check_disabled' ) && $file['size'] > get_upload_space_available() ) {
			return new WP_Error( 'quota', __( 'There isn\'t enough storage space left on this site.', 'multisite-tools' ) );
		}

		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		// media_handle_sideload() moves the file it's given, so give it a copy.
		$name = wp_basename( $file['path'] );
		$tmp  = wp_tempnam( $name );

		if ( ! $tmp || ! copy( $file['path'], $tmp ) ) {
			if ( $tmp ) {
				wp_delete_file( $tmp );
			}
			return new WP_Error( 'copy', __( 'It couldn\'t be copied to a temporary file. Check that the server has enough disk space.', 'multisite-tools' ) );
		}

		$id = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $tmp,
			)
		);

		if ( is_wp_error( $id ) && file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}

		return $id;
	}

	/**
	 * @param array[] $results From import_media().
	 */
	private function render_results( $results ) {
		$imported = array_filter(
			$results,
			function ( $result ) {
				return isset( $result['id'] );
			}
		);
		$failed   = array_diff_key( $results, $imported );

		if ( ! $results ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'No files were selected.', 'multisite-tools' ) . '</p></div>';
			return;
		}
		?>
		<?php if ( $imported ) : ?>
			<div class="notice notice-success is-dismissible">
				<p>
					<?php
					/* translators: %s: number of files */
					echo esc_html( sprintf( _n( '%s file added to the Media Library:', '%s files added to the Media Library:', count( $imported ), 'multisite-tools' ), number_format_i18n( count( $imported ) ) ) );
					?>
				</p>
				<ul class="ul-disc">
					<?php foreach ( $imported as $result ) : ?>
						<li><a href="<?php echo esc_url( get_edit_post_link( $result['id'] ) ); ?>"><?php echo esc_html( $result['file'] ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>

		<?php if ( $failed ) : ?>
			<div class="notice notice-error is-dismissible">
				<p>
					<?php
					/* translators: %s: number of files */
					echo esc_html( sprintf( _n( '%s file couldn\'t be imported:', '%s files couldn\'t be imported:', count( $failed ), 'multisite-tools' ), number_format_i18n( count( $failed ) ) ) );
					?>
				</p>
				<ul class="ul-disc">
					<?php foreach ( $failed as $result ) : ?>
						<li><code><?php echo esc_html( $result['file'] ); ?></code>: <?php echo esc_html( $result['error'] ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param int $time
	 * @return string
	 */
	private function format_time( $time ) {
		/* translators: %s: how long ago, e.g. "3 hours" */
		return sprintf( __( '%s ago', 'multisite-tools' ), human_time_diff( $time ) );
	}
}
