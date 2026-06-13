<?php
/**
 * Mail log: a capped, per-blog custom table of recent sends.
 *
 * Replaces the original option-backed ring buffer with a real table (created
 * via dbDelta) so we can search / filter (by recipient + status), paginate, and
 * show a per-entry detail view. The table is still capped (newest-first) so it
 * never grows without bound; the cap is configurable via settings + filter.
 *
 * Each row: { id, time, to, subject, via:'bext'|'wp', status:'ok'|'fail'|
 * 'fallback', note, attempts }. "fallback" is recorded when bext declined and
 * WordPress took over; "fail" is a hard failure on the chosen transport.
 *
 * Multisite: each blog gets its own `{$wpdb->prefix}inklura_mail_log` table, so
 * logs never bleed across sites. The legacy option (inklura_mail_log) is
 * migrated into the table once, then deleted.
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

class Log {

	/** Default cap when no setting/filter overrides it. */
	const DEFAULT_MAX_ENTRIES = 500;

	/** Hard floor/ceiling for the configurable cap (keeps the table sane). */
	const MIN_MAX_ENTRIES = 10;
	const MAX_MAX_ENTRIES = 100000;

	/** Bumped whenever the table schema changes; stored per-blog. */
	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'inklura_mail_db_version';

	/** Valid status values. */
	const STATUS_OK       = 'ok';
	const STATUS_FAIL     = 'fail';
	const STATUS_FALLBACK = 'fallback';

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/** No hooks of its own; it's a service used by the Mailer + admin pages. */
	public function register(): void {}

	/** The (per-blog) log table name, including the wpdb prefix. */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'inklura_mail_log';
	}

	/** The configured cap (setting > filter default), clamped to sane bounds. */
	public function max_entries(): int {
		$cap = (int) $this->plugin->resolved( 'max_log_rows', 0 );
		if ( $cap <= 0 ) {
			$cap = self::DEFAULT_MAX_ENTRIES;
		}
		$cap = (int) apply_filters( 'inklura/inklura-mail/log_max_entries', $cap );
		if ( $cap < self::MIN_MAX_ENTRIES ) {
			$cap = self::MIN_MAX_ENTRIES;
		}
		if ( $cap > self::MAX_MAX_ENTRIES ) {
			$cap = self::MAX_MAX_ENTRIES;
		}
		return $cap;
	}

	// ---------------------------------------------------------------------
	// Schema (dbDelta), multisite-aware
	// ---------------------------------------------------------------------

	/**
	 * Create / upgrade the log table for the current blog. Idempotent: safe to
	 * call on every admin load (it only runs dbDelta when the stored DB version
	 * is behind), and migrates the legacy option on first run.
	 */
	public function maybe_install(): void {
		$installed = (string) get_option( self::DB_VERSION_OPTION, '' );
		if ( self::DB_VERSION === $installed ) {
			return;
		}
		$this->install_table();
		$this->migrate_legacy_option();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/** Run dbDelta to create the table for the current blog. */
	public function install_table(): void {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$table   = $this->table();
		$collate = $wpdb->get_charset_collate();

		// dbDelta is finicky: two spaces after PRIMARY KEY, lowercase types, one
		// definition per line.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at int(11) unsigned NOT NULL DEFAULT 0,
			recipient varchar(255) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			via varchar(10) NOT NULL DEFAULT 'wp',
			status varchar(10) NOT NULL DEFAULT 'ok',
			note varchar(255) NOT NULL DEFAULT '',
			attempts smallint(5) unsigned NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY status (status)
		) {$collate};";

		dbDelta( $sql );
	}

	/**
	 * Migrate the legacy option-backed ring buffer (v0.1.0) into the table once,
	 * then delete it. No-op when the option is absent.
	 */
	private function migrate_legacy_option(): void {
		$legacy = get_option( Plugin::LOG_OPTION, null );
		if ( ! is_array( $legacy ) || empty( $legacy ) ) {
			return;
		}
		// Legacy entries were stored newest-first; insert oldest-first so the new
		// auto-increment id order matches chronology.
		foreach ( array_reverse( $legacy ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$ok     = ! empty( $row['ok'] );
			$via    = ( isset( $row['via'] ) && 'bext' === $row['via'] ) ? 'bext' : 'wp';
			$status = $ok ? self::STATUS_OK : self::STATUS_FAIL;
			$this->insert_row(
				array(
					'created_at' => isset( $row['time'] ) ? (int) $row['time'] : time(),
					'recipient'  => (string) ( isset( $row['to'] ) ? $row['to'] : '' ),
					'subject'    => (string) ( isset( $row['subject'] ) ? $row['subject'] : '' ),
					'via'        => $via,
					'status'     => $status,
					'note'       => (string) ( isset( $row['note'] ) ? $row['note'] : '' ),
					'attempts'   => 1,
				)
			);
		}
		delete_option( Plugin::LOG_OPTION );
		$this->trim();
	}

	// ---------------------------------------------------------------------
	// Recording
	// ---------------------------------------------------------------------

	/**
	 * Record one send. Newest rows have the highest id; the table is trimmed to
	 * the cap afterwards.
	 *
	 * @param array{to:string,subject:string,via:string,status?:string,ok?:bool,note:string,attempts?:int} $entry
	 * @return int Inserted row id (0 on failure).
	 */
	public function record( array $entry ): int {
		$row = $this->build_row( $entry );
		$id  = $this->insert_row( $row );
		if ( $id > 0 ) {
			$this->maybe_trim();
		}
		return $id;
	}

	/**
	 * Normalize a raw entry into a storable row (sanitized + clamped). Public so
	 * it can be unit-tested directly.
	 *
	 * @param array $entry
	 * @return array<string,mixed>
	 */
	public function build_row( array $entry ): array {
		$status = $this->normalize_status( $entry );
		$via    = ( isset( $entry['via'] ) && 'bext' === $entry['via'] ) ? 'bext' : 'wp';

		$attempts = isset( $entry['attempts'] ) ? (int) $entry['attempts'] : 1;
		if ( $attempts < 1 ) {
			$attempts = 1;
		}

		return array(
			'created_at' => isset( $entry['time'] ) ? (int) $entry['time'] : time(),
			'recipient'  => $this->truncate( sanitize_text_field( (string) ( isset( $entry['to'] ) ? $entry['to'] : '' ) ), 255 ),
			'subject'    => $this->truncate( sanitize_text_field( (string) ( isset( $entry['subject'] ) ? $entry['subject'] : '' ) ), 255 ),
			'via'        => $via,
			'status'     => $status,
			'note'       => $this->truncate( sanitize_text_field( (string) ( isset( $entry['note'] ) ? $entry['note'] : '' ) ), 255 ),
			'attempts'   => $attempts,
		);
	}

	/**
	 * Resolve the canonical status for an entry. Accepts an explicit 'status'
	 * ('ok'|'fail'|'fallback'); otherwise derives from the boolean 'ok'.
	 *
	 * @param array $entry
	 * @return string One of STATUS_*.
	 */
	public function normalize_status( array $entry ): string {
		if ( isset( $entry['status'] ) ) {
			$s = (string) $entry['status'];
			if ( in_array( $s, array( self::STATUS_OK, self::STATUS_FAIL, self::STATUS_FALLBACK ), true ) ) {
				return $s;
			}
		}
		return ! empty( $entry['ok'] ) ? self::STATUS_OK : self::STATUS_FAIL;
	}

	/**
	 * Low-level insert. Returns the new row id, or 0 on failure.
	 *
	 * @param array<string,mixed> $row
	 * @return int
	 */
	private function insert_row( array $row ): int {
		global $wpdb;
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array(
				'created_at' => (int) $row['created_at'],
				'recipient'  => (string) $row['recipient'],
				'subject'    => (string) $row['subject'],
				'via'        => (string) $row['via'],
				'status'     => (string) $row['status'],
				'note'       => (string) $row['note'],
				'attempts'   => (int) $row['attempts'],
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Trim the table to the cap, but only occasionally (1-in-N inserts) so a hot
	 * send loop doesn't run a DELETE on every message.
	 */
	private function maybe_trim(): void {
		// Trim roughly every 25th insert; always trim when we happen to land on it.
		if ( 0 === wp_rand( 0, 24 ) ) {
			$this->trim();
		}
	}

	/**
	 * Delete rows beyond the cap (keep the newest N by id). Returns the number of
	 * rows deleted.
	 */
	public function trim(): int {
		global $wpdb;
		$cap   = $this->max_entries();
		$table = $this->table();

		// Find the id cutoff: the id of the Nth-newest row. Anything below it goes.
		// LIMIT can't be parameterised inside a subquery on all MySQL versions, so
		// we read the cutoff id in one query then delete in another.
		$cutoff = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cap
			)
		);
		if ( null === $cutoff ) {
			return 0; // Fewer than $cap rows; nothing to trim.
		}
		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE id <= %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $cutoff
			)
		);
		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}

	// ---------------------------------------------------------------------
	// Queries (search / filter / pagination / detail)
	// ---------------------------------------------------------------------

	/**
	 * Build the WHERE clause + bound params for a query() / count() call.
	 *
	 * Pure (no DB); returns ['where' => string, 'params' => array]. Exposed so it
	 * can be unit-tested. $args: search (string, recipient/subject LIKE),
	 * status ('ok'|'fail'|'fallback'|'' for any), via ('bext'|'wp'|'').
	 *
	 * @param array<string,mixed> $args
	 * @return array{where:string,params:array<int,mixed>}
	 */
	public function build_where( array $args ): array {
		$clauses = array();
		$params  = array();

		$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' !== $search ) {
			$clauses[] = '(recipient LIKE %s OR subject LIKE %s)';
			$like      = '%' . $this->esc_like( $search ) . '%';
			$params[]  = $like;
			$params[]  = $like;
		}

		$status = isset( $args['status'] ) ? (string) $args['status'] : '';
		if ( in_array( $status, array( self::STATUS_OK, self::STATUS_FAIL, self::STATUS_FALLBACK ), true ) ) {
			$clauses[] = 'status = %s';
			$params[]  = $status;
		}

		$via = isset( $args['via'] ) ? (string) $args['via'] : '';
		if ( in_array( $via, array( 'bext', 'wp' ), true ) ) {
			$clauses[] = 'via = %s';
			$params[]  = $via;
		}

		$where = empty( $clauses ) ? '' : ( 'WHERE ' . implode( ' AND ', $clauses ) );
		return array(
			'where'  => $where,
			'params' => $params,
		);
	}

	/**
	 * Query rows newest-first with filtering + pagination.
	 *
	 * @param array<string,mixed> $args search, status, via, per_page, page.
	 * @return array<int,array<string,mixed>>
	 */
	public function query( array $args = array() ): array {
		global $wpdb;
		$table = $this->table();
		$wb    = $this->build_where( $args );

		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 25;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset   = ( $page - 1 ) * $per_page;

		$sql    = "SELECT * FROM {$table} {$wb['where']} ORDER BY id DESC LIMIT %d OFFSET %d";
		$params = array_merge( $wb['params'], array( $per_page, $offset ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count rows matching a filter (for pagination).
	 *
	 * @param array<string,mixed> $args search, status, via.
	 * @return int
	 */
	public function count( array $args = array() ): int {
		global $wpdb;
		$table = $this->table();
		$wb    = $this->build_where( $args );
		$sql   = "SELECT COUNT(*) FROM {$table} {$wb['where']}";
		if ( empty( $wb['params'] ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$n = $wpdb->get_var( $sql );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$n = $wpdb->get_var( $wpdb->prepare( $sql, $wb['params'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return is_numeric( $n ) ? (int) $n : 0;
	}

	/**
	 * Fetch a single row by id (for the detail view), or null.
	 *
	 * @param int $id
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ) {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	// ---------------------------------------------------------------------
	// Stats
	// ---------------------------------------------------------------------

	/**
	 * Aggregate sent / failed / fallback counts since a cutoff timestamp.
	 *
	 * @param int $since Unix timestamp (inclusive lower bound on created_at).
	 * @return array{ok:int,fail:int,fallback:int,total:int}
	 */
	public function stats_since( int $since ): array {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status, COUNT(*) AS c FROM {$table} WHERE created_at >= %d GROUP BY status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			),
			ARRAY_A
		);
		return $this->summarize_status_counts( is_array( $rows ) ? $rows : array() );
	}

	/** Convenience: stats over the last 7 days. */
	public function stats_last_7_days(): array {
		return $this->stats_since( time() - ( 7 * DAY_IN_SECONDS ) );
	}

	/**
	 * Fold a list of {status, c} rows into the ok/fail/fallback/total shape.
	 * Pure; exposed for unit testing the aggregation independent of the DB.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array{ok:int,fail:int,fallback:int,total:int}
	 */
	public function summarize_status_counts( array $rows ): array {
		$out = array(
			'ok'       => 0,
			'fail'     => 0,
			'fallback' => 0,
			'total'    => 0,
		);
		foreach ( $rows as $r ) {
			$status = isset( $r['status'] ) ? (string) $r['status'] : '';
			$count  = isset( $r['c'] ) ? (int) $r['c'] : 0;
			if ( array_key_exists( $status, $out ) ) {
				$out[ $status ] += $count;
			}
			$out['total'] += $count;
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Maintenance
	// ---------------------------------------------------------------------

	/** Remove all log rows (truncate the table). */
	public function clear(): void {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * Escape a LIKE term. Uses $wpdb->esc_like when available; otherwise a
	 * functional fallback (so the helper is unit-testable WP-free).
	 *
	 * @param string $s
	 * @return string
	 */
	private function esc_like( string $s ): string {
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'esc_like' ) ) {
			return (string) $wpdb->esc_like( $s );
		}
		return addcslashes( $s, '_%\\' );
	}

	/**
	 * Truncate a string to a maximum length (multibyte-safe when possible).
	 *
	 * @param string $s
	 * @param int    $len
	 * @return string
	 */
	private function truncate( string $s, int $len ): string {
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $s ) <= $len ) {
				return $s;
			}
			return mb_substr( $s, 0, $len - 1 ) . "\xE2\x80\xA6";
		}
		if ( strlen( $s ) <= $len ) {
			return $s;
		}
		return substr( $s, 0, $len - 1 ) . '...';
	}
}
