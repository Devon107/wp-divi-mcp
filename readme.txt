=== WP Divi MCP ===
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Built-in MCP server so Claude can manage a WordPress site and build Divi 5 pages.

== Description ==

WP Divi MCP adds a Model Context Protocol (MCP) endpoint to your site. Create a connection URL under Settings > Divi MCP and add it to Claude as a custom connector. Claude can then read and manage content, media, menus and settings, and build Divi 5 pages (Divi theme required for the Divi tools).

Source code, releases and issues: https://github.com/Devon107/wp-divi-mcp (by the WP Divi MCP contributors).

Connection URLs contain a secret token. Treat them like passwords, revoke them when you are done, and serve the site over HTTPS.

== Installation ==

1. Upload the zip under Plugins > Add New Plugin > Upload Plugin and activate it.
2. Deactivate the "Divi 5 MCP Companion" plugin if it is installed.
3. Go to Settings > Divi MCP and create a connection.
4. Add the URL to Claude as a custom connector, or use "Download for Claude Desktop" to install a Claude Desktop extension for that connection. The extension runs on your computer, so it also works on hosts that block Anthropic's cloud connector (such as WP Engine).

== Changelog ==

= 0.6.1 =
* New: in a translation, global modules inside other global modules are translated too, dynamic values inside a text are protected, and attributes such as class or src cannot change.
* New: `i18n_status` warns when the Theme Builder footer cannot be read, and when Polylang and WPML are both active. `i18n_extract` and `i18n_create_translation` warn about tags, such as an iframe, that your account cannot save.
* New: `not_shown` in the translation tools lists the languages of translations that you may not read.
* New: `divi_list_presets` shows the priority of a preset when it is not the usual one.
* Changed: adding or detaching a component needs access to the Divi Library in Divi's role editor.
* Changed: `dry_run` of `divi_save_preset` works on a preset in use without `confirm_in_use`, and warns about it.
* Fixed: the eyebrow of a centered or right-aligned `section_header` stayed on the left.
* Fixed: in `divi_edit_layout`, `{}` inside `set` was stored as `[]`, a list was accepted as `set`, and `first_child` and `last_child` reversed the order of blocks in an empty container.
* Fixed: changing a preset could delete data in it that is not style.
* Fixed: a component stayed in the library when another plugin failed while it was created.
* Fixed: with WPML, a new translation could not take the place of one in the trash. Tested only with a stand-in for WPML.
* Fixed: a post whose creation failed could stay published on a site without a trash.

= 0.6.0 =
* New: Divi components (global sections, rows and modules). `divi_list_components` lists them, where each one is used and which fields a page may change; `divi_create_component` turns a section, row or module of a page into one, and the page looks the same.
* New: `component` in a layout tree shows a component of the site, in every tool that takes a layout.
* New: in `divi_edit_layout`, `update` on a component changes the values that the page has of its own, and `detach` replaces it with an independent copy.
* New: changing the original of a component names the published pages that will change, keeps its single main block, and clears the CSS that Divi generated for the site.
* New: a component that is in use cannot go to the trash or stop being published.
* New: the reference `divi://guide/components`.
* Changed: `divi_apply_layout` no longer replaces the original of a component. Use `divi_edit_layout`.

= 0.5.0 =
* New: Divi presets. `divi_list_presets` lists them and shows where each one is used; `divi_save_preset` creates one from an existing module or from scratch, and changes one. Only style is stored, never text or links. All presets are backed up first, and a preset that is the default or is used by published content needs `confirm_in_use`.
* New: `set_preset` in `divi_edit_layout` assigns presets to a module, and `clear_styles` removes the values of its own that would hide them.
* New: `preset` in every helper of a layout tree.
* New: a warning when a layout names a preset that the site does not have.
* New: the reference `divi://guide/presets`.

= 0.4.1 =
* New: `loop` in a layout. A section, row, column or group can be created already looped, in `divi_edit_layout` (`insert`), `divi_create_page` and `divi_apply_layout`, so a published page never shows the card without its loop.
* New: `align` for the `icon` helper.
* Fixed: icons over left-aligned text came out centered. Icons and icon badges in new layouts now follow their column or group, or the text beside them. Icons in existing pages do not change.
* Fixed: `align` of `body_text`, and of the intro of `section_header`, had no effect in Divi 5.21: the text stayed on the left. It now uses the Text Alignment setting of the module.
* New: a warning when an icon in markup, or in an edited page, will not line up with the content around it.

= 0.4.0 =
* New: `divi_edit_layout` changes part of a Divi page without resending it: insert, update, move, duplicate or remove sections, rows and modules. The rest of the page stays exactly as it was. It backs up first, has a dry run, and refuses the edit if the page changed since it was inspected.
* New: Divi loops. `divi_edit_layout` can set up, change or turn off a loop over posts, and the `$loop_field` helper writes the title, image, excerpt, date, link, author, terms or a custom field of each post.
* New: `divi_inspect_page` shows a reference for every block, reads one block with `mode: "block"`, and returns a `content_hash`.
* New: the reference `divi://guide/editing` explains partial edits and loops, with examples.
* Tested with Divi 5.21.0.

= 0.3.1 =
* New: large pages are translated in parts. `i18n_extract` takes `offset` and returns at most 100 segments or about 30 KB of text per call, with `total_segments` and `next_offset`. `i18n_create_translation` takes `stage=true` to keep a batch for 6 hours; the final call without `stage` creates the draft from all batches. Staged batches are dropped if the source page changes.

= 0.3.0 =
* New: publication dates. `update_post` and `create_post` accept `date` with any status: a past date backdates, a future date with publish schedules the post.
* New: multilingual content on sites with Polylang or WPML. `i18n_status`, `i18n_get_translations`, `i18n_set_language`, `i18n_link_translation`, `i18n_extract` and `i18n_create_translation` create a linked translation with the same Divi design and only the texts changed. Links, global modules (the Theme Builder footer included), categories, the featured image, Yoast fields and JSON-LD schema are carried over to the target language. Scripts and styles in code modules are protected.
* New: Yoast SEO tools `seo_get` and `seo_update` read and set the SEO title and meta description.
* New: `edit_post_content` replaces exact snippets of any post, Divi pages included, without resending the whole page. It backs up the content first.
* New: `divi_get_reference` reads the Divi guide, the layout schema and the module references for clients that cannot read MCP resources.
* Improved: much lower token use. `create_post` and `update_post` no longer echo the whole content unless `include_content` is true. Tool definitions shrank from about 310 KB to 43 KB, because the layout schema is now read on demand.

= 0.2.0 =
* New: "Download for Claude Desktop" in the new-connection box. It installs a Claude Desktop extension (.mcpb) for that connection, which runs on your computer and works on hosts that block Anthropic's cloud connector, such as WP Engine.

= 0.1.0 =
* First release.
