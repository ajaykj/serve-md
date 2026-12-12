<?php
/**
 * Core class — handles rewrite rules, content serving, and Markdown conversion.
 *
 * @package Serve_Markdown
 */

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Rewrite rules, request handling, and HTML to Markdown conversion.
 */
final class Serve_MD_Core {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Get the singleton instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function init(): void {
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_filter( 'request', array( $this, 'resolve_md_url' ) );
		add_action( 'template_redirect', array( $this, 'handle_markdown_request' ), 1 );
		add_action( 'wp_head', array( $this, 'add_markdown_discovery_link' ) );

		// Boot sub-components.
		Serve_MD_Admin::instance();
		Serve_MD_Metabox::instance();
	}

	/*
	 * ------------------------------------------------------------------
	 * Activation / Deactivation
	 * ------------------------------------------------------------------
	 */

	/**
	 * Activation: create the log table, seed settings, flush rewrites.
	 */
	public static function activate(): void {
		Serve_MD_Logger::create_log_table();

		// Set default options if not present.
		if ( ! get_option( 'serve_md_settings' ) ) {
			update_option( 'serve_md_settings', Serve_MD_Admin::default_settings() );
		}

		flush_rewrite_rules();
	}

	/**
	 * Deactivation: flush rewrite rules.
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}

	/*
	 * ------------------------------------------------------------------
	 * URL Resolution
	 * ------------------------------------------------------------------
	 */

	/**
	 * Register the serve_md query var.
	 *
	 * @param array $vars Public query vars.
	 */
	public function register_query_vars( array $vars ): array {
		$vars[] = 'serve_md_format';
		return $vars;
	}

	/**
	 * Resolve .md URLs to the underlying post using url_to_postid().
	 * Works with all permalink structures (post-name, date-based, numeric, pages).
	 *
	 * @param array $query_vars Parsed request query vars.
	 */
	public function resolve_md_url( array $query_vars ): array {
		$settings = self::get_settings();
		if ( empty( $settings['enable_md_url'] ) ) {
			return $query_vars;
		}

		$path = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
		$path = strtok( $path, '?' ); // Strip query string.

		if ( ! str_ends_with( $path, '.md' ) ) {
			return $query_vars;
		}

		$clean_path = substr( $path, 0, -3 ); // Strip .md suffix.
		$clean_url  = home_url( $clean_path );
		$post_id    = url_to_postid( $clean_url );

		if ( $post_id > 0 ) {
			// Without post_type, WP_Query treats 'p' as a post and 404s pages and CPTs.
			return array(
				'p'               => $post_id,
				'post_type'       => get_post_type( $post_id ),
				'serve_md_format' => 'md',
			);
		}

		return $query_vars;
	}

	/*
	 * ------------------------------------------------------------------
	 * Serve Markdown
	 * ------------------------------------------------------------------
	 */

	/**
	 * Serve the Markdown version of a singular post when requested via .md URL or Accept header.
	 */
	public function handle_markdown_request(): void {
		if ( ! is_singular() ) {
			return;
		}

		$settings = self::get_settings();

		$negotiate = ! empty( $settings['enable_content_negotiation'] );
		$via_url   = ! empty( $settings['enable_md_url'] ) && get_query_var( 'serve_md_format' ) === 'md';

		if ( ! $via_url && ! $negotiate ) {
			return;
		}

		$post = get_queried_object();

		if ( ! $post instanceof WP_Post ) {
			return;
		}

		// Check if post type is enabled.
		if ( ! in_array( $post->post_type, self::enabled_post_types(), true ) ) {
			return;
		}

		// Check per-post opt-out.
		if ( get_post_meta( $post->ID, '_serve_md_disabled', true ) ) {
			return;
		}

		// Check category / tag exclusions.
		if ( $this->is_excluded( $post ) ) {
			return;
		}

		// Password-protected posts must not bypass the password gate.
		if ( post_password_required( $post ) ) {
			return;
		}

		// This URL's response now depends on the Accept header, so tell caches
		// (page cache, CDN, browser) to key on it. Sent for HTML responses too.
		if ( $negotiate && ! headers_sent() ) {
			header( 'Vary: Accept', false );
		}

		$via_header = $negotiate && $this->accepts_markdown();

		if ( ! $via_url && ! $via_header ) {
			return;
		}

		$markdown = $this->post_to_markdown( $post );

		// Log the request.
		Serve_MD_Logger::instance()->log_request( $post->ID, $via_url ? 'url' : 'header' );

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- External caching API constant
		}

		// Edge caches that ignore Vary (WordPress.com, many CDNs) would serve this Markdown
		// to browsers at the HTML URL. The .md URL has its own cache key and stays cacheable.
		if ( ! $via_url ) {
			nocache_headers();
		}

		status_header( 200 );
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );

		echo $markdown; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional: raw text/markdown output, escaping would corrupt content
		exit;
	}

	/*
	 * ------------------------------------------------------------------
	 * Auto-discovery Link Tag
	 * ------------------------------------------------------------------
	 */

	/**
	 * Print a rel="alternate" link to the Markdown version in the page head.
	 */
	public function add_markdown_discovery_link(): void {
		$settings = self::get_settings();
		if ( empty( $settings['enable_discovery_link'] ) ) {
			return;
		}

		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		if ( ! in_array( $post->post_type, self::enabled_post_types(), true ) ) {
			return;
		}

		if ( get_post_meta( $post->ID, '_serve_md_disabled', true ) ) {
			return;
		}

		if ( $this->is_excluded( $post ) ) {
			return;
		}

		if ( post_password_required( $post ) ) {
			return;
		}

		$md_url = self::get_markdown_url( $post );

		printf(
			'<link rel="alternate" type="text/markdown" href="%s" title="%s (Markdown)" />' . "\n",
			esc_url( $md_url ),
			esc_attr( get_the_title( $post ) )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Public helpers used by Metabox
	 * ------------------------------------------------------------------
	 */

	/**
	 * Get enabled post types from settings.
	 */
	public static function enabled_post_types(): array {
		$settings = self::get_settings();
		return $settings['post_types'] ?? array( 'post', 'page' );
	}

	/**
	 * Build the .md URL for a given post.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function get_markdown_url( WP_Post $post ): string {
		$permalink = get_permalink( $post );

		if ( str_ends_with( $permalink, '/' ) ) {
			return rtrim( $permalink, '/' ) . '.md';
		}

		return $permalink . '.md';
	}

	/*
	 * ------------------------------------------------------------------
	 * Settings helper
	 * ------------------------------------------------------------------
	 */

	/**
	 * Get plugin settings merged over the defaults, cached per request.
	 */
	public static function get_settings(): array {
		static $cache = null;
		if ( null === $cache ) {
			$cache = wp_parse_args(
				get_option( 'serve_md_settings', array() ),
				Serve_MD_Admin::default_settings()
			);
		}
		return $cache;
	}

	/*
	 * ------------------------------------------------------------------
	 * Exclusion checks
	 * ------------------------------------------------------------------
	 */

	/**
	 * Whether the post is excluded by ID, category, or tag settings.
	 *
	 * @param WP_Post $post Post object.
	 */
	private function is_excluded( WP_Post $post ): bool {
		$settings = self::get_settings();

		// Category exclusion.
		if ( ! empty( $settings['exclude_categories'] ) ) {
			$post_cats = wp_get_post_categories( $post->ID );
			if ( array_intersect( $post_cats, $settings['exclude_categories'] ) ) {
				return true;
			}
		}

		// Tag exclusion.
		if ( ! empty( $settings['exclude_tags'] ) ) {
			$post_tags = wp_get_post_tags( $post->ID, array( 'fields' => 'ids' ) );
			if ( array_intersect( $post_tags, $settings['exclude_tags'] ) ) {
				return true;
			}
		}

		return false;
	}

	/*
	 * ------------------------------------------------------------------
	 * Accept header check
	 * ------------------------------------------------------------------
	 */

	/**
	 * Whether the request Accept header prefers text/markdown.
	 */
	private function accepts_markdown(): bool {
		$accept = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ?? '' ) );
		if ( '' === $accept ) {
			return false;
		}

		foreach ( explode( ',', $accept ) as $range ) {
			$parts      = explode( ';', $range );
			$media_type = strtolower( trim( $parts[0] ) );

			if ( 'text/markdown' !== $media_type ) {
				continue;
			}

			// Check for explicit q=0 rejection.
			for ( $i = 1, $len = count( $parts ); $i < $len; $i++ ) {
				$param = strtolower( trim( $parts[ $i ] ) );
				if ( preg_match( '/^q\s*=\s*0(\.0{0,3})?$/', $param ) ) {
					return false;
				}
			}

			return true;
		}

		return false;
	}

	/*
	 * ------------------------------------------------------------------
	 * Markdown conversion
	 * ------------------------------------------------------------------
	 */

	/**
	 * Render a post as frontmatter plus Markdown body.
	 *
	 * @param WP_Post $post Post object.
	 */
	private function post_to_markdown( WP_Post $post ): string {
		$frontmatter = $this->build_frontmatter( $post );
		$body        = $this->html_to_markdown( $post );

		return $frontmatter . $body . "\n";
	}

	/**
	 * Build YAML frontmatter from settings-driven field list.
	 *
	 * @param WP_Post $post Post object.
	 */
	private function build_frontmatter( WP_Post $post ): string {
		$s    = self::get_settings();
		$meta = array();

		if ( ! empty( $s['fm_url'] ) ) {
			$meta['url'] = get_permalink( $post );
		}

		if ( ! empty( $s['fm_title'] ) ) {
			$meta['title'] = get_the_title( $post );
		}

		if ( ! empty( $s['fm_author'] ) ) {
			$author = get_userdata( $post->post_author );
			if ( $author ) {
				$meta['author'] = array(
					'name' => $author->display_name,
					'url'  => get_author_posts_url( $author->ID ),
				);
			}
		}

		if ( ! empty( $s['fm_date'] ) ) {
			$meta['date'] = get_the_date( 'c', $post );
		}

		if ( ! empty( $s['fm_modified'] ) ) {
			$meta['modified'] = get_the_modified_date( 'c', $post );
		}

		if ( ! empty( $s['fm_type'] ) ) {
			$meta['type'] = $post->post_type;
		}

		if ( ! empty( $s['fm_summary'] ) && has_excerpt( $post ) ) {
			$meta['summary'] = wp_strip_all_tags( get_the_excerpt( $post ) );
		}

		if ( ! empty( $s['fm_categories'] ) ) {
			$cats = wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) );
			if ( ! empty( $cats ) ) {
				$meta['categories'] = array_values( $cats );
			}
		}

		if ( ! empty( $s['fm_tags'] ) ) {
			$tags = wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) );
			if ( ! empty( $tags ) ) {
				$meta['tags'] = array_values( $tags );
			}
		}

		if ( ! empty( $s['fm_image'] ) ) {
			$thumb = get_post_thumbnail_id( $post );
			if ( $thumb ) {
				$meta['image'] = wp_get_attachment_url( $thumb );
			}
		}

		if ( ! empty( $s['fm_published'] ) ) {
			$meta['published'] = 'publish' === $post->post_status;
		}

		// Custom static fields.
		if ( ! empty( $s['custom_fields'] ) ) {
			$lines = array_filter( array_map( 'trim', explode( "\n", $s['custom_fields'] ) ) );
			foreach ( $lines as $line ) {
				$parts = explode( ':', $line, 2 );
				if ( count( $parts ) === 2 ) {
					$meta[ trim( $parts[0] ) ] = trim( $parts[1] );
				}
			}
		}

		// Post meta keys.
		if ( ! empty( $s['meta_keys'] ) ) {
			$keys = array_filter( array_map( 'trim', explode( "\n", $s['meta_keys'] ) ) );
			foreach ( $keys as $mk ) {
				$val = get_post_meta( $post->ID, $mk, true );
				if ( '' !== $val && false !== $val ) {
					$meta[ $mk ] = $val;
				}
			}
		}

		if ( empty( $meta ) ) {
			return '';
		}

		return "---\n" . $this->array_to_yaml( $meta ) . "---\n\n";
	}

	/*
	 * ------------------------------------------------------------------
	 * YAML serializer
	 * ------------------------------------------------------------------
	 */

	/**
	 * Serialize an array to YAML.
	 *
	 * @param array $data   Data to serialize.
	 * @param int   $indent Indent level.
	 */
	private function array_to_yaml( array $data, int $indent = 0 ): string {
		$yaml   = '';
		$prefix = str_repeat( '  ', $indent );

		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) && ! array_is_list( $value ) ) {
				$yaml .= $prefix . $this->yaml_key( $key ) . ":\n";
				$yaml .= $this->array_to_yaml( $value, $indent + 1 );
			} elseif ( is_array( $value ) ) {
				$yaml .= $prefix . $this->yaml_key( $key ) . ":\n";
				foreach ( $value as $item ) {
					$yaml .= $prefix . '  - ' . $this->yaml_value( $item ) . "\n";
				}
			} else {
				$yaml .= $prefix . $this->yaml_key( $key ) . ': ' . $this->yaml_value( $value ) . "\n";
			}
		}

		return $yaml;
	}

	/**
	 * Format a YAML key.
	 *
	 * @param string $key Key name.
	 */
	private function yaml_key( string $key ): string {
		return $key;
	}

	/**
	 * Format a scalar as a YAML value, quoting when needed.
	 *
	 * @param mixed $value Value to format.
	 */
	private function yaml_value( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_null( $value ) ) {
			return 'null';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		if ( preg_match( '/[:#\[\]{}|>*&!%@`,\n]/', (string) $value ) || '' === $value ) {
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}
		return (string) $value;
	}

	/*
	 * ------------------------------------------------------------------
	 * HTML → Markdown converter
	 * ------------------------------------------------------------------
	 */

	/**
	 * Convert the post content HTML to Markdown.
	 *
	 * @param WP_Post $post Post object.
	 */
	private function html_to_markdown( WP_Post $post ): string {
		// Jetpack appends share buttons, likes, and related posts to the_content; they are page chrome, not content.
		$chrome_filters = array( 'sharing_show', 'wpl_is_likes_visible', 'jetpack_relatedposts_filter_enabled_for_request' );
		foreach ( $chrome_filters as $chrome_filter ) {
			add_filter( $chrome_filter, '__return_false', 99 );
		}

		$html = apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Calling WP core filter, not registering one

		foreach ( $chrome_filters as $chrome_filter ) {
			remove_filter( $chrome_filter, '__return_false', 99 );
		}

		$html = trim( $html );

		if ( empty( $html ) ) {
			return '';
		}

		$pre_blocks = array();
		$md         = $this->normalize_block_markup( $html, $pre_blocks );

		// Preserve <pre><code> blocks.
		$md = preg_replace_callback(
			'/<pre[^>]*><code[^>]*>(.*?)<\/code><\/pre>/si',
			function ( $m ) use ( &$pre_blocks ) {
				$key                = '%%PREBLOCK_' . count( $pre_blocks ) . '%%';
				$pre_blocks[ $key ] = "\n```\n" . html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) . "\n```\n";
				return $key;
			},
			$md
		);

		$md = preg_replace_callback(
			'/<pre[^>]*>(.*?)<\/pre>/si',
			function ( $m ) use ( &$pre_blocks ) {
				$key                = '%%PREBLOCK_' . count( $pre_blocks ) . '%%';
				$code               = preg_replace( '/<br[^>]*\/?>/si', "\n", $m[1] );
				$pre_blocks[ $key ] = "\n```\n" . html_entity_decode( wp_strip_all_tags( $code ), ENT_QUOTES, 'UTF-8' ) . "\n```\n";
				return $key;
			},
			$md
		);

		// Inline code.
		$md = preg_replace( '/<code[^>]*>(.*?)<\/code>/si', '`$1`', $md );

		// Headings.
		for ( $i = 6; $i >= 1; $i-- ) {
			$hashes = str_repeat( '#', $i );
			$md     = preg_replace( '/<h' . $i . '[^>]*>(.*?)<\/h' . $i . '>/si', "\n" . $hashes . ' $1' . "\n", $md );
		}

		// Images.
		$md = preg_replace( '/<img[^>]+alt=["\']([^"\']*)["\'][^>]+src=["\']([^"\']*)["\'][^>]*\/?>/si', '![$1]($2)', $md );
		$md = preg_replace( '/<img[^>]+src=["\']([^"\']*)["\'][^>]+alt=["\']([^"\']*)["\'][^>]*\/?>/si', '![$2]($1)', $md );
		$md = preg_replace( '/<img[^>]+src=["\']([^"\']*)["\'][^>]*\/?>/si', '![]($1)', $md );

		// Links.
		$md = preg_replace( '/<a[^>]+href=["\']([^"\']*)["\'][^>]*>(.*?)<\/a>/si', '[$2]($1)', $md );

		// Bold.
		$md = preg_replace( '/<(strong|b)>(.*?)<\/\1>/si', '**$2**', $md );

		// Italic.
		$md = preg_replace( '/<(em|i)>(.*?)<\/\1>/si', '*$2*', $md );

		// Strikethrough.
		$md = preg_replace( '/<(del|s|strike)>(.*?)<\/\1>/si', '~~$2~~', $md );

		// Blockquotes.
		$md = preg_replace_callback(
			'/<blockquote[^>]*>(.*?)<\/blockquote>/si',
			function ( $m ) {
				$inner = $m[1];
				$inner = preg_replace( '/<cite[^>]*>(.*?)<\/cite>/si', "\n\n— \$1\n\n", $inner );
				$inner = preg_replace( '/<\/p>/si', "\n\n", $inner );
				$inner = preg_replace( '/<br[^>]*\/?>/si', "\n", $inner );
				$inner = trim( wp_strip_all_tags( $inner ) );
				$inner = preg_replace( '/\n{3,}/', "\n\n", $inner );
				$lines = array_map(
					fn( $l ) => trim( $l ) === '' ? '>' : '> ' . trim( $l ),
					explode( "\n", $inner )
				);
				return "\n\n" . implode( "\n", $lines ) . "\n\n";
			},
			$md
		);

		// Lists.
		$list_pattern = '/<(ul|ol)\b([^>]*)>((?:(?!<(?:ul|ol)\b).)*?)<\/\1>/si';
		while ( preg_match( $list_pattern, $md ) ) {
			$md = preg_replace_callback( $list_pattern, array( $this, 'convert_html_list' ), $md );
		}

		// Horizontal rules.
		$md = preg_replace( '/<hr[^>]*\/?>/si', "\n---\n", $md );

		// Paragraphs.
		$md = preg_replace( '/<p[^>]*>(.*?)<\/p>/si', "\n" . '$1' . "\n", $md );

		// Line breaks.
		$md = preg_replace( '/<br[^>]*\/?>/si', "  \n", $md );

		// Figure / figcaption.
		$md = preg_replace( '/<\/?figure[^>]*>/si', "\n", $md );
		$md = preg_replace( '/<figcaption[^>]*>(.*?)<\/figcaption>/si', "\n\n" . '*$1*' . "\n\n", $md );

		// Tables — basic support for simple WordPress tables.
		$md = preg_replace_callback( '/<table[^>]*>(.*?)<\/table>/si', array( $this, 'convert_html_table' ), $md );

		// Strip remaining HTML.
		$md = wp_strip_all_tags( $md );

		// Decode entities.
		$md = html_entity_decode( $md, ENT_QUOTES, 'UTF-8' );

		// Blank out whitespace-only lines left by removed markup.
		$md = preg_replace( '/^[ \t]+$/m', '', $md );

		// Restore pre blocks.
		foreach ( $pre_blocks as $key => $block ) {
			$md = str_replace( $key, $block, $md );
		}

		// Collapse excessive blank lines.
		$md = preg_replace( '/\n{3,}/', "\n\n", $md );

		return '# ' . get_the_title( $post ) . "\n\n" . trim( $md ) . "\n";
	}

	/**
	 * Rewrite block-specific markup into plain HTML the generic rules handle:
	 * drops UI chrome (icons, toggles, tab bars, download buttons) and keeps
	 * the content each block carries.
	 *
	 * @param string $html       Rendered post content.
	 * @param array  $pre_blocks Placeholder store for verbatim output, by reference.
	 */
	private function normalize_block_markup( string $html, array &$pre_blocks ): string {
		// Decorative markup: inline SVG icons, PDF preview objects, aria-hidden glyphs.
		$html = preg_replace( '/<svg\b.*?<\/svg>/si', '', $html );
		$html = preg_replace( '/<object\b.*?<\/object>/si', '', $html );
		$html = preg_replace( '/<span\b[^>]*aria-hidden=["\']true["\'][^>]*>.*?<\/span>/si', '', $html );

		// File block: the download button repeats the file link.
		$html = preg_replace( '/<a\b[^>]*class=["\'][^"\']*wp-block-file__button[^"\']*["\'][^>]*>.*?<\/a>/si', '', $html );

		// Details block: summary becomes a bold lead paragraph.
		$html = preg_replace( '/<summary[^>]*>(.*?)<\/summary>/si', '<p><strong>$1</strong></p>', $html );

		// Tabs block: label each panel with its tab, then drop the tab bar.
		if ( preg_match_all( '/<button\b[^>]*\baria-controls=["\']([^"\']+)["\'][^>]*\brole=["\']tab["\'][^>]*>(.*?)<\/button>/si', $html, $tabs, PREG_SET_ORDER ) ) {
			foreach ( $tabs as $tab ) {
				$html = preg_replace(
					'/(<section\b[^>]*\bid=["\']' . preg_quote( $tab[1], '/' ) . '["\'][^>]*>)/si',
					'$1<p><strong>' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $tab[2] ) . '</strong></p>',
					$html,
					1
				);
			}
			$html = preg_replace( '/<div\b[^>]*role=["\']tablist["\'][^>]*>.*?<\/div>/si', '', $html );
		}

		// Playlist tracks: "Title — Artist (length)".
		$html = preg_replace_callback(
			'/<li class="wp-block-playlist-track">(.*?)<\/li>/si',
			function ( $m ) {
				$part   = function ( $name ) use ( $m ) {
					if ( ! preg_match( '/<span class="wp-block-playlist-track__' . $name . '">(.*?)<\/span>(?=<span|<\/span>|<\/button>)/si', $m[1], $p ) ) {
						return '';
					}
					return trim( wp_strip_all_tags( preg_replace( '/<span class="screen-reader-text">.*?<\/span>/si', '', $p[1] ) ) );
				};
				$line   = implode( ' — ', array_filter( array( $part( 'title' ), $part( 'artist' ) ) ) );
				$length = $part( 'length' );
				return '<li>' . $line . ( '' !== $length ? ' (' . $length . ')' : '' ) . '</li>';
			},
			$html
		);

		// Math block and inline math: prefer the TeX annotation.
		$html = preg_replace_callback(
			'/<math\b([^>]*)>(.*?)<\/math>/si',
			function ( $m ) use ( &$pre_blocks ) {
				$block = (bool) preg_match( '/display=["\']block["\']/i', $m[1] );
				if ( preg_match( '/<annotation[^>]*encoding=["\']application\/x-tex["\'][^>]*>(.*?)<\/annotation>/si', $m[2], $tex ) ) {
					$tex = trim( html_entity_decode( $tex[1], ENT_QUOTES, 'UTF-8' ) );
					$out = $block ? "\n\n$$\n" . $tex . "\n$$\n\n" : '$' . $tex . '$';
				} else {
					$out = trim( html_entity_decode( wp_strip_all_tags( $m[2] ), ENT_QUOTES, 'UTF-8' ) );
				}
				$key                = '%%PREBLOCK_' . count( $pre_blocks ) . '%%';
				$pre_blocks[ $key ] = $out;
				return $key;
			},
			$html
		);

		// Audio and video: link to the media file.
		$html = preg_replace_callback(
			'/<(audio|video)\b([^>]*)>(.*?)<\/\1>/si',
			function ( $m ) {
				if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $m[2] . $m[3], $src ) ) {
					return '';
				}
				return '<p><a href="' . $src[1] . '">' . ( 'audio' === strtolower( $m[1] ) ? 'Audio' : 'Video' ) . '</a></p>';
			},
			$html
		);

		// Embeds and other iframes: link to the source with its title.
		$html = preg_replace_callback(
			'/<iframe\b([^>]*)>.*?<\/iframe>/si',
			function ( $m ) {
				if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $m[1], $src ) ) {
					return '';
				}
				$title = preg_match( '/\btitle=["\']([^"\']+)["\']/i', $m[1], $t ) ? $t[1] : 'Embedded content';
				return '<p><a href="' . $src[1] . '">' . $title . '</a></p>';
			},
			$html
		);

		// Verse block: keep line breaks as Markdown hard breaks, not a code block.
		return preg_replace_callback(
			'/<pre\b[^>]*class=["\'][^"\']*wp-block-verse[^"\']*["\'][^>]*>(.*?)<\/pre>/si',
			fn( $m ) => '<p>' . preg_replace( '/\r?\n/', '<br>', trim( $m[1] ) ) . '</p>',
			$html
		);
	}

	/**
	 * Convert one HTML list (with no nested list tags left inside) to Markdown.
	 * Ordered lists honor the start attribute; continuation lines are indented
	 * under the marker so nested lists render correctly.
	 *
	 * @param array $parts Regex match: tag name, attributes, inner HTML.
	 */
	private function convert_html_list( array $parts ): string {
		$ordered = strtolower( $parts[1] ) === 'ol';
		$number  = 1;

		if ( $ordered && preg_match( '/\bstart=["\']?(-?\d+)/i', $parts[2], $start ) ) {
			$number = (int) $start[1];
		}

		preg_match_all( '/<li\b[^>]*>(.*?)<\/li>/si', $parts[3], $items );

		$out = array();
		foreach ( $items[1] as $item ) {
			$marker = $ordered ? ( $number++ ) . '. ' : '- ';
			$pad    = str_repeat( ' ', strlen( $marker ) );
			$lines  = explode( "\n", preg_replace( '/\n\s*\n/', "\n", trim( $item ) ) );
			$first  = array_shift( $lines );
			$rest   = array_map( fn( $l ) => trim( $l ) === '' ? '' : $pad . $l, $lines );
			$out[]  = rtrim( implode( "\n", array_merge( array( $marker . trim( $first ) ), $rest ) ) );
		}

		return "\n\n" . implode( "\n", $out ) . "\n\n";
	}

	/**
	 * Convert an HTML table to a Markdown table.
	 *
	 * @param array $parts Regex match: full table HTML and inner HTML.
	 */
	private function convert_html_table( array $parts ): string {
		$html = $parts[1];
		$rows = array();

		preg_match_all( '/<tr[^>]*>(.*?)<\/tr>/si', $html, $tr_matches );

		foreach ( $tr_matches[1] as $tr ) {
			$cells = array();
			preg_match_all( '/<(?:td|th)[^>]*>(.*?)<\/(?:td|th)>/si', $tr, $td_matches );
			foreach ( $td_matches[1] as $cell ) {
				$cells[] = trim( wp_strip_all_tags( $cell ) );
			}
			$rows[] = $cells;
		}

		if ( empty( $rows ) ) {
			return $parts[0];
		}

		$md = "\n";
		foreach ( $rows as $i => $cells ) {
			$md .= '| ' . implode( ' | ', $cells ) . " |\n";
			if ( 0 === $i ) {
				$md .= '| ' . implode( ' | ', array_fill( 0, count( $cells ), '---' ) ) . " |\n";
			}
		}

		return $md . "\n";
	}
}
