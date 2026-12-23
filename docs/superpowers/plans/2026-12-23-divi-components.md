# Divi Components (v0.6) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** List, create, insert, edit and detach Divi components, and change on one page the fields a component allows.

**Architecture:** `ComponentRef` is pure: it reads and writes the block that points to a component, and turns it into a copy. `Components` holds what needs the site: originals, usage, permissions, creation and cache. Two new tools, one new layout helper and one new `divi_edit_layout` operation are thin layers over both.

**Tech Stack:** PHP 7.4+, WordPress 6.8+, Divi 5, PHPUnit through wp-env.

**Spec:** `docs/superpowers/specs/2026-12-23-divi-components-design.md`

## Global Constraints

- No use of `ET\Builder\McpServer`. Divi functions used must exist in 5.9.0 and 5.21.0.
- PHP 7.4 syntax. No Composer dependency at run time.
- Each tool input schema under 4,000 bytes, all together under 30,000; instructions at most 1,500 characters. Do not raise the limits.
- Never delete a component. The one exception is the original created in the same call, when the page could not be written.
- Never choose or change own fields (`localAttrsMap`).
- Never commit Divi, client exports, or text, URLs or ids from them.
- Test groups that share a database run one after another. Separate databases may run at the same time.
- No push, tag or release without the owner's word.

## Review Focus

1. A page saved by the Visual Builder holds a full copy of the design inside the reference: set, unset and detach work from the original, not from that copy (Tasks 1 and 4).
2. A component used only inside another component: the published pages that show it are named before a change (Tasks 2 and 6).
3. The original changes or is trashed between the read and the write: refused, nothing written (Tasks 4 and 5).
4. An original changed through `update_post`, `edit_post_content` or `divi_restore_backup` instead of `divi_edit_layout`: same notice, same single main block, same cache clearing (Task 6).
5. A user without `unfiltered_html` creates a component from a block with a script: refused before anything is created (Task 5).

---

### Task 1: ComponentRef

**Files:** Create `includes/Divi/ComponentRef.php`; test `tests/Unit/Divi/ComponentRefTest.php`.

**Interfaces — produces** (attributes are `\stdClass`, as in `BlockIndex`; `$map` is the original's `localAttrsMap` as a list of `{attrName, subName?}`; errors are `EditError`):
- `ComponentRef::allowed( string $path, array $map ): bool`. The path is `attrName.<breakpoint>.<state>` or under it. With `subName`, it is `attrName.<breakpoint>.<state>.<subName>` or under it.
- `ComponentRef::markup( int $id, string $block_name, string $version, \stdClass $own ): string` returns the light void reference. `globalModule` is text. `localAttrs` and `localAttrOverridePaths` are written only when `$own` is not empty.
- `ComponentRef::own( \stdClass $attrs, array $map ): array` returns `{path: value}` of the page's own values.
- `ComponentRef::change( \stdClass $attrs, array $set, array $unset, array $map ): \stdClass` returns the new attributes.
- `ComponentRef::detach( \stdClass $attrs, string $original, array $map ): string` returns the original's main block with the own values applied.

Rules:
- Own values are the leaves at `localAttrOverridePaths` that the map allows. When that key is absent, they are all the leaves of `localAttrs` that the map allows, as Divi does.
- `change` keeps `localAttrOverridePaths` absent when it was absent and `localAttrs` already had values. Otherwise it writes the exact leaf paths. Objects in `set` become leaf paths; lists are one leaf. `unset` removes the value from `localAttrs` and from the list.
- `change` and `detach` refuse with `unsupported_content` a reference with nested `localAttrs.localAttrs`, `localModule` or `localChildren`.
- `detach` removes `globalModule`, `localAttrsMap`, `localAttrOverridePaths` and `syncNodeId` from every block. A block that has none of them keeps its bytes.

- [ ] **Step 1: Failing tests**
  - `test_allowed_paths`: map `content.innerContent` allows `content.innerContent.desktop.value` and `.phone.hover`; it refuses `content.innerContent`, `content.innerContentX.desktop.value` and `content.decoration.bodyFont...`. With `subName: text`, `...desktop.value.text` is allowed and `...desktop.value.linkUrl` is not.
  - `test_markup_without_own_values`: exactly `<!-- wp:divi/global-layout {"globalModule":"34","blockName":"divi/section","builderVersion":"5.21.0"} /-->`.
  - `test_change_writes_leaf_paths`, `test_change_keeps_legacy_form`, `test_unset_removes_value_and_path`.
  - `test_change_on_a_visual_builder_copy`: only the own value and its path differ.
  - `test_detach_applies_own_values_and_cleans_marks`: later content identical, marks gone from the root and from inner blocks.
  - `test_unusual_references_are_refused`: nested, `localModule`, `localChildren`.
  - `test_special_characters_survive`: slashes, quotes, Unicode, `{}` and `$variable(...)$`.
- [ ] **Step 2:** `bin/test --filter ComponentRef`. Expected: errors, class not found.
- [ ] **Step 3:** Implement. **Step 4:** Same command. Expected: OK.
- [ ] **Step 5:** Commit `feat(divi): read and write component references`.

### Task 2: Components and their usage

**Files:** Create `includes/Divi/Components.php`, `includes/Divi/ContentSearch.php`, `includes/Tools/Divi/ListComponents.php`; modify `includes/Divi/Presets.php` (`posts_with()` uses `ContentSearch`), `includes/Tools/Divi/Registrar.php`; tests `tests/WP/Divi/ComponentsTest.php`, `tests/WP/Tools/ComponentToolsTest.php` (`@group divi`), and the tool lists in existing tests.

**Interfaces — produces:**
- `ContentSearch::posts( string[] $needles, callable $matches ): array` returns `{id, title, type, status, content}`. It narrows with `LIKE` and confirms with `$matches( string $content ): bool`. It leaves out what `Presets` leaves out today.
- `Components::find( int $id ): ?array` returns `{id, title, type: section|row|module, block, status, content, map}`. Null when it is not a global library item.
- `Components::all(): array` returns the same without `content`.
- `Components::lookup(): ?callable` returns `fn( int $id ): ?array`: `find()` for published components only, cached for the call. Null without Divi.
- `Components::usage(): array` returns `{component id: posts}` from one search, each post `{id, title, type, status, own: bool}`.
- `Components::shown_on( int $id ): array` returns the published, scheduled and private posts that show it, directly or through other components.
- `Components::contains( string $content, int $id ): bool`, directly or through other components. It stops on a cycle that already exists.

`divi_list_components` arguments and results are the table and text in the spec. It needs `edit_posts` and Divi's `divi_library` permission. Posts the user cannot read are counted but not named.

- [ ] **Step 1: Failing tests**
  - `find` for a section, row, module, non-global item, page and trashed original.
  - Usage counts a page, a library item and a Theme Builder layout; it counts `"globalModule":"34"`, `"globalModule":34` and Divi 4 `global_module="34"`. It ignores 340, the id in page text, a revision and a backup.
  - `test_pages_that_show_it_through_another_component`; `test_existing_cycle_does_not_hang`.
  - Tool: list, `type`, `id` with own fields, own-value posts and parent components; `unknown_component`; no permission gives `forbidden`; language with Polylang active (`@group polylang`).
- [ ] **Step 2:** `WPDM_TEST_DIVI=1 bin/test --filter 'ComponentsTest|ComponentToolsTest'`. Expected: errors, class not found.
- [ ] **Step 3:** Implement. **Step 4:** Same command, then `--filter Preset`. Expected: OK.
- [ ] **Step 5:** Commit `feat(divi): list components and where they are used`.

### Task 3: Components in layouts

**Files:** Modify `includes/Divi/LayoutTree.php`, `includes/Divi/LayoutInput.php`, `includes/Divi/Validator.php`, `tools/gen-layout-schema.php` and the generated schema; tests `tests/Unit/Divi/LayoutTreeTest.php`, `tests/Unit/Divi/ValidatorTest.php`, `tests/WP/Tools/ComponentToolsTest.php`.

**Interfaces:**
- Consumes: `ComponentRef::markup()`, `ComponentRef::allowed()`, `Components::lookup()`.
- Produces: node `{"component": {"id": 34, "set": {path: value}}}`, the same form as every other helper; `LayoutTree::build( array $tree, ?string $parent, ?callable $presets, ?callable $components )`; key `components` in `LayoutInput::site_globals()`, `fn( int $id ): bool`.

- Placement is checked with the original's main block. Value helpers work inside `set`.
- Without a lookup (no Divi), the node is refused and the message says that components need the site.
- The validator warns `component <id> is missing or not published on this site`. Without `components` in the site data it keeps today's warning.
- A component and a page in different languages give one warning.

- [ ] **Step 1: Failing tests:** a section, row and module component in valid places; a module component at the top level refused; `set` with an own field and with another path (the message lists the allowed ones); unknown, trashed and draft ids give `unknown_component`; create, apply, validate and `divi_set_theme_builder_layout` accept the node; markup that points to a missing component warns, to an existing one does not; golden tests still equal; front end shows the design and the own value.
- [ ] **Step 2–4:** `bin/test --testsuite unit`, then `WPDM_TEST_DIVI=1 bin/test --filter 'ComponentToolsTest|DiviToolsTest'`: FAIL, implement, OK.
- [ ] **Step 5:** Commit `feat(divi): use components in layouts`.

### Task 4: Own values and detach in divi_edit_layout

**Files:** Modify `includes/Divi/LayoutEditor.php`, `includes/Tools/Divi/EditLayout.php`; tests `tests/Unit/Divi/LayoutEditorTest.php`, `tests/WP/Tools/EditLayoutTest.php`.

**Interfaces:**
- Consumes: `ComponentRef::change()`, `ComponentRef::detach()`, `Components::lookup()`.
- Produces: `LayoutEditor::__construct( string $content, ?callable $clean, ?callable $presets, ?callable $components )`; `FIELDS['detach'] = array( 'ref' )`, also in `WHOLE`.

- `update` on a reference changes only its opening comment. A path outside the map gives `component_instance` with the allowed paths; with an empty map the message says that all pages show the same.
- `detach` refuses with `unsupported_content` when a block inside has a non-empty `localAttrOverridePaths`. The copy gets new loop and interaction ids, as `duplicate` does.
- `component_instance` messages name the title and id, and the two ways forward: edit the original, or detach.
- Right before writing, the tool reads again each original it used and compares its content. A change gives `content_changed`.

- [ ] **Step 1: Failing tests:** `set` and `unset` on light references and on references with a full copy; refused path; block inside a component; `detach` alone, with own values, with inner own values, on a component that no longer exists (`unknown_component`), and with another operation on the same block (`conflicting_operations`); bytes outside the block unchanged; `insert` of a component; an original changed in between gives `content_changed`; front end: a detached copy looks the same and does not follow the original.
- [ ] **Step 2–4:** `bin/test --testsuite unit`, then `WPDM_TEST_DIVI=1 bin/test --filter EditLayoutTest`: FAIL, implement, OK.
- [ ] **Step 5:** Commit `feat(divi): own values and detach for components`.

### Task 5: divi_create_component

**Files:** Create `includes/Tools/Divi/CreateComponent.php`; modify `includes/Divi/Components.php`, `includes/Tools/Divi/Registrar.php`; tests `tests/WP/Tools/ComponentToolsTest.php` and the tool lists in existing tests.

**Interfaces — produces:**
- `Components::create( string $name, string $markup, string $type, string $width ): int` inserts the published `et_pb_layout` with the placeholder wrapper, the terms in the spec, and the meta `_et_pb_use_builder` and `_et_pb_use_divi_5` set to `on`.
- `Components::check_can_create(): void` and `Components::check_can_edit(): void` throw `forbidden`. Both need `et_pb_is_allowed( 'edit_global_library' )`; create also needs `divi_library`, and the post type's `create_posts` and `publish_posts`.

- `layout_type` is `section` for `divi/section`, `row` for `divi/row`, else `module`. `module_width` is `fullwidth` for a fullwidth section or a `divi/fullwidth-*` module, else `regular`.
- `divi/column`, `divi/column-inner` and `divi/row-inner` are refused with `unsupported_content`.
- Order: permission, hash, block checks, `PostContentWriter::check()`, dry-run return, page backup, create, hash again, write the page. If the page write fails, `wp_delete_post( $id, true )` on the new original only.
- With `replace: false` there is no backup, no `confirm_published` and no change to the page.

- [ ] **Step 1: Failing tests:** section, row and module: same bytes, terms, meta, and the front end prints the same text and font size before and after; `replace: false`; dry run creates nothing; `duplicate_name`; old hash; column, inner row, block inside a component and block containing one; published page without confirmation; script without `unfiltered_html`; no permission; a failed page write leaves no new `et_pb_layout`; `divi_list_components` shows the new one with one use.
- [ ] **Step 2–4:** `WPDM_TEST_DIVI=1 bin/test --filter ComponentToolsTest`: FAIL, implement, OK; then `--filter DiviToolsTest`, OK, including schema sizes.
- [ ] **Step 5:** Commit `feat(tools): create a component from a block`.

### Task 6: Protect the originals

**Files:** Modify `includes/Divi/Components.php`, `includes/Divi/LayoutEditor.php`, `includes/Tools/Divi/DiviSupport.php`, `EditLayout.php`, `ApplyLayout.php`, `RestoreBackup.php`, and `includes/Tools/WordPress/UpdatePost.php`, `EditPostContent.php`, `TrashPost.php`; tests `tests/WP/Tools/ComponentToolsTest.php`, `tests/Unit/Divi/LayoutEditorTest.php`.

**Interfaces — produces:**
- `Components::notice( int $id ): ?string` returns the text for the confirmation error: it is a component, and the title and id of up to five posts from `shown_on()`, plus the total. Null for anything else.
- `Components::check_original( \WP_Post $post, string $content ): void` does nothing for other posts. For an original it checks permission, one main block of the same type (`invalid_position`) and `component_loop`.
- `Components::written( \WP_Post $post ): void` clears Divi's CSS of the whole site after a write to an original: `ET_Core_PageResource::remove_static_resources( 'all', 'all', true )`. The third argument is needed: without it 5.9.0 kept the old CSS in the trial.
- `LayoutEditor::protect_root(): void`: afterwards `move`, `duplicate`, `remove`, `detach` and `insert` before or after the main block give `invalid_position`; `update` of `localAttrsMap`, `globalModule`, `localAttrs`, `localAttrOverridePaths` or `syncNodeId` gives `invalid_argument`.

- `divi_edit_layout`, `divi_restore_backup`, `update_post` (content) and `edit_post_content` call `notice()`, `check_original()` and `written()`. `divi_apply_layout` refuses originals and names `divi_edit_layout`.
- `trash_post`, and `update_post` when it takes an original out of `publish`, refuse with `component_in_use` and the posts, when any post uses it. An original that is not published disappears from pages in 5.9.0.
- `divi_edit_layout` lists the posts that keep their own value when an edit changes an own field.

- [ ] **Step 1: Failing tests:** the confirmation error names the pages, also through another component; a write through each of the four tools changes the front end and the CSS of two pages; second main block, other main type; direct and indirect loop; root operations; own-field paths; apply refused; trash and unpublish refused in use and allowed when unused; own-value pages listed; a normal page gets no notice and no cache clearing.
- [ ] **Step 2–4:** `bin/test --testsuite unit`, then `WPDM_TEST_DIVI=1 bin/test --filter ComponentToolsTest`: FAIL, implement, OK; then `bin/test --testsuite wp`, OK.
- [ ] **Step 5:** Commit `feat(divi): protect component originals`.

### Task 7: Guide, version and release checks

**Files:** Create `knowledge/components.md`; modify `includes/Knowledge/Resources.php`, `includes/Knowledge/Instructions.php`, `includes/Tools/Divi/GetReference.php`, `knowledge/guide.md`, `knowledge/editing.md`, `readme.txt`, `wp-divi-mcp.php`, `package.json`, `package-lock.json`, `tests/Unit/PluginTest.php`, `tests/WP/KnowledgeTest.php`.

- [ ] **Step 1: Failing test:** `test_components_guide_examples_work` runs each JSON example of `divi://guide/components`. Expected: FAIL, unknown reference.
- [ ] **Step 2:** Write the guide: list first, create from a block, insert, own values, detach, change the original, how the owner allows own fields in Divi, reload any open Visual Builder, the 5.9.0 limit. Version 0.6.0 and changelog.
- [ ] **Step 3:** Every suite: `bin/test --testsuite unit`, `bin/test --testsuite wp`, `WPDM_TEST_DIVI=1 bin/test --group divi`, `WPDM_TEST_YOAST=1 bin/test --group yoast`, `WPDM_TEST_POLYLANG=1 bin/test --group polylang,wpml`, `npm run test:node`, `php -l` with PHP 7.4. The component tests also on a copy of Divi 5.9.0. Expected: all OK.
- [ ] **Step 4:** Through the tools on the local site: create from a section, a row and a module, insert, set an own value, detach, change the original. Front end and Visual Builder open and save in 5.21.0 and 5.9.0. Restore the site afterwards.
- [ ] **Step 5:** Commit `release: 0.6.0`, build the zip. The owner tries it on Divi 5.14 before any push or release.
