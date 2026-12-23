# Divi Presets (v0.5) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** List, create, edit and assign Divi module presets, and warn when a layout names a missing one.

**Architecture:** `PresetStyle` is pure: it decides which attributes are style and splits them the way Divi stores them. `Presets` wraps Divi's `GlobalPreset`, as `Globals` wraps `GlobalData`. Two new tools and one new `divi_edit_layout` operation are thin layers over both.

**Tech Stack:** PHP 7.4+, WordPress 6.8+, Divi 5, PHPUnit through wp-env.

**Spec:** `docs/superpowers/specs/2026-12-23-divi-presets-design.md`

## Global Constraints

- No use of `ET\Builder\McpServer`. Divi functions used must exist in 5.9.0 and 5.21.0.
- PHP 7.4 syntax. No Composer dependency at run time.
- Each tool input schema under 4,000 bytes, all together under 30,000. Do not raise the limits.
- Never delete a preset, change a `default`, or write option group presets.
- Permission to write: `edit_theme_options` and access to the Visual Builder in Divi's role editor.
- Never commit Divi, client exports, or text, URLs or ids from them.
- All test groups share one database: run them one after another, never while `wp-env start` runs.
- No push, tag or release without the owner's word.

## Review Focus

1. Preset attributes with slashes, quotes, Unicode, empty objects and `$variable(...)$` tokens: stored exactly as sent (Task 3).
2. Another user saves presets between the read and the write: refused with `presets_changed`, nothing lost (Task 3).
3. A preset id that is a prefix of another, or that appears in page text: not counted as usage (Task 2).
4. Old content with `modulePreset` as a string instead of a list: read as one id (Tasks 2, 5 and 6).
5. Restoring a backup from before the site's first preset: presets created later stay (Task 3).

---

### Task 1: PresetStyle

**Files:** Create `includes/Divi/PresetStyle.php`; test `tests/Unit/Divi/PresetStyleTest.php`.

**Interfaces — produces:**
- `PresetStyle::split( array $attrs, array $map ): array` returns `{attrs, styleAttrs, renderAttrs, left_out}`; `left_out` is a list of paths.
- `PresetStyle::refused_path( string $path, array $map ): bool`
- `PresetStyle::paths( array $attrs ): string[]` returns leaf paths, stopping at lists.
- `PresetStyle::without( array $attrs, string[] $paths ): array` removes them and the empty parents left behind.
- `$map` is what `Conversion::get_preset_attrs_mapping()` returns: `{key: {attrName, subName?, preset}}`, where `preset` is a string or a list.

A leaf belongs to a map entry when its path is `attrName.<breakpoint>.<state>.<subName>` or under it; the longest match wins. A leaf with no entry is left out. `html` and `script` entries are accepted only for `*.advanced.text.text`, `*.decoration.animation`, `*.decoration.scroll`, `*.decoration.sticky` and `*.decoration.background` video.

- [ ] **Step 1: Failing tests**, with a small hand-written map:
  - `test_style_goes_in_and_content_stays_out`: font size and hover padding in `attrs` and `styleAttrs`; `content.innerContent` and link url in `left_out`.
  - `test_alignment_and_animation_go_to_render_attrs`: in `attrs` and `renderAttrs`, not in `styleAttrs`.
  - `test_structure_and_identity_are_left_out`: loop, conditions, class, attributes, interactions, `sizing.flexType`, admin label.
  - `test_unknown_settings_are_left_out`.
  - `test_phone_and_hover_values_are_kept`.
  - `test_without_removes_only_the_given_leaves_and_empty_parents`.
- [ ] **Step 2:** `bin/test --filter PresetStyle`. Expected: errors, class not found.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Same command. Expected: OK.
- [ ] **Step 5:** Commit `feat(divi): split preset styles from content`.

### Task 2: Read presets and their usage

**Files:** Create `includes/Divi/Presets.php`; modify `includes/Divi/Env.php` (class name constants); test `tests/WP/Divi/PresetsTest.php` (`@group divi`).

**Interfaces — produces:**
- `Presets::read(): array` returns `GlobalPreset::get_data()` with `module` and `group` always present.
- `Presets::hash(): string` returns the SHA-256 of the JSON of `read()`.
- `Presets::find( string $id ): ?array` returns `{type, owner, default: bool, item}`.
- `Presets::map( string $module ): array` returns the map, or throws `ToolError( 'unknown_module' )`.
- `Presets::ids( $value ): string[]` normalizes string, list, `default` and `_initial`.
- `Presets::usage( string $id ): array` returns `{total, posts: [{id, title, type, status}], presets: string[]}`; at most 50 posts.

Usage: a `LIKE` on the quoted id narrows the posts, then `BlockScanner` confirms it in `modulePreset` or `groupPreset`. Revisions, `auto-draft` and `wpdm_backup` are left out.

- [ ] **Step 1: Failing tests:** empty site; `find` for module, group and unknown; `usage` counts a page, a `et_pb_layout` and a Theme Builder layout, and ignores a revision, a backup, an id in text and a longer id with the same start; string `modulePreset` counted; hash changes when a preset changes.
- [ ] **Step 2:** `WPDM_TEST_DIVI=1 bin/test --filter PresetsTest`. Expected: errors, class not found.
- [ ] **Step 3:** Implement. **Step 4:** Expected: OK. **Step 5:** Commit `feat(divi): read presets and where they are used`.

### Task 3: Save and restore presets

**Files:** Modify `includes/Divi/Presets.php`, `includes/Divi/Backups.php` (kind `presets`), `includes/Tools/Divi/RestoreBackup.php`, `includes/Tools/Divi/ListBackups.php` (access as for `globals`); test `tests/WP/Divi/PresetsTest.php`.

**Interfaces — produces:**
- `Presets::build( ?array $current, string $module, string $name, array $attrs ): array` returns the item, split by `PresetStyle`; new ids from `wp_generate_uuid4()`.
- `Presets::save( array $item, string $base_hash, string $label ): array` returns `{backup_id, presets_hash, stored, warnings}`.
- `Presets::needs_confirmation( string $id ): ?string` returns the reason: it is the default, or published content uses it.
- `Presets::restore( array $snapshot, bool $confirm, string $label ): array` returns `{backup_id, restored: string[], kept: string[]}`.

`save` uses `prepare_data()` on the one item only and puts the result in the catalog just read. A module type without presets gets `default: ''`. The hash is checked again right before `save_data()`. The read-back comparison ignores `authorId`.

- [ ] **Step 1: Failing tests:** new preset; first preset of a type leaves `default` empty; edit keeps every other preset and all of `group` identical; old hash gives `presets_changed` and writes nothing; special characters and tokens survive; no `edit_theme_options` gives `forbidden`; restore returns the old style and default, keeps later presets, and needs confirmation when a published page uses a changed one.
- [ ] **Step 2–4:** Run as in Task 2: FAIL, implement, OK. **Step 5:** Commit `feat(divi): save, back up and restore presets`.

### Task 4: divi_list_presets and divi_save_preset

**Files:** Create `includes/Tools/Divi/ListPresets.php`, `includes/Tools/Divi/SavePreset.php`; modify `includes/Tools/Divi/Registrar.php`; test `tests/WP/Tools/PresetToolsTest.php` (`@group divi`), plus the tool lists in existing tests.

**Interfaces — consumes:** Tasks 1 to 3. Arguments, rules and error codes are the tables in the spec. `from` reads the block with `BlockIndex` and checks `base_hash` like `divi_edit_layout`; its effective style is `GlobalPreset::get_merged_attrs()`.

- [ ] **Step 1: Failing tests:**
  - list: all, by module, by id with usage and the note for a default preset.
  - `from`: style in, content in `left_out`, source page unchanged byte for byte, inherited preset style included, `groupPreset` gives `unsupported_content`, old `base_hash` gives `content_changed`.
  - `module` + `set`: created; content path refused with its path; `$color_var` resolved.
  - `id`: `set` and `unset` change only those paths; missing `presets_hash` refused; in use gives `preset_in_use`, and works with `confirm_in_use`.
  - duplicate name gives `duplicate_name`; dry run writes nothing and takes no backup.
  - front end: a module with the preset and no local style prints the same font size as the source; after an edit it prints the new one.
- [ ] **Step 2–4:** `WPDM_TEST_DIVI=1 bin/test --filter PresetToolsTest`: FAIL, implement, OK; then `bin/test --testsuite wp`, OK, including schema sizes. **Step 5:** Commit `feat(tools): list and save Divi presets`.

### Task 5: Use presets in layouts and in divi_edit_layout

**Files:** Modify `includes/Divi/LayoutTree.php`, `includes/Divi/LayoutInput.php`, `includes/Divi/LayoutEditor.php`, `includes/Tools/Divi/EditLayout.php`, `tools/gen-layout-schema.php` and the generated schema; tests `tests/Unit/Divi/LayoutTreeTest.php`, `tests/Unit/Divi/LayoutEditorTest.php`, `tests/WP/Tools/EditLayoutTest.php`.

**Interfaces — consumes:** `PresetStyle::paths()`, `PresetStyle::without()`, `Presets::find()`, `Presets::ids()`.
**Produces:** a lookup `callable( string $module, string $id ): ?array` with the preset's `attrs`, passed to `LayoutTree::build()` and `LayoutEditor`. Without a lookup (no Divi), ids are written and nothing is stripped.

- In a tree, a helper with `preset` is built without `attrs`, loses the values at the preset's paths, and then gets `attrs` merged in. `builderVersion` and content always stay.
- `FIELDS['set_preset'] = array( 'ref', 'preset', 'clear_styles' )`. It rewrites only the opening comment.

- [ ] **Step 1: Failing tests:** helper values give way and `attrs` stays; string and list; stack; refused on patterns; `set_preset` with `clear_styles`, without it (warning with the count), with null (warning), unknown id and other module type (`unknown_preset`), inside a component (`component_instance`), and together with `update` on the same block (`conflicting_operations`); bytes outside the block unchanged; golden tests still equal.
- [ ] **Step 2–4:** `bin/test --testsuite unit`, then `WPDM_TEST_DIVI=1 bin/test --group divi`: FAIL, implement, OK. **Step 5:** Commit `feat(divi): use presets in layouts and edits`.

### Task 6: Warn about missing presets

**Files:** Modify `includes/Divi/Presets.php`, `includes/Divi/LayoutInput.php`, `includes/Tools/Divi/EditLayout.php`; test `tests/WP/Tools/PresetToolsTest.php`.

**Interfaces — produces:** `Presets::missing_warnings( string $content ): string[]`, one `content line N <module>: preset "<id>" is not on this site` for each. Empty without Divi.

- [ ] **Step 1: Failing tests:** warning from validate, create, apply and `divi_set_theme_builder_layout`; none for `default`, `_initial` or an existing id; `groupPreset` too; `divi_edit_layout` reports only new ones; an export with `presets` adds one "not imported" warning.
- [ ] **Step 2–4:** FAIL, implement, OK. **Step 5:** Commit `feat(divi): warn about missing presets`.

### Task 7: Guide, version and release checks

**Files:** Create `knowledge/presets.md`; modify `includes/Knowledge/Resources.php`, `includes/Knowledge/Instructions.php`, `includes/Tools/Divi/GetReference.php`, `knowledge/guide.md`, `knowledge/editing.md`, `readme.txt`, `wp-divi-mcp.php`, `package.json`, `package-lock.json`, `tests/Unit/PluginTest.php`, `tests/WP/KnowledgeTest.php`.

- [ ] **Step 1: Failing test:** `test_presets_guide_examples_work` runs each JSON example of `divi://guide/presets`. Expected: FAIL, unknown reference.
- [ ] **Step 2:** Write the guide: list first, create from a module, assign with `clear_styles`, edit, reload any open Visual Builder, the text alignment limit on old Divi versions. Version 0.5.0 and changelog.
- [ ] **Step 3:** Every suite, one after another: `bin/test --testsuite unit`, `bin/test --testsuite wp`, `WPDM_TEST_DIVI=1 bin/test --group divi`, `WPDM_TEST_YOAST=1 bin/test --group yoast`, `WPDM_TEST_POLYLANG=1 bin/test --group polylang,wpml`, `npm run test:node`, `php -l` with PHP 7.4. Expected: all OK.
- [ ] **Step 4:** Repeat create, assign and edit through the tools on the local site, with Divi 5.21.0 and 5.9.0: front end in both, Visual Builder open and save in 5.21.0. Restore the site afterwards.
- [ ] **Step 5:** Commit `release: 0.5.0`, build the zip. The owner tries it on Divi 5.14 before any push or release.
