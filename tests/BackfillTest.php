<?php

use Tangible\ContentChanges\ContentChanges;

class BackfillTest extends WP_UnitTestCase {

  public function test_pages_by_id_and_filters_non_public(): void {
    $public = self::factory()->post->create_many( 5 );
    self::factory()->post->create( [ 'post_status' => 'draft' ] );
    self::factory()->post->create( [ 'post_status' => 'private' ] );
    self::factory()->post->create( [ 'post_password' => 'secret' ] );
    self::factory()->post->create( [ 'post_type' => 'page' ] );

    $seen = [];
    foreach ( ContentChanges::each( [ 'post' ], 2 ) as $ids ) {
      $seen = array_merge( $seen, $ids );
    }

    $this->assertSame( $public, $seen );
  }

  public function test_a_delete_mid_run_skips_nothing(): void {
    $ids = self::factory()->post->create_many( 6 );

    $first = ContentChanges::batch( [ 'post' ], 0, 3 );
    $this->assertSame( array_slice( $ids, 0, 3 ), $first['ids'] );

    wp_delete_post( $ids[0], true ); // OFFSET paging would now skip $ids[3].

    $second = ContentChanges::batch( [ 'post' ], $first['next'], 3 );
    $this->assertSame( array_slice( $ids, 3, 3 ), $second['ids'] );

    $third = ContentChanges::batch( [ 'post' ], (int) $second['next'], 3 );
    $this->assertSame( [], $third['ids'] );
    $this->assertNull( $third['next'] );
  }

  public function test_visibility_any_matches_live_rules(): void {
    $draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    $trash = self::factory()->post->create( [ 'post_status' => 'trash' ] );
    $auto  = self::factory()->post->create( [ 'post_status' => 'auto-draft' ] );

    $page = ContentChanges::batch( [ 'post' ], 0, 50, 'any' );

    $this->assertContains( $draft, $page['ids'] );
    $this->assertContains( $trash, $page['ids'], 'Live "any" reports trash as a change; backfill agrees.' );
    $this->assertNotContains( $auto, $page['ids'] );
  }

  public function test_rejects_unknown_visibility(): void {
    $this->expectException( InvalidArgumentException::class );
    ContentChanges::batch( [ 'post' ], 0, 10, 'drafts' );
  }

  public function test_includes_media_but_not_media_on_drafts(): void {
    $draft     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
    $loose     = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
    $on_draft  = self::factory()->attachment->create( [ 'post_parent' => $draft, 'post_mime_type' => 'image/jpeg' ] );

    $page = ContentChanges::batch( [ 'attachment' ], 0, 50 );

    $this->assertContains( $loose, $page['ids'] );
    $this->assertNotContains( $on_draft, $page['ids'] );
  }
}
