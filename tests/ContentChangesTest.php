<?php

use Tangible\ContentChanges\ContentChanges;

class ContentChangesTest extends WP_UnitTestCase {

  /** @var array<string, array{changes: array, removed: int[]}> */
  private $seen = [];

  public function set_up(): void {
    parent::set_up();
    ContentChanges::flush(); // Drain anything fixtures caused.
    $this->watch( 'a', [ 'post_types' => [ 'post', 'attachment' ] ] );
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

  /** Flush, then return what consumer $id saw. */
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

  // Posts.

  public function test_publishing_a_post_is_a_change(): void {
    $id = self::factory()->post->create();

    $seen = $this->seen();
    $this->assertSame( [ $id ], array_keys( $seen['changes'] ) );
    $this->assertContains( 'created', $seen['changes'][ $id ]['reasons'] );
    $this->assertSame( [], $seen['removed'] );
  }

  public function test_one_save_touching_post_terms_and_meta_is_one_entry(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    wp_update_post( [ 'ID' => $id, 'post_title' => 'New title' ] );
    wp_set_post_terms( $id, [ 'news' ], 'post_tag' );
    update_post_meta( $id, 'subtitle', 'Hello' );

    $seen = $this->seen();
    $this->assertSame( [ $id ], array_keys( $seen['changes'] ) );
    $this->assertEqualsCanonicalizing( [ 'saved', 'terms', 'meta' ], $seen['changes'][ $id ]['reasons'] );
    $this->assertSame( [ 'subtitle' ], $seen['changes'][ $id ]['meta_keys'] );
  }

  public function test_drafts_are_silent(): void {
    $id = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    update_post_meta( $id, 'subtitle', 'x' );
    wp_set_post_terms( $id, [ 'news' ], 'post_tag' );

    $seen = $this->seen();
    $this->assertSame( [], $seen['changes'] );
    $this->assertSame( [], $seen['removed'] );
  }

  public function test_unpublishing_removes(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    wp_update_post( [ 'ID' => $id, 'post_status' => 'draft' ] );

    $seen = $this->seen();
    $this->assertSame( [], $seen['changes'] );
    $this->assertSame( [ $id ], $seen['removed'] );
  }

  public function test_making_private_removes(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    wp_update_post( [ 'ID' => $id, 'post_status' => 'private' ] );

    $this->assertSame( [ $id ], $this->seen()['removed'] );
  }

  public function test_adding_a_password_removes(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    wp_update_post( [ 'ID' => $id, 'post_password' => 'secret' ] );

    $seen = $this->seen();
    $this->assertSame( [], $seen['changes'] );
    $this->assertSame( [ $id ], $seen['removed'] );
  }

  public function test_trashing_removes_and_deleting_from_trash_is_silent(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    wp_trash_post( $id );
    $this->assertSame( [ $id ], $this->seen()['removed'] );
    $this->reset_seen();

    wp_delete_post( $id, true );
    $this->assertSame( [], $this->seen()['removed'], 'Already removed when it was trashed.' );
  }

  public function test_force_deleting_a_public_post_removes(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    wp_delete_post( $id, true );

    $seen = $this->seen();
    $this->assertSame( [], $seen['changes'] );
    $this->assertSame( [ $id ], $seen['removed'] );
  }

  public function test_scheduled_post_going_live_is_a_change(): void {
    $id = self::factory()->post->create( [
      'post_status' => 'future',
      'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
    ] );
    $this->assertSame( [], $this->seen()['changes'] );

    wp_publish_post( $id );

    $this->assertSame( [ $id ], array_keys( $this->seen()['changes'] ) );
  }

  public function test_custom_public_status_counts(): void {
    register_post_status( 'graded', [ 'public' => true ] );
    $id = self::factory()->post->create( [ 'post_status' => 'graded' ] );

    $this->assertSame( [ $id ], array_keys( $this->seen()['changes'] ) );
  }

  public function test_post_types_out_of_scope_are_ignored(): void {
    self::factory()->post->create( [ 'post_type' => 'page' ] );

    $this->assertSame( [], $this->seen()['changes'] );
  }

  public function test_post_types_can_be_a_callable(): void {
    $this->watch( 'b', [ 'post_types' => function () {
      return [ 'page' ];
    } ] );
    $id = self::factory()->post->create( [ 'post_type' => 'page' ] );

    $this->assertSame( [ $id ], array_keys( $this->seen( 'b' )['changes'] ) );
  }

  // Meta.

  public function test_meta_only_change_on_a_public_post(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    update_post_meta( $id, '_price', '10' );

    $seen = $this->seen();
    $this->assertSame( [ 'meta' ], $seen['changes'][ $id ]['reasons'] );
    $this->assertSame( [ '_price' ], $seen['changes'][ $id ]['meta_keys'] );
  }

  public function test_edit_lock_is_noise(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    update_post_meta( $id, '_edit_lock', time() . ':1' );
    update_post_meta( $id, '_edit_last', 1 );

    $this->assertSame( [], $this->seen()['changes'] );
  }

  public function test_meta_false_ignores_meta_only_changes(): void {
    $this->watch( 'b', [ 'post_types' => [ 'post' ], 'meta' => false ] );
    $id = self::factory()->post->create();
    $this->reset_seen();

    update_post_meta( $id, 'anything', 'x' );

    $this->assertSame( [], $this->seen( 'b' )['changes'] );
  }

  public function test_meta_list_filters_keys(): void {
    $this->watch( 'b', [ 'post_types' => [ 'post' ], 'meta' => [ '_price' ] ] );
    $id = self::factory()->post->create();
    $this->reset_seen();

    update_post_meta( $id, '_irrelevant', 'x' );
    $this->assertSame( [], $this->seen( 'b' )['changes'] );

    update_post_meta( $id, '_price', '12' );
    $this->assertSame( [ '_price' ], $this->seen( 'b' )['changes'][ $id ]['meta_keys'] );
  }

  // Terms.

  public function test_setting_the_same_terms_is_silent(): void {
    $id = self::factory()->post->create( [ 'tags_input' => [ 'news' ] ] );
    $this->reset_seen();

    wp_set_post_terms( $id, [ 'news' ], 'post_tag' );

    $this->assertSame( [], $this->seen()['changes'] );
  }

  public function test_editing_a_term_changes_its_public_posts_only(): void {
    $term      = self::factory()->term->create( [ 'taxonomy' => 'post_tag', 'name' => 'Old' ] );
    $public    = self::factory()->post->create();
    $protected = self::factory()->post->create( [ 'post_password' => 'secret' ] );
    $draft     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    foreach ( [ $public, $protected, $draft ] as $id ) {
      wp_set_object_terms( $id, [ $term ], 'post_tag' );
    }
    $this->reset_seen();

    wp_update_term( $term, 'post_tag', [ 'name' => 'New' ] );

    $seen = $this->seen();
    $this->assertSame( [ $public ], array_keys( $seen['changes'] ), 'SearchSync #148: protected posts must not come back.' );
    $this->assertSame( [ 'term_edited' ], $seen['changes'][ $public ]['reasons'] );
    $this->assertSame( [], $seen['removed'] );
  }

  public function test_deleting_a_term_changes_its_posts(): void {
    $term = self::factory()->term->create( [ 'taxonomy' => 'post_tag' ] );
    $id   = self::factory()->post->create();
    wp_set_object_terms( $id, [ $term ], 'post_tag' );
    $this->reset_seen();

    wp_delete_term( $term, 'post_tag' );

    $this->assertContains( 'term_deleted', $this->seen()['changes'][ $id ]['reasons'] );
  }

  // Attachments.

  public function test_attachments_are_seen(): void {
    $id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
    $this->assertContains( 'created', $this->seen()['changes'][ $id ]['reasons'] );
    $this->reset_seen();

    wp_update_post( [ 'ID' => $id, 'post_excerpt' => 'A caption' ] );
    $this->assertContains( 'saved', $this->seen()['changes'][ $id ]['reasons'] );
    $this->reset_seen();

    wp_delete_attachment( $id, true );
    $this->assertSame( [ $id ], $this->seen()['removed'] );
  }

  public function test_attachments_on_drafts_and_protected_posts_are_not_public(): void {
    $draft     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    $protected = self::factory()->post->create( [ 'post_password' => 'secret' ] );
    $this->reset_seen();

    self::factory()->attachment->create( [ 'post_parent' => $draft, 'post_mime_type' => 'image/jpeg' ] );
    self::factory()->attachment->create( [ 'post_parent' => $protected, 'post_mime_type' => 'image/jpeg' ] );

    $this->assertSame( [], $this->seen()['changes'] );
  }

  // Block editor.

  public function test_block_editor_save_reports_terms_assigned_after_save_post(): void {
    wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
    $id   = self::factory()->post->create();
    $term = self::factory()->term->create( [ 'taxonomy' => 'post_tag' ] );
    $this->reset_seen();

    $request = new WP_REST_Request( 'POST', "/wp/v2/posts/$id" );
    $request->set_body_params( [ 'title' => 'Edited', 'tags' => [ $term ] ] );
    $response = rest_do_request( $request );
    $this->assertSame( 200, $response->get_status() );

    $seen = $this->seen();
    $this->assertSame( [ $id ], array_keys( $seen['changes'] ) );
    $this->assertEqualsCanonicalizing( [ 'saved', 'terms' ], array_intersect( [ 'saved', 'terms' ], $seen['changes'][ $id ]['reasons'] ) );
    $this->assertSame( [ $term ], wp_get_post_terms( $id, 'post_tag', [ 'fields' => 'ids' ] ), 'Terms are in place by flush time.' );
  }

  // Visibility "any".

  public function test_visibility_any_sees_drafts_and_removes_only_on_delete(): void {
    $this->watch( 'b', [ 'post_types' => [ 'post' ], 'visibility' => 'any' ] );

    $id = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    $this->assertSame( [ $id ], array_keys( $this->seen( 'b' )['changes'] ) );
    $this->reset_seen();

    wp_update_post( [ 'ID' => $id, 'post_status' => 'private' ] );
    $this->assertSame( [ $id ], array_keys( $this->seen( 'b' )['changes'] ) );
    $this->assertSame( [], $this->seen( 'b' )['removed'] );
    $this->reset_seen();

    wp_delete_post( $id, true );
    $this->assertSame( [ $id ], $this->seen( 'b' )['removed'] );
  }

  public function test_visibility_any_skips_auto_drafts(): void {
    $this->watch( 'b', [ 'post_types' => [ 'post' ], 'visibility' => 'any' ] );

    self::factory()->post->create( [ 'post_status' => 'auto-draft' ] );

    $this->assertSame( [], $this->seen( 'b' )['changes'] );
  }

  // Isolation.

  public function test_a_failing_consumer_does_not_stop_others(): void {
    ContentChanges::watch( 'broken', [
      'post_types' => [ 'post' ],
      'on_change'  => function () {
        throw new RuntimeException( 'Engine down' );
      },
    ] );
    $this->watch( 'z', [ 'post_types' => [ 'post' ] ] );
    $errors = [];
    add_action( 'tangible_content_changes_error', function ( $error, $consumer ) use ( &$errors ) {
      $errors[] = [ $consumer, $error->getMessage() ];
    }, 10, 2 );

    $id = self::factory()->post->create();

    $this->assertSame( [ $id ], array_keys( $this->seen( 'z' )['changes'] ) );
    $this->assertSame( [ [ 'broken', 'Engine down' ] ], $errors );
    ContentChanges::unwatch( 'broken' );
  }

  public function test_writes_inside_a_consumer_do_not_loop(): void {
    $calls = 0;
    ContentChanges::watch( 'cache', [
      'post_types' => [ 'post' ],
      'on_change'  => function ( $changes ) use ( &$calls ) {
        $calls++;
        foreach ( array_keys( $changes ) as $id ) {
          update_post_meta( $id, '_cached_markdown', 'md' );
        }
      },
    ] );

    self::factory()->post->create();
    ContentChanges::flush();
    ContentChanges::flush();

    $this->assertSame( 1, $calls );
    ContentChanges::unwatch( 'cache' );
  }

  public function test_quietly_records_nothing(): void {
    $id = self::factory()->post->create();
    $this->reset_seen();

    $result = ContentChanges::quietly( function () use ( $id ) {
      update_post_meta( $id, 'subtitle', 'x' );
      return 'done';
    } );

    $this->assertSame( 'done', $result );
    $this->assertSame( [], $this->seen()['changes'] );
  }

  // Arguments.

  public function test_watch_rejects_bad_arguments(): void {
    $this->expectException( InvalidArgumentException::class );
    ContentChanges::watch( 'bad', [ 'post_types' => [ 'post' ], 'on_change' => 'strlen', 'visibility' => 'drafts' ] );
  }
}
