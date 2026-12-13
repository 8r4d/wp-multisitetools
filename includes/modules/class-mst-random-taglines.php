<?php
/**
 * Random taglines: each site can list alternate taglines under Settings ›
 * Taglines. On the front end, each page view shows one picked at random from
 * the site's own tagline and its alternates. A site with no alternates keeps
 * its tagline.
 */

defined( 'ABSPATH' ) || exit;

class MST_Random_Taglines {

	/**
	 * Per-site option holding the alternate taglines, as a list of strings.
	 */
	const OPTION = 'mst_taglines';

	const PAGE  = 'mst-taglines';
	const GROUP = 'mst_taglines';

	/**
	 * The tagline picked for this request, so the title, header and anywhere
	 * else that shows it agree on one page.
	 *
	 * @var string|null
	 */
	private $picked = null;

	public static function label() {
		return __( 'Random taglines', 'multisite-tools' );
	}

	public static function description() {
		return __( 'Lets each site add alternate taglines under Settings › Taglines. Each page view on the front end shows one at random, chosen from the site\'s tagline and its alternates.', 'multisite-tools' );
	}

	public static function category() {
		return 'publishing';
	}

	/**
	 * Off until chosen, since it changes what visitors see.
	 */
	public static function default_enabled() {
		return false;
	}

	public function register() {
		add_filter( 'option_blogdescription', array( $this, 'random_tagline' ) );

		if ( is_admin() && ! is_network_admin() && ! is_user_admin() ) {
			add_action( 'admin_menu', array( $this, 'add_page' ) );
			add_action( 'admin_init', array( $this, 'register_setting' ) );
		}
	}

	public function add_page() {
		add_options_page(
			__( 'Taglines', 'multisite-tools' ),
			__( 'Taglines', 'multisite-tools' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	public function register_setting() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Accepts the textarea's text (one tagline per line) or a list.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	public function sanitize( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\R/', $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$taglines = array_map( 'sanitize_text_field', array_map( 'strval', $value ) );

		return array_values( array_unique( array_filter( $taglines, 'strlen' ) ) );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The admin always sees the stored tagline.
		$tagline    = (string) get_option( 'blogdescription', '' );
		$alternates = $this->alternates();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Taglines', 'multisite-tools' ); ?></h1>

			<p><?php esc_html_e( 'Add alternate taglines and each page view on the front end will show one at random, chosen from the site\'s tagline and these. With no alternates, the tagline is shown as usual.', 'multisite-tools' ); ?></p>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Tagline', 'multisite-tools' ); ?></th>
						<td>
							<p>
								<?php if ( '' !== $tagline ) : ?>
									<strong><?php echo esc_html( $tagline ); ?></strong>
								<?php else : ?>
									<em><?php esc_html_e( 'None set', 'multisite-tools' ); ?></em>
								<?php endif; ?>
							</p>
							<p class="description">
								<?php
								printf(
									/* translators: %s: link to Settings › General */
									esc_html__( 'Included in the rotation. Change it under %s.', 'multisite-tools' ),
									'<a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Settings › General', 'multisite-tools' ) . '</a>'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="mst_taglines"><?php esc_html_e( 'Alternate taglines', 'multisite-tools' ); ?></label>
						</th>
						<td>
							<textarea name="<?php echo esc_attr( self::OPTION ); ?>" id="mst_taglines" rows="8" class="large-text"><?php echo esc_textarea( implode( "\n", $alternates ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line. Blank lines and duplicates are ignored.', 'multisite-tools' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Swaps the tagline for a random one on front-end page views. The admin,
	 * REST API (which the editor and Settings › General save through), cron,
	 * WP-CLI and the Customizer preview all see the real tagline.
	 *
	 * @param mixed $value The stored tagline.
	 * @return mixed
	 */
	public function random_tagline( $value ) {
		if ( ! $this->is_front_end_view() ) {
			return $value;
		}

		if ( null === $this->picked ) {
			$pool = $this->alternates();

			if ( '' !== trim( (string) $value ) ) {
				$pool[] = (string) $value;
			}

			$pool = array_values( array_unique( $pool ) );

			$this->picked = count( $pool ) > 1
				? $pool[ wp_rand( 0, count( $pool ) - 1 ) ]
				: (string) $value;
		}

		return $this->picked;
	}

	/**
	 * @return bool
	 */
	private function is_front_end_view() {
		if ( is_admin() || wp_doing_cron() || wp_doing_ajax() ) {
			return false;
		}

		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}

		return ! is_customize_preview();
	}

	/**
	 * @return string[]
	 */
	private function alternates() {
		$alternates = get_option( self::OPTION, array() );

		return is_array( $alternates ) ? array_values( array_filter( array_map( 'strval', $alternates ), 'strlen' ) ) : array();
	}
}
