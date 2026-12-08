<?php

use Tangible\ContentChanges\ContentChanges;

/**
 * One test per finding from the first review. Each failed before its fix.
 */
class ReviewFindingsTest extends WP_UnitTestCase {

  /** @var array<string, array{changes: array, removed: int[]}> */
  private $seen = [];

  public function set_up(): void {
    parent::set_up();
    ContentChanges::flush();
    $this->watch( 'a', [ 'post_types' => [ 'post', 'page', 'attachment' ] ] );
  }

  public function tear_down(): void {
    foreach ( array_keys( $this->seen ) as $id ) {
      ContentChanges::unwatch( $id );
    }
    $this->seen = [];
    ContentChanges::flush();
    parent::tear_down();
  }

  private function watch( string $id, array $args ): void {
    $this->seen[ $id ] = [ 'changes' => [], 'removed' => [] ];
    ContentChanges::watch( $id, $args + [
      'on_change' => function ( $changes ) use ( $id ) {
        $this->seen[ $id ]['changes'] = $this->seen[ $id ]['changes'] + $changes;
      },
      'on_remove' => function ( $ids ) use ( $id ) {
        $this->seen[ $id ]['removed'] = array_merge( $this->seen[ $id ]['removed'], $ids );
      },
    ] );
  }

  private function seen( string $id = 'a' ): array {
    ContentChanges::flush();
    return $this->seen[ $id ];
  }

  private function reset_seen(): void {
    ContentChanges::flush();
    foreach ( $this->seen as $id => $_ ) {
      $this->seen[ $id ] = [ 'changes' => [], 'removed' => [] ];
    }
  }

  private function image( int $parent = 0 ): int {
    return self::factory()->attachment->create( [ 'post_parent' => $parent, 'post_mime_type' => 'image/jpeg' ] );
  }

  // 1. Attachments follow their parent's visibility.

  public function test_parent_going_private_removes_its_media(): void {
    $parent = self::factory()->post->create();
    $media  = $this->image( $parent );
    $this->reset_seen();

    wp_update_post( [ 'ID' => $parent, 'post_status' => 'private' ] );

    $this->assertEqualsCanonicalizing( [ $parent, $media ], $this->seen()['removed'] );
  }

  public function test_parent_getting_a_password_removes_its_media(): void {
    $parent = self::factory()->post->create();
    $media  = $this->image( $parent );
    $this->reset_seen();

    wp_update_post( [ 'ID' => $parent, 'post_password' => 'secret' ] );

    $this->assertContains( $media, $this->seen()['removed'] );
  }

  public function test_draft_parent_published_brings_its_media(): void {
    $parent = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    $media  = $this->image( $parent );
    $this->reset_seen();

    wp_update_post( [ 'ID' => $parent, 'post_status' => 'publish' ] );

    $this->assertEqualsCanonicalizing( [ $parent, $media ], array_keys( $this->seen()['changes'] ) );
  }

  public function test_trashed_parent_removes_its_media(): void {
    $parent = self::factory()->post->create();
    $media  = $this->image( $parent );
    $this->reset_seen();

    wp_trash_post( $parent );

    $this->assertContains( $media, $this->seen()['removed'] );
    $this->assertFalse( ContentChanges::is_public( $media ) );
  }

  public function test_deleting_a_private_parent_reports_its_now_unattached_media(): void {
    $parent = self::factory()->post->create( [ 'post_status' => 'private' ] );
    $media  = $this->image( $parent );
    $this->reset_seen();

    wp_delete_post( $parent, true );

    // Core leaves post_parent pointing at the deleted post, which resolves as unattached: public.
    $this->assertTrue( ContentChanges::is_public( $media ) );
    $this->assertArrayHasKey( $media, $this->seen()['changes'] );
  }

  public function test_media_library_attach_to_a_draft_removes(): void {
    $draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    $media = $this->image();
    $this->reset_seen();

    // What wp_media_attach_action() does: a raw update, then the action.
    global $wpdb;
    $wpdb->update( $wpdb->posts, [ 'post_parent' => $draft ], [ 'ID' => $media ] );
    clean_post_cache( $media );
    do_action( 'wp_media_attach_action', 'attach', $media, $draft );

    $this->assertSame( [ $media ], $this->seen()['removed'] );
  }

  // 2. Leaving a consumer's scope by changing post type.

  public function test_changing_post_type_out_of_scope_removes(): void {
    $this->watch( 'posts', [ 'post_types' => [ 'post' ] ] );
    $id = self::factory()->post->create();
    $this->reset_seen();

    wp_update_post( [ 'ID' => $id, 'post_type' => 'page' ] );

    $this->assertSame( [ $id ], $this->seen( 'posts' )['removed'] );
    $this->assertArrayHasKey( $id, $this->seen( 'a' )['changes'], 'Still in scope for a consumer watching pages.' );
  }

  // 3. A throwing error listener can't break a save.

  public function test_a_throwing_error_listener_is_contained(): void {
    ContentChanges::watch( 'broken', [
      'post_types' => [ 'post' ],
      'on_change'  => function () {
        throw new RuntimeException( 'Engine down' );
      },
    ] );
    add_action( 'tangible_content_changes_error', function () {
      throw new LogicException( 'Logger down' );
    } );

    $id = self::factory()->post->create();
    ContentChanges::flush(); // Must not throw.

    $this->assertArrayHasKey( $id, $this->seen['a']['changes'] );
    ContentChanges::unwatch( 'broken' );
  }

  // 4. Removing terms.

  public function test_removing_a_term_is_a_change(): void {
    $id = self::factory()->post->create( [ 'tags_input' => [ 'a', 'b' ] ] );
    $this->reset_seen();

    wp_remove_object_terms( $id, 'a', 'post_tag' );

    $this->assertContains( 'terms', $this->seen()['changes'][ $id ]['reasons'] );
  }

  public function test_appending_a_term_already_there_is_silent(): void {
    $id = self::factory()->post->create( [ 'tags_input' => [ 'a' ] ] );
    $this->reset_seen();

    wp_set_post_terms( $id, [ 'a' ], 'post_tag', true );

    $this->assertSame( [], $this->seen()['changes'] );
  }

  // 5. Deleting a meta key from every post.

  public function test_delete_post_meta_by_key_reports_each_post(): void {
    $one = self::factory()->post->create();
    $two = self::factory()->post->create();
    update_post_meta( $one, 'legacy', 'x' );
    update_post_meta( $two, 'legacy', 'y' );
    $this->reset_seen();

    delete_post_meta_by_key( 'legacy' );

    $this->assertEqualsCanonicalizing( [ $one, $two ], array_keys( $this->seen()['changes'] ) );
  }

  // 6. oEmbed cache writes on page views are noise.

  public function test_oembed_cache_is_noise(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    update_post_meta( $id, '_oembed_' . md5( 'x' ), '<iframe></iframe>' );
    update_post_meta( $id, '_oembed_time_' . md5( 'x' ), time() );

    $this->assertSame( [], $this->seen()['changes'] );
  }

  // 7. post_types that look like lists but are callables.

  public function test_array_callable_post_types_is_rejected(): void {
    $this->expectException( InvalidArgumentException::class );
    ContentChanges::watch( 'bad', [
      'post_types' => [ new ArrayObject(), 'getArrayCopy' ],
      'on_change'  => '__return_null',
    ] );
  }

  public function test_invokable_object_post_types_works(): void {
    $types = new class() {
      public function __invoke() {
        return [ 'page' ];
      }
    };
    $this->watch( 'b', [ 'post_types' => $types ] );

    $id = self::factory()->post->create( [ 'post_type' => 'page' ] );

    $this->assertArrayHasKey( $id, $this->seen( 'b' )['changes'] );
  }

  // 8. Hierarchies: a parent's slug is in its descendants' URLs.

  public function test_parent_page_slug_change_reports_descendants(): void {
    $parent     = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'about' ] );
    $child      = self::factory()->post->create( [ 'post_type' => 'page', 'post_parent' => $parent ] );
    $grandchild = self::factory()->post->create( [ 'post_type' => 'page', 'post_parent' => $child ] );
    $this->reset_seen();

    wp_update_post( [ 'ID' => $parent, 'post_name' => 'about-us' ] );

    $seen = $this->seen();
    $this->assertEqualsCanonicalizing( [ $parent, $child, $grandchild ], array_keys( $seen['changes'] ) );
    $this->assertSame( [ 'ancestor' ], $seen['changes'][ $grandchild ]['reasons'] );
  }

  public function test_deleting_a_parent_page_reports_its_reparented_children(): void {
    $parent = self::factory()->post->create( [ 'post_type' => 'page' ] );
    $child  = self::factory()->post->create( [ 'post_type' => 'page', 'post_parent' => $parent ] );
    $this->reset_seen();

    wp_delete_post( $parent, true );

    $seen = $this->seen();
    $this->assertSame( [ $parent ], $seen['removed'] );
    $this->assertArrayHasKey( $child, $seen['changes'] );
  }

  // 11. Term edits only fan out when posts would show the difference.

  public function test_term_description_edit_is_silent(): void {
    $term = self::factory()->term->create( [ 'taxonomy' => 'post_tag' ] );
    $id   = self::factory()->post->create();
    wp_set_object_terms( $id, [ $term ], 'post_tag' );
    $this->reset_seen();

    wp_update_term( $term, 'post_tag', [ 'description' => 'Now with a description' ] );
    $this->assertSame( [], $this->seen()['changes'] );

    wp_update_term( $term, 'post_tag', [ 'slug' => 'renamed' ] );
    $this->assertArrayHasKey( $id, $this->seen()['changes'] );
  }
}
