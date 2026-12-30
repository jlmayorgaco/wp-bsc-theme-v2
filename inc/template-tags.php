<?php
/**
 * Custom template tags for this theme
 *
 * Eventually, some of the functionality here could be replaced by core features.
 *
 * @package BSC2
 */

if ( ! function_exists( 'bsc_2_0_posted_on' ) ) :
	/**
	 * Prints HTML with meta information for the current post-date/time.
	 */
	function bsc_2_0_posted_on() {
		$time_string = '<time class="entry-date published updated" datetime="%1$s">%2$s</time>';
		if ( get_the_time( 'U' ) !== get_the_modified_time( 'U' ) ) {
			$time_string = '<time class="entry-date published" datetime="%1$s">%2$s</time><time class="updated" datetime="%3$s">%4$s</time>';
		}

		$time_string = sprintf(
			$time_string,
			esc_attr( get_the_date( DATE_W3C ) ),
			esc_html( get_the_date() ),
			esc_attr( get_the_modified_date( DATE_W3C ) ),
			esc_html( get_the_modified_date() )
		);

		$posted_on = sprintf(
			/* translators: %s: post date. */
			esc_html_x( 'Posted on %s', 'post date', 'bsc-2-0' ),
			'<a href="' . esc_url( get_permalink() ) . '" rel="bookmark">' . $time_string . '</a>'
		);

		echo '<span class="posted-on">' . $posted_on . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
endif;

if ( ! function_exists( 'bsc_available_category_links' ) ) :
	/**
	 * Top-level product categories that have at least one product that can be bought.
	 *
	 * Used by empty states so a dead end always offers somewhere to go. A category whose
	 * products are all sold out is never suggested.
	 *
	 * @return array<int, array{name: string, url: string}>
	 */
	function bsc_available_category_links( int $limit = 4 ): array {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'parent'     => 0,
				'hide_empty' => true,
				'exclude'    => array( (int) get_option( 'default_product_cat', 0 ) ),
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$links = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( count( $links ) >= $limit ) {
				break;
			}
			$url = get_term_link( $term );
			if ( is_string( $url ) && ( ! function_exists( 'bsc_catalog_term_has_sellable_products' ) || bsc_catalog_term_has_sellable_products( (int) $term->term_id ) ) ) {
				$links[] = array(
					'name' => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ),
					'url'  => $url,
				);
			}
		}

		return $links;
	}
endif;

if ( ! function_exists( 'bsc_get_products_empty_state_html' ) ) :
	/**
	 * Returns the shared empty state used by product grids and AJAX filters.
	 */
	function bsc_get_products_empty_state_html( bool $show_button = true, string $reset_url = '' ): string {
		ob_start();
		get_template_part(
			'components/products/empty-state',
			null,
			array(
				'show_button' => $show_button,
				'reset_url'   => $reset_url,
			)
		);

		return trim( (string) ob_get_clean() );
	}
endif;

if ( ! function_exists( 'bsc_render_products_empty_state' ) ) :
	/**
	 * Renders the shared product-grid empty state.
	 */
	function bsc_render_products_empty_state( bool $show_button = true, string $reset_url = '' ): void {
		echo bsc_get_products_empty_state_html( $show_button, $reset_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template values are escaped at their source.
	}
endif;

if ( ! function_exists( 'bsc_2_0_posted_by' ) ) :
	/**
	 * Prints HTML with meta information for the current author.
	 */
	function bsc_2_0_posted_by() {
		$byline = sprintf(
			/* translators: %s: post author. */
			esc_html_x( 'by %s', 'post author', 'bsc-2-0' ),
			'<span class="author vcard"><a class="url fn n" href="' . esc_url( get_author_posts_url( get_the_author_meta( 'ID' ) ) ) . '">' . esc_html( get_the_author() ) . '</a></span>'
		);

		echo '<span class="byline"> ' . $byline . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
endif;

if ( ! function_exists( 'bsc_2_0_entry_footer' ) ) :
	/**
	 * Prints HTML with meta information for the categories, tags and comments.
	 */
	function bsc_2_0_entry_footer() {
		// Hide category and tag text for pages.
		if ( 'post' === get_post_type() ) {
			/* translators: used between list items, there is a space after the comma */
			$categories_list = get_the_category_list( esc_html__( ', ', 'bsc-2-0' ) );
			if ( $categories_list ) {
				/* translators: 1: list of categories. */
				printf( '<span class="cat-links">' . esc_html__( 'Posted in %1$s', 'bsc-2-0' ) . '</span>', $categories_list ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}

			/* translators: used between list items, there is a space after the comma */
			$tags_list = get_the_tag_list( '', esc_html_x( ', ', 'list item separator', 'bsc-2-0' ) );
			if ( $tags_list ) {
				/* translators: 1: list of tags. */
				printf( '<span class="tags-links">' . esc_html__( 'Tagged %1$s', 'bsc-2-0' ) . '</span>', $tags_list ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}

		if ( ! is_single() && ! post_password_required() && ( comments_open() || get_comments_number() ) ) {
			echo '<span class="comments-link">';
			comments_popup_link(
				sprintf(
					wp_kses(
						/* translators: %s: post title */
						__( 'Leave a Comment<span class="screen-reader-text"> on %s</span>', 'bsc-2-0' ),
						array(
							'span' => array(
								'class' => array(),
							),
						)
					),
					wp_kses_post( get_the_title() )
				)
			);
			echo '</span>';
		}

		edit_post_link(
			sprintf(
				wp_kses(
					/* translators: %s: Name of current post. Only visible to screen readers */
					__( 'Edit <span class="screen-reader-text">%s</span>', 'bsc-2-0' ),
					array(
						'span' => array(
							'class' => array(),
						),
					)
				),
				wp_kses_post( get_the_title() )
			),
			'<span class="edit-link">',
			'</span>'
		);
	}
endif;

if ( ! function_exists( 'bsc_2_0_post_thumbnail' ) ) :
	/**
	 * Displays an optional post thumbnail.
	 *
	 * Wraps the post thumbnail in an anchor element on index views, or a div
	 * element when on single views.
	 */
	function bsc_2_0_post_thumbnail() {
		if ( post_password_required() || is_attachment() || ! has_post_thumbnail() ) {
			return;
		}

		if ( is_singular() ) :
			?>

			<div class="post-thumbnail">
				<?php the_post_thumbnail(); ?>
			</div><!-- .post-thumbnail -->

		<?php else : ?>

			<a class="post-thumbnail" href="<?php the_permalink(); ?>" aria-hidden="true" tabindex="-1">
				<?php
					the_post_thumbnail(
						'post-thumbnail',
						array(
							'alt' => the_title_attribute(
								array(
									'echo' => false,
								)
							),
						)
					);
				?>
			</a>

			<?php
		endif; // End is_singular().
	}
endif;

if ( ! function_exists( 'wp_body_open' ) ) :
	/**
	 * Shim for sites older than 5.2.
	 *
	 * @link https://core.trac.wordpress.org/ticket/12563
	 */
	function wp_body_open() {
		do_action( 'wp_body_open' );
	}
endif;
