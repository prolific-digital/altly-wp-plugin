<?php
/**
 * Integration tests. They run inside a real WordPress and never contact Altly.
 *
 *   ALTLY_TESTING=1 wp eval-file wp-content/plugins/altly/tests/run.php
 *
 * They add and remove attachments and reset Altly's own settings, so use a
 * development site only.
 *
 * @package Altly
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable -- test code.

use Altly\{ Api, Credentials, Images, Plugin, Queue, Recovery, Schedule, Settings, Status, Upgrade, Worker };

if ( ! getenv( 'ALTLY_TESTING' ) ) {
	WP_CLI::error( 'Set ALTLY_TESTING=1 on a development site to run these tests.' );
}

final class T {
	public static $calls = array();
	public static $api;
	public static $ids = array();
	public static $failed = 0;
	public static $real_time = false;
	public static $passed = 0;

	public static function is( $expected, $actual, $name ) {
		if ( $expected === $actual ) {
			++self::$passed;
			return;
		}
		++self::$failed;
		WP_CLI::log( "FAIL  $name\n      expected " . wp_json_encode( $expected ) . "\n      got      " . wp_json_encode( $actual ) );
	}

	/** A real JPEG in the media library, added the way WordPress adds uploads. */
	public static function image( $name = 'photo.jpg', $width = 1600, $height = 900, $mime = 'image/jpeg' ) {
		$dir  = wp_upload_dir();
		$file = $dir['path'] . '/' . wp_unique_filename( $dir['path'], $name );
		$gd   = imagecreatetruecolor( $width, $height );
		imagefill( $gd, 0, 0, imagecolorallocate( $gd, wp_rand( 0, 255 ), 90, 90 ) );
		imagejpeg( $gd, $file );
		$id = wp_insert_attachment( array( 'post_mime_type' => $mime, 'post_title' => $name, 'post_status' => 'inherit' ), $file );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
		if ( ! self::$real_time ) {
			self::due();
		}
		return self::$ids[] = $id;
	}

	public static function reset() {
		global $wpdb;
		foreach ( self::$ids as $id ) {
			wp_delete_attachment( $id, true );
		}
		self::$ids   = array();
		self::$calls = array();
		$wpdb->query( 'TRUNCATE ' . Queue::table() );
		foreach ( array( Settings::STATE, Settings::AUTO, Settings::MODE) as $option ) {
			delete_option( $option );
		}
		Credentials::store( 'test-key-1234567890' );
		wp_clear_scheduled_hook( Schedule::SOON_HOOK );
		self::$api = array(
			'queue'   => array( 200, array( 'success' => true ) ),
			'results' => array(),
			'ack'     => array( 200, array( 'acked' => 1 ) ),
			'credits' => 100,
		);
	}

	/** Stands in for Altly. */
	public static function http( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, ALTLY_API_BASE_URL ) ) {
			return new WP_Error( 'blocked', 'no outside requests in tests' );
		}
		$path          = substr( $url, strlen( ALTLY_API_BASE_URL ) );
		self::$calls[] = array( $args['method'], $path, $args );
		$answer        = static function ( $code, $body ) {
			return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ) );
		};
		if ( ! empty( self::$api['down'] ) ) {
			return new WP_Error( 'http_request_failed', 'timed out' );
		}
		if ( 0 === strpos( $path, '/results/ack' ) ) {
			$ids = json_decode( $args['body'], true );
			parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
			self::$api['results'] = array_values( array_filter( self::$api['results'], static function ( $r ) use ( $ids, $query ) {
				return $r['_site'] !== $query['platform_id'] || ! ( isset( $ids['result_ids'] ) ? in_array( $r['id'], $ids['result_ids'], true ) : in_array( $r['wp_attachment_id'], $ids['wp_attachment_ids'], true ) );
			} ) );
			return $answer( self::$api['ack'][0], self::$api['ack'][1] );
		}
		if ( 0 === strpos( $path, '/results' ) ) {
			if ( isset( self::$api['results_code'] ) ) {
				return $answer( self::$api['results_code'], array( 'error' => 'x' ) );
			}
			parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$rows = array_values( array_filter( self::$api['results'], static function ( $r ) use ( $query ) {
				return $r['_site'] === $query['platform_id'] && $r['id'] > ( isset( $query['after'] ) ? $query['after'] : 0 );
			} ) );
			usort( $rows, static function ( $x, $y ) {
				return $x['id'] - $y['id'];
			} );
			$full = count( $rows ) >= (int) $query['limit'];
			$rows = array_slice( $rows, 0, (int) $query['limit'] );
			return $answer( 200, array( 'results' => isset( self::$api['junk'] ) ? array_merge( array( 'junk', 7, null ), $rows ) : $rows, 'next_cursor' => $full ? end( $rows )['id'] : null ) );
		}
		if ( '/validate' === $path ) {
			return 'Bearer bad-key-000000' === $args['headers']['Authorization'] ? $answer( 401, array( 'error' => 'Invalid license key.' ) ) : $answer( 200, array( 'data' => array( 'credits' => self::$api['credits'] ) ) );
		}
		$response = is_callable( self::$api['queue'] ) ? call_user_func( self::$api['queue'], $args ) : self::$api['queue'];
		return $answer( $response[0], $response[1] );
	}

	public static function result( $id, $text, $extra = array() ) {
		static $n = 100;
		self::$api['results'][] = $extra + array( 'id' => ++$n, 'wp_attachment_id' => $id, 'alt_text' => $text, 'file_name' => wp_basename( get_attached_file( $id ) ), 'created_at' => gmdate( 'c' ), '_site' => Plugin::site_host() );
	}

	public static function sent() {
		return count( array_filter( self::$calls, static function ( $c ) {
			return '/queue' === $c[1];
		} ) );
	}
	public static function row( $id ) {
		$row = Queue::get( $id );
		return $row ? $row->status : null;
	}
	/** Everything waiting may be sent now. */
	public static function due() {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Queue::table() . " SET next_at = 0 WHERE status = 'pending'" );
	}
	public static function resume() {
		Settings::update_state( array( 'paused_until' => 0 ) );
	}
}

add_filter( 'pre_http_request', array( 'T', 'http' ), 1, 3 );
add_filter( 'altly/site/is_copy', '__return_false', 1 );
add_filter( 'altly/cron/seconds', '__return_zero', 1 );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
global $wpdb;
$saved_key = get_option( Credentials::OPTION, null );
Upgrade::maybe_run( true );

// ── The job: a new upload gets alt text with nobody clicking ────────────────
T::reset();
$id = T::image();
T::is( 'pending', T::row( $id ), 'an upload is put in line' );
T::is( 0, count( T::$calls ), 'an upload makes no request to Altly' );
T::is( true, (bool) wp_next_scheduled( Schedule::SOON_HOOK ), 'an upload plans a run' );
T::$real_time = true;
$fresh = T::image( 'fresh.jpg' );
T::is( true, Queue::get( $fresh )->next_at > time() + 20, 'and leaves WordPress time to make the smaller sizes' );
wp_delete_attachment( $fresh, true );
T::$real_time = false;
do_action( Schedule::SOON_HOOK );
T::is( 'sent', T::row( $id ), 'the scheduled run sends it' );
$body = array_values( array_filter( T::$calls, static function ( $c ) {
	return '/queue' === $c[1];
} ) )[0][2]['body'];
T::is( true, false !== strpos( $body, 'name="platform_id"' . "\r\n\r\n" . Plugin::site_host() ), 'under this site\'s own name' );
T::is( true, strlen( $body ) < filesize( get_attached_file( $id ) ) + 2000, 'not larger than the original' );
T::result( $id, "A dog's \"red\" ball \\ <script>x</script>" );
do_action( Schedule::HOURLY_HOOK );
T::is( "A dog's \"red\" ball \\", get_post_meta( $id, '_wp_attachment_image_alt', true ), 'the text is saved as plain text, quotes and backslash intact' );
T::is( null, T::row( $id ), 'and the image leaves the list' );
T::is( array(), T::$api['results'], 'and Altly is told' );

T::reset();
Settings::set_auto_generate( false );
T::is( null, T::row( T::image() ), 'nothing is queued when automatic mode is off' );
Settings::set_auto_generate( true );
T::is( null, T::row( T::image( 'x.jpg', 50, 50, 'image/webp' ) ), 'unsupported types are ignored' );

// ── People's text is never replaced ─────────────────────────────────────────
T::reset();
$before_send = T::image();
update_post_meta( $before_send, '_wp_attachment_image_alt', 'Written by Ana' );
T::due();
Worker::run( 5 );
T::is( 0, T::sent(), 'an image somebody described meanwhile is not sent' );
$after_send = T::image();
Worker::run( 5 );
update_post_meta( $after_send, '_wp_attachment_image_alt', 'Written by Ben' );
T::result( $after_send, 'Machine text' );
Worker::run( 5, true );
T::is( 'Written by Ben', get_post_meta( $after_send, '_wp_attachment_image_alt', true ), 'text added while waiting is kept' );
T::is( array(), T::$api['results'], 'and the unused result is cleared at Altly' );

// ── What Altly's answers may do to the site ─────────────────────────────────
T::reset();
$other = T::image( 'other.jpg' );
Queue::remove( $other );
T::result( $other, 'Not asked for' );
$page = wp_insert_post( array( 'post_title' => 'p', 'post_status' => 'draft' ) );
T::$api['results'][] = array( 'id' => 900, 'wp_attachment_id' => $page, 'alt_text' => 'x', 'file_name' => 'x.jpg', '_site' => Plugin::site_host() );
$mine = T::image( 'mine.jpg' );
T::result( $mine, 'Wrong file', array( 'file_name' => 'somebody-elses.jpg' ) );
T::$api['junk'] = true;
Worker::run( 5, true );
T::is( '', get_post_meta( $other, '_wp_attachment_image_alt', true ), 'a result for an image we did not send is ignored' );
T::is( '', get_post_meta( $page, '_wp_attachment_image_alt', true ), 'a result for something that is not an image is ignored' );
T::is( '', get_post_meta( $mine, '_wp_attachment_image_alt', true ), 'a result for a different file is ignored' );
wp_delete_post( $page, true );
T::reset();
$long = T::image();
T::result( $long, str_repeat( 'é', 5000 ) );
Worker::run( 5, true );
T::is( 500, mb_strlen( get_post_meta( $long, '_wp_attachment_image_alt', true ) ), 'the length is limited' );
$none = T::image();
T::result( $none, '   ' );
Worker::run( 5, true );
T::is( 'no_text', T::row( $none ), 'an empty answer is shown to a person, not sent again and again' );

// ── Altly down, slow or refusing ────────────────────────────────────────────
T::reset();
$a = T::image();
$b = T::image();
T::$api['down'] = true;
for ( $i = 0; $i < 30; $i++ ) {
	Worker::run( 5 );
}
T::is( true, count( T::$calls ) <= 2, 'after a failure the site waits instead of retrying at once' );
for ( $i = 0; $i < 20; $i++ ) {
	T::resume();
	Worker::run( 5 );
}
T::is( array( 'pending', 'pending' ), array( T::row( $a ), T::row( $b ) ), 'a long outage loses nothing' );
T::is( true, Settings::state()['paused_until'] - time() <= HOUR_IN_SECONDS, 'the wait never exceeds an hour' );
Settings::update_state( array( 'problem_at' => time() - 3 * HOUR_IN_SECONDS ) );
T::is( array( 'unreachable' ), wp_list_pluck( Status::notices(), 'code' ), 'an outage of hours is shown in wp-admin' );
unset( T::$api['down'] );
T::resume();
Worker::run( 5 );
T::is( array( 'sent', 'sent' ), array( T::row( $a ), T::row( $b ) ), 'and everything is sent afterwards' );
T::is( array(), Status::notices(), 'and the message disappears' );

T::reset();
$bad  = T::image( 'bad.jpg' );
$good = T::image( 'good.jpg' );
T::$api['queue'] = static function ( $args ) use ( $bad ) {
	return false !== strpos( $args['body'], "name=\"image_id\"\r\n\r\n{$bad}\r\n" ) ? array( 500, array() ) : array( 200, array( 'success' => true ) );
};
Worker::run( 5 );
T::resume();
Worker::run( 5 );
T::is( 'sent', T::row( $good ), 'one image that makes Altly fail does not hold up the others' );
for ( $i = 0; $i < 15; $i++ ) {
	T::resume();
	Queue::update( $bad, array( 'next_at' => 0 ) );
	Worker::run( 5 );
}
T::is( 'failed', T::row( $bad ), 'and is given up on in the end' );
T::is( array( 'failed' ), wp_list_pluck( Status::notices(), 'code' ), 'and reported' );

foreach ( array( 401 => 'bad_key', 402 => 'no_credits' ) as $code => $problem ) {
	T::reset();
	$id = T::image();
	T::image();
	T::$api['queue'] = array( $code, array( 'credits' => 2 ) );
	Worker::run( 5 );
	T::is( 1, T::sent(), "$code stops after one image" );
	T::is( 'pending', T::row( $id ), "$code keeps the image" );
	T::is( array( $problem ), wp_list_pluck( Status::notices(), 'code' ), "$code is shown in wp-admin" );
	T::is( 'error', Status::notices()[0]['level'], "$code is an error" );
}
T::$api['queue'] = array( 200, array( 'success' => true ) );
Credentials::store( 'new-key-1234567890' );
Worker::run( 5 );
T::is( 'sent', T::row( $id ), 'a new key resumes at once' );

T::reset();
$id = T::image();
for ( $i = 0; $i < 5; $i++ ) {
	Queue::update( $id, array( 'next_at' => 0 ) );
	Worker::run( 5 );
}
T::is( 3, T::sent(), 'an image without an answer is sent three times at most' );
T::is( 'failed', T::row( $id ), 'then reported' );

T::reset();
$gone = T::image();
unlink( get_attached_file( $gone ) );
foreach ( wp_get_attachment_metadata( $gone )['sizes'] as $size ) {
	@unlink( path_join( dirname( get_attached_file( $gone ) ), $size['file'] ) );
}
Worker::run( 5 );
T::is( 'no_file', Queue::get( $gone )->error, 'a missing file is reported' );
wp_delete_attachment( $gone, true );
T::is( null, T::row( $gone ), 'a deleted image leaves the list' );
$gone = T::image( 'soon-gone.jpg' );
Worker::run( 5 );
T::result( $gone, 'Too late' );
wp_delete_attachment( $gone, true );
Worker::run( 5, true );
T::is( array( null, 0 ), array( T::row( $gone ), count( T::$api['results'] ) ), 'the result of an image deleted meanwhile is cleared at Altly' );

// ── Two WordPress sites on one address and key ──────────────────────────────
T::reset();
$mine = T::image( 'mine.jpg' );
Worker::run( 5 );
for ( $i = 0; $i < 3; $i++ ) {
	T::$api['results'][] = array( 'id' => 10 + $i, 'wp_attachment_id' => 900000 + $i, 'alt_text' => 'Theirs', 'file_name' => 'theirs.jpg', '_site' => Plugin::site_host() );
}
T::result( $mine, 'Mine' );
Worker::run( 5, true );
T::is( 'Mine', get_post_meta( $mine, '_wp_attachment_image_alt', true ), 'our own result is found behind somebody else\'s' );
T::is( 3, count( T::$api['results'] ), 'and theirs stay at Altly for them' );
T::result( $mine, 'No name', array( 'file_name' => null ) );
delete_post_meta( $mine, '_wp_attachment_image_alt' );
Queue::add( $mine );
Worker::run( 5, true );
T::is( '', get_post_meta( $mine, '_wp_attachment_image_alt', true ), 'a result without a file name is not trusted' );

// ── A copy that nothing marks as one ────────────────────────────────────────
T::reset();
$id = T::image();
Worker::run( 5 );
$id = T::image();
T::$calls = array();
add_filter( 'home_url', $other_domain = static function () {
	return 'https://fr.example.org';
} );
$name = Plugin::site_host();
T::is( 'done', Worker::run( 5 )['result'], 'another domain in one request (translation plugins) changes nothing' );
T::is( (string) wp_parse_url( get_option( 'home' ), PHP_URL_HOST ), $name, 'and the name used at Altly stays the same' );
remove_filter( 'home_url', $other_domain );
$old_name = Plugin::site_host();
$moving   = T::image( 'moving.jpg' );
Worker::run( 5 );
T::$calls = array();
add_filter( 'alloptions', $raw_home = static function ( $all ) {
	$all['home'] = 'https://www.staging.example.org/copy/';
	return $all;
} );
add_filter( 'pre_option_home', $staging = static function () {
	return 'https://www.staging.example.org/copy';
} );
T::is( 'staging.example.org/copy', Plugin::stored_address(), 'the stored address is compared without protocol and www, with its folder' );
T::is( 'moved', Worker::run( 5 )['result'], 'a site whose address changed pauses' );
T::is( 0, count( T::$calls ), 'and contacts nobody' );
T::is( array( 'moved' ), wp_list_pluck( Status::notices(), 'code' ), 'and says so' );
T::is( true, is_wp_error( Recovery::run( false ) ), 'and does not recover either' );
T::is( true, true === \Altly\Rest::save_key( 'fresh-key-1234567890' ) && Plugin::has_moved(), 'entering a key again does not confirm the address' );
Plugin::adopt_address();
T::is( 'staging.example.org', Plugin::site_host(), 'a confirmed move uses the new name' );
T::$api['results'][] = array( 'id' => 50, 'wp_attachment_id' => $moving, 'alt_text' => 'Moved', 'file_name' => wp_basename( get_attached_file( $moving ) ), '_site' => $old_name );
Worker::run( 5, true );
T::is( 'Moved', get_post_meta( $moving, '_wp_attachment_image_alt', true ), 'and still collects what was on its way under the old one' );
remove_filter( 'alloptions', $raw_home );
wp_cache_delete( 'alloptions', 'options' ); // WordPress cached the pretended address.
remove_filter( 'pre_option_home', $staging );
T::reset();
Worker::run( 5, true );
$name = Plugin::site_host();
add_filter( 'pre_option_home', $staging );
T::is( true, Plugin::has_moved(), 'a copy that only changes WP_HOME pauses as well' );
T::is( true, false !== strpos( Status::notices()[0]['text'], 'staging.example.org' ), 'and names the address it is asking about' );
T::image( 'multi.jpg' );
T::is( 'moved', Worker::run( 5 )['result'], 'a scheduled run on an unconfirmed domain does nothing' );
remove_filter( 'pre_option_home', $staging );
T::is( array( 'moved' ), wp_list_pluck( Status::notices(), 'code' ), 'and the main domain says so too' );
T::is( true, Settings::state()['due_at'] > 0, 'and the work stays planned' );
add_filter( 'pre_option_home', $staging );
Plugin::adopt_address();
T::is( array( false, $name ), array( Plugin::has_moved(), Plugin::site_host() ), 'an extra domain is confirmed once and keeps the name' );
remove_filter( 'pre_option_home', $staging );
T::is( false, Plugin::has_moved(), 'and the first domain keeps working' );
add_filter( 'pre_option_home', $none = static function () {
	return 'http://';
} );
T::is( true, '' !== Plugin::site_host(), 'a WP_HOME that is empty on the command line does not lose the name' );
remove_filter( 'pre_option_home', $none );

// ── Answers that are not Altly's, and simultaneous writes ───────────────────
T::reset();
$id = T::image();
T::$api['queue'] = array( 403, array() );
Worker::run( 5 );
T::is( 'pending', T::row( $id ), 'a firewall in between is not held against the image' );
Settings::update_state( array( 'problem_at' => time() - 3 * HOUR_IN_SECONDS ) );
$sent = T::image( 'sent-before.jpg' );
Queue::update( $sent, array( 'status' => 'sent', 'next_at' => time() + 9999 ) );
for ( $i = 0; $i < 3; $i++ ) {
	T::resume();
	Worker::run( 5 );
}
T::is( array( 'unreachable' ), wp_list_pluck( Status::notices(), 'code' ), 'and is reported after two hours, although results can still be read' );
T::is( true, Settings::state()['failures'] >= 4, 'with growing pauses' );
T::reset();
$only = T::image( 'only.jpg' );
$sent = T::image( 'on-its-way.jpg' );
Queue::update( $sent, array( 'status' => 'sent', 'next_at' => time() + 9999 ) );
T::$api['queue'] = array( 503, array() );
Worker::run( 5 );
T::is( 'unreachable', Settings::state()['problem'], 'a queue that answers with errors is a problem, also with one image waiting' );
Settings::state();
$wpdb->update( $wpdb->options, array( 'option_value' => serialize( array( 'unsupported_at' => 123 ) + Settings::state() ) ), array( 'option_name' => Settings::STATE ) );
Settings::update_state( array( 'due_at' => 5 ) );
T::is( array( 123, 5 ), array( Settings::state()['unsupported_at'], Settings::state()['due_at'] ), 'a change made by another request meanwhile is kept' );

// ── A pile of results that belong to others ─────────────────────────────────
T::reset();
for ( $i = 1; $i <= 300; $i++ ) {
	T::$api['results'][] = array( 'id' => $i, 'wp_attachment_id' => 900000 + $i, 'alt_text' => 'x', 'file_name' => 'x.jpg', '_site' => Plugin::site_host() );
}
$a = T::image( 'behind.jpg' );
Worker::run( 5, true );
T::is( 300, (int) Settings::state()['cursor'], 'foreign results are remembered as such' );
T::$calls = array();
T::result( $a, 'Found', array( 'id' => 301 ) );
Worker::run( 5, true );
T::is( true, false !== strpos( T::$calls[0][1], 'after=300' ), 'and not read again every time' );
T::is( 'Found', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'our result behind them is found' );
$b = T::image( 'again.jpg' );
T::$api['queue'] = array( 200, array( 'success' => true, 'cached' => true ) );
Worker::run( 5 );
T::result( $b, 'Older number', array( 'id' => 5 ) );
Worker::run( 5, true );
T::is( 'Older number', get_post_meta( $b, '_wp_attachment_image_alt', true ), 'a result that comes back under an old number is found as well' );

// ── Other formats, and a lost table ─────────────────────────────────────────
T::reset();
T::image( 'x.jpg', 50, 50, 'image/webp' );
T::is( array( 'unsupported' ), wp_list_pluck( Status::notices(), 'code' ), 'an upload Altly cannot read is mentioned' );
T::reset();
$wpdb->query( 'DROP TABLE ' . Queue::table() );
$wpdb->suppress_errors( true );
$id = T::image();
$wpdb->suppress_errors( false );
T::is( 'pending', T::row( $id ), 'a lost table is created again and the upload is kept' );

// ── Copies of a live site ───────────────────────────────────────────────────
T::reset();
T::image();
add_filter( 'altly/site/is_copy', '__return_true', 2 );
T::is( 'copy', Worker::run( 5 )['result'], 'a staging copy stays idle' );
T::is( 0, count( T::$calls ), 'and neither spends credits nor collects the live site\'s results' );
remove_filter( 'altly/site/is_copy', '__return_true', 2 );

// ── Upgrade from 0.0.1 and 1.1.x, and recovery ──────────────────────────────
T::reset();
Settings::set_auto_generate( false );
$old  = array( T::image( 'one.jpg' ), T::image( 'two.jpg' ), T::image( 'three.jpg' ), T::image( 'four.jpg' ) );
$told = $old[3];
Settings::set_auto_generate( true );
foreach ( $old as $id ) {
	update_post_meta( $id, '_altly_queued', true );
}
update_post_meta( $told, '_wp_attachment_image_alt', 'By hand' );
update_option( Upgrade::OPTION, 0 );
$dry = Upgrade::adopt_old_markers( true );
T::is( array( 'markers' => 4, 'without_text' => 3 ), $dry, 'the upgrade can be previewed' );
T::is( '1', get_post_meta( $old[0], '_altly_queued', true ), 'and previewing changes nothing' );
Upgrade::maybe_run();
Upgrade::maybe_run( true );
T::is( 3, Queue::counts()['legacy'], 'old markers move to the list, once' );
T::is( '', get_post_meta( $old[0], '_altly_queued', true ), 'and are removed from postmeta' );
Worker::run( 5 );
T::is( 0, T::sent(), 'nothing is sent, and no credits are spent, without a decision' );
T::is( array( 'legacy' ), wp_list_pluck( Status::notices(), 'code' ), 'but wp-admin says so' );
T::is( 'off', in_array( wp_load_alloptions(), array( null ), true ) ? 'on' : ( isset( wp_load_alloptions()[ Credentials::OPTION ] ) ? 'on' : 'off' ), 'the API key is not autoloaded' );

T::result( $old[0], 'First', array( '_site' => 'sandbox', 'file_name' => preg_replace( '/\.jpg$/', '-1024x576.jpg', wp_basename( get_attached_file( $old[0] ) ) ) ) );
T::result( $old[1], 'Another site', array( '_site' => 'sandbox', 'file_name' => 'elsewhere.jpg' ) );
T::result( $told, 'Machine', array( '_site' => 'sandbox' ) );
$plan = Recovery::run( true );
T::is( array( 1, 1, 1, 2, 6 ), array( $plan['collected'], $plan['other_sites'], $plan['already_filled'], $plan['to_send'], $plan['credits_needed'] ), 'the preview counts correctly' );
T::is( '', get_post_meta( $old[0], '_wp_attachment_image_alt', true ), 'and writes nothing' );
T::is( 3, count( T::$api['results'] ), 'and acknowledges nothing' );
$done = Recovery::run( false );
T::is( array( 1, 2 ), array( $done['collected'], $done['to_send'] ), 'the recovery does what the preview said' );
T::is( 'First', get_post_meta( $old[0], '_wp_attachment_image_alt', true ), 'text already paid for is collected' );
T::is( '', get_post_meta( $old[1], '_wp_attachment_image_alt', true ), 'another site\'s text is not used' );
T::is( 2, count( T::$api['results'] ), 'and is left at Altly for its own site, like a result we do not need ourselves' );
T::is( 'By hand', get_post_meta( $told, '_wp_attachment_image_alt', true ), 'text by a person is kept' );
$again = Recovery::run( false );
T::is( array( 0, 0 ), array( $again['collected'], $again['to_send'] ), 'a second recovery does nothing' );
Worker::run( 5 );
T::is( 2, T::sent(), 'the rest is sent once' );
Settings::set_auto_generate( false );
$back = T::image( 'five.jpg' );
update_post_meta( $back, '_altly_queued', true );
T::is( 1, Recovery::run( false )['to_send'], 'markers from a temporary return to 1.1.x are recovered too' );

// ── Cron from the command line, once an hour (Pantheon) ─────────────────────
T::reset();
for ( $i = 0; $i < Worker::BATCH + 5; $i++ ) {
	T::image( "hourly$i.jpg", 40, 30 );
}
add_filter( 'altly/cron/seconds', $patient = static function () {
	return 60;
}, 2 );
T::$api['queue'] = static function ( $args ) {
	preg_match( '/name="image_id"\r\n\r\n(\d+)/', $args['body'], $m );
	T::result( (int) $m[1], 'Described' );
	return array( 200, array( 'success' => true ) );
};
Worker::run_from_cron();
T::is( Worker::BATCH + 5, T::sent(), 'one hourly run sends more than one batch' );
T::is( 0, Queue::counts()['pending'] + Queue::counts()['sent'], 'and collects the text it asked for' );
T::image( 'refused.jpg' );
T::$api['queue'] = array( 402, array( 'credits' => 0 ) );
$started = time();
Worker::run_from_cron();
T::is( true, time() - $started < 5, 'but does not hang on when Altly refuses' );
remove_filter( 'altly/cron/seconds', $patient, 2 );

// ── The key ─────────────────────────────────────────────────────────────────
T::reset();
Credentials::store( 'secret-abcdef-WXYZ' );
rest_get_server();
$request = static function ( $method, $path, $params = array() ) {
	$r = new WP_REST_Request( $method, '/altly/v1' . $path );
	$r->set_body_params( $params );
	return rest_do_request( $r );
};
$status = $request( 'GET', '/status' );
T::is( 200, $status->get_status(), 'an administrator can read the status' );
T::is( false, strpos( wp_json_encode( $status->get_data() ), 'secret-abcdef' ), 'the status never contains the key' );
T::is( 'WXYZ', $status->get_data()['key']['last4'], 'only its last four characters' );
T::is( 400, $request( 'POST', '/settings', array( 'key' => 'bad-key-000000' ) )->get_status(), 'a key Altly refuses is not saved' );
T::is( 'secret-abcdef-WXYZ', Credentials::get(), 'and the old key stays' );
$seen = null;
add_filter( 'altly/http/args', static function ( $args ) use ( &$seen ) {
	return $seen = $args;
} );
Api::validate();
T::is( false, strpos( wp_json_encode( $seen ), 'secret-abcdef' ), 'other code that filters requests does not see the key' );
T::is( 0, end( T::$calls )[2]['redirection'], 'redirects are not followed with the key' );
add_filter( 'altly/credential', static function () {
	return 'from-code-12345678';
} );
T::is( array( true, 'filter' ), array( Credentials::is_locked(), Credentials::source() ), 'a key set in code locks the setting' );
T::is( 409, $request( 'POST', '/settings', array( 'key' => 'another-key-123456' ) )->get_status(), 'and cannot be changed on the screen' );
remove_all_filters( 'altly/credential' );

// ── Who may do what ─────────────────────────────────────────────────────────
$routes = array_filter( array_keys( rest_get_server()->get_routes() ), static function ( $r ) {
	return 0 === strpos( $r, '/altly/v1/' );
} );
T::is( 9, count( $routes ), 'all routes are covered below' );
T::is( false, in_array( '/altly/v1/receive-alt', $routes, true ), 'the public inbound route of 0.0.1 does not exist' );
$admin  = get_current_user_id();
$editor = wp_insert_user( array( 'user_login' => 'altly_editor_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
foreach ( array( 0 => 401, $editor => 403 ) as $user => $expected ) {
	wp_set_current_user( $user );
	foreach ( $routes as $route ) {
		$method = in_array( $route, array( '/altly/v1/status', '/altly/v1/images' ), true ) ? 'GET' : 'POST';
		T::is( $expected, $request( $method, substr( $route, 9 ) )->get_status(), "$route refuses " . ( $user ? 'an editor' : 'a visitor' ) );
	}
}
wp_set_current_user( $admin );
wp_delete_user( $editor );
if ( function_exists( 'wp_get_ability' ) ) {
	foreach ( array( 'get-status', 'list-missing', 'queue-images', 'preview-recovery' ) as $name ) {
		$ability = wp_get_ability( 'altly/' . $name );
		T::is( true, null !== $ability, "ability $name exists" );
		wp_set_current_user( 0 );
		T::is( false, true === $ability->check_permissions( 'queue-images' === $name ? array( 'ids' => array( 1 ) ) : array() ), "ability $name refuses visitors" );
		wp_set_current_user( $admin );
	}
	T::is( false, is_wp_error( wp_get_ability( 'altly/get-status' )->execute() ), 'ability get-status runs' );
	T::is( false, is_wp_error( wp_get_ability( 'altly/list-missing' )->execute( array() ) ), 'ability list-missing runs' );
}

// ── Removing generated text ─────────────────────────────────────────────────
T::reset();
$others = Images::clear_generated( true )['count'];
$auto   = T::image( 'a.jpg' );
$edited = T::image( 'b.jpg' );
$human  = T::image( 'c.jpg' );
update_post_meta( $human, '_wp_attachment_image_alt', 'Human' );
T::result( $auto, 'Auto' );
T::result( $edited, 'Auto two' );
Worker::run( 5, true );
update_post_meta( $edited, '_wp_attachment_image_alt', 'Auto two, corrected' );
T::is( $others + 1, Images::clear_generated( true )['count'], 'only unedited text by Altly counts' );
Images::clear_generated( false );
T::is( array( '', 'Auto two, corrected', 'Human' ), array( get_post_meta( $auto, '_wp_attachment_image_alt', true ), get_post_meta( $edited, '_wp_attachment_image_alt', true ), get_post_meta( $human, '_wp_attachment_image_alt', true ) ), 'and only that is removed' );

// ── When scheduled tasks do not run ─────────────────────────────────────────
T::reset();
$id = T::image();
Settings::update_state( array( 'due_at' => time() - 2 * HOUR_IN_SECONDS ) );
T::is( array(), Status::notices(), 'a quiet site is late until the first visit: no alarm yet' );
Settings::update_state( array( 'late_since' => time() - HOUR_IN_SECONDS ) );
T::is( array( 'cron' ), wp_list_pluck( Status::notices(), 'code' ), 'broken scheduling is shown in wp-admin' );
wp_clear_scheduled_hook( Schedule::HOURLY_HOOK );
wp_schedule_event( time() - 5 * HOUR_IN_SECONDS, 'hourly', Schedule::HOURLY_HOOK );
Settings::update_state( array( 'due_at' => 0, 'last_run' => time() - 60 ) );
T::is( array(), Status::notices(), 'but not when a system cron job does the work' );
Settings::update_state( array( 'last_run' => time() - DAY_IN_SECONDS ) );
T::is( array( 'cron' ), wp_list_pluck( Status::notices(), 'code' ), 'and again when nothing does' );
wp_clear_scheduled_hook( Schedule::HOURLY_HOOK );
Schedule::ensure_hourly();
Settings::update_state( array( 'due_at' => time() - 2 * HOUR_IN_SECONDS ) );

if ( ! function_exists( 'fastcgi_finish_request' ) && ! function_exists( 'litespeed_finish_request' ) ) {
	function litespeed_finish_request() {
		T::$api['finished_first'] = 0 === count( T::$calls );
	}
	Worker::rescue();
	T::is( 'sent', T::row( $id ), 'an administration request does the work instead' );
	T::is( true, T::$api['finished_first'], 'after the page has been delivered' );
	// Cron stays dead: the next uploads must be helped as well, not only the first.
	for ( $i = 0; $i < 3; $i++ ) {
		$next = T::image( "later$i.jpg" );
		$cron = _get_cron_array();
		foreach ( $cron as $time => $events ) {
			if ( isset( $events[ Schedule::SOON_HOOK ] ) ) {
				$cron[ time() - 1200 - $i ][ Schedule::SOON_HOOK ] = $events[ Schedule::SOON_HOOK ];
				unset( $cron[ $time ][ Schedule::SOON_HOOK ] );
			}
		}
		_set_cron_array( array_filter( $cron ) );
		Schedule::soon( 30 );
		Worker::rescue();
		T::is( 'sent', T::row( $next ), 'and again for upload ' . ( $i + 2 ) );
	}
}

// ── Done ────────────────────────────────────────────────────────────────────
T::reset();
null === $saved_key ? delete_option( Credentials::OPTION ) : Credentials::store( $saved_key );
WP_CLI::log( T::$passed . ' passed, ' . T::$failed . ' failed' );
if ( T::$failed ) {
	WP_CLI::halt( 1 );
}
