# Editing part of a Divi page, and loops (v0.4) — design

Date: 2026-12-23. Status: approved by the owner on 2026-12-23.

## Why

Adding one section to an existing page (the owner's case: IMMEDEX) means downloading the whole layout, adding the section and sending everything back. That is slow, costs many tokens and puts the untouched part of the page at risk. Claude should send only the new or changed part.

The owner also wants loops, presets and components. This is the first of three releases:

- **v0.4 (this document):** partial edits and loops.
- **v0.5:** presets.
- **v0.6:** components.

v0.5 and v0.6 get their own designs.

## Goals

- Insert, change, move, duplicate and remove sections, rows and modules without sending the rest of the page.
- Everything outside the edited blocks stays byte for byte the same.
- Configure Divi loops, and bind text, images and links inside them to the looped post.
- Work on every Divi 5 site the plugin supports today.

## Non-goals

- Presets and components, beyond not breaking them.
- Theme Builder layouts. `divi_set_theme_builder_layout` stays the way to change them.
- Adding, removing, moving or duplicating columns. The row's column structure would have to change with them; insert a new row instead.
- Classic or empty pages. `divi_apply_layout` covers those.
- Changing `divi_apply_layout` or `edit_post_content`.

## Anti-goals

- **No dependency on Divi's MCP.** No use of `ET\Builder\McpServer`, its abilities or its approval settings.
- No re-serializing of the whole page.
- No refusing an edit because of a problem the page already had.

## Approaches

1. **Everything in our plugin, in stages (chosen by the owner).** Works on all Divi 5 sites and does not depend on Divi's internal classes. It needs more work, mostly for components.
2. Mixed: our own edits and loops, Divi's engine for presets and components. Faster, but that half could break with any Divi release and needs Divi 5.21+, WordPress 6.9+, Divi's MCP switched on and its approvals switched off.
3. Divi's engine for everything. Rejected for the same reasons.

We still depend on the format Divi stores pages in. That is already true today.

## Design

### Finding the block: refs

`divi_inspect_page` changes as follows:

- `mode=tree` puts a ref before each line. A ref is the position at each level: `3` is the third section, `3.1.2.4` is the fourth module in the second column of the first row of that section.
- Every mode returns `content_hash`, the SHA-256 of the raw content.
- New `mode=block` with `ref` returns that block's full attributes and the refs and names of its children.

```
1  SECTION 1  [Hero]
  1.1  row (4_4)
    1.1.1  column
      1.1.1.1  text  Warehouse solutions
2  SECTION 2  [Services]
```

Refs count `divi/` blocks only, inside `divi/placeholder` when it is the single wrapper, as the tree does today.

### New tool: `divi_edit_layout`

| Argument | Meaning |
|---|---|
| `post_id` | Page or post |
| `base_hash` | `content_hash` from the inspection. Required |
| `operations` | 1 to 20 operations, all or nothing |
| `dry_run` | Validate and report; write nothing |
| `confirm_published` | As in the other tools |
| `sync_globals`, `overwrite_globals`, `upload_images` | As in `divi_apply_layout`, for inserted content |

Operations:

| `op` | Fields | Effect |
|---|---|---|
| `insert` | `position` (`before`, `after`, `first_child`, `last_child`), `ref`, and `layout` or `markup` | Adds sections, rows or modules |
| `update` | `ref`, `set` {path: value}, `unset` [paths] | Changes attributes |
| `move` | `ref`, `position`, `to` | Moves a block with its children |
| `duplicate` | `ref`, optional `position` and `to` (default: right after itself) | Copies a block with its children |
| `remove` | `ref` | Removes a block with its children |
| `set_loop` | `ref`, `loop` (object, or null to turn it off) | Configures a loop |

Rules:

- **All refs mean the content that was inspected**, not the result of earlier operations in the call. Two operations that change the same block are refused with `conflicting_operations`, and so is any operation on or inside a block that another one moves, duplicates or removes. Updating a block and another inside it is allowed. Removing a block and inserting next to it replaces it. Several inserts at the same point are allowed and keep their order.
- **Paths** in `set` and `unset` are the ones `mode=paths` shows, for example `content.innerContent.desktop.value`. A value replaces everything under its path. Numeric keys address existing list items. Paths through a scalar are refused. The value helpers (`$color_var` and the others) work in `set`.
- **`layout`** is the same tree as today, but its `blocks` may hold sections, rows or modules, whichever fits the insertion point. `LayoutTree` already checks placement when it knows the parent, so it gets the parent as an argument.
- **`custom_css`** in a fragment is refused, because it would replace the CSS of the whole page. `divi_set_page_css` does that.
- **Placement** after moves and copies follows the same rules as a new layout.
- **Columns** can be updated and looped, but not inserted, moved, duplicated or removed.

The result has the new `content_hash`, the new refs of the blocks touched, `backup_id`, links, image and globals reports, and warnings.

### How the content is changed

`BlockScanner` already gives the byte offsets of every block comment. The edit works on those:

1. Read the content fresh and compare its hash with `base_hash`. A difference gives `content_changed` with the current hash, and nothing is written.
2. Parse to nodes with start and end offsets. Content that is not valid UTF-8, or whose blocks do not nest properly, is refused.
3. Turn each operation into byte replacements:
   - insert, move, duplicate and remove work on whole blocks as text;
   - `update` and `set_loop` rewrite only the opening comment of that block.
4. Apply the replacements from the end to the start.

Attributes are decoded as objects, so `{}` and `[]` stay different, and encoded with `D5::encode_attrs`.

### Validation

The validator runs on the page before and after the edit. Only errors that are new, or that occur more often than before, stop the edit (`validation_failed`). Messages are compared without their line numbers, which shift. Existing errors are returned as a count.

### Saving

Order: permission, published check, hash, build, validate, dry-run return, backup, images, globals, hash check again, write.

The write uses the routine `edit_post_content` already has, moved to a shared place. It handles `unfiltered_html` correctly and does not go through Divi's REST route. After the write, the stored content is read back. If it differs from what was sent, the result carries a warning.

If a step fails after the backup, the error reports what was already written and the `backup_id`, as `divi_apply_layout` does.

### Existing components, loops and ids

- **Components.** A block inside a component instance (`globalModule`, `divi/global-layout`) cannot be edited, because the change belongs to the component: `component_instance`. The whole instance can be moved, duplicated or removed.
- **Copies.** A duplicated loop gets a new `loopId`, and references to it inside the copy (`targetLoop`) follow. A duplicated HTML id gives a warning.
- **Interactions.** Removing a block another block points to gives a warning when the reference can be found.
- **Editing lock.** If another user has the page open, the result warns that saving there would overwrite this change. An open Visual Builder of the same user cannot be detected, so the guide tells Claude to ask the user to close or reload it.

### Loops

A loop is stored in the block, under `module.advanced.loop.desktop.value`. `set_loop` accepts:

| Field | Meaning |
|---|---|
| `post_type` | One or more post types |
| `per_page`, `offset` | How many, and how many to skip |
| `order_by`, `order` | Sorting |
| `include_terms`, `exclude_terms` | Filter by taxonomy terms |
| `include_posts`, `exclude_posts` | Specific posts |
| `exclude_current` | Leave out the page being viewed |

- Only the given fields change; the others keep their value. Turning a loop on creates its `loopId`.
- Post types, terms and posts must exist on the site.
- A loop inside another loop is refused (`unsupported_content`). Divi's own MCP refuses it too.
- When the looped block's parent is a flex container that does not wrap, the result warns: all the copies would share one line. The warning names the parent's ref and the path to set.
- Turning a loop off is allowed when another block targets it, with a warning.
- v0.4 configures loops over posts. Existing loops of other kinds (terms, users, menus, ACF repeaters) are kept, and `set_loop` refuses to change them. They can still be changed with `update`.

A loop needs fields that change per item. A new value helper `$loop_field` writes Divi's dynamic token. It covers title, excerpt, featured image, link, date, author, terms and a custom field by key. It works in `layout` trees and in `set`.

#### Stored format

Taken from a real Divi 5.18 page (`Noticias.json`, given by the owner) and checked against the Divi 5.21.0 source. They agree.

| `set_loop` field | Stored key | Stored value |
|---|---|---|
| (turned on) | `enable`, `loopId` | `"on"`, `"loop-"` + 10 characters `[a-z0-9]` |
| (new loop) | `queryType` | `"post_types"`. A missing key means the same: 5.18 does not write it |
| `post_type` | `subTypes` | `[{"value":"post","label":"Posts"}]` |
| `per_page`, `offset` | `postPerPage`, `postOffset` | Strings: `"8"`, `"1"`. Limits 1 to 100 and 0 to 10000 |
| `order_by` | `orderBy` | `date`, `modified`, `title`, `name`, `ID`, `author`, `menu_order`, `comment_count`, `parent`, `rand`, `none` |
| `order` | `order` | `ascending` or `descending` |
| `include_terms`, `exclude_terms` | `includePostWithSpecificTerms`, `excludePostWithSpecificTerms` | `[{"categoryId":"category","categoryName":"Categories","selectedOptions":[{"value":"4","label":"News"}]}]` |
| `include_posts`, `exclude_posts` | `includeSpecificPosts`, `excludeSpecificPosts` | `[{"value":"12","label":"Title"}]` |
| `exclude_current` | `excludeCurrentPost` | `"on"` or `"off"` |

The token is `$variable({"type":"content","value":{"name":"<name>","settings":{...}}})$`:

| `$loop_field` | Name | Settings besides `before`, `after` and `loop_position` |
|---|---|---|
| `title` | `loop_post_title` | |
| `excerpt` | `loop_post_excerpt` | `words`, `read_more_label` |
| `image` | `loop_post_featured_image` | `thumbnail_size` (default `large`); no `before` or `after` |
| `link` | `loop_post_link` | |
| `date` | `loop_post_date` | `date_format`, `custom_date_format` |
| `author` | `loop_post_author` | |
| `terms` | `loop_post_terms` | `taxonomy_type`, `separator`, `links` |
| `custom` | `loop_post_meta_key_manual_custom_field` | `select_loop_meta_key` = `loop_post_meta_key_manual_custom_field_value`, `loop_meta_key` = the key |

That page also has a `targetLoop` that points to a loop that no longer exists. Such references are left as they are and do not block an edit.

### Schema size

Tests limit each tool's input schema to 4,000 bytes and the total to 30,000. The operations list has a short schema, and the details go in a new reference, `divi://guide/editing`, read through `divi_get_reference`. The server checks every field and names the exact path of a mistake. If the total goes over the limit, shorten descriptions; do not raise the limit.

### Error codes

New: `content_changed`, `conflicting_operations`, `invalid_ref`, `invalid_position`, `component_instance`, `unsupported_content`. The rest are the existing ones.

## Tests

- **IMMEDEX case:** insert a section between two others on a large real-size page. Every byte outside the insertion is the same.
- Each operation alone, and several in one call, including inserts at the same point.
- Every conflict and placement refusal; column operations refused.
- Old hash; content changed between build and write.
- A page with existing errors accepts a clean edit and refuses one that adds an error.
- `update` keeps `{}`, `[]`, numbers, Unicode and `$variable(...)$` tokens.
- Foreign blocks and text between blocks survive.
- Component instances: inner edit refused; whole instance moved.
- Loops: turn on, change, turn off, duplicate; `$loop_field` output rendered by Divi on the front end.
- Dry run writes nothing. Published page needs the flag. Restoring the backup gives the original.
- A user without `unfiltered_html`.
- Limits: 20 operations, schema sizes.
- The four Divi tests that hard-code `5.19.1` use the installed version, so a Divi update does not break them.
- The Divi group runs on 5.19.1 and 5.21.0 before the release, if the 5.19.1 theme is available.

Before the release, the owner tries it on a draft copy of a real IMMEDEX page and checks that the Visual Builder opens and saves it.

## To confirm first

1. The custom field token. `Noticias.json` does not use one, so its shape comes from the Divi 5.21.0 source. A front-end test has to show that it renders.
2. That saving through WordPress instead of Divi's route refreshes Divi's generated CSS for the page. Divi clears page resources on `save_post` (`ET_Core_PageResource::save_post_cb`), so it should; the test has to show it. If it does not, the edit clears that page's cache itself.

## Left to the builder

- Class names and how the code is split. Suggestion: a pure `LayoutEditor` without WordPress, with the tool as a thin layer.
- Wording of descriptions and warnings.
- Whether the shared image and globals steps are extracted from `DiviSupport::apply()` or called from it, as long as `divi_apply_layout` behaves the same.
