# Divi components

A component is a section, row or module of the Divi Library that many pages show (Divi also calls
it a global item). Change the original and every page changes. Use one when the user wants the same
**content** in several places: a notice, opening hours, a call to action. For the same *look* with
different content, use a preset (`divi://guide/presets`).

These tools, and adding or detaching a component, need access to the Divi Library in Divi's role
editor and, to create or change originals, also "Edit Global Items".

## 1. Rules

- **Look first.** `divi_list_components` gives the ids. Reuse a component of the site before
  creating one.
- A page holds only a reference to the component. What is inside cannot be edited in the page: edit
  the original, or detach.
- **Own fields:** a component may allow each page to have its own value for some fields, such as the
  text. The list shows them in `own_fields`. A new component allows none, and only the user can
  choose them, in Divi: open the component from the Divi Library in the Visual Builder and turn
  off the sync of that field (selective sync).
- Changing an original changes published pages at once: it needs `confirm_published: true`. The
  error names the pages. **Tell the user which ones, and ask first.**
- **Ask the user to close or reload every open Visual Builder** that shows the component after a
  change. Saving an old copy there could undo it.
- These tools never delete a component, rename its type or choose own fields.

## 2. Steps

### List

`divi_list_components`:

```json
{"type": "module"}
```

With `id` you also get `own_fields` with the values of the original, `usage` (the posts that show
it, and which have their own values) and `inside` (the components that contain it).

### Create one from a block
`ref` and `base_hash` come from `divi_inspect_page` (`content_hash`). The block becomes the original,
byte for byte, and the page then shows the component in its place and looks the same.
`replace: false` creates it and leaves the page as it is. Columns, inner rows, items of a module
(such as one toggle of an accordion) and blocks that contain a component are refused.

`divi_create_component`:

```json
{
  "name": "Opening hours",
  "from": {"post_id": 12, "ref": "1.1.1.1", "base_hash": "<content_hash>"}
}
```

The result has the id in `component`. In the next examples it is 34.

### Use it in a page
The node `component` works in every layout tree, where its main block would go: a section component
at the top level, a row in a section, a module in a column or group.

`divi_edit_layout`:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {
      "op": "insert", "position": "last_child", "ref": "1.1.1",
      "layout": {"blocks": [{"component": {"id": 34}}]}
    }
  ]
}
```

### Give this page its own value
Only in the own fields that the component allows. In a new node, `set` does it:
`{"component": {"id": 34, "set": {"content.innerContent.desktop.value": "<p>Closed today</p>"}}}`. In
a page that already shows the component, use `update` with the ref of the component. `unset` goes
back to the value of the original.

`divi_edit_layout`:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {"op": "update", "ref": "1.1.1.1", "set": {"content.innerContent.desktop.value": "<p>Closed today</p>"}}
  ]
}
```

### Detach
Replaces the component in this page with an independent copy that looks the same, own values
included. The original and the other pages do not change.

`divi_edit_layout`:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {"op": "detach", "ref": "1.1.1.1"}
  ]
}
```

### Change the original
Use its id as `post_id` in `divi_inspect_page`, and then in `divi_edit_layout`. Its main block is ref
`1`: it can be updated and filled, but not moved, duplicated or removed, and nothing goes next to
it. If the edit changes an own field, `keep_own_value` lists the pages with their own value, which
will not show the change.

`divi_edit_layout`:

```json
{
  "post_id": 34,
  "base_hash": "<component_hash>",
  "operations": [
    {"op": "update", "ref": "1", "set": {"content.innerContent.desktop.value": "<p>Monday to Friday, 9 to 18</p>"}}
  ],
  "confirm_published": true
}
```

## 3. Undo

Changes to a page or to an original return `backup_id`; `divi_restore_backup` puts that content back.
After creating a component, that restores the page; the component stays in the Divi Library, and
`trash_post` removes it while nothing uses it.

## 4. Limits

- **Older Divi 5 versions freeze own fields** (seen in 5.9 and 5.14). Saving a page in the Visual
  Builder copies the original's value of every own field into the page. From then on, changing that
  field in the original does not reach that page: look at `usage` and `keep_own_value`. `update` with
  `unset` on that page makes it follow the original again. Divi 5.21 does not do this.
- An original must stay published: pages lose it otherwise.
- When the Visual Builder saves a page, it can write a copy of the component's content into it.
  `divi_inspect_page` shows that copy, which can be older than the original. Visitors see the
  original: read it with its id as `post_id`.
- Components in Divi 4 format are listed with a `note`. Open and save them in the Visual Builder
  before using them here.
- In some components each page fills a part itself (also with a `note`). Insert and detach those in
  the Visual Builder.
- With Polylang or WPML, a warning says when the component and the page are in different languages.

## 5. Errors

| Error | What to do |
|---|---|
| `unknown_component` | No published component with that id. List again |
| `component_instance` | The block belongs to a component, or the path is not an own field. Edit the original or detach; the message has the id |
| `component_in_use` | Pages still show it, so it cannot be trashed or unpublished. Remove or detach it there first. Pages in the trash count too: the message says which ones to restore or delete |
| `component_loop` | A component cannot contain itself, directly or through another |
| `duplicate_name` | A component already has that name. Use it, or choose another name |
| `invalid_position` | It does not go there, or the original would lose its single main block |
| `unsupported_content` | That block cannot become a component, or this one can only be detached in the Visual Builder; the message says why |
| `content_changed` | The page or the component changed meanwhile. Inspect again |
| `confirmation_required` | Published pages would change. Ask the user, then pass `confirm_published: true` |
| `forbidden` | The user lacks the permissions named above |
