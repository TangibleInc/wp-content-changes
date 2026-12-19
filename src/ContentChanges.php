<?php

namespace Tangible\ContentChanges;

/**
 * Tells plugins which posts changed, once per request, after the dust settles.
 *
 * One set of core hooks is shared by every consumer. Each consumer says what it cares about
 * (post types, public-only or not, which meta) and gets back IDs, never a half-saved post.
 */
final class ContentChanges {

  const VERSION = '0.2.0';

  /** Posts loaded and delivered per chunk, so a huge term edit doesn't hold every post at once. */
  const CHUNK = 200;

  /** @var array<string, array{post_types: callable, visibility: string, meta: callable, term_meta: callable, on_change: callable, on_remove: ?callable}> */
  private static $consumers = [];

  /** @var Collector|null */
  private static $collector;

  /**
   * Start receiving changes.
   *
   * @param string $id   Unique per consumer, usually the plugin slug. Watching again replaces.
   * @param array  $args {
   *   @type string|string[]|\Closure     $post_types Required. Post types in scope, or a closure
   *                                                  (or invokable object) returning them, read
   *                                                  at each flush.
   *   @type string                       $visibility 'public' (default): only posts a visitor
   *                                                  could see count, and a post leaving public
   *                                                  view (or this scope) is removed. 'any': every
   *                                                  status except auto-draft; removed when
   *                                                  deleted or out of scope.
   *   @type null|false|string[]|callable $meta       Which meta changes count. null (default):
   *                                                  any key except core's noise. false: none
   *                                                  (meta-only changes are ignored). A list of
   *                                                  keys, or callable( string $key, int $post_id ): bool.
   *   @type null|false|string[]|callable $term_meta  Which term meta changes reach the posts that
   *                                                  carry the term. false (default): none. null:
   *                                                  any key. A list of keys, or
   *                                                  callable( string $key, string $taxonomy ): bool.
   *   @type callable                     $on_change  Required. Receives array<int, array{reasons:
   *                                                  string[], meta_keys: string[], taxonomies:
   *                                                  string[], term_meta_keys: string[]}> keyed by
   *                                                  post ID. Can be called more than once per
   *                                                  request (in chunks).
   *   @type callable|null                $on_remove  Receives int[] of post IDs to drop.
   * }
   */
  public static function watch( string $id, array $args ): void {
    if ( $id === '' ) {
      throw new \InvalidArgumentException( 'ContentChanges::watch() needs a consumer id.' );
    }

    self::$consumers[ $id ] = self::normalise( $args );
    self::collector()->start();
  }

  public static function unwatch( string $id ): void {
    unset( self::$consumers[ $id ] );
  }

  /**
   * Run a callable without recording the changes it makes. Consumer callbacks already run this
   * way. Queued work (a cron job, Action Scheduler) that writes posts or meta, or renders
   * content, must wrap itself in this too, or its writes come back as changes.
   *
   * The pause is global: other consumers don't see these writes either.
   *
   * @return mixed Whatever the callable returns.
   */
  public static function quietly( callable $callback ) {
    self::collector()->pause();
    try {
      return $callback();
    } finally {
      self::collector()->resume();
    }
  }

  /**
   * Hand pending changes to consumers now. Runs by itself at the very end of `shutdown`, and
   * during bulk work once 500 changes are pending. Call it yourself in a long WP-CLI command.
   */
  public static function flush(): void {
    $pending   = self::collector()->take();
    $term_meta = self::collector()->take_term_meta();
    if ( ( ! $pending && ! $term_meta ) || ! self::$consumers ) {
      return;
    }

    self::quietly( function () use ( $pending, $term_meta ) {
      $pending = self::fan_out_term_meta( $pending, $term_meta );

      foreach ( array_chunk( $pending, self::CHUNK, true ) as $chunk ) {
        $posts = self::load( array_keys( $chunk ) );

        foreach ( self::$consumers as $id => $consumer ) {
          self::deliver( $id, $consumer, $chunk, $posts );
        }
      }
    } );
  }

  /**
   * @internal The `shutdown` handler. Flushes until nothing new turns up, bounded, in case a
   * consumer's work (outside `quietly`) produces changes of its own.
   */
  public static function flush_all(): void {
    for ( $pass = 0; $pass < 3 && self::collector()->has_pending(); $pass++ ) {
      self::flush();
    }
  }

  /**
   * One page of a full backfill, for onboarding steps and rebuilds. Pages by ID, not offset, so
   * posts deleted mid-run never make it skip others.
   *
   * @param string[] $post_types
   * @return array{ids: int[], next: ?int} `next` is the `$after_id` for the following call, or
   *                                       null when done. A page can hold fewer IDs than
   *                                       `$limit` (non-public ones are filtered out) and still
   *                                       have a next page.
   */
  public static function batch( array $post_types, int $after_id = 0, int $limit = 200, string $visibility = 'public' ): array {
    self::assert_visibility( $visibility );

    return Backfill::batch( $post_types, $after_id, $limit, $visibility );
  }

  /**
   * Every in-scope ID, a page at a time.
   *
   * @param string[] $post_types
   * @return \Generator<int[]>
   */
  public static function each( array $post_types, int $limit = 200, string $visibility = 'public' ): \Generator {
    self::assert_visibility( $visibility );

    $after = 0;
    do {
      $page  = Backfill::batch( $post_types, $after, $limit, $visibility );
      $after = $page['next'];
      if ( $page['ids'] ) {
        yield $page['ids'];
      }
    } while ( $after !== null );
  }

  /** @param \WP_Post|int $post */
  public static function is_public( $post ): bool {
    return Visibility::is_public( $post );
  }

  // Internals.

  private static function collector(): Collector {
    if ( ! self::$collector ) {
      self::$collector = new Collector();
    }

    return self::$collector;
  }

  /**
   * @param int[] $ids
   * @return array<int, \WP_Post>
   */
  private static function load( array $ids ): array {
    _prime_post_caches( $ids, false, false );

    $posts = [];
    foreach ( $ids as $id ) {
      $post = get_post( $id );
      if ( $post instanceof \WP_Post ) {
        $posts[ $id ] = $post;
      }
    }

    return $posts;
  }

  /**
   * Term meta changes become changes to the posts that carry the term, but only for terms with a
   * key some consumer wants: the posts are looked up only then.
   *
   * @param array<int, array> $pending
   * @param array<int, array{taxonomy: string, keys: string[]}> $term_meta
   * @return array<int, array>
   */
  private static function fan_out_term_meta( array $pending, array $term_meta ): array {
    foreach ( $term_meta as $term_id => $change ) {
      $wanted = false;
      foreach ( self::$consumers as $consumer ) {
        foreach ( $change['keys'] as $key ) {
          if ( call_user_func( $consumer['term_meta'], $key, $change['taxonomy'] ) ) {
            $wanted = true;
            break 2;
          }
        }
      }
      if ( ! $wanted ) {
        continue;
      }

      $ids = get_objects_in_term( (int) $term_id, $change['taxonomy'] );
      if ( is_wp_error( $ids ) ) {
        continue;
      }

      foreach ( $ids as $post_id ) {
        $post_id = (int) $post_id;
        if ( ! isset( $pending[ $post_id ] ) ) {
          $pending[ $post_id ] = [
            'reasons'       => [],
            'meta_keys'     => [],
            'taxonomies'    => [],
            'was_public'    => false,
            'deleted'       => false,
            'post_type'     => null,
            'previous_type' => null,
          ];
        }
        if ( ! in_array( 'term_meta', $pending[ $post_id ]['reasons'], true ) ) {
          $pending[ $post_id ]['reasons'][] = 'term_meta';
        }
        $pending[ $post_id ]['term_meta'][] = $change;
      }
    }

    return $pending;
  }

  private static function deliver( string $id, array $consumer, array $pending, array $posts ): void {
    try {
      $types   = (array) call_user_func( $consumer['post_types'] );
      $any     = $consumer['visibility'] === 'any';
      $changes = [];
      $removed = [];

      foreach ( $pending as $post_id => $entry ) {
        $post_id = (int) $post_id;
        $post    = $posts[ $post_id ] ?? null;
        $type    = $post ? $post->post_type : $entry['post_type'];

        if ( $type === null || $type === 'revision' ) {
          continue;
        }

        $gone = $entry['deleted'] || ! $post;

        // Out of scope now. If it was in scope before this request changed its type, drop it.
        if ( ! in_array( $type, $types, true ) ) {
          $left_scope = $entry['previous_type'] !== null && in_array( $entry['previous_type'], $types, true );
          if ( $left_scope && ( $any || $entry['was_public'] ) ) {
            $removed[] = $post_id;
          }
          continue;
        }

        $meta_keys = array_values( array_filter(
          $entry['meta_keys'],
          function ( $key ) use ( $consumer, $post_id ) {
            return (bool) call_user_func( $consumer['meta'], $key, $post_id );
          }
        ) );

        // Term meta this consumer wants, and the taxonomies it came from.
        $taxonomies     = $entry['taxonomies'] ?? [];
        $term_meta_keys = [];
        foreach ( $entry['term_meta'] ?? [] as $change ) {
          foreach ( $change['keys'] as $key ) {
            if ( call_user_func( $consumer['term_meta'], $key, $change['taxonomy'] ) ) {
              $term_meta_keys[ $key ] = true;
              $taxonomies[]           = $change['taxonomy'];
            }
          }
        }
        $term_meta_keys = array_keys( $term_meta_keys );
        $taxonomies     = array_values( array_unique( $taxonomies ) );

        $reasons = $entry['reasons'];
        if ( ! $meta_keys ) {
          $reasons = array_values( array_diff( $reasons, [ 'meta' ] ) );
        }
        if ( ! $term_meta_keys ) {
          $reasons = array_values( array_diff( $reasons, [ 'term_meta' ] ) );
        }
        if ( ! $reasons ) {
          continue; // Only meta this consumer ignores.
        }

        $change = [
          'reasons'        => $reasons,
          'meta_keys'      => $meta_keys,
          'taxonomies'     => $taxonomies,
          'term_meta_keys' => $term_meta_keys,
        ];

        if ( $any ) {
          if ( $gone ) {
            $removed[] = $post_id;
          } elseif ( $post->post_status !== 'auto-draft' ) {
            $changes[ $post_id ] = $change;
          }
          continue;
        }

        if ( ! $gone && Visibility::is_public( $post ) ) {
          $changes[ $post_id ] = $change;
        } elseif ( $entry['was_public'] ) {
          $removed[] = $post_id;
        }
        // Otherwise it was never public as far as this request knows: nothing to tell.
      }

      if ( $changes ) {
        call_user_func( $consumer['on_change'], $changes );
      }
      if ( $removed && $consumer['on_remove'] ) {
        call_user_func( $consumer['on_remove'], $removed );
      }
    } catch ( \Throwable $error ) {
      self::report( $error, $id );
    }
  }

  /** One consumer failing never breaks a save or another consumer, and neither does a listener. */
  private static function report( \Throwable $error, string $id ): void {
    try {
      do_action( 'tangible_content_changes_error', $error, $id );
    } catch ( \Throwable $listener_error ) {
      $error = $listener_error;
    }

    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
      error_log( sprintf( '[wp-content-changes] %s: %s', $id, $error->getMessage() ) );
    }
  }

  private static function normalise( array $args ): array {
    $post_types = $args['post_types'] ?? null;

    if ( is_string( $post_types ) && $post_types !== '' ) {
      $post_types = [ $post_types ];
    }

    if ( is_array( $post_types ) ) {
      $list = $post_types;
      if ( ! $list || array_filter( $list, 'is_string' ) !== $list ) {
        throw new \InvalidArgumentException( 'ContentChanges::watch(): post_types is a list of post type names, or a closure.' );
      }
      $post_types = function () use ( $list ) {
        return $list;
      };
    } elseif ( ! ( $post_types instanceof \Closure || ( is_object( $post_types ) && is_callable( $post_types ) ) ) ) {
      // Closures and invokable objects only: [ $object, 'method' ] and 'function_name' look
      // like lists and names, and would otherwise match nothing, silently.
      throw new \InvalidArgumentException( 'ContentChanges::watch(): post_types is a list of post type names, or a closure.' );
    }

    if ( empty( $args['on_change'] ) || ! is_callable( $args['on_change'] ) ) {
      throw new \InvalidArgumentException( 'ContentChanges::watch() needs a callable on_change.' );
    }

    $visibility = $args['visibility'] ?? 'public';
    self::assert_visibility( $visibility );

    $meta      = self::key_filter( array_key_exists( 'meta', $args ) ? $args['meta'] : null, 'meta' );
    $term_meta = self::key_filter( array_key_exists( 'term_meta', $args ) ? $args['term_meta'] : false, 'term_meta' );

    return [
      'post_types' => $post_types,
      'visibility' => $visibility,
      'meta'       => $meta,
      'term_meta'  => $term_meta,
      'on_change'  => $args['on_change'],
      'on_remove'  => isset( $args['on_remove'] ) && is_callable( $args['on_remove'] ) ? $args['on_remove'] : null,
    ];
  }

  /**
   * null: every key. false: none. A list of keys. Or a callable deciding per key.
   *
   * @param mixed $filter
   */
  private static function key_filter( $filter, string $name ): callable {
    if ( $filter === null ) {
      return '__return_true';
    }
    if ( $filter === false ) {
      return '__return_false';
    }
    if ( is_array( $filter ) && array_filter( $filter, 'is_string' ) === $filter ) {
      $keys = $filter;
      return function ( $key ) use ( $keys ) {
        return in_array( $key, $keys, true );
      };
    }
    if ( is_callable( $filter ) ) {
      return $filter;
    }

    throw new \InvalidArgumentException( "ContentChanges::watch(): {$name} is null, false, a list of keys or a callable." );
  }

  private static function assert_visibility( $visibility ): void {
    if ( ! in_array( $visibility, [ 'public', 'any' ], true ) ) {
      throw new \InvalidArgumentException( "ContentChanges: visibility is 'public' or 'any'." );
    }
  }
}
