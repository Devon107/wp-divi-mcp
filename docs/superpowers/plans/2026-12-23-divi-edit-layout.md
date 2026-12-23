# Editing part of a Divi page, and loops (v0.4) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let Claude insert, change, move, duplicate, remove and loop blocks of an existing Divi page by sending only that part.

**Architecture:** A pure `LayoutEditor` finds blocks by byte offset (from `BlockScanner`) and turns operations into text splices, so everything else stays byte for byte the same. `EditLayout` is the MCP tool around it: permissions, hash, validation, backup, images, globals, write. `Loops` translates the short loop settings to Divi's stored format.

**Tech Stack:** PHP 7.4+, WordPress 6.8+, PHPUnit through wp-env (`bin/test`).

**Spec:** `docs/superpowers/specs/2026-12-23-divi-edit-layout-design.md`

## Global Constraints

- PHP 7.4 syntax. No new dependencies.
- No use of `ET\Builder\McpServer`, its abilities or its approval settings.
- Never re-serialize the whole page. Only spliced ranges change.
- Problems the page already had never block an edit.
- 1 to 20 operations per call, all or nothing. All refs mean the inspected content.
- Each tool input schema is under 4000 bytes and the total under 30000. Do not raise the limits.
- `divi_apply_layout` and `edit_post_content` keep their behavior; their existing tests are not edited.
- New error codes: `content_changed`, `conflicting_operations`, `invalid_ref`, `invalid_position`, `component_instance`, `unsupported_content`. Otherwise reuse existing ones.
- The repository is on GitHub: never commit `Noticias.json`, `homepage 2026.json` or text, URLs or ids from them, nor any Divi file. Fixtures are hand-written with the same structure.
- Work on branch `feat/v0.4`. Do not push, tag or publish without the owner's go-ahead.
- Test only on local wp-env. No client site is touched.

## Review Focus

1. Inserting into an empty, self-closing container (`<!-- wp:divi/column /-->`): it is opened and the child goes inside. (Task 3)
2. Divi content without the `divi/placeholder` wrapper, or with a non-Divi block beside it: refs match the tree and the foreign block survives. (Task 1)
3. A page with a `targetLoop` that points to a loop that does not exist, as in the owner's real page: edits work and the reference stays. (Task 5)
4. Removing the only section of the page: refused with `invalid_position`, because an empty page has no place to insert into. (Task 3)
5. Text with accents, emoji, quotes and backslashes in an edited block and in its neighbors: stored exactly, through WordPress slashing. (Task 6)

## Files

| File | Responsibility |
|---|---|
| `includes/Divi/BlockIndex.php` (new) | Nodes with refs and byte offsets |
| `includes/Divi/LayoutEditor.php` (new) | Operations to splices. No WordPress calls |
| `includes/Divi/AttrPath.php` (new) | Get, set and unset by dotted path on decoded attributes |
| `includes/Divi/Loops.php` (new) | Loop settings, loop ids, site checks |
| `includes/Divi/EditError.php` (new) | Exception with an error code and data |
| `includes/Tools/Divi/EditLayout.php` (new) | The `divi_edit_layout` tool |
| `includes/Tools/WordPress/PostContentWriter.php` (new) | The write routine, moved from `EditPostContent` |
| `knowledge/editing.md` (new) | `divi://guide/editing` |
| `Inspector`, `InspectPage`, `LayoutTree`, `D5`, `DiviSupport`, `EditPostContent`, `Resources`, `GetReference`, `Instructions`, `Registrar` | Changes named in the tasks |

---

### Task 1: Refs, content hash and `mode=block`

**Files:** Create `includes/Divi/BlockIndex.php`, `includes/Divi/EditError.php`, `tests/Unit/Divi/BlockIndexTest.php`. Modify `includes/Divi/Inspector.php`, `includes/Tools/Divi/InspectPage.php`, `tests/Unit/Divi/InspectorTest.php`, `tests/WP/Tools/DiviToolsTest.php`.

**Interfaces — Produces:**
- `EditError extends \RuntimeException`: `__construct( string $message, string $error_code, array $data = array() )`, `error_code(): string`, `data(): array`.
- `BlockIndex::parse( string $content ): BlockIndex`. Throws `EditError` `unsupported_content` on invalid UTF-8, unbalanced blocks or attributes that are not a JSON object.
- `BlockIndex->nodes(): array` keyed by ref (string), in document order. Node: `ref, name, parent` (ref, or `''` at the top), `children` (refs), `start, end` (whole block), `open_end, close_start` (null when void), `void, raw, attrs` (`\stdClass`), `component` (bool: `divi/global-layout`, or has `globalModule`).
- `BlockIndex->node( string $ref ): array`. Throws `invalid_ref`, naming the last ref that does exist.
- `BlockIndex->content(): string`.
- `Inspector::block( string $content, string $ref ): array` returns `ref, name, attrs, children` (list of `{ref, name}`).

- [ ] **Step 1: Write the failing tests**

`BlockIndexTest`, using `InspectorTest::PAGE` as content:

```php
$index = BlockIndex::parse( InspectorTest::PAGE );
$this->assertSame( array( '1', '1.1', '1.1.1', '1.1.1.1', '1.1.1.2', '2', '2.1', '2.1.1', '2.1.1.1' ), array_map( 'strval', array_keys( $index->nodes() ) ) );
$node = $index->node( '1.1.1.2' );
$this->assertSame( 'divi/text', $node['name'] );
$this->assertStringStartsWith( '<!-- wp:divi/text ', substr( InspectorTest::PAGE, $node['start'], $node['end'] - $node['start'] ) );
$section = $index->node( '2' );
$this->assertStringEndsWith( '<!-- /wp:divi/section -->', substr( InspectorTest::PAGE, $section['start'], $section['end'] - $section['start'] ) );
```

Also: `test_without_placeholder_refs_match` (same refs with the wrapper removed); `test_foreign_blocks_are_not_counted` (a `<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->` before section 1 changes no ref); `test_empty_object_and_list_stay_different` (`{"a":{},"b":[]}` decodes to `\stdClass` and `array`); `test_component_flag` (`divi/global-layout`, and a section with `globalModule`); one test each for the three `unsupported_content` causes and for `invalid_ref` on `9`, `1.1.9`, `0`, `1..2`, `abc` and `''`.

In `InspectorTest::test_tree`, the expected lines get their ref: `1  SECTION 1  [Hero]`, `  1.1  row (1_2,1_2)`, `    1.1.1  column`, `      1.1.1.1  heading  Big & bold`, `2  SECTION 2 [HIDDEN]`. Add `test_block`: `Inspector::block( self::PAGE, '1.1' )` has name `divi/row` and children `array( array( 'ref' => '1.1.1', 'name' => 'divi/column' ) )`.

In `DiviToolsTest` (group `divi`): every mode returns `content_hash === hash( 'sha256', $raw )`; `mode=block` without `ref` fails with `invalid_argument`; with an unknown ref it fails with `invalid_ref`.

- [ ] **Step 2:** Run `bin/test --testsuite unit --filter 'BlockIndexTest|InspectorTest'`. Expected: FAIL, class not found and tree mismatch.
- [ ] **Step 3:** Implement `EditError` and `BlockIndex`. The wrapper is skipped only when `divi/placeholder` is the single top-level Divi block, as in `Inspector::parse()`. PHP turns the key `'1'` into an int: cast to string wherever a ref is returned.
- [ ] **Step 4:** Add refs in `Inspector::tree_lines()` by position. Keep its tolerant parser, so `mode=tree` still works on damaged content. Add `Inspector::block()`, `mode=block`, the `ref` argument and `content_hash` in `InspectPage`, and mention them in its description.
- [ ] **Step 5:** Run `bin/test --testsuite unit` and `WPDM_TEST_DIVI=1 bin/test --group divi --filter DiviToolsTest`. Expected: PASS.
- [ ] **Step 6:** Commit `feat: block refs and content hash in divi_inspect_page`.

### Task 2: Attribute paths and `update`

**Files:** Create `includes/Divi/AttrPath.php`, `includes/Divi/LayoutEditor.php`, `tests/Unit/Divi/AttrPathTest.php`, `tests/Unit/Divi/LayoutEditorTest.php`. Modify `includes/Divi/LayoutTree.php`.

**Interfaces**
- Consumes: `BlockIndex`, `EditError`, `D5::encode_attrs()`.
- Produces:
  - `AttrPath::set( \stdClass $attrs, string $path, $value ): void`, `AttrPath::unset( \stdClass $attrs, string $path ): bool` (false when it was not there), `AttrPath::get( \stdClass $attrs, string $path )` (null when missing). They throw `EditError` `invalid_argument`.
  - `LayoutTree::resolve_value( $value, string $path )`: resolves value helpers (`$color_var`, ...) outside a tree. Throws `LayoutError`.
  - `new LayoutEditor( string $content )`; `->apply( array $operations ): array` returns `content` (string), `touched` (list of `{op, ref, name}` with **new** refs), `warnings` (string[]). Throws `EditError`, whose data has `operation` (0-based index).

- [ ] **Step 1: Write the failing tests**

`AttrPathTest`: set creates missing objects; `items.0.label` changes a list item; `items.5.label` on a two-item list, a path through a scalar, `''`, `a..b` and `a.` throw; unset of the last key leaves `{}`.

`LayoutEditorTest`:

```php
public function test_update_changes_only_that_opening_comment() {
	$before = InspectorTest::PAGE;
	$node   = BlockIndex::parse( $before )->node( '1.1.1.2' );
	$out    = ( new LayoutEditor( $before ) )->apply( array( array(
		'op'  => 'update',
		'ref' => '1.1.1.2',
		'set' => array( 'content.innerContent.desktop.value' => '<p>Ñandú 🙂</p>' ),
	) ) );
	$this->assertSame( substr( $before, 0, $node['start'] ), substr( $out['content'], 0, $node['start'] ) );
	$this->assertStringEndsWith( substr( $before, $node['end'] ), $out['content'] );
	$this->assertSame( '<p>Ñandú 🙂</p>', AttrPath::get( BlockIndex::parse( $out['content'] )->node( '1.1.1.2' )['attrs'], 'content.innerContent.desktop.value' ) );
	$this->assertStringContainsString( 'gcid-brand', $out['content'] );
}
```

Also: `update` on a block without attributes; `{}`, `[]`, `1`, `1.5`, `true` and `null` elsewhere in the block survive; `{"$color_var":"gcid-brand"}` in `set` stores the token; a value equal to the current one leaves the content identical; `unset` of a missing path gives a warning; neither `set` nor `unset`, or both on overlapping paths, is `invalid_argument`; `component` nodes and their descendants throw `component_instance`; 0 and 21 operations throw `invalid_argument`; an unknown `op` or field throws `invalid_argument` naming it (`operations[0].foo`).

- [ ] **Step 2:** Run `bin/test --testsuite unit --filter 'AttrPathTest|LayoutEditorTest'`. Expected: FAIL.
- [ ] **Step 3:** Implement. Clone the decoded attributes before changing them. Collect splices as `[start, end, text]` and apply them from the end. The opening comment keeps its original whitespace and its `/` when void.
- [ ] **Step 4:** Run `bin/test --testsuite unit`. Expected: PASS.
- [ ] **Step 5:** Commit `feat: LayoutEditor with attribute updates`.

### Task 3: Insert, move, duplicate and remove

**Files:** Modify `includes/Divi/LayoutEditor.php`, `includes/Divi/LayoutTree.php`, `includes/Divi/LayoutInput.php`, `tests/Unit/Divi/LayoutEditorTest.php`, `tests/Unit/Divi/LayoutTreeTest.php`.

**Interfaces — Produces:**
- `LayoutTree::build( array $tree, ?string $parent = null ): array`. `$parent` is a block name, or null for the top level. Same result keys as today plus `fragment` (serialized blocks without the wrapper).
- `LayoutTree::assert_placement( string $name, ?string $parent ): void`. Throws `LayoutError`.
- `LayoutInput::fragment( array $operation, ?string $parent ): array` returns `markup, envelope, images`. Refuses `portability`, and `custom_css` in the tree, with `invalid_input`. For `markup` it removes one outer `divi/placeholder`.
- `LayoutEditor` operations as in the spec's table. An `insert` operation reaches the editor with `markup` already resolved; the tool calls `LayoutInput::fragment()`.
- `LayoutEditor->parent_for( array $operation ): ?string`: block name of the parent an insert will have, for that call.

- [ ] **Step 1: Write the failing tests**

```php
public function test_insert_section_between_two_leaves_the_rest_identical() {
	$new   = '<!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column /--><!-- /wp:divi/row --><!-- /wp:divi/section -->';
	$at    = BlockIndex::parse( InspectorTest::PAGE )->node( '1' )['end'];
	$out   = ( new LayoutEditor( InspectorTest::PAGE ) )->apply( array( array( 'op' => 'insert', 'position' => 'after', 'ref' => '1', 'markup' => $new ) ) );
	$this->assertSame( substr( InspectorTest::PAGE, 0, $at ) . $new . substr( InspectorTest::PAGE, $at ), $out['content'] );
	$this->assertSame( '2', $out['touched'][0]['ref'] );
}
```

One test per line:
- All four positions for a module in a column, including `first_child` and `last_child` of `<!-- wp:divi/column /-->`.
- Two inserts at the same point keep call order.
- `move` a module to another column, and a section `before` the first one; the moved bytes are identical.
- `move` a block next to or into itself: `invalid_position`.
- `duplicate` defaults to right after itself; with `position` and `to`, it goes there.
- `remove` a middle module; `remove` the only section: `invalid_position`.
- `insert after 1`, `update 1.1.1.1` and `remove 2` in one call all apply to the inspected refs.
- `conflicting_operations`: the same block twice; a block and its ancestor; an insert or move target inside a removed or moved block. Two inserts next to the same block are allowed.
- `invalid_position`: row in a column, module in a row, section in a section, module at the top level, any column insert, move, duplicate or remove. The column message says to insert a new row.
- A component instance can be moved, duplicated and removed whole; inserting inside it is `component_instance`.
- Non-Divi blocks and text between blocks are still there after each operation.
- Duplicating a block with an HTML id gives a warning with the id. The id is at `module.advanced.htmlAttributes.desktop.value.id`.
- Removing a block whose id or loop another remaining block mentions gives a warning with that block's ref.

`LayoutTreeTest`: `build( $tree, 'divi/column' )` accepts `text`, refuses `section`; `build( $tree )` behaves as before.

- [ ] **Step 2:** Run `bin/test --testsuite unit --filter 'LayoutEditorTest|LayoutTreeTest'`. Expected: FAIL.
- [ ] **Step 3:** Implement. Check conflicts and placement for all operations before making any splice. Splices at the same offset are joined in operation order. Compute new refs by parsing the result and matching the offset where each piece landed; do not derive them by arithmetic on refs.
- [ ] **Step 4:** Run `bin/test --testsuite unit`. Expected: PASS.
- [ ] **Step 5:** Commit `feat: insert, move, duplicate and remove blocks`.

### Task 4: `$loop_field` value helper

**Files:** Modify `includes/Divi/D5.php`, `includes/Divi/LayoutTree.php`, `includes/Divi/schema/layout.schema.json`, `tests/Unit/Divi/D5Test.php`, `tests/Unit/Divi/LayoutTreeTest.php`.

**Interfaces — Produces:** `D5::loop_field( string $field, array $opts = array() ): string`. Tree form: `{"$loop_field":"title"}` with optional siblings `before, after, words, read_more, size, format, taxonomy, separator, links, key`.

- [ ] **Step 1: Write the failing test**

```php
$this->assertSame(
	array(
		'type'  => 'content',
		'value' => array(
			'name'     => 'loop_post_title',
			'settings' => array( 'before' => '<h3>', 'after' => '</h3>', 'loop_position' => '' ),
		),
	),
	json_decode( substr( D5::loop_field( 'title', array( 'before' => '<h3>', 'after' => '</h3>' ) ), 10, -2 ), true )
);
```

Add one assertion per row of the spec's token table: `image` has only `loop_position` and `thumbnail_size: large`; `date` with `format: 'd M Y'` gives `date_format: custom` and `custom_date_format: 'd M Y'`, without it `date_format: default` and `custom_date_format: ''`; `terms` defaults to `category`, `', '` and `off`; `custom` needs `key`. An unknown field, or a sibling that does not belong to that field, is a `LayoutError` listing the valid ones.

- [ ] **Step 2:** Run `bin/test --testsuite unit --filter 'D5Test|LayoutTreeTest'`. Expected: FAIL.
- [ ] **Step 3:** Implement, including `VALUE_HELPERS`, `VALUE_SIBLINGS`, `shape()` and the JSON schema entry.
- [ ] **Step 4:** Run `bin/test --testsuite unit`. Expected: PASS.
- [ ] **Step 5:** Commit `feat: $loop_field value helper`.

### Task 5: Loops

**Files:** Create `includes/Divi/Loops.php`, `tests/Unit/Divi/LoopsTest.php`, `tests/WP/Divi/LoopsSiteTest.php`. Modify `includes/Divi/LayoutEditor.php`, `tests/Unit/Divi/LayoutEditorTest.php`.

**Interfaces — Produces:**
- `Loops::PATH = 'module.advanced.loop.desktop.value'`.
- `Loops::merge( ?\stdClass $current, array $settings, callable $new_id ): \stdClass`. `$settings` is already in stored keys. Creates `enable`, `loopId` and `queryType` for a new loop, keeps all other keys. Throws `unsupported_content` when the current `queryType` exists and is neither `post_types` nor `post_type`.
- `Loops::from_input( array $loop, array $current_types ): array`: `set_loop` fields to stored keys, checked against the site. Throws `EditError` `invalid_argument`.
- `Loops::new_id(): string`, matching `/\Aloop-[a-z0-9]{10}\z/`.
- `Loops::remap_ids( string $markup, callable $new_id ): string`: new ids for loops defined in a copied piece, and for `targetLoop` references to them.
- `LayoutEditor` accepts `set_loop` with `loop` already converted by the tool, or null.

Input shapes: `post_type` string or list; `include_terms` and `exclude_terms` `{"category":[4,"news"]}` (ids or slugs); `include_posts` and `exclude_posts` lists of ids; `exclude_current` bool; `order` `asc`, `desc`, `ascending` or `descending`.

- [ ] **Step 1: Write the failing tests**

`LoopsTest`: a new loop from `array( 'postPerPage' => '3' )` is exactly `enable, loopId, queryType, subTypes, postPerPage`, with `subTypes` defaulting to `post`; changing `postOffset` of a loop with the 5.18 shape (no `queryType`) keeps every other key, adds no `queryType` and keeps `loopId`; `queryType: user_roles` is refused; `remap_ids` changes the loop and the `targetLoop` that points to it, and leaves a `targetLoop` to an unknown id alone.

`LoopsSiteTest` (WordPress, no Divi): `per_page: 8` gives `"8"`; the stored term group has `categoryId`, `categoryName` and `selectedOptions` with string ids and names; `asc` gives `ascending`; `per_page` 0 and 101, `offset` 10001, an unknown type, a non-public type, `attachment`, an unknown term, a taxonomy that does not belong to the type, an unpublished post and an unknown `order_by` are each `invalid_argument` naming the field.

`LayoutEditorTest`: `set_loop` on a column, null removes `enable` and `loopId` and keeps the rest; a loop inside a loop, in both directions, is `unsupported_content`; a parent without `flexWrap: wrap` whose layout is flex gives a warning with its ref and `module.decoration.layout.desktop.value.flexWrap`; duplicating a looped row gives a new id; turning off a targeted loop warns; a dangling `targetLoop` elsewhere does not block anything.

- [ ] **Step 2:** Run `bin/test --filter 'LoopsTest|LoopsSiteTest|LayoutEditorTest'`. Expected: FAIL.
- [ ] **Step 3:** Implement. Rows, and any block whose stored `display` is `flex`, count as flex parents; `grid` and `block` do not warn. Sections default to block.
- [ ] **Step 4:** Run the same command. Expected: PASS.
- [ ] **Step 5:** Commit `feat: configure Divi loops`.

### Task 6: The `divi_edit_layout` tool

**Files:** Create `includes/Tools/Divi/EditLayout.php`, `includes/Tools/WordPress/PostContentWriter.php`, `tests/WP/Tools/EditLayoutTest.php`. Modify `includes/Tools/WordPress/EditPostContent.php`, `includes/Tools/Divi/DiviSupport.php`, `includes/Tools/Divi/Registrar.php`, `tests/WP/Tools/DiviToolsTest.php`.

**Interfaces**
- Consumes: everything above; `DiviSupport::editable_post()`, `check_published()`, `backup_post()`, `links()`; `Validator::validate_content()`.
- Produces:
  - `PostContentWriter::write( int $post_id, string $content ): void`: `EditPostContent::write()` moved unchanged, which now calls it.
  - `DiviSupport::plan_assets( array $envelope, array $images, array $opts, Context $ctx ): array` and `DiviSupport::import_assets( array $plan, string $content ): array`: the image and globals parts of `apply()`, extracted. `apply()` calls them and behaves as before.
  - `EditLayout::new_errors( Report $before, Report $after ): string[]`.

Order in `execute()`: validate arguments; `editable_post`; `check_published`; hash; resolve inserts; `LayoutEditor::apply`; validate; permission checks for globals and images; return if `dry_run`; backup; images and globals; read the content again and compare its hash; write; read back.

- [ ] **Step 1: Write the failing tests**

`EditLayoutTest`, group `divi`, with a hand-written page of 12 sections and about 200 KB:

```php
$raw = get_post_field( 'post_content', $id, 'raw' );
$out = $this->ok( $this->admin, 'divi_edit_layout', array(
	'post_id'    => $id,
	'base_hash'  => hash( 'sha256', $raw ),
	'operations' => array( array( 'op' => 'insert', 'position' => 'after', 'ref' => '2', 'layout' => self::section_tree( 'New' ) ) ),
) );
$new = get_post_field( 'post_content', $id, 'raw' );
$cut = BlockIndex::parse( $raw )->node( '2' )['end'];
$this->assertSame( substr( $raw, 0, $cut ), substr( $new, 0, $cut ) );
$this->assertStringEndsWith( substr( $raw, $cut ), $new );
$this->assertSame( hash( 'sha256', $new ), $out['content_hash'] );
$this->assertSame( '3', $out['touched'][0]['ref'] );
$this->assertGreaterThan( 0, $out['backup_id'] );
```

One test per line:
- Accents, emoji, `"`, `\` and `\\` in the edited block and its neighbors are stored exactly.
- A wrong `base_hash` is `content_changed` with the current hash in the data; content and backups are unchanged.
- Content changed during the image step (through a filter in the test) is `content_changed`; the error has `backup_id`, and the other change is kept.
- A page with one existing validation error accepts a clean edit and returns `existing_errors: 1`. An edit that adds the same error a second time is `validation_failed`.
- `dry_run` returns the report and `touched`, and leaves content, backups, media and globals unchanged.
- A published page needs `confirm_published`.
- `divi_restore_backup` with the returned `backup_id` gives the original bytes.
- An author without `unfiltered_html` can edit text; a `<script>` insert is `forbidden`. The author cannot edit another user's page.
- An insert with a new global color adds it; an editor gets `forbidden` unless `sync_globals` is false.
- A classic page and an empty page are `unsupported_content`, and the message points to `divi_apply_layout`.
- With `_edit_lock` held by another user, the result has a warning with that user's display name.
- `set_loop` and `$loop_field` with three published posts: the front end shows the three titles, links and one custom field value. This closes "To confirm first" item 1.
- After an `update` of a background color, the front end's CSS has the new color and not the old one, with Divi's static CSS file generation on. This closes item 2. If it fails, call `ET_Core_PageResource::remove_static_resources( $post_id, 'all' )` after the write.

In `DiviToolsTest`: add the tool to `ALL_TOOLS` and to the destructive list. The existing size test covers the schema.

- [ ] **Step 2:** Run `WPDM_TEST_DIVI=1 bin/test --filter 'EditLayoutTest|DiviToolsTest'`. Expected: FAIL.
- [ ] **Step 3:** Move the write routine and extract the asset steps, then run `WPDM_TEST_DIVI=1 bin/test`. Expected: only the new tests and the four `5.19.1` tests fail. Commit `refactor: share content write and asset import`.
- [ ] **Step 4:** Implement the tool. `new_errors()` compares messages as a multiset after replacing `/ line \d+ /` with a space. The schema describes `operations` items as objects with `op` as an enum and the other fields as short properties; per-operation rules are checked in PHP. If the total schema size passes 30000 bytes, shorten descriptions.
- [ ] **Step 5:** Run `WPDM_TEST_DIVI=1 bin/test`. Expected: only the four `5.19.1` tests fail.
- [ ] **Step 6:** Commit `feat: divi_edit_layout`.

### Task 7: Reference, docs and version-independent tests

**Files:** Create `knowledge/editing.md`. Modify `includes/Knowledge/Resources.php`, `includes/Tools/Divi/GetReference.php`, `includes/Knowledge/Instructions.php`, `knowledge/guide.md`, `README.md`, `readme.txt`, `docs/connect.md`, `tests/WP/KnowledgeTest.php`, `tests/WP/Divi/CatalogTest.php`, `tests/WP/Divi/DiviLayerTest.php`.

**Interfaces — Produces:** `Resources::EDITING = 'divi://guide/editing'`, readable through `divi_get_reference`.

- [ ] **Step 1:** Write the failing tests in `KnowledgeTest`: the resource is listed and readable; it contains every `op`, every `$loop_field` name and every new error code; each JSON example in it runs through `LayoutEditor` (after `LayoutInput::fragment()`) against a fixture page without an exception; `Instructions::text()` stays within `Instructions::MAX` (1500) and mentions `divi_edit_layout`.
- [ ] **Step 2:** Run `bin/test --filter KnowledgeTest`. Expected: FAIL.
- [ ] **Step 3:** Write `editing.md`: the inspect, dry run, apply sequence; the operations with one example each; paths; a complete loop example (a row with a looped column holding image, title and link); error codes and what to do for each; and that Claude asks the user to close or reload an open Visual Builder first. In `guide.md`, the section on changing an existing page now sends partial changes to `divi_edit_layout` and keeps `divi_apply_layout` for full redesigns. Update the tool lists in the other documents.
- [ ] **Step 4:** In `CatalogTest` and `DiviLayerTest`, replace the literal `5.19.1` in assertions and transient names with `wp_get_theme( 'Divi' )->get( 'Version' )`. Module counts become a lower bound (at least the 5.19 count). Fixture markup keeps its literal version.
- [ ] **Step 5:** Run all groups: `bin/test`, `WPDM_TEST_DIVI=1 bin/test`, `WPDM_TEST_YOAST=1 bin/test --group yoast`, `WPDM_TEST_POLYLANG=1 bin/test --group polylang,wpml`. Expected: PASS on Divi 5.21.0. To run them in parallel, give each its own `WORDPRESS_TABLE_PREFIX`.
- [ ] **Step 6:** Commit `docs: partial editing guide`.

### Task 8: End-to-end check and release preparation

**Files:** Modify `wp-divi-mcp.php`, `package.json`, `package-lock.json`, `readme.txt`, `tests/Unit/PluginTest.php`.

- [ ] **Step 1:** On local wp-env, import `Noticias.json` (outside the repository) as a draft. Through the MCP endpoint: inspect it, insert a section, change a loop's `per_page`, duplicate a looped row, move a module. Check in a browser that the front end shows the change and that the Visual Builder opens the page, saves it and keeps the edits. Delete the draft and anything else the check created.
- [ ] **Step 2:** Run the Divi group on 5.19.1 if that theme is available. If it is not, say so in the release notes for the owner; do not report it as tested.
- [ ] **Step 3:** Set the version to `0.4.0` in every file above and add the changelog entry. Run `bin/test`. Expected: PASS.
- [ ] **Step 4:** Commit `release: 0.4.0`. Stop there: the owner tries it on a draft copy of a real IMMEDEX page, and decides on the push and the GitHub release.
