<?php

namespace Tangible\ContentChanges;

/**
 * Could a visitor see this post?
 *
 * Ported from SearchSync's indexable-status.php, which is the hardened answer:
 *
 * - It asks WordPress instead of listing statuses. `get_post_status()` resolves an attachment's
 *   `inherit` through its parent (unattached reads as `publish`), and `is_post_status_viewable()`
 *   honours custom public statuses that plugins register (LearnDash `graded`, for example).
 * - A password-protected post is `publish` but not public. Its attachments aren't either.
 * - It deliberately does NOT ask `is_post_type_viewable()`. Scope by post type is the consumer's
 *   choice (`post_types`), and some consumers sync non-public types on purpose.
 */
final class Visibility {

  /**
   * @param \WP_Post|int $post A post object is used as given (so a `$post_before` snapshot
   *                           answers for the moment it was taken). An ID is looked up.
   */
  public static function is_public( $post ): bool {
    $post = get_post( $post );

    if ( ! $post instanceof \WP_Post ) {
      return false;
    }

    if ( $post->post_password !== '' ) {
      return false;
    }

    if ( $post->post_type === 'attachment' && $post->post_parent ) {
      $parent = get_post( $post->post_parent );
      // Core resolves a trashed parent to its pre-trash status, so its media would still read as
      // public. Media of a trashed post shouldn't stay in search results or sitemaps.
      if ( $parent instanceof \WP_Post && ( $parent->post_password !== '' || $parent->post_status === 'trash' ) ) {
        return false;
      }
    }

    return is_post_status_viewable( get_post_status( $post ) );
  }

  /**
   * Statuses a query needs in order to see every public post: every status
   * `is_post_status_viewable()` accepts (the same rule `is_public()` uses), plus `inherit`, which
   * every attachment is stored with and which resolves through the parent.
   *
   * This only widens what a query returns. `is_public()` decides per post.
   *
   * @return string[]
   */
  public static function public_statuses(): array {
    $statuses   = array_values( array_filter( get_post_stati(), 'is_post_status_viewable' ) );
    $statuses[] = 'inherit';

    return array_values( array_unique( $statuses ) );
  }
}
