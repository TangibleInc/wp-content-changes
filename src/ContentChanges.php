<?php

namespace Tangible\ContentChanges;

/**
 * Tells plugins which posts changed, once per request, after the dust settles.
 *
 * One set of core hooks is shared by every consumer. Each consumer says what it cares about
 * (post types, public-only or not, which meta) and gets back IDs, never a half-saved post.
 */
final class ContentChanges {

  const VERSION = '0.1.0';

  /** Posts loaded and delivered per chunk, so a huge term edit doesn't hold every post at once. */
  const CHUNK = 200;

  /** @var array<string, array{post_types: callable, visibility: string, meta: callable, on_change: callable, on_remove: ?callable}> */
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
   *   @type callable                     $on_change  Required. Receives array<int, array{reasons:
   *                                                  string[], meta_keys: string[]}> keyed by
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
    $pending = self::collector()->take();
    if ( ! $pending || ! self::$consumers ) {
      return;
    }

    self::quietly( function () use ( $pending ) {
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

        $reasons = $entry['reasons'];
        if ( ! $meta_keys ) {
          $reasons = array_values( array_diff( $reasons, [ 'meta' ] ) );
        }
        if ( ! $reasons ) {
          continue; // Only meta this consumer ignores.
        }

        if ( $any ) {
          if ( $gone ) {
            $removed[] = $post_id;
          } elseif ( $post->post_status !== 'auto-draft' ) {
            $changes[ $post_id ] = [ 'reasons' => $reasons, 'meta_keys' => $meta_keys ];
          }
          continue;
        }

        if ( ! $gone && Visibility::is_public( $post ) ) {
          $changes[ $post_id ] = [ 'reasons' => $reasons, 'meta_keys' => $meta_keys ];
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

    $meta = array_key_exists( 'meta', $args ) ? $args['meta'] : null;

    if ( $meta === null ) {
      $meta = '__return_true';
    } elseif ( $meta === false ) {
      $meta = '__return_false';
    } elseif ( is_array( $meta ) && array_filter( $meta, 'is_string' ) === $meta ) {
      $keys = $meta;
      $meta = function ( $key ) use ( $keys ) {
        return in_array( $key, $keys, true );
      };
    } elseif ( ! is_callable( $meta ) ) {
      throw new \InvalidArgumentException( 'ContentChanges::watch(): meta is null, false, a list of keys or a callable.' );
    }

    return [
      'post_types' => $post_types,
      'visibility' => $visibility,
      'meta'       => $meta,
      'on_change'  => $args['on_change'],
      'on_remove'  => isset( $args['on_remove'] ) && is_callable( $args['on_remove'] ) ? $args['on_remove'] : null,
    ];
  }

  private static function assert_visibility( $visibility ): void {
    if ( ! in_array( $visibility, [ 'public', 'any' ], true ) ) {
      throw new \InvalidArgumentException( "ContentChanges: visibility is 'public' or 'any'." );
    }
  }
}
