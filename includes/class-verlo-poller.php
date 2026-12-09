<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Pull delivery. Many sites cannot receive calls from outside (firewalls, basic auth, staging, private networks), so
 * this site also asks Verlo every few minutes whether anything is waiting. Everything it receives is checked and
 * published exactly as a pushed article would be, and the result is reported back so Verlo can show it.
 * WordPress runs its schedule when the site gets visits; "Check now" on the settings page does it immediately.
 */
class Verlo_Poller {

	const INTERVAL = 'verlo_five_minutes';
	const LOCK     = 'verlo_poll_lock';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( VERLO_HOOK_POLL, array( __CLASS__, 'run' ) );
		// Self-heal: if the schedule was lost (a migration, a cleaned cron table), put it back.
		if ( Verlo_Settings::is_connected() && ! wp_next_scheduled( VERLO_HOOK_POLL ) ) {
			wp_schedule_event( time() + 60, self::INTERVAL, VERLO_HOOK_POLL );
		}
	}

	public static function schedules( $s ) {
		$s[ self::INTERVAL ] = array( 'interval' => 300, 'display' => 'Every five minutes (Verlo)' );
		return $s;
	}

	public static function activate() {
		if ( ! wp_next_scheduled( VERLO_HOOK_POLL ) ) {
			wp_schedule_event( time() + 60, self::INTERVAL, VERLO_HOOK_POLL );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( VERLO_HOOK_POLL );
	}

	/** @return array  array( 'ok' => bool, 'message' => string, 'published' => int ) */
	public static function run() {
		if ( ! Verlo_Settings::is_connected() ) { return array( 'ok' => false, 'message' => 'Not connected.', 'published' => 0 ); }
		if ( get_transient( self::LOCK ) ) { return array( 'ok' => true, 'message' => 'Another check is already running.', 'published' => 0 ); }
		set_transient( self::LOCK, 1, 120 );

		try {
			$res = Verlo_Api::request( 'GET', '/v1/connect/pending' );
			if ( is_wp_error( $res ) || 200 !== $res['status'] ) {
				$msg = Verlo_Api::friendly_error( $res );
				Verlo_Settings::note_error( $msg );
				return array( 'ok' => false, 'message' => $msg, 'published' => 0 );
			}
			Verlo_Settings::update( array( 'last_contact' => time(), 'last_ok' => time(), 'last_error' => '' ) );
			self::sync_categories();

			$items = isset( $res['data']['items'] ) && is_array( $res['data']['items'] ) ? $res['data']['items'] : array();
			$done  = 0;
			foreach ( array_slice( $items, 0, 5 ) as $item ) {
				if ( ! is_array( $item ) || empty( $item['attempt_id'] ) ) { continue; }
				$key    = isset( $item['idempotency_key'] ) ? (string) $item['idempotency_key'] : '';
				$result = Verlo_Publisher::publish( $item, $key );
				if ( is_wp_error( $result ) ) {
					Verlo_Api::request( 'POST', '/v1/connect/result', array( 'attempt_id' => $item['attempt_id'], 'ok' => false, 'error' => mb_substr( $result->get_error_message(), 0, 280 ) ) );
					Verlo_Settings::note_error( $result->get_error_message() );
					continue;
				}
				$report = Verlo_Api::request( 'POST', '/v1/connect/result', array(
					'attempt_id'  => $item['attempt_id'],
					'ok'          => true,
					'external_id' => $result['external_id'],
					'url'         => $result['url'],
				) );
				if ( ! is_wp_error( $report ) && 200 === $report['status'] ) {
					$done++;
					Verlo_Settings::update( array( 'last_article' => array( 'title' => sanitize_text_field( (string) ( $item['article']['title'] ?? '' ) ), 'at' => time(), 'status' => $result['status'] ) ) );
				}
			}
			return array( 'ok' => true, 'message' => $done ? sprintf( '%d article(s) received.', $done ) : 'Nothing waiting.', 'published' => $done );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/** The site's own categories, as Verlo needs them to file articles under them. */
	public static function category_list() {
		$terms = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'number' => 500 ) );
		if ( is_wp_error( $terms ) ) { return array(); }
		$default = (int) get_option( 'default_category' );
		$out     = array();
		foreach ( $terms as $t ) {
			$out[] = array( 'name' => mb_substr( html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ), 0, 100 ), 'slug' => mb_substr( $t->slug, 0, 200 ), 'count' => (int) $t->count, 'default' => (int) $t->term_id === $default );
		}
		return $out;
	}

	/**
	 * Tells Verlo which categories this site has, when they change (and at least every 12 hours). Best effort: a
	 * failure never stops a delivery, it is simply tried again at the next check.
	 */
	public static function sync_categories( $force = false ) {
		$list = self::category_list();
		$hash = md5( wp_json_encode( $list ) );
		$s    = Verlo_Settings::get();
		if ( ! $force && ( $s['cats_hash'] ?? '' ) === $hash && ( time() - (int) ( $s['cats_at'] ?? 0 ) ) < 12 * HOUR_IN_SECONDS ) { return false; }
		$res = Verlo_Api::request( 'POST', '/v1/connect/categories', array( 'categories' => $list ) );
		if ( is_wp_error( $res ) || 200 !== $res['status'] ) { return false; }
		Verlo_Settings::update( array( 'cats_hash' => $hash, 'cats_at' => time() ) );
		return true;
	}

	/** "Send test": confirms this site can reach Verlo and that the key is accepted. */
	public static function test() {
		$res = Verlo_Api::request( 'POST', '/v1/connect/ping', new stdClass() );
		if ( is_wp_error( $res ) || 200 !== $res['status'] ) {
			$msg = Verlo_Api::friendly_error( $res );
			Verlo_Settings::note_error( $msg );
			return array( 'ok' => false, 'message' => $msg );
		}
		Verlo_Settings::update( array( 'last_contact' => time(), 'last_ok' => time(), 'last_error' => '' ) );
		self::sync_categories( true );
		return array( 'ok' => true, 'message' => 'Connected. Verlo accepted this site\'s key.' );
	}
}
