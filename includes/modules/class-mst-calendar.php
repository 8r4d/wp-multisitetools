<?php
/**
 * Calendar: a month calendar and an upcoming-posts agenda covering every site
 * you can edit, under Dashboard › Calendar in Network Admin and on each site.
 *
 * Posts are shown at their own site's local date and time, since sites can be
 * in different time zones.
 */

defined( 'ABSPATH' ) || exit;

class MST_Calendar {

	const PAGE = 'mst-calendar';

	/**
	 * Post types shown on the calendar.
	 */
	const POST_TYPES = array( 'post' );

	/**
	 * Most posts read from one site for a month, or for the agenda.
	 */
	const PER_SITE_LIMIT = 500;

	/**
	 * Per-site option holding the site's editorial schedule: the weekdays it
	 * should post on, as PHP 'w' numbers (0 = Sunday).
	 */
	const SCHEDULE_OPTION = 'mst_editorial_schedule';

	/**
	 * Capability, on a site, needed to change its editorial schedule.
	 */
	const SCHEDULE_CAP = 'edit_others_posts';

	const SAVE_ACTION = 'mst_save_editorial_schedule';

	const SITE_WIDGET    = 'mst_editorial_schedule';
	const NETWORK_WIDGET = 'mst_editorial_schedules';

	/**
	 * Days ahead, from today, checked for open slots.
	 */
	const SLOT_DAYS = 14;

	public static function label() {
		return __( 'Calendar', 'multisite-tools' );
	}

	public static function description() {
		return __( 'Adds Dashboard › Calendar, in Network Admin and on each site: a month calendar of published and scheduled posts and an agenda of everything upcoming, across every site you can edit. Each site can have an editorial schedule (the weekdays it posts on), shown on the calendar and in a dashboard widget.', 'multisite-tools' );
	}

	public static function category() {
		return 'publishing';
	}

	public function register() {
		add_action( 'network_admin_menu', array( $this, 'add_network_page' ) );
		add_action( 'admin_menu', array( $this, 'add_site_page' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'add_site_widget' ) );
		add_action( 'wp_network_dashboard_setup', array( $this, 'add_network_widget' ) );
	}

	public function add_network_page() {
		$hook = add_submenu_page( 'index.php', __( 'Calendar', 'multisite-tools' ), __( 'Calendar', 'multisite-tools' ), 'manage_sites', self::PAGE, array( $this, 'render_page' ) );
		add_action( 'load-' . $hook, array( $this, 'save_schedules' ) );
	}

	public function add_site_page() {
		$hook = add_submenu_page( 'index.php', __( 'Calendar', 'multisite-tools' ), __( 'Calendar', 'multisite-tools' ), 'edit_posts', self::PAGE, array( $this, 'render_page' ) );
		add_action( 'load-' . $hook, array( $this, 'save_schedules' ) );
	}

	public function render_page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
		$view    = sanitize_key( $_GET['view'] ?? '' );
		$view    = in_array( $view, array( 'agenda', 'schedule' ), true ) ? $view : 'month';
		$site_id = absint( $_GET['site'] ?? 0 );
		$month   = sanitize_text_field( wp_unslash( $_GET['month'] ?? '' ) );
		$updated = isset( $_GET['updated'] );
		// phpcs:enable

		$sites = $this->sites();
		$shown = isset( $sites[ $site_id ] ) ? array( $site_id => $sites[ $site_id ] ) : $sites;
		?>
		<div class="wrap mst-cal">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Calendar', 'multisite-tools' ); ?></h1>
			<hr class="wp-header-end" />

			<?php if ( $updated ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Editorial schedules saved.', 'multisite-tools' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! $sites ) : ?>
				<p><?php esc_html_e( 'You can\'t edit posts on any site.', 'multisite-tools' ); ?></p>
			<?php else : ?>
				<?php $this->print_styles(); ?>

				<div class="mst-cal-toolbar">
					<nav class="mst-cal-views">
						<?php
						foreach ( array(
							'month'    => __( 'Month', 'multisite-tools' ),
							'agenda'   => __( 'Agenda', 'multisite-tools' ),
							'schedule' => __( 'Schedule', 'multisite-tools' ),
						) as $key => $label ) :
							?>
							<a href="<?php echo esc_url( $this->url( array( 'view' => $key, 'site' => $site_id ?: false ) ) ); ?>" class="button<?php echo $key === $view ? ' button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</nav>

					<?php if ( count( $sites ) > 1 ) : ?>
						<form method="get" class="mst-cal-filter">
							<?php foreach ( array( 'page' => self::PAGE, 'view' => $view, 'month' => $month ) as $name => $value ) : ?>
								<?php if ( '' !== $value ) : ?>
									<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" />
								<?php endif; ?>
							<?php endforeach; ?>
							<label class="screen-reader-text" for="mst-cal-site"><?php esc_html_e( 'Site', 'multisite-tools' ); ?></label>
							<select name="site" id="mst-cal-site" onchange="this.form.submit()">
								<option value=""><?php esc_html_e( 'All sites', 'multisite-tools' ); ?></option>
								<?php foreach ( $sites as $id => $site ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $site_id, $id ); ?>><?php echo esc_html( $site['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<noscript><?php submit_button( __( 'Filter', 'multisite-tools' ), 'secondary', '', false ); ?></noscript>
						</form>
					<?php endif; ?>
				</div>

				<?php
				if ( 'schedule' === $view ) {
					$this->render_schedule_form( $shown, $site_id );
				} else {
					if ( 'agenda' === $view ) {
						$this->render_agenda( $shown );
					} else {
						$this->render_month( $shown, $month, $site_id );
					}

					$this->render_legend( $shown );
					$this->render_dialog();
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @param array<int, array> $sites
	 * @param string            $month   'YYYY-MM', or '' for this month.
	 * @param int               $site_id Site filter, or 0.
	 */
	private function render_month( $sites, $month, $site_id ) {
		global $wp_locale;

		$tz    = wp_timezone();
		$today = new DateTimeImmutable( 'now', $tz );
		$first = preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month )
			? new DateTimeImmutable( $month . '-01', $tz )
			: $today->modify( 'first day of this month' )->setTime( 0, 0 );

		// Pad the grid out to whole weeks.
		$start_of_week = (int) get_option( 'start_of_week', 1 );
		$grid_start    = $first->modify( '-' . ( ( (int) $first->format( 'w' ) - $start_of_week + 7 ) % 7 ) . ' days' );
		$last          = $first->modify( 'last day of this month' );
		$grid_end      = $last->modify( '+' . ( ( $start_of_week + 6 - (int) $last->format( 'w' ) ) % 7 ) . ' days' );

		$by_day = array();
		foreach ( $this->get_posts( $sites, array( 'publish', 'future' ), $grid_start->format( 'Y-m-d 00:00:00' ), $grid_end->modify( '+1 day' )->format( 'Y-m-d 00:00:00' ) ) as $post ) {
			$by_day[ substr( $post['date'], 0, 10 ) ][] = $post;
		}

		$due       = $this->due_days( $sites, $by_day, $grid_start, $grid_end );
		$today_key = $today->format( 'Y-m-d' );

		$nav = function ( $date ) use ( $site_id ) {
			return $this->url(
				array(
					'month' => $date->format( 'Y-m' ),
					'site'  => $site_id ?: false,
				)
			);
		};
		?>
		<div class="mst-cal-monthnav">
			<a class="button" href="<?php echo esc_url( $nav( $first->modify( '-1 month' ) ) ); ?>" aria-label="<?php esc_attr_e( 'Previous month', 'multisite-tools' ); ?>">&lsaquo;</a>
			<h2><?php echo esc_html( $wp_locale->get_month( $first->format( 'm' ) ) . ' ' . $first->format( 'Y' ) ); ?></h2>
			<a class="button" href="<?php echo esc_url( $nav( $first->modify( '+1 month' ) ) ); ?>" aria-label="<?php esc_attr_e( 'Next month', 'multisite-tools' ); ?>">&rsaquo;</a>
			<a class="button" href="<?php echo esc_url( $nav( $today ) ); ?>"><?php esc_html_e( 'Today', 'multisite-tools' ); ?></a>
		</div>

		<table class="mst-cal-grid">
			<thead>
				<tr>
					<?php for ( $i = 0; $i < 7; $i++ ) : ?>
						<th scope="col"><?php echo esc_html( $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( ( $start_of_week + $i ) % 7 ) ) ); ?></th>
					<?php endfor; ?>
				</tr>
			</thead>
			<tbody>
				<?php
				for ( $day = $grid_start; $day <= $grid_end; $day = $day->modify( '+1 day' ) ) :
					$key     = $day->format( 'Y-m-d' );
					$classes = array();
					if ( $day->format( 'm' ) !== $first->format( 'm' ) ) {
						$classes[] = 'is-other-month';
					}
					if ( $key === $today_key ) {
						$classes[] = 'is-today';
					}

					if ( (int) $day->format( 'w' ) === $start_of_week ) {
						echo '<tr>';
					}
					?>
					<td class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>">
						<div class="mst-cal-dayhead">
							<span class="mst-cal-daynum"><?php echo esc_html( number_format_i18n( (int) $day->format( 'j' ) ) ); ?></span>
							<?php if ( isset( $due[ $key ] ) ) : ?>
								<span class="mst-cal-due">
									<?php
									foreach ( $due[ $key ] as $id => $site_posts ) {
										$this->render_due_marker( $sites[ $id ], $key, $site_posts, $today_key );
									}
									?>
								</span>
							<?php endif; ?>
						</div>
						<?php foreach ( $by_day[ $key ] ?? array() as $post ) : ?>
							<?php $this->render_item( $post, mysql2date( get_option( 'time_format' ), $post['date'] ) ); ?>
						<?php endforeach; ?>
					</td>
					<?php
					if ( (int) $day->modify( '+1 day' )->format( 'w' ) === $start_of_week ) {
						echo '</tr>';
					}
				endfor;
				?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param array<int, array> $sites
	 */
	private function render_agenda( $sites ) {
		$this->render_open_slots( $sites );

		$posts = $this->get_posts( $sites, array( 'future' ) );

		if ( ! $posts ) {
			echo '<p>' . esc_html__( 'Nothing is scheduled.', 'multisite-tools' ) . '</p>';
			return;
		}

		$today    = current_time( 'Y-m-d' );
		$tomorrow = gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) );
		$groups   = array();

		foreach ( $posts as $post ) {
			$groups[ $post['missed'] ? 'missed' : substr( $post['date'], 0, 10 ) ][] = $post;
		}

		// Missed posts first.
		uksort(
			$groups,
			function ( $a, $b ) {
				return 'missed' === $a ? -1 : ( 'missed' === $b ? 1 : strcmp( $a, $b ) );
			}
		);
		?>
		<div class="mst-cal-agenda">
			<?php foreach ( $groups as $key => $items ) : ?>
				<h2 class="<?php echo 'missed' === $key ? 'is-missed' : ''; ?>">
					<?php
					if ( 'missed' === $key ) {
						esc_html_e( 'Missed schedule', 'multisite-tools' );
					} elseif ( $today === $key ) {
						esc_html_e( 'Today', 'multisite-tools' );
					} elseif ( $tomorrow === $key ) {
						esc_html_e( 'Tomorrow', 'multisite-tools' );
					} else {
						echo esc_html( mysql2date( 'l, ' . get_option( 'date_format' ), $key ) );
					}
					?>
				</h2>
				<ul>
					<?php foreach ( $items as $post ) : ?>
						<li>
							<?php
							$when = 'missed' === $key
								? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $post['date'] )
								: mysql2date( get_option( 'time_format' ), $post['date'] );

							$this->render_item( $post, $when, true );
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * A post as a button that opens the details dialog.
	 *
	 * @param array  $post
	 * @param string $when     Time (or date and time) label.
	 * @param bool   $detailed Also show the site and author inline.
	 */
	private function render_item( $post, $when, $detailed = false ) {
		$status = $post['missed'] ? __( 'Missed schedule', 'multisite-tools' ) : ( 'future' === $post['status'] ? __( 'Scheduled', 'multisite-tools' ) : __( 'Published', 'multisite-tools' ) );

		$details = array(
			'title'     => $post['title'],
			'site'      => $post['site']['name'],
			'color'     => $post['site']['color'],
			'status'    => $status,
			'when'      => mysql2date( 'l, ' . get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $post['date'] ),
			'author'    => $post['author'],
			'edit'      => $post['edit_url'],
			'view'      => $post['view_url'],
			'viewLabel' => 'publish' === $post['status'] ? __( 'View', 'multisite-tools' ) : __( 'Preview', 'multisite-tools' ),
		);
		?>
		<button type="button" class="mst-cal-item is-<?php echo esc_attr( $post['missed'] ? 'missed' : $post['status'] ); ?>" style="--mst-site: <?php echo esc_attr( $post['site']['color'] ); ?>" data-post="<?php echo esc_attr( wp_json_encode( $details ) ); ?>" title="<?php echo esc_attr( $post['title'] . ' — ' . $post['site']['name'] ); ?>">
			<span class="mst-cal-time"><?php echo esc_html( $when ); ?></span>
			<span class="mst-cal-title"><?php echo esc_html( $post['title'] ); ?></span>
			<?php if ( $detailed ) : ?>
				<span class="mst-cal-meta"><?php echo esc_html( $post['site']['name'] . ( '' !== $post['author'] ? ' · ' . $post['author'] : '' ) ); ?></span>
			<?php endif; ?>
			<?php if ( 'future' === $post['status'] ) : ?>
				<span class="mst-cal-status"><?php echo esc_html( $status ); ?></span>
			<?php endif; ?>
		</button>
		<?php
	}

	/**
	 * Scheduled days in the next SLOT_DAYS days with nothing published or
	 * scheduled for that site.
	 *
	 * @param array<int, array> $sites
	 */
	private function render_open_slots( $sites ) {
		if ( ! self::any_schedule( $sites ) ) {
			return;
		}

		$slots = array();
		foreach ( $this->upcoming_due_days( $sites ) as $key => $site_posts ) {
			foreach ( $site_posts as $id => $posts ) {
				if ( ! $posts ) {
					$slots[] = array( $key, $sites[ $id ] );
				}
			}
		}
		?>
		<div class="mst-cal-slots">
			<h2>
				<?php
				/* translators: %s: number of days */
				echo esc_html( sprintf( __( 'Open slots in the next %s days', 'multisite-tools' ), number_format_i18n( self::SLOT_DAYS ) ) );
				?>
			</h2>
			<?php if ( ! $slots ) : ?>
				<p><?php esc_html_e( 'Every scheduled posting day has a post.', 'multisite-tools' ); ?></p>
			<?php else : ?>
				<ul>
					<?php foreach ( $slots as list( $key, $site ) ) : ?>
						<li style="--mst-site: <?php echo esc_attr( $site['color'] ); ?>">
							<span class="mst-cal-marker is-open" aria-hidden="true"></span>
							<strong><?php echo esc_html( self::day_label( $key ) ); ?></strong>
							<span class="mst-cal-meta"><?php echo esc_html( $site['name'] ); ?> · <?php esc_html_e( 'nothing scheduled', 'multisite-tools' ); ?></span>
							<a href="<?php echo esc_url( $site['admin_url'] . 'post-new.php' ); ?>"><?php esc_html_e( 'Write a post', 'multisite-tools' ); ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A dot in the site's colour on a day the site is due to post: filled if
	 * it has a post that day, hollow if not.
	 *
	 * @param array   $site
	 * @param string  $key       Day, 'Y-m-d'.
	 * @param array[] $posts     The site's posts that day.
	 * @param string  $today_key Today, 'Y-m-d'.
	 */
	private function render_due_marker( $site, $key, $posts, $today_key ) {
		if ( $posts ) {
			$state = 'covered';
			/* translators: %s: site name */
			$label = sprintf( __( '%s: post due, covered', 'multisite-tools' ), $site['name'] );
		} elseif ( $key < $today_key ) {
			$state = 'missed';
			/* translators: %s: site name */
			$label = sprintf( __( '%s: post was due, nothing published', 'multisite-tools' ), $site['name'] );
		} else {
			$state = 'open';
			/* translators: %s: site name */
			$label = sprintf( __( '%s: post due, nothing scheduled yet', 'multisite-tools' ), $site['name'] );
		}

		$attrs = sprintf(
			'class="mst-cal-marker is-%s" style="--mst-site: %s" title="%s" aria-label="%s"',
			esc_attr( $state ),
			esc_attr( $site['color'] ),
			esc_attr( $label ),
			esc_attr( $label )
		);

		if ( 'open' === $state ) {
			printf( '<a href="%s" %s></a>', esc_url( $site['admin_url'] . 'post-new.php' ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		} else {
			printf( '<span role="img" %s></span>', $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
	}

	/**
	 * @param array<int, array> $sites
	 */
	private function render_legend( $sites ) {
		$schedules = self::any_schedule( $sites );

		if ( count( $sites ) < 2 && ! $schedules ) {
			return;
		}
		?>
		<ul class="mst-cal-legend">
			<?php foreach ( $sites as $site ) : ?>
				<li>
					<span class="mst-cal-swatch" style="background: <?php echo esc_attr( $site['color'] ); ?>"></span><?php echo esc_html( $site['name'] ); ?>
					<?php if ( $site['schedule'] ) : ?>
						<span class="mst-cal-meta"><?php echo esc_html( self::describe_schedule( $site['schedule'] ) ); ?></span>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( $schedules ) : ?>
			<ul class="mst-cal-legend mst-cal-key" style="--mst-site: #50575e">
				<li><span class="mst-cal-marker is-covered"></span><?php esc_html_e( 'Post due, covered', 'multisite-tools' ); ?></li>
				<li><span class="mst-cal-marker is-open"></span><?php esc_html_e( 'Post due, nothing scheduled yet', 'multisite-tools' ); ?></li>
				<li><span class="mst-cal-marker is-missed"></span><?php esc_html_e( 'Post was due, nothing published', 'multisite-tools' ); ?></li>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * The Schedule view: a weekday grid for every shown site whose schedule
	 * the user can change.
	 *
	 * @param array<int, array> $sites
	 * @param int               $site_id Site filter, or 0.
	 */
	private function render_schedule_form( $sites, $site_id ) {
		$editable = array_filter(
			$sites,
			function ( $site ) {
				return self::can_edit_schedule( (int) $site['site']->blog_id );
			}
		);
		$days     = self::week_order();
		?>
		<p class="mst-cal-intro"><?php esc_html_e( 'Tick the days each site should publish on. They\'re marked on the calendar in the site\'s colour, listed as open slots in the agenda when nothing is booked, and shown in a dashboard widget on the site.', 'multisite-tools' ); ?></p>

		<?php if ( ! $editable ) : ?>
			<p><?php esc_html_e( 'You can\'t change the editorial schedule of any of these sites.', 'multisite-tools' ); ?></p>
			<?php
			return;
		endif;
		?>

		<form method="post" action="<?php echo esc_url( $this->url( array( 'view' => 'schedule', 'site' => $site_id ?: false ) ) ); ?>">
			<?php wp_nonce_field( self::SAVE_ACTION ); ?>
			<input type="hidden" name="mst_action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />

			<table class="widefat striped mst-cal-schedule">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Site', 'multisite-tools' ); ?></th>
						<?php foreach ( $days as $w ) : ?>
							<th scope="col"><?php echo esc_html( self::weekday_abbrev( $w ) ); ?></th>
						<?php endforeach; ?>
						<th scope="col"><?php esc_html_e( 'Reminder', 'multisite-tools' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $editable as $id => $site ) :
						?>
						<tr style="--mst-site: <?php echo esc_attr( $site['color'] ); ?>">
							<th scope="row">
								<input type="hidden" name="mst_schedule_sites[]" value="<?php echo esc_attr( $id ); ?>" />
								<span class="mst-cal-swatch" style="background: <?php echo esc_attr( $site['color'] ); ?>"></span><?php echo esc_html( $site['name'] ); ?>
							</th>
							<?php foreach ( $days as $w ) : ?>
								<td>
									<label>
										<span class="screen-reader-text"><?php echo esc_html( $site['name'] . ': ' . self::weekday( $w ) ); ?></span>
										<input type="checkbox" name="mst_schedule[<?php echo esc_attr( $id ); ?>][]" value="<?php echo esc_attr( $w ); ?>" <?php checked( in_array( $w, $site['schedule'], true ) ); ?> />
									</label>
								</td>
							<?php endforeach; ?>
							<td class="mst-cal-meta"><?php echo esc_html( $site['schedule'] ? self::describe_schedule( $site['schedule'] ) : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php submit_button( __( 'Save schedules', 'multisite-tools' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Saves the Schedule view's form, on its page's load hook.
	 */
	public function save_schedules() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || self::SAVE_ACTION !== ( $_POST['mst_action'] ?? '' ) ) {
			return;
		}

		check_admin_referer( self::SAVE_ACTION );

		$sites     = $this->sites();
		$ids       = array_map( 'absint', (array) ( $_POST['mst_schedule_sites'] ?? array() ) );
		$submitted = (array) ( $_POST['mst_schedule'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per site below.

		foreach ( array_unique( $ids ) as $id ) {
			if ( ! isset( $sites[ $id ] ) || ! self::can_edit_schedule( $id ) ) {
				continue;
			}

			$days = self::sanitize_schedule( $submitted[ $id ] ?? array() );

			if ( $days ) {
				update_blog_option( $id, self::SCHEDULE_OPTION, $days );
			} else {
				delete_blog_option( $id, self::SCHEDULE_OPTION );
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked above.
		$site_id = absint( $_GET['site'] ?? 0 );

		wp_safe_redirect(
			$this->url(
				array(
					'view'    => 'schedule',
					'site'    => $site_id ?: false,
					'updated' => 1,
				)
			)
		);
		exit;
	}

	public function add_site_widget() {
		if ( ! current_user_can( 'edit_posts' ) || ! self::sanitize_schedule( get_option( self::SCHEDULE_OPTION, array() ) ) ) {
			return;
		}

		wp_add_dashboard_widget( self::SITE_WIDGET, __( 'Editorial schedule', 'multisite-tools' ), array( $this, 'render_site_widget' ) );
	}

	public function add_network_widget() {
		wp_add_dashboard_widget( self::NETWORK_WIDGET, __( 'Editorial schedules', 'multisite-tools' ), array( $this, 'render_network_widget' ) );
	}

	/**
	 * This site's schedule and its scheduled days over the next SLOT_DAYS
	 * days, with what's booked for each.
	 */
	public function render_site_widget() {
		$id    = get_current_blog_id();
		$sites = self::with_schedules( MST_Sites::details( array( get_site( $id ) ), array( self::SCHEDULE_OPTION ) ) );
		$site  = $sites[ $id ];

		self::print_widget_styles( self::SITE_WIDGET );
		?>
		<p class="mst-sched-headline" style="--mst-site: <?php echo esc_attr( $site['color'] ); ?>"><?php echo esc_html( self::describe_schedule( $site['schedule'] ) ); ?></p>
		<ul>
			<?php
			foreach ( $this->upcoming_due_days( $sites ) as $key => $site_posts ) :
				$posts = $site_posts[ $id ];
				?>
				<li style="--mst-site: <?php echo esc_attr( $site['color'] ); ?>">
					<span class="mst-cal-marker is-<?php echo $posts ? 'covered' : 'open'; ?>" aria-hidden="true"></span>
					<strong><?php echo esc_html( self::day_label( $key ) ); ?></strong>
					<?php if ( $posts ) : ?>
						<?php foreach ( $posts as $i => $post ) : ?>
							<?php echo $i ? ', ' : ' '; ?><a href="<?php echo esc_url( $post['edit_url'] ); ?>"><?php echo esc_html( $post['title'] ); ?></a>
						<?php endforeach; ?>
					<?php else : ?>
						<span class="mst-muted"><?php esc_html_e( 'nothing scheduled', 'multisite-tools' ); ?></span>
						· <a href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>"><?php esc_html_e( 'Write a post', 'multisite-tools' ); ?></a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<p class="mst-sched-links">
			<a href="<?php echo esc_url( $this->url( array( 'site' => $id ) ) ); ?>"><?php esc_html_e( 'Calendar', 'multisite-tools' ); ?></a>
			<?php if ( self::can_edit_schedule( $id ) ) : ?>
				| <a href="<?php echo esc_url( $this->url( array( 'view' => 'schedule', 'site' => $id ) ) ); ?>"><?php esc_html_e( 'Change schedule', 'multisite-tools' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Every site with a schedule, its posting days and its open slots over
	 * the next SLOT_DAYS days.
	 */
	public function render_network_widget() {
		$sites = array_filter(
			$this->sites(),
			function ( $site ) {
				return (bool) $site['schedule'];
			}
		);

		self::print_widget_styles( self::NETWORK_WIDGET );

		if ( ! $sites ) {
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html__( 'No site has an editorial schedule yet.', 'multisite-tools' ),
				esc_url( $this->url( array( 'view' => 'schedule' ) ) ),
				esc_html__( 'Set one up', 'multisite-tools' )
			);
			return;
		}

		$open = array();
		foreach ( $this->upcoming_due_days( $sites ) as $key => $site_posts ) {
			foreach ( $site_posts as $id => $posts ) {
				if ( ! $posts ) {
					$open[ $id ][] = $key;
				}
			}
		}
		?>
		<ul>
			<?php foreach ( $sites as $id => $site ) : ?>
				<li style="--mst-site: <?php echo esc_attr( $site['color'] ); ?>">
					<span class="mst-cal-marker is-<?php echo empty( $open[ $id ] ) ? 'covered' : 'open'; ?>" aria-hidden="true"></span>
					<a href="<?php echo esc_url( $this->url( array( 'site' => $id ) ) ); ?>"><strong><?php echo esc_html( $site['name'] ); ?></strong></a>
					<span class="mst-muted"><?php echo esc_html( self::describe_schedule( $site['schedule'] ) ); ?></span>
					<br />
					<?php if ( empty( $open[ $id ] ) ) : ?>
						<?php
						/* translators: %s: number of days */
						echo esc_html( sprintf( __( 'Covered for the next %s days', 'multisite-tools' ), number_format_i18n( self::SLOT_DAYS ) ) );
						?>
					<?php else : ?>
						<span class="mst-flag">
							<?php
							/* translators: %s: number of open slots */
							echo esc_html( sprintf( _n( '%s open slot', '%s open slots', count( $open[ $id ] ), 'multisite-tools' ), number_format_i18n( count( $open[ $id ] ) ) ) );
							?>
						</span>
						<?php
						/* translators: %s: a day, e.g. "Wednesday, December 16" */
						echo esc_html( sprintf( __( 'next: %s', 'multisite-tools' ), self::day_label( $open[ $id ][0] ) ) );
						?>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<p class="mst-sched-links">
			<a href="<?php echo esc_url( $this->url( array( 'view' => 'agenda' ) ) ); ?>"><?php esc_html_e( 'Agenda', 'multisite-tools' ); ?></a>
			| <a href="<?php echo esc_url( $this->url( array( 'view' => 'schedule' ) ) ); ?>"><?php esc_html_e( 'Change schedules', 'multisite-tools' ); ?></a>
		</p>
		<?php
	}

	/**
	 * @param string $id Widget ID.
	 */
	private static function print_widget_styles( $id ) {
		$w = '#' . $id;
		?>
		<style>
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a constant. ?> ul { margin: 0 0 12px; }
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> li { margin: 0 0 8px; }
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> .mst-muted { color: #646970; }
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> .mst-flag { display: inline-block; margin-right: 4px; padding: 0 6px; border-radius: 10px; font-size: 11px; line-height: 1.6; background: #fcf9e8; color: #8a6d00; }
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> .mst-sched-headline { margin: 0 0 12px; padding: 8px 12px; border-left: 4px solid var(--mst-site); background: #f6f7f7; font-size: 14px; font-weight: 600; }
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> .mst-sched-links { margin: 0; }
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> .mst-cal-marker { display: inline-block; width: 10px; height: 10px; margin-right: 6px; border-radius: 50%; vertical-align: -1px; box-sizing: border-box; background: var(--mst-site); }
			<?php echo $w; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> .mst-cal-marker.is-open { background: transparent; border: 2px solid var(--mst-site); }
		</style>
		<?php
	}

	/**
	 * Scheduled days from today through the next SLOT_DAYS days, with each
	 * site's published or scheduled posts on them.
	 *
	 * @param array<int, array> $sites
	 * @return array<string, array<int, array[]>> As due_days().
	 */
	private function upcoming_due_days( $sites ) {
		$sites = array_filter(
			$sites,
			function ( $site ) {
				return (bool) $site['schedule'];
			}
		);

		if ( ! $sites ) {
			return array();
		}

		$from = new DateTimeImmutable( 'today', wp_timezone() );
		$to   = $from->modify( '+' . ( self::SLOT_DAYS - 1 ) . ' days' );

		$by_day = array();
		foreach ( $this->get_posts( $sites, array( 'publish', 'future' ), $from->format( 'Y-m-d 00:00:00' ), $to->modify( '+1 day' )->format( 'Y-m-d 00:00:00' ) ) as $post ) {
			$by_day[ substr( $post['date'], 0, 10 ) ][] = $post;
		}

		return $this->due_days( $sites, $by_day, $from, $to );
	}

	/**
	 * The days in a range that each site is due to post on, with that site's
	 * posts on each.
	 *
	 * @param array<int, array>      $sites
	 * @param array<string, array[]> $by_day Posts by local 'Y-m-d'.
	 * @param DateTimeImmutable      $from   First day.
	 * @param DateTimeImmutable      $to     Last day, inclusive.
	 * @return array<string, array<int, array[]>> 'Y-m-d' => site ID => posts.
	 */
	private function due_days( $sites, $by_day, $from, $to ) {
		$due = array();

		for ( $day = $from; $day <= $to; $day = $day->modify( '+1 day' ) ) {
			$key = $day->format( 'Y-m-d' );
			$w   = (int) $day->format( 'w' );

			foreach ( $sites as $id => $site ) {
				if ( in_array( $w, $site['schedule'], true ) ) {
					$due[ $key ][ $id ] = array_values(
						array_filter(
							$by_day[ $key ] ?? array(),
							function ( $post ) use ( $id ) {
								return (int) $post['site']['site']->blog_id === (int) $id;
							}
						)
					);
				}
			}
		}

		return $due;
	}

	/**
	 * Adds each site's parsed 'schedule' (weekday numbers) to its details.
	 *
	 * @param array<int, array> $sites As MST_Sites::details(), with SCHEDULE_OPTION read.
	 * @return array<int, array>
	 */
	private static function with_schedules( $sites ) {
		foreach ( $sites as $id => $site ) {
			$sites[ $id ]['schedule'] = self::sanitize_schedule( maybe_unserialize( $site['options'][ self::SCHEDULE_OPTION ] ?? '' ) );
		}

		return $sites;
	}

	/**
	 * @param array<int, array> $sites
	 * @return bool
	 */
	private static function any_schedule( $sites ) {
		foreach ( $sites as $site ) {
			if ( $site['schedule'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param mixed $days
	 * @return int[] Unique weekday numbers, 0 (Sunday) to 6, ascending.
	 */
	private static function sanitize_schedule( $days ) {
		$days = array_unique(
			array_filter(
				array_map( 'intval', is_array( $days ) ? $days : array() ),
				function ( $w ) {
					return $w >= 0 && $w <= 6;
				}
			)
		);
		sort( $days );

		return $days;
	}

	/**
	 * @return int[] Weekday numbers, starting from the site's first day of the week.
	 */
	private static function week_order() {
		$start = (int) get_option( 'start_of_week', 1 );
		$days  = array();

		for ( $i = 0; $i < 7; $i++ ) {
			$days[] = ( $start + $i ) % 7;
		}

		return $days;
	}

	/**
	 * E.g. "Posts due Wednesdays and Sundays".
	 *
	 * @param int[] $days
	 * @return string
	 */
	public static function describe_schedule( $days ) {
		if ( count( $days ) === 7 ) {
			return __( 'Posts due every day', 'multisite-tools' );
		}

		$plurals = array(
			__( 'Sundays', 'multisite-tools' ),
			__( 'Mondays', 'multisite-tools' ),
			__( 'Tuesdays', 'multisite-tools' ),
			__( 'Wednesdays', 'multisite-tools' ),
			__( 'Thursdays', 'multisite-tools' ),
			__( 'Fridays', 'multisite-tools' ),
			__( 'Saturdays', 'multisite-tools' ),
		);

		$names = array();
		foreach ( self::week_order() as $w ) {
			if ( in_array( $w, $days, true ) ) {
				$names[] = $plurals[ $w ];
			}
		}

		/* translators: %s: list of weekdays, e.g. "Wednesdays and Sundays" */
		return sprintf( __( 'Posts due %s', 'multisite-tools' ), wp_sprintf_l( '%l', $names ) );
	}

	/**
	 * @param int $w Weekday number, 0 (Sunday) to 6.
	 * @return string
	 */
	private static function weekday( $w ) {
		global $wp_locale;
		return $wp_locale->get_weekday( $w );
	}

	/**
	 * @param int $w Weekday number, 0 (Sunday) to 6.
	 * @return string
	 */
	private static function weekday_abbrev( $w ) {
		global $wp_locale;
		return $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $w ) );
	}

	/**
	 * "Today", "Tomorrow" or e.g. "Wednesday, December 16, 2026".
	 *
	 * @param string $key Day, 'Y-m-d'.
	 * @return string
	 */
	private static function day_label( $key ) {
		$today = current_time( 'Y-m-d' );

		if ( $key === $today ) {
			return __( 'Today', 'multisite-tools' );
		}
		if ( gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) === $key ) {
			return __( 'Tomorrow', 'multisite-tools' );
		}

		return mysql2date( 'l, ' . get_option( 'date_format' ), $key );
	}

	/**
	 * @param int $site_id
	 * @return bool Whether the current user can change the site's schedule.
	 */
	private static function can_edit_schedule( $site_id ) {
		return is_super_admin() || self::user_can_on( $site_id, self::SCHEDULE_CAP );
	}

	/**
	 * @param int    $site_id
	 * @param string $cap
	 * @return bool
	 */
	private static function user_can_on( $site_id, $cap ) {
		// current_user_can_for_blog() is deprecated as of WordPress 6.7.
		return function_exists( 'current_user_can_for_site' )
			? current_user_can_for_site( $site_id, $cap )
			: current_user_can_for_blog( $site_id, $cap );
	}

	private function render_dialog() {
		?>
		<dialog class="mst-cal-dialog" aria-labelledby="mst-cal-dialog-title">
			<form method="dialog">
				<button class="mst-cal-close" aria-label="<?php esc_attr_e( 'Close', 'multisite-tools' ); ?>">&times;</button>
			</form>
			<p class="mst-cal-dialog-site"><span class="mst-cal-swatch"></span><span data-field="site"></span></p>
			<h2 id="mst-cal-dialog-title" data-field="title"></h2>
			<dl>
				<dt><?php esc_html_e( 'Status', 'multisite-tools' ); ?></dt><dd data-field="status"></dd>
				<dt><?php esc_html_e( 'Date', 'multisite-tools' ); ?></dt><dd data-field="when"></dd>
				<dt><?php esc_html_e( 'Author', 'multisite-tools' ); ?></dt><dd data-field="author"></dd>
			</dl>
			<p class="mst-cal-dialog-actions">
				<a class="button button-primary" data-link="edit"><?php esc_html_e( 'Edit', 'multisite-tools' ); ?></a>
				<a class="button" data-link="view" target="_blank" rel="noopener"></a>
			</p>
		</dialog>
		<script>
			( function () {
				var dialog = document.querySelector( '.mst-cal-dialog' );

				document.addEventListener( 'click', function ( event ) {
					var item = event.target.closest( '.mst-cal-item' );
					if ( ! item ) {
						return;
					}

					var post = JSON.parse( item.dataset.post );

					dialog.querySelectorAll( '[data-field]' ).forEach( function ( el ) {
						el.textContent = post[ el.dataset.field ] || '—';
					} );
					dialog.querySelector( '.mst-cal-swatch' ).style.background = post.color;
					dialog.querySelector( '[data-link="edit"]' ).href = post.edit;
					dialog.querySelector( '[data-link="view"]' ).href = post.view;
					dialog.querySelector( '[data-link="view"]' ).textContent = post.viewLabel;
					dialog.showModal();
				} );

				// Close when clicking the backdrop.
				dialog.addEventListener( 'click', function ( event ) {
					if ( event.target === dialog ) {
						dialog.close();
					}
				} );
			} )();
		</script>
		<?php
	}

	private function print_styles() {
		?>
		<style>
			.mst-cal-toolbar { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; margin: 12px 0; }
			.mst-cal-views { display: flex; gap: 4px; }
			.mst-cal-monthnav { display: flex; align-items: center; gap: 6px; margin: 8px 0 12px; }
			.mst-cal-monthnav h2 { margin: 0 8px; min-width: 10em; text-align: center; }

			.mst-cal-grid { width: 100%; table-layout: fixed; border-collapse: collapse; background: #fff; }
			.mst-cal-grid th { padding: 6px; text-align: left; font-weight: 600; border-bottom: 1px solid #c3c4c7; }
			.mst-cal-grid td { height: 110px; padding: 4px; vertical-align: top; border: 1px solid #dcdcde; overflow: hidden; }
			.mst-cal-grid td.is-other-month { background: #f6f7f7; }
			.mst-cal-grid td.is-other-month .mst-cal-daynum { color: #a7aaad; }
			.mst-cal-grid td.is-today { box-shadow: inset 0 0 0 2px #2271b1; }
			.mst-cal-dayhead { display: flex; align-items: center; justify-content: space-between; gap: 4px; margin-bottom: 2px; }
			.mst-cal-daynum { display: block; font-weight: 600; color: #50575e; }
			.mst-cal-due { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 3px; }

			/* Editorial schedule markers: filled = covered, ring = open, faded dashed ring = missed. */
			.mst-cal-marker { display: inline-block; flex: none; width: 12px; height: 12px; border-radius: 50%; box-sizing: border-box; background: var(--mst-site); border: 2px solid var(--mst-site); vertical-align: -1px; }
			.mst-cal-marker.is-open { background: transparent; }
			a.mst-cal-marker.is-open:hover, a.mst-cal-marker.is-open:focus { background: var(--mst-site); }
			.mst-cal-marker.is-missed { background: transparent; border-style: dashed; opacity: .55; }
			.mst-cal-key .mst-cal-marker { margin-right: 6px; }

			.mst-cal-slots { max-width: 800px; margin-bottom: 8px; }
			.mst-cal-slots h2 { margin: 16px 0 8px; font-size: 14px; text-transform: uppercase; letter-spacing: .03em; color: #50575e; }
			.mst-cal-slots ul { margin: 0; }
			.mst-cal-slots li { display: flex; align-items: center; gap: 8px; margin: 0 0 6px; padding: 8px 12px; background: #fff; border: 1px solid #dcdcde; border-left: 4px solid var(--mst-site); }
			.mst-cal-slots li a { margin-left: auto; }
			.mst-cal-meta { color: #646970; }
			.mst-cal-legend .mst-cal-meta { margin-left: 4px; }

			.mst-cal-intro { max-width: 800px; }
			.mst-cal-schedule { max-width: 900px; }
			.mst-cal-schedule th[scope="row"] { border-left: 4px solid var(--mst-site); font-weight: 600; }
			.mst-cal-schedule thead th:not(:first-child):not(:last-child), .mst-cal-schedule td:not(:last-child) { width: 3.5em; text-align: center; }

			.mst-cal-item { display: block; width: 100%; margin: 0 0 3px; padding: 2px 4px 2px 6px; border: 0; border-left: 3px solid var(--mst-site); border-radius: 2px; background: #f0f0f1; text-align: left; font: inherit; font-size: 12px; line-height: 1.4; cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
			.mst-cal-item:hover, .mst-cal-item:focus { background: #e0e0e0; }
			.mst-cal-item.is-future, .mst-cal-item.is-missed { background: #fff; outline: 1px dashed #c3c4c7; outline-offset: -1px; }
			.mst-cal-item.is-missed { border-left-color: #d63638; }
			.mst-cal-time { color: #50575e; margin-right: 4px; }
			.mst-cal-grid .mst-cal-status { display: none; }

			.mst-cal-agenda { max-width: 800px; }
			.mst-cal-agenda h2 { margin: 24px 0 8px; font-size: 14px; text-transform: uppercase; letter-spacing: .03em; color: #50575e; }
			.mst-cal-agenda h2.is-missed { color: #d63638; }
			.mst-cal-agenda ul { margin: 0; }
			.mst-cal-agenda li { margin: 0 0 6px; }
			.mst-cal-agenda .mst-cal-item { display: grid; grid-template-columns: 8em 1fr auto; grid-template-areas: "time title status" "time meta status"; padding: 8px 12px; font-size: 13px; white-space: normal; background: #fff; outline: 0; border: 1px solid #dcdcde; border-left: 4px solid var(--mst-site); }
			.mst-cal-agenda .mst-cal-time { grid-area: time; }
			.mst-cal-agenda .mst-cal-title { grid-area: title; font-weight: 600; }
			.mst-cal-agenda .mst-cal-meta { grid-area: meta; color: #646970; }
			.mst-cal-agenda .mst-cal-status { grid-area: status; align-self: center; color: #646970; }
			.mst-cal-agenda .is-missed .mst-cal-status { color: #d63638; font-weight: 600; }

			.mst-cal-legend { display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 16px 0; }
			.mst-cal-legend li { margin: 0; }
			.mst-cal-swatch { display: inline-block; width: 10px; height: 10px; margin-right: 6px; border-radius: 2px; vertical-align: baseline; }

			.mst-cal-dialog { width: min(440px, calc(100vw - 32px)); padding: 20px 24px; border: 0; border-radius: 4px; box-shadow: 0 8px 32px rgba(0,0,0,.25); }
			.mst-cal-dialog::backdrop { background: rgba(0,0,0,.4); }
			.mst-cal-dialog h2 { margin: 4px 0 12px; font-size: 18px; }
			.mst-cal-dialog-site { margin: 0; color: #50575e; }
			.mst-cal-dialog dl { display: grid; grid-template-columns: auto 1fr; gap: 4px 16px; margin: 0 0 16px; }
			.mst-cal-dialog dt { font-weight: 600; }
			.mst-cal-dialog dd { margin: 0; }
			.mst-cal-dialog-actions { display: flex; gap: 8px; margin: 0; }
			.mst-cal-close { position: absolute; top: 8px; right: 12px; border: 0; background: none; font-size: 22px; line-height: 1; cursor: pointer; color: #50575e; }

			@media (max-width: 782px) {
				.mst-cal-grid td { height: 70px; }
				.mst-cal-grid .mst-cal-time { display: none; }
				.mst-cal-agenda .mst-cal-item { grid-template-columns: 5em 1fr; grid-template-areas: "time title" "time meta" "time status"; }
			}
		</style>
		<?php
	}

	/**
	 * Posts from the given sites, sorted by local date.
	 *
	 * @param array<int, array> $sites
	 * @param string[]          $statuses
	 * @param string|null       $from Local 'Y-m-d H:i:s', inclusive.
	 * @param string|null       $to   Local 'Y-m-d H:i:s', exclusive.
	 * @return array[]
	 */
	private function get_posts( $sites, $statuses, $from = null, $to = null ) {
		global $wpdb;

		$types    = "'" . implode( "', '", array_map( 'esc_sql', self::POST_TYPES ) ) . "'";
		$statuses = "'" . implode( "', '", array_map( 'esc_sql', $statuses ) ) . "'";
		$range    = $from ? $wpdb->prepare( ' AND post_date >= %s AND post_date < %s', $from, $to ) : '';

		$rows = MST_Sites::query(
			wp_list_pluck( $sites, 'site' ),
			function ( $site ) use ( $wpdb, $types, $statuses, $range ) {
				$table = $wpdb->get_blog_prefix( $site->blog_id ) . 'posts';
				// Matches the type_status_date index.
				return $wpdb->prepare(
					"SELECT %d AS blog_id, ID, post_title, post_status, post_date, post_date_gmt, post_author FROM `{$table}` WHERE post_type IN ({$types}) AND post_status IN ({$statuses}){$range} ORDER BY post_date LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$site->blog_id,
					self::PER_SITE_LIMIT
				);
			}
		);

		$authors = $this->author_names( wp_list_pluck( $rows, 'post_author' ) );
		$now_gmt = gmdate( 'Y-m-d H:i:s' );
		$posts   = array();

		foreach ( $rows as $row ) {
			$site    = $sites[ (int) $row->blog_id ];
			$id      = (int) $row->ID;
			$posts[] = array(
				'title'    => '' !== $row->post_title ? $row->post_title : __( '(no title)', 'multisite-tools' ),
				'status'   => $row->post_status,
				'missed'   => 'future' === $row->post_status && $row->post_date_gmt < $now_gmt,
				'date'     => $row->post_date,
				'author'   => $authors[ (int) $row->post_author ] ?? '',
				'site'     => $site,
				'edit_url' => $site['admin_url'] . 'post.php?post=' . $id . '&action=edit',
				'view_url' => $site['home_url'] . '?p=' . $id . ( 'publish' === $row->post_status ? '' : '&preview=true' ),
			);
		}

		usort(
			$posts,
			function ( $a, $b ) {
				return strcmp( $a['date'], $b['date'] );
			}
		);

		return $posts;
	}

	/**
	 * @param int[] $ids
	 * @return array<int, string> User ID => display name.
	 */
	private function author_names( $ids ) {
		$ids = array_unique( array_map( 'intval', $ids ) );

		if ( ! $ids ) {
			return array();
		}

		$users = get_users(
			array(
				'blog_id' => 0,
				'include' => $ids,
				'fields'  => array( 'ID', 'display_name' ),
			)
		);

		return wp_list_pluck( $users, 'display_name', 'ID' );
	}

	/**
	 * Active sites the current user can edit posts on, as site ID => details.
	 * Super admins get every active site.
	 *
	 * @return array<int, array> As MST_Sites::details().
	 */
	private function sites() {
		if ( is_super_admin() ) {
			$sites = MST_Sites::active();
		} else {
			$ids = array();
			foreach ( get_blogs_of_user( get_current_user_id() ) as $site ) {
				if ( self::user_can_on( $site->userblog_id, 'edit_posts' ) ) {
					$ids[] = (int) $site->userblog_id;
				}
			}

			$sites = $ids ? get_sites(
				array(
					'site__in' => $ids,
					'number'   => 0,
					'archived' => 0,
					'deleted'  => 0,
					'spam'     => 0,
				)
			) : array();
		}

		return self::with_schedules( MST_Sites::details( $sites, array( self::SCHEDULE_OPTION ) ) );
	}

	/**
	 * This page's URL, in Network Admin or the current site's admin.
	 *
	 * @param array $args Query args; false values are dropped.
	 * @return string
	 */
	private function url( $args ) {
		$base = is_network_admin() ? network_admin_url( 'index.php' ) : admin_url( 'index.php' );
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), array_filter( $args ) ), $base );
	}
}
