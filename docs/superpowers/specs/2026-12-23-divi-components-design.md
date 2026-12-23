# Divi components (v0.6) — design

Date: 2026-12-23. Status: approved by the owner on 2026-12-23.

## Why

A component is a section, row or module that lives once and appears on many pages. Change the original and every page changes. Today the plugin can only move, duplicate or remove a component that is already on a page. A call-to-action section that repeats on ten pages is copied ten times, and changing it takes ten edits.

This is the last of three releases: v0.4 partial edits and loops, v0.5 presets (both released), **v0.6 components**.

## Goals

- See the site's components, and the pages that use each one.
- Put a component in a new layout or on an existing page.
- Turn a section, row or module of a page into a component.
- Change the original, knowing first which published pages change.
- On one page, change the fields that the component lets each page change.
- Detach: replace a component on a page with an independent copy.

## Non-goals

- Choosing which fields a page may change (the owner does it in Divi's Visual Builder).
- Own values for modules *inside* a section or row component. Divi 5.21 tracks those modules by an id that 5.9 does not have.
- Creating components that contain other components. Existing ones can be listed and inserted.
- Renaming and deleting components.
- Library items that are not global, and the library's categories and tags.

## Anti-goals

- No use of `ET\Builder\McpServer`.
- No change to an original that published pages use without the user's confirmation.
- No component that disappears from a page without anyone being told.

## Approaches

Scope, chosen by the owner:

- **A. Use only:** list, insert, and edit the original. Components are made by hand in Divi.
- **B. Use and create (chosen):** A, plus create, own values and detach.
- **C. Everything:** B, plus choosing the own fields, own values inside a section, nesting, renaming and deleting. Much larger, part of it only works in recent versions, and deleting can break pages.

How a page refers to the component:

- **A light reference (proposed).** Only the id, the block type and the page's own values. Tried in 5.9.0 and 5.21.0: both show it correctly, and both Visual Builders open and save it, adding their own copy of the design.
- A reference with a full copy of the design inside, as Divi writes it. Rejected: we would have to repeat Divi's serialization, which differs between versions, for no visible gain.

## How Divi stores components

- **The original** is a published `et_pb_layout` post with the term `global` in `scope`, the term `section`, `row` or `module` in `layout_type`, and `regular` or `fullwidth` in `module_width`.
- **The page** holds `divi/global-layout` with `globalModule` (id as text), `blockName` (type of the original's main block) and `localAttrs`.
- **Own fields:** `localAttrsMap` on the original's main block lists the fields a page may change. The page's values are in `localAttrs`. 5.21 also needs their exact paths in `localAttrOverridePaths`; 5.9 ignores that list.
- An original in the trash disappears from every page without a notice.

## Design

### New tool: `divi_list_components` (read only)

| Argument | Meaning |
|---|---|
| `id` | One component, in detail |
| `type` | Only `section`, `row` or `module` |

The list gives id, title, type, main block, status, the number of posts that use it and, when Polylang or WPML is active, the language. With `id` it adds the own fields with the original's values, the posts that use it (id, title, type, status, at most 50, plus the total), which of them have own values, and the other components that contain it.

Usage covers all post types, the library and Theme Builder layouts, and leaves out revisions and the plugin's backups. It also counts Divi 4 content, which writes `global_module="id"`.

### New tool: `divi_create_component`

| Argument | Meaning |
|---|---|
| `name` | Title in the library |
| `from` | `{post_id, ref, base_hash}`: the section, row or module |
| `replace` | Default true: the page then uses the component in place of that block. False: the page does not change |
| `dry_run` | Report only |
| `confirm_published` | Needed when `replace` changes a published, scheduled or private page |

- The original gets the block byte for byte. The page looks the same before and after.
- Refused: a column, an inner row, a block inside a component, and a block that contains one (`unsupported_content`).
- A name already used by another component is refused with `duplicate_name`.
- **A new component has no own fields:** all pages show the same. The result says how to allow them in Divi.
- Order: checks, dry-run return, page backup, create the original, change the page. If the page cannot be written, the original just created is removed and the error says so.

### Using a component in a layout

New node in the layout tree: `{"component": {"id": 34, "set": {path: value}}}`, the same form as the other helpers. It works in `divi_create_page`, `divi_apply_layout`, `divi_edit_layout` (`insert`), `divi_validate_layout` and the Theme Builder tools.

- It is placed by the type of its main block: a section component goes at the top level, a row in a section, a module in a column or group.
- `set` accepts only own fields. Any other path is refused with the list of the ones allowed.
- An id that is missing, in the trash, not published or not a component: `unknown_component`.
- If the component and the page are in different languages, the result has a warning.

### On an existing page: `divi_edit_layout`

| `op` | On a component |
|---|---|
| `update` | New: `set` and `unset` change the page's own values, only in own fields. `unset` goes back to the original's value |
| `detach` (new) | Field: `ref`. Replaces the component with an independent copy that looks the same, own values included |
| `move`, `duplicate`, `remove` | As now |

- Other operations on a component, and any operation on a block inside it, are still refused with `component_instance`. The message now names the component, its id and the two ways forward: edit the original, or detach.
- `detach` is refused with `unsupported_content` when modules inside have their own values on that page, because the copy would lose them.

### Changing the original

`divi_inspect_page` and `divi_edit_layout` with the component's id as `post_id`. No new tool.

- Originals are published, so `confirm_published` is already required. **The error now says it is a component and names the published posts that will change** (five, plus the total).
- The main block cannot be removed, moved or duplicated, and nothing can be inserted next to it: an original has exactly one. `detach` does not apply to it.
- Inserting a component inside itself, directly or through another, is refused with `component_loop`.
- `divi_apply_layout` on an original is refused and points to `divi_edit_layout`, because replacing everything would lose the own fields.
- When an edit changes an own field, the result lists the pages that keep their own value and will not change.
- After any write to an original, the plugin clears the generated CSS of the whole site. In 5.9.0 the pages otherwise keep the old styles.
- `trash_post` refuses an original that is in use, with `component_in_use` and the posts that use it. `update_post` refuses in the same way to take it out of `publish`. Unused ones can go to the trash.
- Undo with `divi_restore_backup`, as with any page.

### Validation

Today every `divi/global-layout` gives the warning that it points to an item on the source site. The tools will check it instead, and warn only when the component is missing or not published on this site. `divi_edit_layout` reports only new warnings.

### Permissions

What Divi asks for: editing the post, access to the library, and "edit global items" in Divi's role editor. Creating also needs permission to create and publish library items.

### Known limit in older Divi

In 5.9.0, saving a page in the Visual Builder copies the original's value of every own field into the page. From then on, changing that field in the original does not reach that page. This is how Divi 5.9 works and the plugin cannot avoid it. It only affects own fields. The list and the edit result show those pages as pages with their own value. 5.21.0 does not do this. 5.14.0 does it too (seen on a real site).

### Reference and limits

A new reference, `divi://guide/components`, holds the details and examples. Each input schema stays under 4,000 bytes and the total under 30,000 (the Divi tools add up to 16,282 today). The instructions stay within 1,500 characters.

New error codes: `unknown_component`, `component_in_use`, `component_loop`.

## Tests

- Create from a section, a row and a module: the original has the same bytes, the page shows the same, and the library recognizes type and scope.
- `replace: false`, dry run, duplicate name, old hash, column, block inside or containing a component. A failed page write leaves no original behind.
- Insert in a tree and with `insert`, in valid and invalid places. Unknown, trashed and draft ids.
- Own values: allowed path, refused path, `unset`. The page keeps its value when the original changes, and other pages follow the original.
- Detach: same look, own values included; later changes to the original do not reach it. Refused when inner modules have own values.
- Edit the original: the confirmation names the pages, the front end changes on all of them, CSS included. One main block. Loops, direct and indirect.
- Trash: refused in use, allowed otherwise.
- Usage: an id that is a prefix of another, an id in page text, Divi 4 content, revisions left out.
- A page saved by each Visual Builder, with its full copy inside: list, own values, detach.
- Users without permission. Slashes, quotes, Unicode, `{}` and `$variable(...)$` survive.

All of it on 5.21.0, and the component tests also on a copy of 5.9.0. Before the release, the owner tries it on the Divi 5.14 site: create a component from a draft, use it in another draft, change the original, open and save both in the Visual Builder.

## Confirmed on 2026-12-23

Tried on a local site with components written from PHP, a section and a text module with one own field:

1. Light references show the original's design in 5.21.0 and 5.9.0. A module with an own value shows that value, with and without `localAttrOverridePaths`.
2. Changing the original changes the page. In 5.21.0 the CSS follows on its own; in 5.9.0 only after clearing Divi's cache.
3. Both Visual Builders open the page, show it correctly and keep the references when saving.
4. In 5.9.0, after that save, an own field that had no value on the page stops following the original. See the known limit.
5. In 5.21.0, an original in the trash leaves nothing on the page. An original in draft disappears in 5.9.0 and still shows in 5.21.0.

Not tried: creating a component by replacing a block, detaching, row components, and Divi 5.14.

## Left to the builder

- Class names and how the code is split. Suggestion: a `Components` class for Divi's data, next to `Presets`, sharing its search for posts that use an id.
- Wording of descriptions, warnings and errors.
