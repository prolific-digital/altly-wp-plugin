<?php
/**
 * Command line.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Generate alt text with Altly.
 */
final class Cli {

	/**
	 * Show how Altly is doing on this site.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) {
		$status = Status::full();
		$rows   = array();
		$flat   = array(
			'version'         => $status['version'],
			'data_version'    => $status['data_version'],
			'site'            => $status['site'],
			'staging_copy'    => $status['is_copy'] ? 'yes' : 'no',
			'api_key'         => $status['key']['set'] ? 'set (' . $status['key']['source'] . ')' : 'empty',
			'automatic'       => $status['auto'] ? 'on' : 'off',
			'speed'           => $status['mode'],
			'credits'         => null === $status['credits'] ? 'unknown' : $status['credits'],
			'images'          => $status['images'],
			'without_alt'     => $status['missing'],
			'last_run'        => $status['last_run'] ? gmdate( 'Y-m-d H:i:s', $status['last_run'] ) . ' UTC' : 'never',
			'last_contact'    => $status['last_ok'] ? gmdate( 'Y-m-d H:i:s', $status['last_ok'] ) . ' UTC' : 'never',
			'needs_attention' => implode( ' | ', wp_list_pluck( $status['notices'], 'text' ) ),
		);
		foreach ( $status['queue'] as $name => $count ) {
			$flat[ 'queue_' . $name ] = $count;
		}
		foreach ( $flat as $field => $value ) {
			$rows[] = compact( 'field', 'value' );
		}
		\WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Send waiting images and collect finished alt text now. Suitable for a system
	 * cron job on sites without visitors.
	 *
	 * ## OPTIONS
	 *
	 * [--until-done]
	 * : Keep going until nothing is waiting to be sent.
	 */
	public function run( $args, $assoc_args ) {
		$total = array(
			'sent'    => 0,
			'saved'   => 0,
			'skipped' => 0,
			'failed'  => 0,
		);
		do {
			$summary = Worker::run( 120, true );
			foreach ( $total as $key => $value ) {
				$total[ $key ] += $summary[ $key ];
			}
		} while ( isset( $assoc_args['until-done'] ) && 'done' === $summary['result'] && $summary['sent'] );
		$line = sprintf( '%s. Sent %d, saved %d, skipped %d, failed %d.', ucfirst( str_replace( '_', ' ', $summary['result'] ) ), $total['sent'], $total['saved'], $total['skipped'], $total['failed'] );
		$bad  = in_array( $summary['result'], array( 'no_key', 'copy', 'moved' ), true ) || Settings::state()['problem'];
		$bad ? \WP_CLI::warning( $line . ' ' . implode( ' ', wp_list_pluck( Status::notices(), 'text' ) ) ) : \WP_CLI::success( $line );
	}

	/**
	 * Queue every image without alt text.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only show how many images and credits it would take.
	 */
	public function generate( $args, $assoc_args ) {
		$missing = Queue::count_missing();
		$cost    = $missing * Settings::cost();
		if ( isset( $assoc_args['dry-run'] ) ) {
			\WP_CLI::success( sprintf( '%d images have no alt text. They would cost at most %d credits. Nothing was changed.', $missing, $cost ) );
			return;
		}
		$added = Queue::add_all_missing();
		Schedule::soon( 0 );
		\WP_CLI::success( sprintf( '%d images queued.', $added ) );
	}

	/**
	 * Get alt text for images an older version sent but never finished.
	 *
	 * First collects text that already exists (free), then queues the rest. Images
	 * that have alt text are never changed. Safe to repeat.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would happen; change nothing.
	 *
	 * [--old-host=<host>]
	 * : Also collect results stored under a former address of this site.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 */
	public function recover( $args, $assoc_args ) {
		$report = Recovery::run( isset( $assoc_args['dry-run'] ), isset( $assoc_args['old-host'] ) ? $assoc_args['old-host'] : '' );
		if ( is_wp_error( $report ) ) {
			\WP_CLI::error( $report->get_error_message() );
		}
		$rows = array();
		foreach ( $report as $field => $value ) {
			$rows[] = array(
				'field' => $field,
				'value' => is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : ( null === $value ? 'unknown' : $value ),
			);
		}
		\WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Move data from older versions. Runs by itself after an update.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would be moved.
	 */
	public function upgrade( $args, $assoc_args ) {
		if ( isset( $assoc_args['dry-run'] ) ) {
			$counts = Upgrade::adopt_old_markers( true );
			\WP_CLI::success( sprintf( 'Data version %d of %d. %d old markers, %d of them on images without alt text. Nothing was changed.', (int) get_option( Upgrade::OPTION, 0 ), Upgrade::CURRENT, $counts['markers'], $counts['without_text'] ) );
			return;
		}
		Upgrade::maybe_run( true );
		Upgrade::is_current() ? \WP_CLI::success( 'Data is up to date.' ) : \WP_CLI::error( 'The Altly table could not be created.' );
	}

	/**
	 * Confirm that this site's new address is the live one, after a move.
	 *
	 * @subcommand confirm-address
	 */
	public function confirm_address() {
		Settings::update_state( array( 'host' => Plugin::site_host() ) );
		Schedule::soon( 5 );
		\WP_CLI::success( 'Altly works for ' . Plugin::site_host() . ' from now on.' );
	}

	/**
	 * Read or change settings.
	 *
	 * The API key is never printed. To set it, leave the value out and it is read
	 * from standard input, so that it does not end up in a shell history or a log.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, get or set.
	 *
	 * [<name>]
	 * : speed, automatic or key.
	 *
	 * [<value>]
	 * : New value. Not allowed for the key.
	 *
	 * [--format=<format>]
	 * : Output format for list.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp altly settings set speed relaxed
	 *     wp altly settings set key < key.txt
	 */
	public function settings( $args, $assoc_args ) {
		$key                           = Credentials::describe();
		$values                        = array(
			'speed'     => Settings::mode(),
			'automatic' => Settings::auto_generate() ? 'on' : 'off',
			'key'       => $key['set'] ? 'set (' . $key['source'] . ')' : 'empty',
		);
		list( $action, $name, $value ) = array_pad( $args, 3, null );
		if ( 'list' === $action ) {
			$rows = array();
			foreach ( $values as $field => $current ) {
				$rows[] = array(
					'name'  => $field,
					'value' => $current,
				);
			}
			\WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'name', 'value' ) );
			return;
		}
		if ( ! isset( $values[ (string) $name ] ) || ! in_array( $action, array( 'get', 'set' ), true ) ) {
			\WP_CLI::error( 'Use: wp altly settings list | get <name> | set <name> [<value>]. Names: speed, automatic, key.' );
		}
		if ( 'get' === $action ) {
			\WP_CLI::line( $values[ $name ] );
			return;
		}
		if ( 'key' === $name ) {
			if ( null !== $value ) {
				\WP_CLI::error( 'Do not pass the key as an argument. Leave it out and send it on standard input.' );
			}
			if ( Credentials::is_locked() ) {
				\WP_CLI::error( 'The key is managed in code (' . $key['source'] . ').' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- standard input.
			$saved = Rest::save_key( trim( (string) file_get_contents( 'php://stdin' ) ) );
			is_wp_error( $saved ) ? \WP_CLI::error( $saved->get_error_message() ) : \WP_CLI::success( 'Key checked and saved.' );
			return;
		}
		if ( 'speed' === $name && in_array( $value, array( 'instant', 'relaxed' ), true ) ) {
			Settings::set_mode( $value );
		} elseif ( 'automatic' === $name && in_array( $value, array( 'on', 'off' ), true ) ) {
			Settings::set_auto_generate( 'on' === $value );
		} else {
			\WP_CLI::error( 'speed is instant or relaxed; automatic is on or off.' );
		}
		\WP_CLI::success( 'Saved.' );
	}
}
