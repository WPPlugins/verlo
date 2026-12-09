<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Creates or updates the WordPress post for one article. The same article always maps to the same post (tracked by
 * the _verlo_article_id meta), so an update changes that post and never creates a second one, and a repeat of the
 * same delivery (same idempotency key) changes nothing at all.
 */
class Verlo_Publisher {

	/**
	 * @param array  $payload          The delivery body from Verlo (already signature-checked by the caller).
	 * @param string $idempotency_key  Stable across retries of the same version and mode.
	 * @return array|WP_Error          array( 'external_id' => string, 'url' => string, 'status' => string )
	 */
	public static function publish( $payload, $idempotency_key = '' ) {
		$a    = isset( $payload['article'] ) && is_array( $payload['article'] ) ? $payload['article'] : null;
		$dest = isset( $payload['destination'] ) && is_array( $payload['destination'] ) ? $payload['destination'] : array();
		if ( ! $a || empty( $a['id'] ) || empty( $a['title'] ) || ! isset( $a['content_html'] ) ) {
			return new WP_Error( 'verlo_bad_payload', 'The article was incomplete.' );
		}
		$article_id = sanitize_text_field( (string) $a['id'] );
		$mode       = isset( $dest['post_mode'] ) && 'publish' === $dest['post_mode'] ? 'publish' : 'draft';

		$post_id = self::find_post( $article_id, isset( $a['external_id'] ) ? $a['external_id'] : '' );

		// The same delivery again (a retry after a lost answer): report the existing post, change nothing.
		if ( $post_id && '' !== $idempotency_key && get_post_meta( $post_id, '_verlo_last_key', true ) === $idempotency_key ) {
			return self::result( $post_id );
		}

		$title   = sanitize_text_field( (string) $a['title'] );
		$excerpt = sanitize_textarea_field( isset( $a['excerpt'] ) ? (string) $a['excerpt'] : '' );
		$content = self::build_content( (string) $a['content_html'] );
		$faq     = Verlo_Faq_Schema::build_json( wp_kses_post( (string) $a['content_html'] ) );

		$postarr = array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $excerpt,
			'post_type'    => 'post',
		);

		if ( $post_id ) {
			$postarr['ID'] = $post_id; // an update keeps the post's status and address
			$id = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$postarr['post_status'] = $mode;
			$postarr['post_author'] = self::author_id();
			$slug = isset( $a['slug'] ) ? sanitize_title( (string) $a['slug'] ) : '';
			if ( '' !== $slug ) { $postarr['post_name'] = $slug; }
			$id = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $id ) ) { return $id; }
		$id = (int) $id;
		if ( ! $id ) { return new WP_Error( 'verlo_save_failed', 'WordPress could not save the post.' ); }

		// FAQ structured data lives in meta and is printed in the page head (see Verlo_Faq_Schema::output).
		if ( '' !== $faq ) {
			update_post_meta( $id, Verlo_Faq_Schema::META_KEY, wp_slash( $faq ) );
		} else {
			delete_post_meta( $id, Verlo_Faq_Schema::META_KEY );
		}
		update_post_meta( $id, '_verlo_article_id', $article_id );
		update_post_meta( $id, '_verlo_version', isset( $a['version'] ) ? (int) $a['version'] : 0 );
		if ( '' !== $idempotency_key ) { update_post_meta( $id, '_verlo_last_key', $idempotency_key ); }

		self::apply_seo_meta( $id, $title, isset( $a['meta_description'] ) ? (string) $a['meta_description'] : '', isset( $a['focus_keyword'] ) ? (string) $a['focus_keyword'] : '' );

		if ( ! empty( $a['image'] ) && is_array( $a['image'] ) ) {
			self::set_featured_image( $id, $a['image'], $title );
		}

		// The article's own category (from the plan) is tried first, then a site-wide setting. Only categories that
		// already exist on the site are used, unless the owner has allowed Verlo to create new ones.
		$names = array();
		if ( ! empty( $a['category'] ) && is_string( $a['category'] ) ) { $names[] = $a['category']; }
		if ( ! empty( $dest['config']['category'] ) && is_string( $dest['config']['category'] ) ) { $names[] = $dest['config']['category']; }
		if ( $names ) { self::apply_category( $id, $names, ! empty( $a['category_create'] ), ! empty( $a['category_replace'] ) ); }

		return self::result( $id );
	}

	/**
	 * Adds the hero image to the media library and makes it the featured image, with its alt text and credit. Only
	 * Pexels photo addresses are accepted, over https, so a delivery cannot make this site fetch an arbitrary URL.
	 * A failure here never stops the article from being published; the post just has no image.
	 */
	protected static function set_featured_image( $post_id, $image, $title ) {
		$url = isset( $image['url'] ) ? (string) $image['url'] : '';
		if ( ! preg_match( '#^https://images\.pexels\.com/photos/\d+/[A-Za-z0-9._%/\-]+(\?[A-Za-z0-9=&._%\-]*)?$#', $url ) ) { return; }
		$alt    = sanitize_text_field( isset( $image['alt'] ) ? (string) $image['alt'] : $title );
		$credit = sanitize_text_field( isset( $image['credit'] ) ? (string) $image['credit'] : 'Photo from Pexels' );

		// Same image already attached to this post: nothing to do (updates must not pile up copies).
		if ( get_post_meta( $post_id, '_verlo_image_url', true ) === $url && has_post_thumbnail( $post_id ) ) { return; }

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( $url, 20 );
		if ( is_wp_error( $tmp ) ) { return; }
		$name = sanitize_file_name( wp_basename( wp_parse_url( $url, PHP_URL_PATH ) ) );
		if ( '' === $name || ! preg_match( '/\.(jpe?g|png|webp)$/i', $name ) ) { $name = 'verlo-' . $post_id . '.jpeg'; }
		$check = wp_check_filetype_and_ext( $tmp, $name );
		if ( empty( $check['type'] ) || 0 !== strpos( $check['type'], 'image/' ) ) { wp_delete_file( $tmp ); return; }

		$att = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), $post_id, $alt );
		if ( is_wp_error( $att ) ) { wp_delete_file( $tmp ); return; }
		update_post_meta( $att, '_wp_attachment_image_alt', $alt );
		wp_update_post( array( 'ID' => $att, 'post_excerpt' => $credit ) ); // shown as the caption
		set_post_thumbnail( $post_id, $att );
		update_post_meta( $post_id, '_verlo_image_url', $url );
	}

	protected static function result( $post_id ) {
		return array(
			'external_id' => (string) $post_id,
			'url'         => get_permalink( $post_id ),
			'status'      => get_post_status( $post_id ),
		);
	}

	protected static function find_post( $article_id, $external_id ) {
		$ids = get_posts( array(
			'post_type'        => 'post',
			'post_status'      => 'any',
			'numberposts'      => 1,
			'fields'           => 'ids',
			'meta_key'         => '_verlo_article_id',
			'meta_value'       => $article_id,
		) );
		if ( $ids ) { return (int) $ids[0]; }
		// Fall back to the id we gave Verlo before, but only if it really is one of ours (and not trashed).
		if ( $external_id && ctype_digit( (string) $external_id ) ) {
			$p = get_post( (int) $external_id );
			if ( $p && 'trash' !== $p->post_status && get_post_meta( $p->ID, '_verlo_article_id', true ) ) { return (int) $p->ID; }
		}
		return 0;
	}

	/** Blocks for the editor. Content is cleaned even though Verlo already did. */
	protected static function build_content( $html ) {
		return Verlo_Blocks::to_blocks( wp_kses_post( $html ) );
	}

	protected static function author_id() {
		$users = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID' ) );
		return $users ? (int) $users[0] : 1;
	}

	/**
	 * Files the post under the first of these categories that already exists on the site (matched on name or
	 * address, ignoring case and spacing). A site's categories belong to its owner, who has menus and layouts built
	 * on them, so a missing one is created ONLY when Verlo says the owner allowed it ($create, decided in the Verlo
	 * dashboard); otherwise the post is left where it is and the wanted name is remembered as a suggestion the owner
	 * can approve here.
	 * A post already in a category other than the WordPress default (moved by the owner, or filed by an earlier
	 * delivery) is never moved, unless $replace: the customer chose a different category in Verlo and pressed "Send
	 * update", so this delivery says so explicitly. Even then a category that does not exist is not invented.
	 */
	protected static function apply_category( $post_id, $names, $create = false, $replace = false ) {
		$current = wp_get_post_categories( $post_id );
		$default = (int) get_option( 'default_category' );
		$other   = array_filter( $current, function ( $cid ) use ( $default ) { return (int) $cid !== $default; } );
		if ( $other && ! $replace ) { return; }

		$wanted = '';
		foreach ( $names as $i => $name ) {
			$name = trim( sanitize_text_field( $name ) );
			if ( '' === $name ) { continue; }
			if ( '' === $wanted ) { $wanted = $name; }
			$term_id = self::find_category( $name );
			// The plan's own category is missing and the delivery says the owner allows new ones: create it.
			if ( ! $term_id && $name === $wanted && $create ) {
				$term = wp_insert_term( $name, 'category' );
				if ( ! is_wp_error( $term ) ) { $term_id = (int) $term['term_id']; }
			}
			if ( $term_id ) {
				wp_set_post_categories( $post_id, array( $term_id ) );
				if ( $name === $wanted ) {
					delete_post_meta( $post_id, '_verlo_category_suggested' );
					delete_post_meta( $post_id, '_verlo_category_fallback' );
				} else {
					// Filed under the site-wide fallback because the plan's own category is missing: keep the wish.
					update_post_meta( $post_id, '_verlo_category_suggested', $wanted );
					update_post_meta( $post_id, '_verlo_category_fallback', 1 );
				}
				return;
			}
		}
		if ( '' === $wanted ) { return; }
		if ( $replace && $other ) { return; } // keep where it is; there is nothing on the site to move it to
		update_post_meta( $post_id, '_verlo_category_suggested', $wanted );
	}

	/** Categories Verlo's plan wanted but the site does not have: name => array of post ids waiting for it. */
	public static function category_suggestions() {
		$ids = get_posts( array(
			'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids',
			'meta_key' => '_verlo_category_suggested'
		) );
		$out = array();
		foreach ( $ids as $pid ) {
			$name = (string) get_post_meta( $pid, '_verlo_category_suggested', true );
			if ( '' !== $name ) { $out[ $name ][] = (int) $pid; }
		}
		return $out;
	}

	/** The owner approved these names: create each (or reuse one that has appeared) and file the waiting posts. Returns the number of posts filed. */
	public static function approve_category_suggestions( $approved ) {
		$filed   = 0;
		$default = (int) get_option( 'default_category' );
		foreach ( self::category_suggestions() as $name => $post_ids ) {
			if ( ! in_array( $name, $approved, true ) ) { continue; }
			$term_id = self::find_category( $name );
			if ( ! $term_id ) {
				$term = wp_insert_term( $name, 'category' );
				if ( is_wp_error( $term ) ) { continue; }
				$term_id = (int) $term['term_id'];
			}
			foreach ( $post_ids as $pid ) {
				$cats = array_filter( wp_get_post_categories( $pid ), function ( $cid ) use ( $default ) { return (int) $cid !== $default; } );
				// Only posts Verlo itself left in the default or in a fallback category are moved, never one the owner filed.
				if ( ! $cats || get_post_meta( $pid, '_verlo_category_fallback', true ) ) { wp_set_post_categories( $pid, array( $term_id ) ); $filed++; }
				delete_post_meta( $pid, '_verlo_category_suggested' );
				delete_post_meta( $pid, '_verlo_category_fallback' );
			}
		}
		return $filed;
	}

	protected static function find_category( $name ) {
		$want = strtolower( preg_replace( '/\s+/', ' ', $name ) );
		$slug = sanitize_title( $name );
		$cats = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false ) );
		if ( is_wp_error( $cats ) ) { return 0; }
		foreach ( $cats as $c ) {
			if ( strtolower( preg_replace( '/\s+/', ' ', trim( $c->name ) ) ) === $want ) { return (int) $c->term_id; }
		}
		foreach ( $cats as $c ) {
			if ( $c->slug === $slug ) { return (int) $c->term_id; }
		}
		return 0;
	}

	/** SEO title, description and focus keyword for whichever SEO plugin is active (detected, not assumed). */
	protected static function apply_seo_meta( $post_id, $title, $meta_desc, $keyword ) {
		$seo_title = Verlo_Blocks::clamp_text( $title, 60 );
		$meta_desc = Verlo_Blocks::clamp_text( $meta_desc, 155 );
		$keyword   = sanitize_text_field( $keyword );

		if ( defined( 'WPSEO_VERSION' ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_title', $seo_title );
			update_post_meta( $post_id, '_yoast_wpseo_metadesc', $meta_desc );
			update_post_meta( $post_id, '_yoast_wpseo_focuskw', $keyword );
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			update_post_meta( $post_id, 'rank_math_title', $seo_title );
			update_post_meta( $post_id, 'rank_math_description', $meta_desc );
			update_post_meta( $post_id, 'rank_math_focus_keyword', $keyword );
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			update_post_meta( $post_id, '_seopress_titles_title', $seo_title );
			update_post_meta( $post_id, '_seopress_titles_desc', $meta_desc );
			update_post_meta( $post_id, '_seopress_analysis_target_kw', $keyword );
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) || class_exists( 'The_SEO_Framework\Load' ) ) {
			update_post_meta( $post_id, '_genesis_title', $seo_title );
			update_post_meta( $post_id, '_genesis_description', $meta_desc );
		}
	}
}
