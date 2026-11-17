<?php
/**
 * Read access to imported Search Console data.
 *
 * @package PaydarPress
 */

declare(strict_types=1);

namespace PaydarWP\PaydarPress\Gsc;

use PaydarWP\PaydarPress\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Search Console repository.
 */
final class GscRepository {

	/** Data older than this (from the last day it covers) is stale: not reliable for decisions. */
	public const STALE_DAYS = 30;

	/** Data older than this is aging: the owner is reminded to upload fresh exports (weekly routine). */
	public const REMIND_DAYS = 7;

	/** Kinds used while an import is being written (readers only see `page` and `query`). */
	public const STAGED = array(
		'page'  => 'page_new',
		'query' => 'query_new',
	);

	/** Latest import of this request: false = not read yet. @var array|null|false */
	private static $latest = false;

	/**
	 * Latest completed (not cleared) Search Console import with decoded summary.
	 */
	public static function latest_import(): ?array {
		global $wpdb;

		// Asked several times per screen (dashboard widget, badges): one query per request.
		if ( false !== self::$latest ) {
			return self::$latest;
		}

		$table = Schema::table( 'imports' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT * FROM {$table} WHERE type = 'gsc' AND status = 'completed' ORDER BY id DESC LIMIT 1", ARRAY_A );

		if ( ! is_array( $row ) ) {
			self::$latest = null;
			return null;
		}

		$summary        = json_decode( (string) $row['summary'], true );
		$row['summary'] = is_array( $summary ) ? $summary : array();
		self::$latest   = $row;

		return $row;
	}

	/**
	 * Forgets the cached latest import (after an import or clear in the same request).
	 */
	public static function forget(): void {
		self::$latest = false;
	}

	/**
	 * Whether Search Console data is available.
	 */
	public static function has_data(): bool {
		return null !== self::latest_import();
	}

	/**
	 * Age of the data in whole days, counted from the last day the export covers (an old file
	 * imported today is still old). Falls back to the import date when the file has no dates.
	 * Null without data.
	 */
	public static function days_since(): ?int {
		$import = self::latest_import();
		if ( null === $import ) {
			return null;
		}
		$end  = (string) ( $import['summary']['period']['end'] ?? '' );
		$time = '' !== $end ? strtotime( $end . ' 23:59:59 UTC' ) : false;
		$time = false !== $time ? $time : strtotime( $import['created_at'] . ' UTC' );
		return max( 0, (int) floor( ( time() - (int) $time ) / DAY_IN_SECONDS ) );
	}

	/**
	 * Last day covered by the data (Y-m-d), or '' when unknown.
	 */
	public static function data_end(): string {
		$import = self::latest_import();
		return (string) ( $import['summary']['period']['end'] ?? '' );
	}

	/**
	 * Freshness of the Search Console data: fresh (≤ 7 days), aging (≤ 30), stale, missing.
	 */
	public static function freshness(): string {
		$days = self::days_since();
		if ( null === $days ) {
			return 'missing';
		}
		return $days > self::STALE_DAYS ? 'stale' : ( $days > self::REMIND_DAYS ? 'aging' : 'fresh' );
	}

	/**
	 * Whether the weekly refresh is due (the data is aging or stale).
	 */
	public static function needs_refresh(): bool {
		return in_array( self::freshness(), array( 'aging', 'stale' ), true );
	}

	/**
	 * Whether the data is too old for decisions.
	 */
	public static function is_stale(): bool {
		return 'stale' === self::freshness();
	}

	/**
	 * Metrics per content item (rows that matched the item's current URL), aggregated:
	 * clicks and impressions summed, position weighted by impressions.
	 *
	 * @return array<int, array{clicks:int, impressions:int, ctr:float, position:float, prev_clicks:?int, prev_impressions:?int, prev_position:?float}>
	 */
	public static function page_metrics(): array {
		global $wpdb;

		$table = Schema::table( 'gsc' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT object_id, SUM(clicks) AS clicks, SUM(impressions) AS impressions,
				SUM(position * impressions) AS pos_weight, AVG(position) AS pos_avg,
				SUM(prev_clicks) AS prev_clicks, SUM(prev_impressions) AS prev_impressions,
				SUM(prev_position * prev_impressions) AS prev_pos_weight, AVG(prev_position) AS prev_pos_avg,
				COUNT(prev_clicks) AS has_prev
			FROM {$table} WHERE kind = 'page' AND match_state = 'matched' AND object_id IS NOT NULL GROUP BY object_id",
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$impressions      = (int) $row['impressions'];
			$prev_impressions = (int) $row['prev_impressions'];
			$has_prev         = (int) $row['has_prev'] > 0;

			$out[ (int) $row['object_id'] ] = array(
				'clicks'           => (int) $row['clicks'],
				'impressions'      => $impressions,
				'ctr'              => $impressions > 0 ? round( (int) $row['clicks'] / $impressions, 4 ) : 0.0,
				'position'         => round( $impressions > 0 ? (float) $row['pos_weight'] / $impressions : (float) $row['pos_avg'], 1 ),
				'prev_clicks'      => $has_prev ? (int) $row['prev_clicks'] : null,
				'prev_impressions' => $has_prev ? $prev_impressions : null,
				'prev_position'    => $has_prev ? round( $prev_impressions > 0 ? (float) $row['prev_pos_weight'] / $prev_impressions : (float) $row['prev_pos_avg'], 1 ) : null,
			);
		}

		return $out;
	}

	/**
	 * Search queries, most impressions first.
	 *
	 * @param int    $limit  Limit.
	 * @param int    $offset Offset.
	 * @param string $search Optional substring.
	 * @return array{items: array<int, array>, total: int}
	 */
	public static function queries( int $limit, int $offset = 0, string $search = '' ): array {
		global $wpdb;

		$table = Schema::table( 'gsc' );
		$where = "kind = 'query'";
		$args  = array();
		if ( '' !== $search ) {
			$where .= ' AND item LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT item, clicks, impressions, ctr, position, prev_clicks, prev_impressions, prev_position FROM {$table} WHERE {$where} ORDER BY impressions DESC, clicks DESC LIMIT %d OFFSET %d",
				array_merge( $args, array( $limit, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'items' => array_map( array( self::class, 'cast' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Page rows that did not match current content (archives, old URLs, deleted pages).
	 *
	 * @param int $limit Limit.
	 * @return array<int, array>
	 */
	public static function unmatched( int $limit = 200 ): array {
		global $wpdb;

		$table = Schema::table( 'gsc' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT item, object_id, match_state, clicks, impressions, ctr, position, prev_clicks, prev_impressions, prev_position FROM {$table} WHERE kind = 'page' AND match_state NOT IN ('matched', 'foreign') ORDER BY clicks DESC, impressions DESC LIMIT %d", $limit ), ARRAY_A );

		return array_map(
			static function ( $row ) {
				$item                = self::cast( $row );
				$item['object_id']   = null === $row['object_id'] ? null : (int) $row['object_id'];
				$item['match_state'] = (string) $row['match_state'];
				return $item;
			},
			(array) $rows
		);
	}

	/**
	 * Removes rows of an unfinished import.
	 */
	public static function drop_staged(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( 'DELETE FROM ' . Schema::table( 'gsc' ) . " WHERE kind IN ('page_new','query_new')" );
	}

	/**
	 * Replaces the visible data with the staged import in one short step (a transaction where
	 * the database supports it) and marks earlier imports as replaced.
	 *
	 * @param int $import_id New import.
	 */
	public static function swap_in( int $import_id ): void {
		global $wpdb;
		$t = Schema::table( 'gsc' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "DELETE FROM {$t} WHERE kind IN ('page','query')" );
		$wpdb->query( "UPDATE {$t} SET kind = 'page' WHERE kind = 'page_new'" );
		$wpdb->query( "UPDATE {$t} SET kind = 'query' WHERE kind = 'query_new'" );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'imports' ) . " SET status = 'cleared' WHERE type = 'gsc' AND status = 'completed' AND id <> %d", $import_id ) );
		// phpcs:enable
		self::forget();
	}

	/**
	 * Deletes all imported Search Console rows and marks the imports as cleared.
	 */
	public static function clear(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( 'DELETE FROM ' . Schema::table( 'gsc' ) );
		$wpdb->query( 'UPDATE ' . Schema::table( 'imports' ) . " SET status = 'cleared' WHERE type = 'gsc' AND status = 'completed'" );
		self::forget();
		// phpcs:enable
	}

	/**
	 * Casts a metrics row.
	 *
	 * @param array $row Row.
	 */
	private static function cast( array $row ): array {
		return array(
			'item'             => (string) $row['item'],
			'clicks'           => (int) $row['clicks'],
			'impressions'      => (int) $row['impressions'],
			'ctr'              => round( (float) $row['ctr'], 4 ),
			'position'         => round( (float) $row['position'], 1 ),
			'prev_clicks'      => null === $row['prev_clicks'] ? null : (int) $row['prev_clicks'],
			'prev_impressions' => null === $row['prev_impressions'] ? null : (int) $row['prev_impressions'],
			'prev_position'    => null === $row['prev_position'] ? null : round( (float) $row['prev_position'], 1 ),
		);
	}
}
