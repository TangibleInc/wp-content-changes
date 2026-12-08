<?php

namespace Tangible\ContentChanges;

/**
 * Pages through every in-scope post by ID (keyset), so the run survives deletes and inserts
 * mid-way and costs the same on page 500 as on page 1.
 *
 * @internal Use ContentChanges::batch() or ContentChanges::each().
 */
final class Backfill {

  /**
   * @param string[] $post_types
   * @return array{ids: int[], next: ?int}
   */
  public static function batch( array $post_types, int $after_id, int $limit, string $visibility ): array {
    global $wpdb;

    $post_types = array_values( array_filter( array_map( 'strval', $post_types ) ) );
    $limit      = max( 1, min( 1000, $limit ) );

    if ( ! $post_types ) {
      return [ 'ids' => [], 'next' => null ];
    }

    $types_in = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

    if ( $visibility === 'any' ) {
      $sql = $wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts}
         WHERE post_type IN ($types_in) AND post_status <> 'auto-draft' AND ID > %d
         ORDER BY ID ASC LIMIT %d",
        array_merge( $post_types, [ $after_id, $limit ] )
      );
    } else {
      $statuses    = Visibility::public_statuses();
      $statuses_in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
      $sql         = $wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts}
         WHERE post_type IN ($types_in) AND post_status IN ($statuses_in) AND ID > %d
         ORDER BY ID ASC LIMIT %d",
        array_merge( $post_types, $statuses, [ $after_id, $limit ] )
      );
    }

    $scanned = array_map( 'intval', (array) $wpdb->get_col( $sql ) );
    $next    = count( $scanned ) === $limit ? end( $scanned ) : null;

    if ( $visibility !== 'any' && $scanned ) {
      // The status filter only widens (`inherit` lets in media on drafts); decide per post.
      _prime_post_caches( $scanned, false, false );
      $scanned = array_values( array_filter( $scanned, [ Visibility::class, 'is_public' ] ) );
    }

    return [ 'ids' => $scanned, 'next' => $next ];
  }
}
