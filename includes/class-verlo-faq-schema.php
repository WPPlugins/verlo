<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Builds FAQPage JSON-LD from an article's ACTUAL rendered FAQ section, not
 * from the brief's original question list (which can drift from what the
 * model actually wrote). Structured data has to match visible page content;
 * building it from anything else risks a mismatch between what's marked up
 * and what a reader (or Google) actually sees on the page.
 */
class Verlo_Faq_Schema {

	const META_KEY = '_verlo_faq_jsonld';

	const HEALED_OPTION = 'verlo_faq_healed';

	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'output' ), 30 );
		add_action( 'init', array( __CLASS__, 'maybe_heal' ), 20 );
	}

	/**
	 * One-time clean-up after the 2.1.1 change. Articles delivered by 2.1.0 and earlier carry the FAQ schema inside
	 * the post body, where WordPress turned it into visible raw JSON. Once per plugin version this repairs every
	 * post Verlo itself created (never any other post), then records that it ran.
	 */
	public static function maybe_heal() {
		if ( get_option( self::HEALED_OPTION ) === VERLO_VERSION ) { return; }
		self::heal_all();
		update_option( self::HEALED_OPTION, VERLO_VERSION, false );
	}

	public static function heal_all() {
		$ids = get_posts( array(
			'post_type'        => 'post',
			'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'numberposts'      => -1,
			'fields'           => 'ids',
			'meta_key'         => '_verlo_article_id',
		) );
		$healed = 0;
		foreach ( $ids as $id ) {
			if ( self::heal_post( (int) $id ) ) { $healed++; }
		}
		return $healed;
	}

	/**
	 * Removes a leftover FAQ schema block (raw JSON text, or a script that survived) from the post body and stores
	 * the schema as post meta instead, rebuilt from the FAQ section the reader can actually see. Returns true if the
	 * post was changed. Leaves a post alone when there is no such block.
	 */
	public static function heal_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || '' === $post->post_content ) { return false; }
		$removed = 0;
		$clean   = preg_replace_callback(
			'#\s*<!-- wp:html -->(.*?)<!-- /wp:html -->#s',
			function ( $m ) use ( &$removed ) {
				$inner = html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' );
				$inner = str_replace( array( "\u{201C}", "\u{201D}", "\u{2033}" ), '"', $inner );
				if ( preg_match( '/"@type"\s*:\s*"FAQPage"/', $inner ) ) { $removed++; return ''; }
				return $m[0];
			},
			$post->post_content
		);
		if ( ! $removed || null === $clean ) { return false; }
		$clean = trim( $clean );

		$res = wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $clean ) ), true );
		if ( is_wp_error( $res ) || ! $res ) { return false; }
		if ( '' === (string) get_post_meta( $post->ID, self::META_KEY, true ) ) {
			$json = self::build_json( $clean );
			if ( '' !== $json ) { update_post_meta( $post->ID, self::META_KEY, wp_slash( $json ) ); }
		}
		return true;
	}

	/**
	 * Prints the FAQ structured data in the page head. It used to be a <script> block inside the post body, but
	 * WordPress strips scripts from content saved by a request that is not an administrator's (which is exactly how
	 * Verlo delivers), and what was left behind was the raw JSON, shown to readers as text. Stored as post meta and
	 * printed here, nothing can strip it.
	 */
	public static function output() {
		if ( ! is_singular() ) { return; }
		$stored = get_post_meta( get_queried_object_id(), self::META_KEY, true );
		if ( ! is_string( $stored ) || '' === $stored ) { return; }
		$data = json_decode( $stored, true );
		if ( ! is_array( $data ) || empty( $data['mainEntity'] ) || 'FAQPage' !== ( $data['@type'] ?? '' ) ) { return; }
		// JSON_HEX_TAG makes a stray "</script" in an answer harmless.
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- encoded with JSON_HEX_TAG and JSON_HEX_AMP above.
		if ( $json ) { echo "\n<script type=\"application/ld+json\">" . $json . "</script>\n"; }
	}

	/**
	 * Extract Q&A pairs from the FAQ section of clean article HTML (before
	 * to_blocks() runs, so plain <h2>/<h3>/<p> tags rather than Gutenberg
	 * block comments) and return the FAQPage schema as JSON text, or '' if no
	 * FAQ section was found.
	 */
	public static function build_json( $html ) {
		$pairs = self::extract_pairs( $html );
		if ( empty( $pairs ) ) { return ''; }

		$schema = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => array_map(
				function ( $p ) {
					return array(
						'@type'          => 'Question',
						'name'           => $p['question'],
						'acceptedAnswer' => array(
							'@type' => 'Answer',
							'text'  => $p['answer'],
						),
					);
				},
				$pairs
			),
		);

		$json = wp_json_encode( $schema, JSON_UNESCAPED_UNICODE );
		return $json ? $json : '';
	}

	/**
	 * Walk the FAQ H2's siblings, pairing each H3 (question) with the plain
	 * text of the paragraph(s) that follow it (answer), stopping at the next
	 * H2 or the end of the document. Defensive throughout: a missing or
	 * malformed FAQ section (shouldn't happen given the prompt always
	 * includes one, but never assume) just yields an empty array.
	 */
	protected static function extract_pairs( $html ) {
		if ( ! class_exists( 'DOMDocument' ) || '' === trim( (string) $html ) ) { return array(); }

		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();

		$bodies = $dom->getElementsByTagName( 'body' );
		$root   = $bodies->length ? $bodies->item( 0 ) : null;
		if ( ! $root ) { return array(); }

		// Find the FAQ heading among the top-level nodes.
		$nodes = iterator_to_array( $root->childNodes );
		$faq_index = null;
		foreach ( $nodes as $i => $node ) {
			if ( XML_ELEMENT_NODE !== $node->nodeType || 'h2' !== strtolower( $node->nodeName ) ) { continue; }
			$text = strtolower( trim( $node->textContent ) );
			if ( 'faq' === $text || false !== strpos( $text, 'frequently asked questions' ) ) {
				$faq_index = $i;
				break;
			}
		}
		if ( null === $faq_index ) { return array(); }

		$pairs        = array();
		$question     = null;
		$answer_parts = array();

		$flush = function () use ( &$pairs, &$question, &$answer_parts ) {
			if ( null === $question ) { return; }
			$answer = trim( implode( ' ', $answer_parts ) );
			if ( '' !== $answer ) {
				$pairs[] = array( 'question' => $question, 'answer' => $answer );
			}
		};

		for ( $i = $faq_index + 1; $i < count( $nodes ); $i++ ) {
			$node = $nodes[ $i ];
			if ( XML_ELEMENT_NODE !== $node->nodeType ) { continue; }
			$tag = strtolower( $node->nodeName );

			if ( 'h2' === $tag ) { break; } // next section, FAQ block is over

			if ( 'h3' === $tag ) {
				$flush();
				$question     = trim( $node->textContent );
				$answer_parts = array();
				if ( '' === $question ) { $question = null; }
				continue;
			}

			if ( null !== $question && in_array( $tag, array( 'p', 'ul', 'ol' ), true ) ) {
				$text = trim( preg_replace( '/\s+/', ' ', $node->textContent ) );
				if ( '' !== $text ) { $answer_parts[] = $text; }
			}
		}
		$flush();

		return $pairs;
	}
}
