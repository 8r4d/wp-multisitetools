<?php
/**
 * Content stats: shortcodes for word and post counts, on one site or across
 * the network.
 *
 *   [mst_word_count]         Words in the current post, or id="123".
 *   [mst_word_count_total]   Words in every published post on this site.
 *   [mst_post_count]         Published posts on this site.
 *
 * The totals take type="post,page" (default "post") and sites="all" or
 * sites="1,4" to count across the network. [mst_post_count] also takes cat=""
 * and tag="" (slugs, comma-separated).
 *
 * Words are counted the way a word processor does: the text between spaces,
 * once HTML, block markup and shortcode tags are removed, counting anything
 * with a letter or number in it. Curly apostrophes, accented letters and
 * numbers all count as part of a word, and each Chinese, Japanese or Korean
 * character counts as one word.
 */

defined( 'ABSPATH' ) || exit;

class MST_Content_Stats {

	/**
	 * Per-site transient holding word totals, as type list => count. Cleared
	 * whenever a post on the site changes.
	 */
	const TRANSIENT = 'mst_word_totals';

	/**
	 * Posts read per query when totalling words.
	 */
	const BATCH = 200;

	/**
	 * Inline elements that can sit inside a word ("wor<b>ld</b>"), so they're
	 * removed without a space. Every other tag becomes a space.
	 */
	const INLINE_TAGS = 'a|abbr|b|bdi|bdo|cite|code|data|del|dfn|em|i|ins|kbd|mark|q|s|samp|small|span|strong|sub|sup|time|u|var';

	/**
	 * Scripts each counted one character at a time, since they don't put
	 * spaces between words.
	 */
	const CJK = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}';

	public static function label() {
		return __( 'Content stats', 'multisite-tools' );
	}

	public static function description() {
		return __( 'Adds [mst_word_count], [mst_word_count_total] and [mst_post_count] shortcodes for word and post counts on a site or across the network. Words are counted as a word processor counts them, ignoring HTML and block markup.', 'multisite-tools' );
	}

	public static function category() {
		return 'publishing';
	}

	public function register() {
		add_shortcode( 'mst_word_count', array( $this, 'word_count_shortcode' ) );
		add_shortcode( 'mst_word_count_total', array( $this, 'word_count_total_shortcode' ) );
		add_shortcode( 'mst_post_count', array( $this, 'post_count_shortcode' ) );

		add_action( 'clean_post_cache', array( $this, 'forget_totals' ), 10, 2 );
	}

	/**
	 * Clears the module's totals when it's switched back on, since posts may
	 * have changed while it wasn't listening.
	 */
	public function enable() {
		foreach ( MST_Sites::all() as $site ) {
			switch_to_blog( (int) $site->blog_id );
			delete_transient( self::TRANSIENT );
			restore_current_blog();
		}
	}

	/**
	 * @param array|string $atts
	 * @return string
	 */
	public function word_count_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'mst_word_count' );
		$id   = absint( $atts['id'] ) ?: get_the_ID();
		$post = $id ? get_post( $id ) : null;

		return $post ? number_format_i18n( self::count_words( $post->post_content ) ) : '';
	}

	/**
	 * @param array|string $atts
	 * @return string
	 */
	public function word_count_total_shortcode( $atts ) {
		$atts  = shortcode_atts(
			array(
				'type'  => 'post',
				'sites' => '',
			),
			$atts,
			'mst_word_count_total'
		);
		$types = self::list_attr( $atts['type'] );

		if ( ! $types ) {
			return '';
		}

		$total = 0;

		foreach ( self::site_ids( $atts['sites'] ) as $site_id ) {
			$total += $this->on_site(
				$site_id,
				function () use ( $types ) {
					return $this->site_word_total( $types );
				}
			);
		}

		return number_format_i18n( $total );
	}

	/**
	 * @param array|string $atts
	 * @return string
	 */
	public function post_count_shortcode( $atts ) {
		$atts  = shortcode_atts(
			array(
				'type'  => 'post',
				'cat'   => '',
				'tag'   => '',
				'sites' => '',
			),
			$atts,
			'mst_post_count'
		);
		$types = self::list_attr( $atts['type'] );

		if ( ! $types ) {
			return '';
		}

		$args = array(
			'post_type'              => $types,
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		if ( '' !== $atts['cat'] ) {
			$args['category_name'] = implode( ',', self::list_attr( $atts['cat'], 'sanitize_title' ) );
		}

		if ( '' !== $atts['tag'] ) {
			$args['tag'] = implode( ',', self::list_attr( $atts['tag'], 'sanitize_title' ) );
		}

		$total = 0;

		foreach ( self::site_ids( $atts['sites'] ) as $site_id ) {
			$total += $this->on_site(
				$site_id,
				function () use ( $args ) {
					return ( new WP_Query( $args ) )->found_posts;
				}
			);
		}

		return number_format_i18n( $total );
	}

	/**
	 * Clears the current site's word totals when one of its posts changes.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 */
	public function forget_totals( $post_id, $post ) {
		if ( $post instanceof WP_Post && 'revision' === $post->post_type ) {
			return;
		}

		delete_transient( self::TRANSIENT );
	}

	/**
	 * Counts words the way a word processor does.
	 *
	 * @param string $content Post content, with HTML, blocks and shortcodes.
	 * @return int
	 */
	public static function count_words( $content ) {
		$text = self::strip_shortcode_tags( (string) $content );

		// Code and comments (which hold block markup) aren't words.
		$text = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $text );
		$text = preg_replace( '#<!--.*?-->#s', ' ', $text );

		$text = preg_replace( '#</?(?:' . self::INLINE_TAGS . ')\b[^>]*>#i', '', $text );
		$text = preg_replace( '#<[^>]*>#', ' ', $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$count = (int) preg_match_all( '/[' . self::CJK . ']/u', $text );
		$text  = preg_replace( '/[' . self::CJK . ']/u', ' ', $text );

		// Split on any whitespace, including non-breaking and ideographic
		// spaces, then count the pieces with a letter or number in them.
		$pieces = preg_split( '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{3000}]+/u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );

		foreach ( (array) $pieces as $piece ) {
			if ( preg_match( '/[\p{L}\p{N}]/u', $piece ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Removes registered shortcodes' tags but keeps the text they enclose,
	 * e.g. a [caption]'s caption. Escaped [[shortcodes]] become plain text.
	 *
	 * @param string $content
	 * @return string
	 */
	private static function strip_shortcode_tags( $content ) {
		if ( false === strpos( $content, '[' ) ) {
			return $content;
		}

		return preg_replace_callback(
			'/' . get_shortcode_regex() . '/',
			function ( $m ) {
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return substr( $m[0], 1, -1 );
				}

				return $m[1] . ' ' . $m[5] . ' ' . $m[6];
			},
			$content
		);
	}

	/**
	 * Total words in the current site's published posts of the given types,
	 * cached until a post on the site changes.
	 *
	 * @param string[] $types
	 * @return int
	 */
	private function site_word_total( $types ) {
		global $wpdb;

		sort( $types );
		$key    = implode( ',', $types );
		$totals = get_transient( self::TRANSIENT );
		$totals = is_array( $totals ) ? $totals : array();

		if ( isset( $totals[ $key ] ) ) {
			return (int) $totals[ $key ];
		}

		$total   = 0;
		$last_id = 0;
		$in      = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		do {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %s placeholders.
			$sql  = $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID > %d ORDER BY ID LIMIT %d", array_merge( $types, array( $last_id, self::BATCH ) ) );
			$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

			foreach ( $rows as $row ) {
				$total  += self::count_words( $row->post_content );
				$last_id = (int) $row->ID;
			}
		} while ( count( $rows ) === self::BATCH );

		$totals[ $key ] = $total;
		set_transient( self::TRANSIENT, $totals, DAY_IN_SECONDS );

		return $total;
	}

	/**
	 * Runs $callback on the given site, switching to it if needed.
	 *
	 * @param int      $site_id
	 * @param callable $callback
	 * @return int
	 */
	private function on_site( $site_id, $callback ) {
		if ( get_current_blog_id() === $site_id ) {
			return (int) $callback();
		}

		switch_to_blog( $site_id );
		$result = (int) $callback();
		restore_current_blog();

		return $result;
	}

	/**
	 * Sites to count, from a shortcode's sites attribute: '' for the current
	 * site, 'all' for every active site, or a list of site IDs (only active
	 * sites in this network are counted).
	 *
	 * @param string $sites
	 * @return int[]
	 */
	private static function site_ids( $sites ) {
		$sites = strtolower( trim( (string) $sites ) );

		if ( '' === $sites ) {
			return array( get_current_blog_id() );
		}

		$active = array_map(
			function ( $site ) {
				return (int) $site->blog_id;
			},
			MST_Sites::active()
		);

		if ( 'all' === $sites ) {
			return $active;
		}

		return array_values( array_intersect( $active, array_map( 'absint', self::list_attr( $sites ) ) ) );
	}

	/**
	 * @param string   $value     Comma-separated list.
	 * @param callable $sanitizer Applied to each item.
	 * @return string[] Unique, non-empty items.
	 */
	private static function list_attr( $value, $sanitizer = 'sanitize_key' ) {
		$items = array_map( $sanitizer, array_map( 'trim', explode( ',', (string) $value ) ) );

		return array_values( array_unique( array_filter( $items, 'strlen' ) ) );
	}
}
