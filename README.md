# WP Complete Export

Exports any post types from one WordPress site and imports them into another, with images, files, terms, comments, menus and fields. Every ID and URL is remapped to the receiving site.

## Use

1. Download `wp-complete-export-<version>.zip` from the [latest release](https://github.com/joelwilsonmt/wp-complete-export/releases/latest) (not "Source code") and install it on both sites (PHP 7.4+, WordPress 6.0+; importing needs the PHP zip extension).
2. Old site: Tools > Complete Export. Choose post types, create the export, download it.
3. New site: Tools > Complete Export > Import. Upload, review, import. Activate ACF first if you want field groups to come too.

Or with WP-CLI, which suits large sites:

    wp complete-export export --post_type=book,page --output=books.zip
    wp complete-export import books.zip --existing=update

## What gets remapped

- Featured images, post parents, authors (by author slug), nav menu items, comments
- Block, shortcode and HTML references in content; image URLs at every size; links to the old site
- ACF: all ID fields, including in repeaters, flexible content, clones, ACF blocks and term fields
- Elementor, Beaver Builder, WPBakery, Divi, Bricks, and others that store `{id, url}` pairs
- Meta Box, Pods, Carbon Fields, WooCommerce, Yoast, Rank Math, SEOPress keys
- Unknown keys whose name looks like an image (`hero_image_id`) and whose value is a real attachment ID
- Anything else: list the key under Settings on the exporting site, or use the `wpce_meta_rules` filter

A reference that cannot be resolved is cleared and listed in the report, rather than left pointing at the wrong item. Links such as `?p=12` to posts that were not imported keep pointing at the old site.

## Importing again

"Skip" leaves posts that are already here alone. "Update" overwrites them, keeping a revision where the post type supports it. Terms, media, menus and ACF field groups the site had before are reused, never changed. When an image file changed at the source, the new one is added next to the old one, which stays in the library.

If an import is interrupted, reopen its address or run the same WP-CLI command to continue. An item that crashes PHP three times is skipped and reported.

## Sharing an export

Exports leave out account and commenter emails, IP addresses, user agents, unapproved comments and editor notes. Orders, subscriptions and known form-entry types cannot be exported. Other types without public pages must be ticked one by one, because they may hold private records. Coupons lose their email restrictions and usage history, and arrive as drafts if they had such a restriction. Authors are matched by their public author slug (which WordPress derives from the login unless you change it); commenters lose their Gravatar. For a zip you will share publicly, choose "Published only", which also leaves out password-protected posts, and check your content and custom fields yourself: whatever is in them (a form's notification address, say) is exported as is.

## What does not travel

- Users, options, ACF options pages, widgets, menu locations, theme templates, WooCommerce orders
- Meta Box, Pods and Carbon Fields definitions (their values do)
- Meta holding PHP objects other than stdClass (skipped and reported, for security)
- Oxygen: its shortcodes are signed per site
- HTML such as iframes and scripts, if the person importing may not post it (site administrators on multisite); reported
- Paid WooCommerce downloads, unless WooCommerce is active on the receiving site
- Custom permissions of a post type: until your theme or a plugin registers it, only administrators can manage it
- File types the receiving site does not allow, such as SVG without an SVG plugin

## How it works

`Rewriter` finds references. On export it feeds a `Collector`, on import a `Resolver`, so both sides always agree on what counts as a reference. Field definitions known to the source ship in the package. Import creates everything first and fills it in second, so order does not matter. Imported objects carry `_wpce_source` meta, which is how repeat imports find them.

Hooks: `wpce_meta_rules`, `wpce_upload_urls` (CDN addresses), `wpce_excluded_post_types`, `wpce_export_post`, `wpce_import_post`, `wpce_comment_types`, `wpce_comment_meta_keys`, `wpce_post_imported`, `wpce_import_finished`.

## Test

    tests/all.sh              # everything below except woo.sh, side by side
    php tests/unit.php        # no WordPress needed
    tests/integration.sh      # full round trips with field plugins and page builders
    tests/edge.sh             # partial imports, clashes, privacy, updates, admin screens; receiver is WP 6.0 on PHP 7.4
    tests/woo.sh              # real WooCommerce; run after integration.sh
    dev/up.sh                 # just the sites, on ports 18081-18085, admin/admin
    docker compose -f dev/compose.yml down -v

The Docker suites reset their sites.

## Build

`./build.sh` writes the installable zip to `dist/`.
