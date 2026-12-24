# Changing part of a Divi page

`divi_edit_layout` inserts, changes, moves, duplicates and removes sections, rows and modules, and
sets up loops, assigns presets, and changes or detaches the components of the page. You send only the change; the rest of the page stays byte for byte the same. Use
`divi_apply_layout` only for a new page or a full redesign.

## 1. Steps

1. Ask the user to close or reload the Visual Builder if they have the page open there: saving
   from it later would overwrite this change. The tool can only see *other* users' locks.
2. `divi_inspect_page` (`mode: "tree"`): gives the `ref` of every block and `content_hash`. Read a
   block before changing it with `mode: "block"` and its `ref`.
3. `divi_edit_layout` with `dry_run: true`: check `touched`, `warnings` and `globals_preview`.
4. The same call without `dry_run`. A published, scheduled or private page needs
   `confirm_published: true`: ask the user first.
5. Give the user the `view` link and the `backup_id` (`divi_restore_backup` undoes the edit).

To edit again, use the returned `content_hash` as the next `base_hash`, and the refs in `touched`.
Other refs may have shifted: inspect again when in doubt.

## 2. Refs and rules

A ref is the position at each level: `2` is the second section, `2.1` its first row, `2.1.1` that
row's first column, `2.1.1.3` the third module in that column.

- **All refs in a call mean the page as you inspected it**, not the result of earlier operations
  in the same call. A block inserted in this call has no ref yet: change it in the next call.
- 1 to 20 operations per call, all or nothing.
- Two operations cannot change the same block, and nothing can be done inside a block that another
  operation moves, duplicates or removes.
- To replace a block: `remove` it and `insert` the new one `after` the same ref.
- **Columns** can be updated and looped, but not inserted, moved, duplicated or removed. For
  another column structure, insert a new row and remove the old one.
- Placement follows the rules of a new layout: sections at the top level, rows in sections,
  modules in columns and groups.
- Nothing inside a component instance (global item, `mode: "block"` gives the ref of the instance in
  `component`) can change here. The whole instance can be moved, duplicated, removed or detached, and
  `update` on it changes the values that this page may have of its own (`divi://guide/components`).

## 3. Operations

### `insert`
`position` is `before`, `after`, `first_child` or `last_child` of `ref`. Give `layout`, a layout
tree as in `divi://guide` whose `blocks` are what fits there (sections, rows or modules), or
`markup`. New globals and images in `layout` are imported as in `divi_apply_layout`. `custom_css` is
not allowed here (use `divi_set_page_css`).

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {
      "op": "insert", "position": "after", "ref": "2",
      "layout": {"blocks": [
        {"section": {"children": [
          {"row": {"children": [{"column": {"children": [
            {"heading": {"title": "Talk to us", "level": "h2"}},
            {"text": {"html": "<p>We answer within one business day.</p>"}}
          ]}}]}}
        ]}}
      ]}
    }
  ]
}
```

A module goes into a column the same way:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {
      "op": "insert", "position": "last_child", "ref": "1.1.1",
      "layout": {"blocks": [{"link": {"label": "See prices", "url": "/prices/"}}]}
    }
  ]
}
```

### `update`
`set` takes attribute paths, as `divi_inspect_page` shows them in `mode: "paths"`, and their new
values; `unset` takes a list of paths to delete. A value replaces **everything** under its path, so
set the deepest path you can. Numbers address items that a list already has (`items.0.label`). The
value helpers (`$color_var`, `$box`, `$rv`...) work here.

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {"op": "update", "ref": "1.1.1.1", "set": {"content.innerContent.desktop.value": "<p>New text</p>"}},
    {
      "op": "update", "ref": "1",
      "set": {
        "module.decoration.background.desktop.value.color": "#f5f7fa",
        "module.decoration.spacing.desktop.value.padding": {"$box": ["96px", "24px"]}
      }
    }
  ]
}
```

### `move`, `duplicate`, `remove`
`move` puts `ref` at `position` of `to`. `duplicate` copies `ref` right after itself, or at
`position` of `to`. All three take the block with everything in it.

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {"op": "move", "ref": "3", "position": "before", "to": "1"},
    {"op": "duplicate", "ref": "1.1.1.2"},
    {"op": "remove", "ref": "2.1.1.1"}
  ]
}
```

### `set_loop`
Repeats a section, row, column or group once per post. Only the fields you give change; `loop: null`
turns the loop off.

| Field | Value |
|---|---|
| `post_type` | One post type or a list. Default `post` |
| `per_page`, `offset` | 1 to 100, and 0 to 10000 |
| `order_by`, `order` | `date`, `modified`, `title`, `name`, `ID`, `author`, `menu_order`, `comment_count`, `parent`, `rand` or `none`; `asc` or `desc` |
| `include_terms`, `exclude_terms` | `{"category": ["news", 7]}`: slugs or ids per taxonomy |
| `include_posts`, `exclude_posts` | Lists of post ids |
| `exclude_current` | `true` leaves out the post being viewed |

An empty value (`{}` or `[]`) clears a filter. A loop cannot be inside another loop. Loops over
terms, users or other sources cannot be changed with `set_loop`.

### `set_preset`
Makes a module use a Divi preset: an id from `divi_list_presets`, a list of ids, or `null` for none.
`clear_styles: true` removes the module's own values that would hide the preset. The preset must be
for that module type. More in `divi://guide/presets`.

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {"op": "set_preset", "ref": "1.1.1.1", "preset": "<preset_id>", "clear_styles": true}
  ]
}
```

### `detach`
Replaces a component (`ref` of the instance) with an independent copy that looks the same. See
`divi://guide/components`.

## 4. Loop fields

Inside a looped block, `$loop_field` writes a value of the current post. It works in `layout` and
in `set`:

| `$loop_field` | Options |
|---|---|
| `title`, `link`, `author` | `before`, `after` |
| `excerpt` | `before`, `after`, `words`, `read_more` |
| `image` | `size` (default `large`). Use it as the `src` of an image |
| `date` | `before`, `after`, `format` (PHP date format, e.g. `d M Y`) |
| `terms` | `before`, `after`, `taxonomy` (default `category`), `separator`, `links` |
| `custom` | `key` (the custom field's name, required), `before`, `after` |

`before` and `after` may hold HTML, such as `<h3>` and `</h3>`.

### Example: a grid of news cards

Insert a row with **one** card and give the card its `loop`. `grid_row` places the copies in equal
tracks. `section`, `row`, `grid_row`, `column` and `group` take `loop` in any layout tree, with the
fields of `set_loop`; `{}` shows the latest posts:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {
      "op": "insert", "position": "last_child", "ref": "2",
      "layout": {"blocks": [
        {"grid_row": {"cols": 3, "tablet": 2, "phone": 1, "children": [
          {"column": {
            "loop": {"post_type": "post", "per_page": 6, "order_by": "date", "order": "desc", "include_terms": {"category": ["news"]}},
            "children": [
            {"image": {"src": {"$loop_field": "image"}, "alt": ""}},
            {"text": {"html": {"$loop_field": "title", "before": "<h3>", "after": "</h3>"}}},
            {"text": {"html": {"$loop_field": "excerpt", "words": 20}}},
            {"link": {"label": "Read more", "url": {"$loop_field": "link"}}}
            ]
          }}
        ]}}
      ]}
    }
  ]
}
```

The result has `touched: [{"ref": "2.2", ...}]`, so the card is column `2.2.1`. To change the loop
later, use `set_loop` with only the fields that change:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash of the previous result>",
  "operations": [
    {
      "op": "set_loop", "ref": "2.2.1",
      "loop": {"per_page": 3, "order_by": "title", "order": "asc"}
    }
  ]
}
```

In a normal `row` (flex) the copies share one line unless the row wraps; the tool warns and names
the path to set to `wrap`.

## 5. Errors

Every error leaves the page as it was, and names the operation when one is to blame. If the write
itself fails, images, colors and variables that were already imported stay on the site; the error
lists them.

| Error | What to do |
|---|---|
| `content_changed` | The page changed after you inspected it. Inspect again: the refs may have changed |
| `invalid_ref` | There is no such block. Inspect again |
| `invalid_position` | That block cannot go there, or a column would have to change. Follow the message |
| `conflicting_operations` | Two operations concern the same block. Use separate calls |
| `component_instance` | The block belongs to a component. Edit the original (it affects every page that shows it: ask the user) or `detach` it |
| `unknown_component` | The site has no published component with that id. See `divi_list_components` |
| `unknown_preset` | The site has no preset with that id for that module type. See `divi_list_presets` (administrators only) |
| `unsupported_content` | Not a Divi 5 page, damaged markup, a nested loop, or a loop over something other than posts |
| `invalid_layout`, `invalid_argument` | A mistake in `layout`, a path or a field; the message has its place |
| `validation_failed` (`data.errors`) | The edit would add errors. Errors the page already had do not block; `existing_errors` counts them |
| `confirmation_required` | Published page: ask the user, then pass `confirm_published: true` |
