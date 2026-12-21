# wp-content-changes

`tangible/wp-content-changes` tells WordPress plugins which posts changed. It reports once per request, after the save has settled.

It's shared by plugins that keep a copy of content somewhere else: a search index (SearchSync), another site (SiteSync), or a cache such as Markdown versions, llms.txt or sitemaps (the SEO plugin). It answers one question, *which posts do I need to look at again, and which should I drop?*, and leaves the actual work to each plugin.

## Model

```
core hooks ──► Collector ──(end of shutdown, or at 500 pending)──► per consumer: scope + visibility + meta filter ──► on_change / on_remove
           notes IDs + reasons                                 decided against the post as it finally stands
```

- **Capture only notes things.** Each hook records the post ID, a reason, and whether that hook saw the post as public. A save that fires a dozen hooks (post, terms, meta) collapses into one entry.
- **Decisions are made once, at flush.** Scope, visibility and the meta filter are checked against the final state of the post, so a consumer never sees a half-saved post. That covers the block editor, which writes terms and meta *after* `save_post`. (An early flush during bulk work can deliver a post twice; never half-saved.)
- **Removals need evidence.** A post is reported as removed only if this request saw it public before it was unpublished, made private, password-protected, trashed or deleted. Drafts stay silent.
- **Consumers are isolated.** Each callback runs inside try/catch and *quietly*, so its own writes (such as a cache in postmeta) never come back as changes. A consumer that throws fires `tangible_content_changes_error` and never breaks the save or another consumer.

### What it hears

| Change | Hooks | Reason |
|---|---|---|
| Post created or updated, including block-editor/REST saves, quick and bulk edit, scheduled posts going live, trash, untrash, revision restore | `wp_after_insert_post` | `created`, `saved` |
| Attachment uploaded or edited (core skips `wp_after_insert_post` for these) | `add_attachment`, `attachment_updated` | `created`, `saved` |
| Media Library attach or detach (a raw query in core) | `wp_media_attach_action` | `saved` |
| A parent becomes public or stops being public, or is deleted, so its media follow | (on the parent's save or delete) | `parent` |
| A hierarchical post's slug or parent changes, or it's deleted, so descendants' URLs change | (on the parent's save or delete) | `ancestor` |
| Post or attachment deleted | `before_delete_post`, `delete_attachment` | `deleted` |
| Meta only (ACF, Woo stock, imports), including `delete_post_meta_by_key()` | `added_`, `updated_` and `deleted_post_meta`, plus `delete_post_metadata` | `meta`, plus `meta_keys` |
| A post gains or loses a term | `added_term_relationship`, `deleted_term_relationships` | `terms` |
| A term's name, slug or parent changes, or it's deleted, so every post carrying it | `edit_terms` / `edited_term`, `delete_term` | `term_edited`, `term_deleted` |
| A term's meta changes (ACF fields on a term, say), so every post carrying it. Only for consumers that ask (`term_meta`), and the posts are looked up only then | `added_`, `updated_` and `deleted_term_meta` | `term_meta`, plus `term_meta_keys` |

Changes that come from a term (`terms`, `term_edited`, `term_deleted`, `term_meta`) name its taxonomy in `taxonomies`.

Ignored as noise: core's edit bookkeeping (`_edit_lock`, `_edit_last`, trash meta) and the oEmbed cache (`_oembed_*`), which WordPress writes while rendering, including on visitors' page views. A term edit that only changes the description doesn't fan out.

**Visibility** is SearchSync's hardened rule. It uses the resolved status (`inherit` resolves through the parent, and custom public statuses count) and excludes password protection on the post or its parent. Media of a **trashed** parent is also excluded (core would still call it public). It deliberately does not check post-type viewability, because scope is the consumer's choice.

**Changing a post's type** out of a consumer's scope counts as a removal for that consumer.

## Use

```php
use Tangible\ContentChanges\ContentChanges;

ContentChanges::watch( 'my-plugin', [
  'post_types' => [ 'post', 'page' ],      // or a closure / invokable object, read at each flush
  'visibility' => 'public',                // 'public' (default) | 'any'
  'meta'       => null,                    // null: any key | false: none | [ 'keys' ] | fn( $key, $post_id ): bool
  'term_meta'  => false,                   // false (default): none | null: any key | [ 'keys' ] | fn( $key, $taxonomy ): bool
  'on_change'  => function ( array $changes ) {
    // [ 123 => [ 'reasons' => [ 'saved', 'terms' ], 'meta_keys' => [], 'taxonomies' => [ 'category' ], 'term_meta_keys' => [] ], ... ]
    // Can arrive in several chunks. Queue the work if it's slow: this runs at shutdown,
    // in the editor's save request.
  },
  'on_remove'  => function ( array $ids ) {
    // [ 456, ... ]: left public view (or, for 'any', were deleted). Make deletes idempotent.
  },
] );
```

- **`visibility: 'public'`** is for things visitors see (search, SEO output). A post that leaves public view is removed.
- **`visibility: 'any'`** is for mirrors (site-to-site sync). Every status except auto-draft is a change, including `private` and `trash`; the consumer reads `post_status`. Only a permanent delete, or leaving scope, counts as a removal. Backfill applies the same rule.

**Queued work must be quiet too.** Callbacks already run inside `quietly()`, but a job you queue runs later, outside it. If that job writes posts or meta, or renders content (which can write the oEmbed cache), wrap it in `ContentChanges::quietly()`. Otherwise its writes come back as changes and can loop.

### Backfill (onboarding, rebuilds)

```php
// A browser-driven step: stateless, so it can resume after a failure.
$page = ContentChanges::batch( [ 'post', 'page' ], $after_id, 200 );
// [ 'ids' => [...], 'next' => 4711 | null ]

// Or in WP-CLI:
foreach ( ContentChanges::each( [ 'post' ] ) as $ids ) { ... }
```

Both take a last `$visibility` argument, `'public'` (default) or `'any'`, with the same meaning as in `watch()`. `each()` takes a page size (default 200) before it.

Pages are keyed on ID (`ID > $after`), never OFFSET, so deletes during a run never cause skips. A page can return fewer IDs than the limit (non-public posts are filtered out) and still have a `next`.

### Other

- **`ContentChanges::unwatch( $id )`** stops a consumer: from the next flush on, it hears nothing.
- **`ContentChanges::quietly( fn )`** runs a callable without recording its changes. The pause is global, so other consumers don't see those writes either.
- **`ContentChanges::flush()`** hands over now. Use it in long WP-CLI commands. It also happens on its own once 500 changes are pending, at the end of a top-level save (never in the middle of a nested one), and finally at the very end of `shutdown`.
- **`ContentChanges::is_public( $post )`** applies the visibility rule above.

### Hooks

- **`tangible_content_changes_error`** (action): `( \Throwable $error, string $consumer_id )`. Fires when a consumer's `on_change` or `on_remove` throws. The save and the other consumers carry on. With `WP_DEBUG`, the error is also written to the error log.

## Bundling

Several plugins can ship this package. Load it through an autoloader that picks the newest copy (for example `automattic/jetpack-autoloader`), so there's one class and one set of hooks on the site.

## Develop

Needs PHP 7.4+, Composer and a MySQL the tests can own (each run drops every table in that database).

```sh
composer install
mysql -uroot -e 'CREATE DATABASE IF NOT EXISTS wp_content_changes_test'
composer test
```

Override the database with `WP_TESTS_DB_NAME`, `WP_TESTS_DB_USER`, `WP_TESTS_DB_PASSWORD` and `WP_TESTS_DB_HOST`.

## Can't see

- **Writes that bypass the WordPress API:** raw `$wpdb` queries, including core's own `set_post_type()`.
- **A consumer that calls `exit` or `wp_die()`:** the rest of that batch is lost for the consumers after it.

## Not yet

- **Site-wide changes** (menus, options, permalink structure). They mean something different to each consumer, so each consumer watches its own for now.
- **Term hierarchies:** a parent term's slug change isn't cascaded to posts in its child terms, which matters only for `%category%` permalinks.
- **Comments, users, sticky posts.**
- **Multisite:** it works per site and hasn't been tested across a network.
