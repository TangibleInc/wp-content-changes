<?php

namespace Tangible\ContentChanges;

/**
 * Listens to core and collects what changed during this request.
 *
 * Only notes IDs and reasons. Nothing is decided here: visibility, scope and meta filtering
 * happen at flush time against the post as it finally stands, once per consumer. So a save that
 * fires a dozen hooks (post, terms, meta) collapses into one entry.
 *
 * @internal Use ContentChanges.
 */
final class Collector {

  /**
   * Meta that changes without the content changing. Ignored before any consumer filter runs.
   * Entries ending in `*` match by prefix.
   */
  const NOISE_META = [
    '_edit_lock',
    '_edit_last',
    '_encloseme',
    '_pingme',
    '_wp_trash_meta_status',
    '_wp_trash_meta_time',
    '_wp_desired_post_slug',
    '_oembed_*', // Written by WP_Embed while rendering, including on visitors' page views.
  ];

  /** Past this many pending entries, hand over at the next safe point (end of a top-level save). */
  const EARLY_FLUSH_AT = 500;

  /** How deep a hierarchy cascade goes (page → child → grandchild …). */
  const MAX_DEPTH = 20;

  /**
   * @var array<int, array{reasons: array<string,true>, meta_keys: array<string,true>, taxonomies: array<string,true>, was_public: bool, deleted: bool, post_type: ?string, previous_type: ?string}>
   */
  private $pending = [];

  /**
   * Term meta that changed, by term. Fanned out to the term's posts at flush, and only for the
   * keys some consumer asked for (`term_meta`), so a busy counter in term meta costs nothing.
   *
   * @var array<int, array{taxonomy: string, keys: array<string,true>}>
   */
  private $term_meta = [];

  /** @var int */
  private $paused = 0;

  /** @var array<int, array{name: string, slug: string, parent: int}> Term state before an edit. */
  private $terms_before = [];

  /**
   * Idempotent. Asks WordPress rather than keeping a flag, so hooks removed by someone else
   * (a test suite restoring `$wp_filter`, `remove_all_actions()`) come back on the next watch.
   */
  public function start(): void {
    if ( has_action( 'wp_after_insert_post', [ $this, 'on_after_insert' ] ) !== false ) {
      return;
    }

    add_action( 'wp_after_insert_post', [ $this, 'on_after_insert' ], 10, 4 );
    add_action( 'add_attachment', [ $this, 'on_attachment_added' ], 10, 1 );
    add_action( 'attachment_updated', [ $this, 'on_attachment_updated' ], 10, 3 );
    add_action( 'wp_media_attach_action', [ $this, 'on_media_attach' ], 10, 3 );
    add_action( 'before_delete_post', [ $this, 'on_delete' ], 10, 2 );
    add_action( 'delete_attachment', [ $this, 'on_delete' ], 10, 2 );
    add_action( 'added_post_meta', [ $this, 'on_meta' ], 10, 3 );
    add_action( 'updated_post_meta', [ $this, 'on_meta' ], 10, 3 );
    add_action( 'deleted_post_meta', [ $this, 'on_meta' ], 10, 3 );
    add_filter( 'delete_post_metadata', [ $this, 'on_delete_meta_everywhere' ], 10, 5 );
    add_action( 'added_term_relationship', [ $this, 'on_terms_changed' ], 10, 3 );
    add_action( 'deleted_term_relationships', [ $this, 'on_terms_changed' ], 10, 3 );
    add_action( 'edit_terms', [ $this, 'on_before_edit_term' ], 10, 2 );
    add_action( 'edited_term', [ $this, 'on_edited_term' ], 10, 3 );
    add_action( 'delete_term', [ $this, 'on_delete_term' ], 10, 5 );
    add_action( 'added_term_meta', [ $this, 'on_term_meta' ], 10, 3 );
    add_action( 'updated_term_meta', [ $this, 'on_term_meta' ], 10, 3 );
    add_action( 'deleted_term_meta', [ $this, 'on_term_meta' ], 10, 3 );
    // Last, so changes other shutdown callbacks make are still handed over.
    add_action( 'shutdown', [ ContentChanges::class, 'flush_all' ], PHP_INT_MAX, 0 );
  }

  // Posts.

  /**
   * Every non-attachment insert or update, including scheduled posts going live
   * (`wp_publish_post`) and block-editor saves, after REST has written terms and meta.
   */
  public function on_after_insert( $post_id, $post, $update, $post_before ): void {
    if ( ! $post instanceof \WP_Post || $post->post_type === 'revision' ) {
      return;
    }

    $post_id    = (int) $post_id;
    $before     = $post_before instanceof \WP_Post ? $post_before : null;
    $was_public = $before && Visibility::is_public( $before );

    $this->note( $post_id, $update ? 'saved' : 'created', $was_public );

    if ( $before ) {
      if ( $before->post_type !== $post->post_type && isset( $this->pending[ $post_id ] ) ) {
        $this->pending[ $post_id ]['previous_type'] = $before->post_type;
      }

      // Attachments inherit this post's visibility without being saved themselves.
      if ( $was_public !== Visibility::is_public( $post ) ) {
        $this->note_attachments_of( $post_id, $was_public );
      }

      // Descendants' URLs are built from this post's slug and parent.
      if ( ( $before->post_name !== $post->post_name || (int) $before->post_parent !== (int) $post->post_parent )
        && is_post_type_hierarchical( $post->post_type ) ) {
        $this->note_descendants_of( $post_id, $post->post_type );
      }
    }

    $this->maybe_flush_early();
  }

  /** Attachments never reach `wp_after_insert_post`: core returns early for them. */
  public function on_attachment_added( $post_id ): void {
    $this->note( (int) $post_id, 'created', false );
    $this->maybe_flush_early();
  }

  public function on_attachment_updated( $post_id, $post_after, $post_before ): void {
    $this->note(
      (int) $post_id,
      'saved',
      $post_before instanceof \WP_Post && Visibility::is_public( $post_before )
    );
    $this->maybe_flush_early();
  }

  /**
   * Media Library "Attach" / "Detach" changes `post_parent` with a raw query. The previous parent
   * is unknown here, so assume it may have been public: removals are idempotent.
   */
  public function on_media_attach( $action, $attachment_id, $parent_id ): void {
    $this->note( (int) $attachment_id, 'saved', true );
  }

  /** Runs while the post still exists, so its type and visibility can be recorded. */
  public function on_delete( $post_id, $post = null ): void {
    $post = $post instanceof \WP_Post ? $post : get_post( $post_id );
    if ( ! $post instanceof \WP_Post || $post->post_type === 'revision' ) {
      return;
    }

    $post_id    = (int) $post_id;
    $was_public = Visibility::is_public( $post );

    $this->note( $post_id, 'deleted', $was_public );

    if ( isset( $this->pending[ $post_id ] ) ) {
      $this->pending[ $post_id ]['deleted']   = true;
      $this->pending[ $post_id ]['post_type'] = $post->post_type;
    }

    if ( $post->post_type !== 'attachment' ) {
      // Core keeps their post_parent pointing at the deleted ID, so they resolve as unattached.
      $this->note_attachments_of( $post_id, $was_public );

      // Core re-parents children with a raw query, which changes their URLs.
      if ( is_post_type_hierarchical( $post->post_type ) ) {
        $this->note_descendants_of( $post_id, $post->post_type );
      }
    }
  }

  // Meta.

  public function on_meta( $meta_id, $object_id, $meta_key ): void {
    if ( self::is_noise( (string) $meta_key ) ) {
      return;
    }

    $this->note( (int) $object_id, 'meta', false, (string) $meta_key );
  }

  /**
   * `delete_post_meta_by_key()` deletes a key from every post and fires `deleted_post_meta`
   * with object ID 0. Find the posts first. Filter: returns `$check` untouched.
   */
  public function on_delete_meta_everywhere( $check, $object_id, $meta_key, $meta_value, $delete_all ) {
    if ( ! $delete_all || $this->paused || self::is_noise( (string) $meta_key ) ) {
      return $check;
    }

    global $wpdb;
    $ids = $wpdb->get_col( $wpdb->prepare(
      "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s",
      $meta_key
    ) );

    foreach ( $ids as $id ) {
      $this->note( (int) $id, 'meta', false, (string) $meta_key );
    }

    return $check;
  }

  // Terms.

  /**
   * A post gained or lost a term. These fire only for real changes, unlike `set_object_terms`,
   * which also fires when the same terms are set again (and passes no old terms in append mode).
   */
  public function on_terms_changed( $object_id, $tt_ids, $taxonomy ): void {
    if ( self::is_post_taxonomy( $taxonomy ) ) {
      $this->note( (int) $object_id, 'terms', false, null, (string) $taxonomy );
    }
  }

  public function on_before_edit_term( $term_id, $taxonomy ): void {
    $term = get_term( (int) $term_id, $taxonomy );
    if ( $term instanceof \WP_Term ) {
      $this->terms_before[ (int) $term_id ] = self::term_shape( $term );
    }
  }

  /**
   * A term's name, slug or parent shows up on (or in the URLs of) every post that carries it.
   * A description-only edit doesn't, so it fans out to nothing.
   */
  public function on_edited_term( $term_id, $tt_id, $taxonomy ): void {
    $term_id = (int) $term_id;
    $before  = $this->terms_before[ $term_id ] ?? null;
    unset( $this->terms_before[ $term_id ] );

    if ( $this->paused || ! self::is_post_taxonomy( $taxonomy ) ) {
      return;
    }

    $term = get_term( $term_id, $taxonomy );
    if ( $before && $term instanceof \WP_Term && $before === self::term_shape( $term ) ) {
      return;
    }

    $ids = get_objects_in_term( $term_id, $taxonomy );
    if ( is_wp_error( $ids ) ) {
      return;
    }

    foreach ( $ids as $id ) {
      $this->note( (int) $id, 'term_edited', false, null, (string) $taxonomy );
    }
  }

  public function on_delete_term( $term, $tt_id, $taxonomy, $deleted_term = null, $object_ids = [] ): void {
    if ( ! self::is_post_taxonomy( $taxonomy ) ) {
      return;
    }

    foreach ( (array) $object_ids as $id ) {
      $this->note( (int) $id, 'term_deleted', false, null, (string) $taxonomy );
    }
  }

  /**
   * A term's meta changed (ACF fields on a term, a plugin's own term settings). Which posts that
   * reaches is decided at flush, per consumer: see ContentChanges' `term_meta`.
   */
  public function on_term_meta( $meta_id, $term_id, $meta_key ): void {
    $term_id = (int) $term_id;
    if ( $this->paused || $term_id <= 0 ) {
      return;
    }

    $term = get_term( $term_id );
    if ( ! $term instanceof \WP_Term || ! self::is_post_taxonomy( $term->taxonomy ) ) {
      return;
    }

    if ( ! isset( $this->term_meta[ $term_id ] ) ) {
      $this->term_meta[ $term_id ] = [ 'taxonomy' => $term->taxonomy, 'keys' => [] ];
    }
    $this->term_meta[ $term_id ]['keys'][ (string) $meta_key ] = true;
  }

  // State.

  public function pause(): void {
    $this->paused++;
  }

  public function resume(): void {
    $this->paused = max( 0, $this->paused - 1 );
  }

  public function has_pending(): bool {
    return $this->pending || $this->term_meta;
  }

  /**
   * Hands over the term meta changes collected so far.
   *
   * @return array<int, array{taxonomy: string, keys: string[]}> By term ID.
   */
  public function take_term_meta(): array {
    $taken           = $this->term_meta;
    $this->term_meta = [];

    foreach ( $taken as $term_id => $entry ) {
      $taken[ $term_id ]['keys'] = array_keys( $entry['keys'] );
    }

    return $taken;
  }

  /**
   * Hands over everything collected so far and starts afresh.
   *
   * @return array<int, array{reasons: string[], meta_keys: string[], taxonomies: string[], was_public: bool, deleted: bool, post_type: ?string, previous_type: ?string}>
   */
  public function take(): array {
    $taken         = $this->pending;
    $this->pending = [];

    foreach ( $taken as $id => $entry ) {
      $taken[ $id ]['reasons']   = array_keys( $entry['reasons'] );
      $taken[ $id ]['meta_keys']  = array_keys( $entry['meta_keys'] );
      $taken[ $id ]['taxonomies'] = array_keys( $entry['taxonomies'] );
    }

    return $taken;
  }

  // Helpers.

  private function note( int $id, string $reason, bool $was_public, ?string $meta_key = null, ?string $taxonomy = null ): void {
    if ( $this->paused || $id <= 0 ) {
      return;
    }

    if ( ! isset( $this->pending[ $id ] ) ) {
      $this->pending[ $id ] = [
        'reasons'       => [],
        'meta_keys'     => [],
        'taxonomies'    => [],
        'was_public'    => false,
        'deleted'       => false,
        'post_type'     => null,
        'previous_type' => null,
      ];
    }

    $entry = &$this->pending[ $id ];

    $entry['reasons'][ $reason ] = true;
    // Evidence is sticky: once any hook saw the post public this request, it was public.
    $entry['was_public'] = $entry['was_public'] || $was_public;

    if ( $meta_key !== null ) {
      $entry['meta_keys'][ $meta_key ] = true;
    }
    if ( $taxonomy !== null ) {
      $entry['taxonomies'][ $taxonomy ] = true;
    }
  }

  private function note_attachments_of( int $parent_id, bool $was_public ): void {
    if ( $this->paused ) {
      return;
    }

    global $wpdb;
    $ids = $wpdb->get_col( $wpdb->prepare(
      "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment'",
      $parent_id
    ) );

    foreach ( $ids as $id ) {
      $this->note( (int) $id, 'parent', $was_public );
    }
  }

  /** Children's URLs include their ancestors' slugs. Breadth-first, bounded. */
  private function note_descendants_of( int $parent_id, string $post_type ): void {
    if ( $this->paused ) {
      return;
    }

    global $wpdb;
    $level = [ $parent_id ];
    $seen  = [ $parent_id => true ];

    for ( $depth = 0; $level && $depth < self::MAX_DEPTH; $depth++ ) {
      $in  = implode( ',', array_map( 'intval', $level ) );
      $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ($in) AND post_type = %s",
        $post_type
      ) ) );

      $level = [];
      foreach ( $ids as $id ) {
        if ( isset( $seen[ $id ] ) ) {
          continue; // Cycles exist in the wild.
        }
        $seen[ $id ] = true;
        $level[]     = $id;
        // A visible child of a public ancestor may already be in a consumer's copy.
        $this->note( $id, 'ancestor', true );
      }
    }
  }

  /**
   * Hand over a large backlog, but only at the end of a top-level save: never while another
   * post's save is still in progress around this one (a plugin inserting posts from `save_post`).
   */
  private function maybe_flush_early(): void {
    if ( count( $this->pending ) < self::EARLY_FLUSH_AT || $this->paused ) {
      return;
    }

    global $wp_current_filter;
    $stack = array_count_values( (array) $wp_current_filter );
    $saves = ( $stack['wp_after_insert_post'] ?? 0 ) + ( $stack['add_attachment'] ?? 0 ) + ( $stack['attachment_updated'] ?? 0 );

    if ( $saves > 1 || ! empty( $stack['save_post'] ) || ! empty( $stack['wp_insert_post'] ) ) {
      return;
    }

    ContentChanges::flush();
  }

  private static function is_noise( string $key ): bool {
    foreach ( self::NOISE_META as $noise ) {
      if ( substr( $noise, -1 ) === '*' ? strpos( $key, substr( $noise, 0, -1 ) ) === 0 : $key === $noise ) {
        return true;
      }
    }

    return false;
  }

  private static function term_shape( \WP_Term $term ): array {
    return [ 'name' => $term->name, 'slug' => $term->slug, 'parent' => (int) $term->parent ];
  }

  /** Taxonomies on posts only. `link_category` IDs are links, which could collide with post IDs. */
  private static function is_post_taxonomy( $taxonomy ): bool {
    $object = get_taxonomy( $taxonomy );
    if ( ! $object ) {
      return false;
    }

    return (bool) array_intersect( (array) $object->object_type, get_post_types() );
  }
}
