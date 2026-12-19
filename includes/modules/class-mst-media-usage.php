<?php
/**
 * Media usage: how much disk space each site's uploads take, and what's
 * taking it, under Network Admin › Sites › Media Usage.
 *
 * Each site's uploads folder is scanned and every file matched against the
 * site's Media Library, so it's counted as one of:
 *
 *   original   The file uploaded to the library (or, for a big image WordPress
 *              scaled down, the untouched upload).
 *   copy       A size WordPress made from an original: thumbnails, the
 *              "-scaled" version of a big image, and backups kept by the
 *              image editor.
 *   orphan     A file no library item refers to, e.g. plugin caches, files
 *              put there by FTP, or leftovers from deleted items.
 *
 * Sizes are read from the disk rather than attachment metadata, since only
 * uploads since WordPress 6.0 record their size and metadata says nothing of
 * files outside the library. Scanning a big site can take a while, so it
 * runs one site per request from the page, and the results are kept in each
 * site's mst_media_usage option until the next scan.
 */

defined( 'ABSPATH' ) || exit;

class MST_Media_Usage {

	const PAGE        = 'mst-media-usage';
	const SCAN_ACTION = 'mst_media_usage_scan';

	/**
	 * Per-site option holding the last scan's results.
	 */
	const OPTION = 'mst_media_usage';

	/**
	 * Attachments read per query when building a site's file map.
	 */
	const BATCH = 500;

	/**
	 * Entries kept in each "largest" list.
	 */
	const TOP = 25;

	/**
	 * Colours for originals, copies and orphans in the bars.
	 */
	const COLORS = array(
		'original' => '#2271b1',
		'copy'     => '#72aee6',
		'orphan'   => '#dba617',
	);

	public static function label() {
		return __( 'Media usage', 'multisite-tools' );
	}

	public static function description() {
		return __( 'Adds Network Admin › Sites › Media Usage: the disk space each site\'s uploads take, split into originals, resized copies and files outside the Media Library, by file type and by folder, with each site\'s largest items.', 'multisite-tools' );
	}

	public static function category() {
		return 'network';
	}

	public function register() {
		add_action( 'wp_ajax_' . self::SCAN_ACTION, array( $this, 'ajax_scan' ) );

		if ( is_network_admin() ) {
			add_action( 'network_admin_menu', array( $this, 'add_page' ) );
		}
	}

	public function add_page() {
		add_submenu_page( 'sites.php', __( 'Media Usage', 'multisite-tools' ), __( 'Media Usage', 'multisite-tools' ), 'manage_sites', self::PAGE, array( $this, 'render_page' ) );
	}

	/* Pages --------------------------------------------------------------- */

	public function render_page() {
		$site_id = absint( $_GET['site'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$site    = $site_id ? get_site( $site_id ) : null;
		?>
		<div class="wrap">
			<?php $this->render_styles(); ?>
			<?php
			if ( $site && (int) $site->network_id === get_current_network_id() ) {
				$this->render_site( $site );
			} else {
				$this->render_network();
			}
			$this->render_script();
			?>
		</div>
		<?php
	}

	/**
	 * Every site's totals, largest first.
	 */
	private function render_network() {
		$sites   = MST_Sites::details( MST_Sites::all(), array( self::OPTION, 'blog_upload_space' ) );
		$quota   = ! get_site_option( 'upload_space_check_disabled' );
		$totals  = array(
			'size'     => 0,
			'files'    => 0,
			'original' => 0,
			'copy'     => 0,
			'orphan'   => 0,
		);
		$scanned = 0;
		$largest = 1;

		foreach ( $sites as $id => &$site ) {
			$site['usage'] = self::usage_from_option( $site['options'][ self::OPTION ] ?? '' );

			if ( $site['usage'] ) {
				++$scanned;
				$largest          = max( $largest, $site['usage']['size'] );
				$totals['size']  += $site['usage']['size'];
				$totals['files'] += $site['usage']['files'];
				foreach ( array_keys( self::COLORS ) as $kind ) {
					$totals[ $kind ] += $site['usage']['kinds'][ $kind ]['size'];
				}
			}
		}
		unset( $site );

		uasort(
			$sites,
			function ( $a, $b ) {
				return ( $b['usage']['size'] ?? -1 ) <=> ( $a['usage']['size'] ?? -1 ) ?: $a['site']->blog_id <=> $b['site']->blog_id;
			}
		);
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Media Usage', 'multisite-tools' ); ?></h1>
		<button type="button" class="page-title-action mst-scan" data-sites="<?php echo esc_attr( wp_json_encode( array_keys( $sites ) ) ); ?>"><?php esc_html_e( 'Scan all sites', 'multisite-tools' ); ?></button>
		<hr class="wp-header-end" />

		<p class="mst-scan-progress" aria-live="polite"></p>

		<?php if ( ! $scanned ) : ?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'No site has been scanned yet. Scan all sites to see how much space their media takes; on a big network it can take a few minutes.', 'multisite-tools' ); ?></p></div>
			<?php
		else :
			$this->render_network_summary( $totals, $scanned, count( $sites ) );
			$this->render_legend();
		endif;
		?>

		<table class="widefat striped mst-usage">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Site', 'multisite-tools' ); ?></th>
					<th scope="col" class="mst-bar-col"><?php esc_html_e( 'Disk space', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Files', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Library items', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Originals', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Resized copies', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Not in library', 'multisite-tools' ); ?></th>
					<?php if ( $quota ) : ?>
						<th scope="col" class="num"><?php esc_html_e( 'Of quota', 'multisite-tools' ); ?></th>
					<?php endif; ?>
					<th scope="col"><?php esc_html_e( 'Scanned', 'multisite-tools' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $sites as $id => $site ) : ?>
					<?php
					$usage  = $site['usage'];
					$status = MST_Sites::status( $site['site'] );
					?>
					<tr>
						<td>
							<?php echo MST_Sites::swatch( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<strong>
								<?php if ( $usage ) : ?>
									<a href="<?php echo esc_url( $this->page_url( $id ) ); ?>"><?php echo esc_html( $site['name'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $site['name'] ); ?>
								<?php endif; ?>
							</strong>
							<?php if ( '' !== $status ) : ?>
								<span class="mst-muted">— <?php echo esc_html( $status ); ?></span>
							<?php endif; ?>
							<div class="row-actions visible">
								<?php if ( $usage ) : ?>
									<a href="<?php echo esc_url( $this->page_url( $id ) ); ?>"><?php esc_html_e( 'Details', 'multisite-tools' ); ?></a> |
								<?php endif; ?>
								<a href="<?php echo esc_url( $site['admin_url'] . 'upload.php' ); ?>"><?php esc_html_e( 'Media Library', 'multisite-tools' ); ?></a> |
								<button type="button" class="button-link mst-scan" data-sites="<?php echo esc_attr( wp_json_encode( array( $id ) ) ); ?>"><?php echo $usage ? esc_html__( 'Rescan', 'multisite-tools' ) : esc_html__( 'Scan', 'multisite-tools' ); ?></button>
							</div>
						</td>
						<?php if ( ! $usage ) : ?>
							<td colspan="<?php echo $quota ? 8 : 7; ?>" class="mst-muted"><?php esc_html_e( 'Not scanned yet', 'multisite-tools' ); ?></td>
						<?php else : ?>
							<td class="mst-bar-col">
								<strong><?php echo esc_html( self::size( $usage['size'] ) ); ?></strong>
								<?php $this->render_bar( $usage['kinds'], $largest ); ?>
								<?php if ( '' !== $usage['error'] ) : ?>
									<span class="mst-flag mst-flag-error"><?php echo esc_html( $usage['error'] ); ?></span>
								<?php endif; ?>
								<?php if ( $usage['missing'] ) : ?>
									<span class="mst-flag"><?php echo esc_html( self::missing_label( $usage['missing'] ) ); ?></span>
								<?php endif; ?>
							</td>
							<td class="num"><?php echo esc_html( number_format_i18n( $usage['files'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $usage['items'] ) ); ?></td>
							<?php foreach ( array_keys( self::COLORS ) as $kind ) : ?>
								<td class="num"><?php $this->render_share( $usage['kinds'][ $kind ]['size'], $usage['size'] ); ?></td>
							<?php endforeach; ?>
							<?php if ( $quota ) : ?>
								<td class="num"><?php $this->render_quota( $usage['size'], $site['options']['blog_upload_space'] ?? '' ); ?></td>
							<?php endif; ?>
							<td><?php $this->render_scanned( $usage ); ?></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param array<string, int> $totals  Network totals.
	 * @param int                $scanned Number of sites scanned.
	 * @param int                $total   Number of sites.
	 */
	private function render_network_summary( $totals, $scanned, $total ) {
		echo '<div class="notice notice-info inline"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: size, e.g. "4.2 GB", 2: number of files, 3: number of sites */
				_n( 'Media takes %1$s in %2$s files on %3$s site.', 'Media takes %1$s in %2$s files across %3$s sites.', $scanned, 'multisite-tools' ),
				self::size( $totals['size'] ),
				number_format_i18n( $totals['files'] ),
				number_format_i18n( $scanned )
			)
		);

		if ( $totals['size'] ) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: 1: size, 2: percentage, 3: size, 4: percentage */
					__( 'Resized copies take %1$s (%2$s), and files outside the Media Library %3$s (%4$s).', 'multisite-tools' ),
					self::size( $totals['copy'] ),
					self::percent( $totals['copy'], $totals['size'] ),
					self::size( $totals['orphan'] ),
					self::percent( $totals['orphan'], $totals['size'] )
				)
			);
		}

		if ( $scanned < $total ) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: %s: number of sites */
					_n( '%s site hasn\'t been scanned yet.', '%s sites haven\'t been scanned yet.', $total - $scanned, 'multisite-tools' ),
					number_format_i18n( $total - $scanned )
				)
			);
		}
		echo '</p></div>';
	}

	/**
	 * One site's breakdown.
	 *
	 * @param WP_Site $site
	 */
	private function render_site( $site ) {
		$id      = (int) $site->blog_id;
		$details = MST_Sites::details( array( $site ), array( self::OPTION, 'blog_upload_space' ) )[ $id ];
		$usage   = self::usage_from_option( $details['options'][ self::OPTION ] ?? '' );
		?>
		<h1 class="wp-heading-inline">
			<?php echo MST_Sites::swatch( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php
			/* translators: %s: site name */
			echo esc_html( sprintf( __( 'Media Usage: %s', 'multisite-tools' ), $details['name'] ) );
			?>
		</h1>
		<button type="button" class="page-title-action mst-scan" data-sites="<?php echo esc_attr( wp_json_encode( array( $id ) ) ); ?>"><?php echo $usage ? esc_html__( 'Rescan', 'multisite-tools' ) : esc_html__( 'Scan', 'multisite-tools' ); ?></button>
		<hr class="wp-header-end" />

		<p>
			<a href="<?php echo esc_url( $this->page_url() ); ?>">&larr; <?php esc_html_e( 'All sites', 'multisite-tools' ); ?></a>
			| <a href="<?php echo esc_url( $details['admin_url'] . 'upload.php' ); ?>"><?php esc_html_e( 'Media Library', 'multisite-tools' ); ?></a>
		</p>

		<p class="mst-scan-progress" aria-live="polite"></p>

		<?php
		if ( ! $usage ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This site hasn\'t been scanned yet.', 'multisite-tools' ) . '</p></div>';
			return;
		}

		if ( '' !== $usage['error'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $usage['error'] ) . '</p></div>';
		}
		?>

		<div class="notice notice-info inline"><p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: size, 2: number of files, 3: number of library items, 4: folder path */
					__( '%1$s in %2$s files, for %3$s Media Library items, in %4$s.', 'multisite-tools' ),
					self::size( $usage['size'] ),
					number_format_i18n( $usage['files'] ),
					number_format_i18n( $usage['items'] ),
					$usage['dir']
				)
			);
			if ( ! get_site_option( 'upload_space_check_disabled' ) ) {
				echo ' ';
				$this->render_quota( $usage['size'], $details['options']['blog_upload_space'] ?? '', true );
			}
			echo ' ';
			$this->render_scanned( $usage );
			?>
		</p></div>

		<?php if ( $usage['missing'] ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of library items */
						_n( '%s Media Library item has no file on disk: its original is missing, so it will show as broken wherever it\'s used.', '%s Media Library items have no file on disk: their originals are missing, so they will show as broken wherever they\'re used.', $usage['missing'], 'multisite-tools' ),
						number_format_i18n( $usage['missing'] )
					)
				);
				?>
			</p></div>
		<?php endif; ?>

		<?php $this->render_legend(); ?>

		<div class="mst-usage-grid">
			<div>
				<h2><?php esc_html_e( 'What the space is', 'multisite-tools' ); ?></h2>
				<?php
				$this->render_breakdown(
					array(
						'original' => __( 'Originals', 'multisite-tools' ),
						'copy'     => __( 'Resized copies', 'multisite-tools' ),
						'orphan'   => __( 'Not in the library', 'multisite-tools' ),
					),
					$usage['kinds'],
					$usage['size'],
					__( 'Kind', 'multisite-tools' ),
					true
				);
				?>
				<p class="description"><?php esc_html_e( 'Resized copies are the thumbnails and other sizes WordPress makes from each image, the scaled-down version of big images, and backups kept by the image editor. Files not in the library are ones no Media Library item refers to, such as plugin caches, files added by FTP, or leftovers from deleted items.', 'multisite-tools' ); ?></p>
			</div>
			<div>
				<h2><?php esc_html_e( 'By file type', 'multisite-tools' ); ?></h2>
				<?php $this->render_breakdown( self::type_labels(), $usage['types'], $usage['size'], __( 'Type', 'multisite-tools' ) ); ?>
			</div>
		</div>

		<h2><?php esc_html_e( 'By folder', 'multisite-tools' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Uploads are filed in a folder for each year, unless the site\'s Media Settings say otherwise. Other folders are usually made by plugins.', 'multisite-tools' ); ?></p>
		<?php $this->render_folders( $usage ); ?>

		<div class="mst-usage-grid">
			<div>
				<h2><?php esc_html_e( 'Largest library items', 'multisite-tools' ); ?></h2>
				<?php $this->render_largest_items( $usage['largest_items'], $details ); ?>
			</div>
			<div>
				<h2><?php esc_html_e( 'Largest files not in the library', 'multisite-tools' ); ?></h2>
				<?php $this->render_largest_orphans( $usage['largest_orphans'] ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * A table of size and file counts per key, largest first.
	 *
	 * @param array<string, string> $labels  Key => label, in order when $fixed.
	 * @param array                 $counts  Key => array{size: int, files: int}.
	 * @param int                   $total   Total size, for percentages.
	 * @param string                $heading First column's heading.
	 * @param bool                  $fixed   Keep $labels' order and colour the rows.
	 */
	private function render_breakdown( $labels, $counts, $total, $heading, $fixed = false ) {
		if ( ! $fixed ) {
			uasort(
				$counts,
				function ( $a, $b ) {
					return $b['size'] <=> $a['size'];
				}
			);

			$sorted = array();
			foreach ( array_keys( $counts ) as $key ) {
				if ( isset( $labels[ $key ] ) ) {
					$sorted[ $key ] = $labels[ $key ];
				}
			}
			$labels = $sorted;
		}
		?>
		<table class="widefat striped mst-usage">
			<thead>
				<tr>
					<th scope="col"><?php echo esc_html( $heading ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Size', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Files', 'multisite-tools' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $labels as $key => $label ) : ?>
					<?php
					if ( empty( $counts[ $key ]['files'] ) ) {
						continue;
					}
					?>
					<tr>
						<td>
							<?php if ( $fixed ) : ?>
								<span class="mst-key" style="background: <?php echo esc_attr( self::COLORS[ $key ] ); ?>;" aria-hidden="true"></span>
							<?php endif; ?>
							<?php echo esc_html( $label ); ?>
						</td>
						<td class="num"><?php $this->render_share( $counts[ $key ]['size'], $total ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $counts[ $key ]['files'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param array $usage
	 */
	private function render_folders( $usage ) {
		$folders = $usage['folders'];

		uksort(
			$folders,
			function ( $a, $b ) use ( $folders ) {
				$a_year = (bool) preg_match( '/^\d{4}$/', (string) $a );
				$b_year = (bool) preg_match( '/^\d{4}$/', (string) $b );

				// Years first, newest first, then other folders largest first.
				if ( $a_year !== $b_year ) {
					return $a_year ? -1 : 1;
				}

				return $a_year ? strcmp( (string) $b, (string) $a ) : $folders[ $b ]['size'] <=> $folders[ $a ]['size'];
			}
		);

		$largest = max( 1, max( array_column( $folders, 'size' ) ?: array( 1 ) ) );
		?>
		<table class="widefat striped mst-usage">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Folder', 'multisite-tools' ); ?></th>
					<th scope="col" class="mst-bar-col"><?php esc_html_e( 'Size', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Files', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Resized copies', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Not in library', 'multisite-tools' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $folders as $folder => $counts ) : ?>
					<tr>
						<td><code><?php echo esc_html( '' === (string) $folder ? '/' : $folder . '/' ); ?></code></td>
						<td class="mst-bar-col">
							<?php echo esc_html( self::size( $counts['size'] ) ); ?>
							<?php
							$this->render_bar(
								array(
									'original' => array( 'size' => $counts['size'] - $counts['copy'] - $counts['orphan'] ),
									'copy'     => array( 'size' => $counts['copy'] ),
									'orphan'   => array( 'size' => $counts['orphan'] ),
								),
								$largest
							);
							?>
						</td>
						<td class="num"><?php echo esc_html( number_format_i18n( $counts['files'] ) ); ?></td>
						<td class="num"><?php $this->render_share( $counts['copy'], $counts['size'] ); ?></td>
						<td class="num"><?php $this->render_share( $counts['orphan'], $counts['size'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param array $items   Each array{id: int, size: int, files: int}.
	 * @param array $details The site's MST_Sites::details() entry.
	 */
	private function render_largest_items( $items, $details ) {
		if ( ! $items ) {
			echo '<p class="mst-muted">' . esc_html__( 'No library items have files on disk.', 'multisite-tools' ) . '</p>';
			return;
		}

		$titles = $this->titles( (int) $details['site']->blog_id, wp_list_pluck( $items, 'id' ) );
		?>
		<table class="widefat striped mst-usage">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Item', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Size', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Files', 'multisite-tools' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<?php
					$title = $titles[ $item['id'] ] ?? null;
					?>
					<tr>
						<td>
							<?php if ( null === $title ) : ?>
								<?php
								/* translators: %d: attachment ID */
								echo esc_html( sprintf( __( 'Item #%d (since deleted)', 'multisite-tools' ), $item['id'] ) );
								?>
							<?php else : ?>
								<a href="<?php echo esc_url( $details['admin_url'] . 'post.php?post=' . $item['id'] . '&action=edit' ); ?>"><?php echo esc_html( '' !== $title ? $title : '#' . $item['id'] ); ?></a>
							<?php endif; ?>
						</td>
						<td class="num"><?php echo esc_html( self::size( $item['size'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $item['files'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Each item\'s size includes its resized copies.', 'multisite-tools' ); ?></p>
		<?php
	}

	/**
	 * @param array $files Each array{path: string, size: int}.
	 */
	private function render_largest_orphans( $files ) {
		if ( ! $files ) {
			echo '<p class="mst-muted">' . esc_html__( 'Every file belongs to a Media Library item.', 'multisite-tools' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped mst-usage">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'File', 'multisite-tools' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Size', 'multisite-tools' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $files as $file ) : ?>
					<tr>
						<td class="mst-path"><code><?php echo esc_html( $file['path'] ); ?></code></td>
						<td class="num"><?php echo esc_html( self::size( $file['size'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Check what a file is before deleting it: plugins keep caches, logs and generated styles here, and a file can be used in a post without being in the library.', 'multisite-tools' ); ?></p>
		<?php
	}

	/* Page pieces --------------------------------------------------------- */

	private function render_styles() {
		?>
		<style>
			.mst-usage td, .mst-usage th { vertical-align: top; }
			.mst-usage .num { text-align: right; white-space: nowrap; }
			.mst-usage .mst-bar-col { min-width: 220px; }
			.mst-muted { color: #8c8f94; }
			.mst-bar { display: flex; height: 8px; margin: 4px 0; border-radius: 2px; overflow: hidden; background: #f0f0f1; }
			.mst-bar span { display: block; height: 100%; }
			.mst-key { display: inline-block; width: 10px; height: 10px; margin-right: 6px; border-radius: 2px; vertical-align: baseline; }
			.mst-legend { margin: 12px 0; }
			.mst-legend span + span { margin-left: 16px; }
			.mst-flag { display: inline-block; margin: 0 4px 4px 0; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; background: #fcf9e8; color: #8a6d00; }
			.mst-flag-error { background: #fcf0f1; color: #b32d2e; }
			.mst-path code { word-break: break-all; }
			.mst-usage-grid { display: grid; grid-template-columns: repeat( auto-fit, minmax( 360px, 1fr ) ); gap: 0 24px; }
			.mst-scan-progress:empty { display: none; }
		</style>
		<?php
	}

	private function render_legend() {
		$labels = array(
			'original' => __( 'Originals', 'multisite-tools' ),
			'copy'     => __( 'Resized copies', 'multisite-tools' ),
			'orphan'   => __( 'Not in the library', 'multisite-tools' ),
		);

		echo '<p class="mst-legend">';
		foreach ( $labels as $kind => $label ) {
			printf( '<span><span class="mst-key" style="background: %s;" aria-hidden="true"></span>%s</span>', esc_attr( self::COLORS[ $kind ] ), esc_html( $label ) );
		}
		echo '</p>';
	}

	/**
	 * A bar as wide as $kinds' total is of $scale, split by kind.
	 *
	 * @param array $kinds Kind => array{size: int}.
	 * @param int   $scale Size of a full-width bar.
	 */
	private function render_bar( $kinds, $scale ) {
		echo '<div class="mst-bar" aria-hidden="true">';
		foreach ( self::COLORS as $kind => $color ) {
			$width = 100 * max( 0, (int) ( $kinds[ $kind ]['size'] ?? 0 ) ) / max( 1, $scale );
			if ( $width > 0 ) {
				printf( '<span style="width: %s%%; background: %s;"></span>', esc_attr( round( $width, 2 ) ), esc_attr( $color ) );
			}
		}
		echo '</div>';
	}

	/**
	 * A size with its share of the total, or a muted dash for nothing.
	 *
	 * @param int $size
	 * @param int $total
	 */
	private function render_share( $size, $total ) {
		if ( ! $size ) {
			echo '<span class="mst-muted">—</span>';
			return;
		}

		echo esc_html( self::size( $size ) ) . '<br /><span class="mst-muted">' . esc_html( self::percent( $size, $total ) ) . '</span>';
	}

	/**
	 * How much of the site's storage quota its uploads use, the way core
	 * works it out in get_space_allowed().
	 *
	 * @param int    $size     Bytes used.
	 * @param string $site_mb  The site's blog_upload_space option, in MB.
	 * @param bool   $sentence Write it as a sentence rather than a figure.
	 */
	private function render_quota( $size, $site_mb, $sentence = false ) {
		$allowed = is_numeric( $site_mb ) ? $site_mb : get_site_option( 'blog_upload_space', 100 );
		$allowed = (float) apply_filters( 'get_space_allowed', is_numeric( $allowed ) ? (float) $allowed : 100.0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		$bytes   = $allowed * MB_IN_BYTES;
		$percent = self::percent( $size, $bytes );

		if ( $sentence ) {
			/* translators: 1: percentage, 2: size, e.g. "100 MB" */
			echo esc_html( sprintf( __( 'That\'s %1$s of its %2$s storage quota.', 'multisite-tools' ), $percent, self::size( $bytes ) ) );
			return;
		}

		$over = $bytes > 0 && $size >= $bytes;

		echo $over ? '<strong style="color: #b32d2e;">' : '';
		echo esc_html( $percent );
		echo $over ? '</strong>' : '';
		echo '<br /><span class="mst-muted">' . esc_html( self::size( $bytes ) ) . '</span>';
	}

	/**
	 * @param array $usage
	 */
	private function render_scanned( $usage ) {
		echo esc_html(
			sprintf(
				/* translators: %s: human-readable time difference, e.g. "3 days" */
				__( 'Scanned %s ago.', 'multisite-tools' ),
				human_time_diff( $usage['scanned'] )
			)
		);
	}

	/**
	 * The script behind every Scan button: scans the button's sites one at a
	 * time, then reloads the page.
	 */
	private function render_script() {
		?>
		<script>
		( function () {
			var progress = document.querySelector( '.mst-scan-progress' );
			var buttons = document.querySelectorAll( '.mst-scan' );
			var i18n = <?php
			echo wp_json_encode(
				array(
					'scanning' => __( 'Scanning site %1$s of %2$s…', 'multisite-tools' ),
					'failed'   => __( 'The scan stopped:', 'multisite-tools' ),
					'timeout'  => __( 'the server didn\'t answer, perhaps because the site has too many files to scan in one go.', 'multisite-tools' ),
				)
			);
			?>;

			function format( text ) {
				var args = Array.prototype.slice.call( arguments, 1 );
				return text.replace( /%(\d)\$s/g, function ( match, n ) {
					return args[ n - 1 ];
				} );
			}

			function scan( sites, index ) {
				if ( index >= sites.length ) {
					window.location.reload();
					return;
				}

				progress.textContent = format( i18n.scanning, index + 1, sites.length );

				var data = new FormData();
				data.append( 'action', <?php echo wp_json_encode( self::SCAN_ACTION ); ?> );
				data.append( '_ajax_nonce', <?php echo wp_json_encode( wp_create_nonce( self::SCAN_ACTION ) ); ?> );
				data.append( 'site', sites[ index ] );

				fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', body: data, credentials: 'same-origin' } )
					.then( function ( response ) {
						return response.json().catch( function () {
							throw new Error( i18n.timeout );
						} );
					} )
					.then( function ( result ) {
						if ( ! result.success ) {
							throw new Error( result.data || '' );
						}
						scan( sites, index + 1 );
					} )
					.catch( function ( error ) {
						progress.textContent = i18n.failed + ' ' + error.message;
						buttons.forEach( function ( button ) { button.disabled = false; } );
					} );
			}

			buttons.forEach( function ( button ) {
				button.addEventListener( 'click', function () {
					buttons.forEach( function ( other ) { other.disabled = true; } );
					scan( JSON.parse( button.dataset.sites ), 0 );
				} );
			} );
		}() );
		</script>
		<?php
	}

	/* Scanning ------------------------------------------------------------ */

	/**
	 * Scans one site and saves the results.
	 */
	public function ajax_scan() {
		check_ajax_referer( self::SCAN_ACTION );

		if ( ! current_user_can( 'manage_sites' ) ) {
			wp_send_json_error( __( 'Sorry, you are not allowed to do that.', 'multisite-tools' ), 403 );
		}

		$site = get_site( absint( $_POST['site'] ?? 0 ) );

		if ( ! $site || (int) $site->network_id !== get_current_network_id() ) {
			wp_send_json_error( __( 'That site doesn\'t exist.', 'multisite-tools' ), 404 );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		switch_to_blog( (int) $site->blog_id );
		$usage = $this->scan();
		update_option( self::OPTION, $usage, false );
		restore_current_blog();

		wp_send_json_success( array( 'size' => $usage['size'] ) );
	}

	/**
	 * Scans the current site's uploads folder.
	 *
	 * @return array The usage record saved in OPTION.
	 */
	private function scan() {
		$start   = microtime( true );
		$uploads = wp_upload_dir( null, false );
		$base    = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$usage   = self::empty_usage();
		$items   = array();

		$usage['dir'] = $base;

		list( $paths, $attached ) = $this->library_paths( $base );
		$usage['items'] = count( $attached );

		// On the main site, other sites' uploads live in sites/, as core's
		// get_dirsize() also assumes.
		$exclude = is_main_site() ? $base . '/sites' : '';
		$found   = array();
		$orphans = array();

		foreach ( $this->files( $base, $exclude, $usage['error'] ) as $path => $size ) {
			$relative = substr( $path, strlen( $base ) + 1 );
			$id       = $paths[ $relative ] ?? 0;
			$kind     = $id > 0 ? 'original' : ( $id < 0 ? 'copy' : 'orphan' );
			$type     = self::type( $relative );
			$slash    = strpos( $relative, '/' );
			$folder   = false === $slash ? '' : substr( $relative, 0, $slash );

			++$usage['files'];
			$usage['size'] += $size;

			$usage['kinds'][ $kind ]['size'] += $size;
			++$usage['kinds'][ $kind ]['files'];

			$usage['types'][ $type ]['size'] += $size;
			++$usage['types'][ $type ]['files'];

			if ( ! isset( $usage['folders'][ $folder ] ) ) {
				$usage['folders'][ $folder ] = array(
					'size'   => 0,
					'files'  => 0,
					'copy'   => 0,
					'orphan' => 0,
				);
			}
			$usage['folders'][ $folder ]['size'] += $size;
			++$usage['folders'][ $folder ]['files'];
			if ( 'original' !== $kind ) {
				$usage['folders'][ $folder ][ $kind ] += $size;
			}

			if ( $id ) {
				$abs = abs( $id );
				if ( ! isset( $items[ $abs ] ) ) {
					$items[ $abs ] = array(
						'id'    => $abs,
						'size'  => 0,
						'files' => 0,
					);
				}
				$items[ $abs ]['size'] += $size;
				++$items[ $abs ]['files'];

				if ( $id > 0 ) {
					$found[ $abs ] = true;
				}
			} else {
				$orphans[ $relative ] = $size;

				// Keep the list short as it grows, rather than sorting
				// every orphan at the end.
				if ( count( $orphans ) > 10 * self::TOP ) {
					arsort( $orphans );
					$orphans = array_slice( $orphans, 0, self::TOP, true );
				}
			}
		}

		usort(
			$items,
			function ( $a, $b ) {
				return $b['size'] <=> $a['size'];
			}
		);
		arsort( $orphans );

		$usage['missing']         = count( array_diff_key( $attached, $found ) );
		$usage['largest_items']   = array_slice( $items, 0, self::TOP );
		$usage['largest_orphans'] = array();

		foreach ( array_slice( $orphans, 0, self::TOP, true ) as $path => $size ) {
			$usage['largest_orphans'][] = array(
				'path' => (string) $path,
				'size' => $size,
			);
		}

		$usage['scanned'] = time();
		$usage['seconds'] = round( microtime( true ) - $start, 1 );

		return $usage;
	}

	/**
	 * Maps every file the current site's Media Library knows about to its
	 * attachment.
	 *
	 * @param string $base Uploads folder, without a trailing slash.
	 * @return array{0: array<string, int>, 1: array<int, true>} Relative path
	 *               => attachment ID, negative for a resized copy; and the IDs
	 *               of attachments with a file.
	 */
	private function library_paths( $base ) {
		global $wpdb;

		$paths    = array();
		$attached = array();
		$last_id  = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID,
						( SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_wp_attached_file' LIMIT 1 ) AS file,
						( SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_wp_attachment_metadata' LIMIT 1 ) AS meta,
						( SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_wp_attachment_backup_sizes' LIMIT 1 ) AS backups
					FROM {$wpdb->posts} p
					WHERE p.post_type = 'attachment' AND p.ID > %d
					ORDER BY p.ID LIMIT %d",
					$last_id,
					self::BATCH
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			foreach ( $rows as $row ) {
				$id      = (int) $row->ID;
				$last_id = $id;
				$file    = self::relative_path( (string) $row->file, $base );

				if ( '' === $file ) {
					continue;
				}

				$attached[ $id ] = true;
				$dir             = dirname( $file );
				$dir             = '.' === $dir ? '' : $dir . '/';
				$meta            = maybe_unserialize( (string) $row->meta );
				$meta            = is_array( $meta ) ? $meta : array();
				$backups         = maybe_unserialize( (string) $row->backups );
				$backups         = is_array( $backups ) ? $backups : array();

				// A big image's untouched upload is the original; the file
				// the library serves is WordPress's scaled-down copy.
				if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
					$paths[ $dir . wp_basename( $meta['original_image'] ) ] = $id;
					$paths[ $file ] = $paths[ $file ] ?? -$id;
				} else {
					$paths[ $file ] = $id;
				}

				$sizes = isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array();

				foreach ( array_merge( array_values( $sizes ), array_values( $backups ) ) as $size ) {
					if ( is_array( $size ) && ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
						$paths[ $dir . wp_basename( $size['file'] ) ] = $paths[ $dir . wp_basename( $size['file'] ) ] ?? -$id;
					}
				}
			}
		} while ( count( $rows ) === self::BATCH );

		return array( $paths, $attached );
	}

	/**
	 * Every file under $base, without following links into other folders.
	 *
	 * @param string $base    Folder, without a trailing slash.
	 * @param string $exclude A folder inside it to skip, or ''.
	 * @param string $error   Set to a message if the folder can't be read.
	 * @return Generator<string, int> Normalized path => size in bytes.
	 */
	private function files( $base, $exclude, &$error ) {
		if ( ! is_dir( $base ) ) {
			return;
		}

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
					function ( $file ) use ( $exclude ) {
						if ( $file->isLink() ) {
							return false;
						}

						return $file->isDir() ? wp_normalize_path( $file->getPathname() ) !== $exclude : $file->isFile();
					}
				),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					yield wp_normalize_path( $file->getPathname() ) => (int) $file->getSize();
				}
			}
		} catch ( Exception $e ) {
			/* translators: 1: folder path, 2: error message */
			$error = sprintf( __( 'The uploads folder %1$s couldn\'t be read in full: %2$s', 'multisite-tools' ), $base, $e->getMessage() );
		}
	}

	/* Helpers ------------------------------------------------------------- */

	/**
	 * @return array A usage record with nothing in it.
	 */
	private static function empty_usage() {
		$zero = array(
			'size'  => 0,
			'files' => 0,
		);

		return array(
			'scanned'         => 0,
			'seconds'         => 0,
			'dir'             => '',
			'error'           => '',
			'size'            => 0,
			'files'           => 0,
			'items'           => 0,
			'missing'         => 0,
			'kinds'           => array_fill_keys( array_keys( self::COLORS ), $zero ),
			'types'           => array_fill_keys( array_keys( self::type_labels() ), $zero ),
			'folders'         => array(),
			'largest_items'   => array(),
			'largest_orphans' => array(),
		);
	}

	/**
	 * @param string $raw The site's raw OPTION value.
	 * @return array|null The saved usage record, or null if never scanned.
	 */
	private static function usage_from_option( $raw ) {
		$usage = maybe_unserialize( $raw );

		if ( ! is_array( $usage ) || empty( $usage['scanned'] ) ) {
			return null;
		}

		return array_merge( self::empty_usage(), $usage );
	}

	/**
	 * @param string $file _wp_attached_file value.
	 * @param string $base Uploads folder, without a trailing slash.
	 * @return string Path relative to $base, or '' if there's none.
	 */
	private static function relative_path( $file, $base ) {
		$file = wp_normalize_path( $file );

		// Very old uploads may store a full path.
		if ( 0 === strpos( $file, $base . '/' ) ) {
			$file = substr( $file, strlen( $base ) + 1 );
		}

		return ltrim( $file, '/' );
	}

	/**
	 * @return array<string, string> Type => label.
	 */
	private static function type_labels() {
		return array(
			'image'    => __( 'Images', 'multisite-tools' ),
			'video'    => __( 'Video', 'multisite-tools' ),
			'audio'    => __( 'Audio', 'multisite-tools' ),
			'document' => __( 'Documents', 'multisite-tools' ),
			'archive'  => __( 'Archives', 'multisite-tools' ),
			'other'    => __( 'Other', 'multisite-tools' ),
		);
	}

	/**
	 * @param string $path
	 * @return string One of the type_labels() keys.
	 */
	private static function type( $path ) {
		$type = wp_ext2type( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) );

		switch ( $type ) {
			case 'image':
			case 'video':
			case 'audio':
			case 'archive':
				return $type;
			case 'document':
			case 'spreadsheet':
			case 'interactive':
			case 'text':
				return 'document';
			default:
				return 'other';
		}
	}

	/**
	 * Titles of the given attachments on a site. Deleted ones are left out.
	 *
	 * @param int   $site_id
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	private function titles( $site_id, $ids ) {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', $ids ) );

		if ( ! $ids ) {
			return array();
		}

		$table = $wpdb->get_blog_prefix( $site_id ) . 'posts';
		$in    = implode( ',', $ids );
		$rows  = $wpdb->get_results( "SELECT ID, post_title FROM `{$table}` WHERE post_type = 'attachment' AND ID IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- IDs are absint'd.

		return array_column( $rows, 'post_title', 'ID' );
	}

	/**
	 * @param int $site_id 0 for the network view.
	 * @return string
	 */
	private function page_url( $site_id = 0 ) {
		$args = array( 'page' => self::PAGE );

		if ( $site_id ) {
			$args['site'] = $site_id;
		}

		return add_query_arg( $args, network_admin_url( 'sites.php' ) );
	}

	/**
	 * @param int|float $bytes
	 * @return string e.g. "4.2 GB".
	 */
	private static function size( $bytes ) {
		return $bytes ? size_format( $bytes, $bytes < MB_IN_BYTES ? 0 : 1 ) : '0 B';
	}

	/**
	 * @param int|float $part
	 * @param int|float $whole
	 * @return string e.g. "12%", or "<1%" for a sliver.
	 */
	private static function percent( $part, $whole ) {
		if ( $whole <= 0 ) {
			return '—';
		}

		$percent = 100 * $part / $whole;

		return $part > 0 && $percent < 1 ? '<1%' : number_format_i18n( $percent ) . '%';
	}

	/**
	 * @param int $count
	 * @return string
	 */
	private static function missing_label( $count ) {
		/* translators: %s: number of library items */
		return sprintf( _n( '%s item missing its file', '%s items missing their files', $count, 'multisite-tools' ), number_format_i18n( $count ) );
	}
}
