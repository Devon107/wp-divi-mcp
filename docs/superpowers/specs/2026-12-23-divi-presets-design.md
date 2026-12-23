# Divi presets (v0.5) — design

Date: 2026-12-23. Status: approved by the owner on 2026-12-23.

## Why

A preset is a saved style that many modules share. Today the plugin does not list or create presets, and says nothing when a layout names one the site does not have. Every page Claude builds repeats its styles in each module, so changing a card design means editing every card.

This is the second of three releases: v0.4 partial edits and loops (released), **v0.5 presets**, v0.6 components.

## Goals

- See the site's presets and where each one is used.
- Save the style of an existing module as a preset, or write one from scratch.
- Change an existing preset without sending all of it.
- Use presets in new layouts and assign them to modules on existing pages.
- Warn when a layout names a preset the site does not have.

## Non-goals

- Finding repeated styles in a page and converting them (option C).
- Deleting presets, or changing which preset is the default.
- Creating, changing or assigning option group presets (typography, border and so on). They are listed and kept.
- Importing the `presets` of a Divi export. The tools warn that they were not imported.
- Theme Builder layouts, beyond counting them as places where a preset is used.

## Anti-goals

- No use of `ET\Builder\McpServer`.
- No change to a preset that is in use without the user's confirmation.
- No silent loss of a preset, whoever created it.

## Approaches

Scope, chosen by the owner:

- **A. Use only:** list, assign and warn. Safest, but presets are made by hand in Divi.
- **B. Use and create (chosen):** A, plus creating and editing. It writes site-wide data, so it needs backups and confirmation.
- **C. Convert:** B, plus moving repeated styles into presets. Much more work, and it can change how existing pages look.

How to write them:

- **Divi's `GlobalPreset` class (proposed).** It cleans the data and clears the CSS cache, and `Globals` already works this way with colors and variables. The functions needed exist in both Divi 5.9.0 and 5.21.0.
- Writing the option directly. Rejected: we would have to copy Divi's cleaning and cache clearing, and keep them up to date.

## How Divi stores presets

One option, `builder_global_presets_d5`, read with `GlobalPreset::get_data()`:

```
module > divi/text > default: "<id>", items > "<id>" > { id, name, type: "module",
  moduleName, version, created, updated, priority, attrs, styleAttrs }
group  > divi/font > ...
```

- A module names its presets in `modulePreset`, a list of ids. Several can be stacked. Option group presets go in `groupPreset`.
- **A value set on the module wins over the preset.** A preset assigned to a module that keeps its own styles changes nothing visible.
- The default preset applies to every module of that type that names none.
- `Conversion::get_preset_attrs_mapping()` says which settings of a module are style and which are content.
- Saving clears the generated CSS of the whole site.

## Design

### New tool: `divi_list_presets` (read only)

| Argument | Meaning |
|---|---|
| `module` | Only this module type, for example `divi/text` |
| `id` | One preset, with its attributes and usage |

The list gives id, name, module or group, whether it is the default, and `presets_hash`. With `id` it adds the attributes, the posts that use the preset (id, title, type, status, at most 50, plus the total) and the presets that refer to it. Usage covers all post types, the Divi Library and Theme Builder layouts. It leaves out revisions and the plugin's own backups. For a default preset the result says that it also applies to every module without a preset; those are not counted.

### New tool: `divi_save_preset`

| Argument | Meaning |
|---|---|
| `id` | Preset to change. Without it, a new one is created |
| `name` | Required for a new preset |
| `from` | `{post_id, ref, base_hash}`: take the style of this module |
| `module`, `set` | Write one from scratch: module type and {path: value} |
| `set`, `unset` | With `id`: change or remove these paths only |
| `presets_hash` | Required with `id` |
| `dry_run` | Report only |
| `confirm_in_use` | Needed to change a preset that is the default, or that published content uses |

- `from` and `set` can be combined: the module's style first, then `set` on top. `from` with `id` replaces the preset's whole style.
- **Only style goes in.** That is what Divi's mapping marks as `style`, plus text alignment and color scheme, animation, scroll effects, sticky and background video, which Divi marks as `html` or `script`. Everything else is left out of `from`, and refused in `set` with the path: text, links, images, admin label, id, class, custom attributes, HTML before and after, display conditions, interactions, loops and column widths. The result lists what was left out.
- With `from`, the style of presets the module already uses is included, so that the new preset looks the same. A module with option group presets is refused with `unsupported_content`, because their values would be lost or duplicated.
- The source module does not change. The result explains how to assign the new preset to it with `set_preset`.
- A name already used for that module type is refused. Divi allows it, but Claude and the user could not tell the two apart.
- A new preset never becomes the default. For the first preset of a module type, `default` stays empty.
- `attrs` holds all of it, `styleAttrs` the part mapped as `style`, and `renderAttrs` the part mapped as `html` or `script`. Divi's own converter splits them this way. Divi 5.9 does not animate without `renderAttrs`.

Order: permission, build, confirmation check, dry-run return, backup, read again and compare the hash, write, read back. If the saved preset differs from what was sent, the result has a warning.

Permission: `edit_theme_options`, as Divi requires, and access to the Visual Builder in Divi's role editor.

### Using presets

**In a layout tree:** module helpers and containers accept `preset`, an id or a list of ids. The preset wins over the helper's own styles: values at paths the preset also sets are left out. Values given in `attrs` stay, as explicit exceptions. Patterns do not accept `preset`, because they are made of several modules.

**On an existing page:** new operation in `divi_edit_layout`:

| `op` | Fields | Effect |
|---|---|---|
| `set_preset` | `ref`, `preset` (id, list, or null to remove), `clear_styles` | Assigns presets to a module |

- `clear_styles: true` removes the module's own values at the paths the preset sets. Without it, a warning says how many local values hide the preset.
- Removing a preset does not copy its style into the module. The result warns that the look will change.
- The preset must exist and belong to that module type: `unknown_preset`.

**By name:** `preset` takes ids only. Claude gets them from `divi_list_presets`.

### Warnings for missing presets

`divi_validate_layout`, `divi_create_page`, `divi_apply_layout`, `divi_edit_layout` and the Theme Builder tools warn for each id in `modulePreset` and `groupPreset` that the site does not have. `default` and `_initial` are not missing. Only new warnings are reported by `divi_edit_layout`. An export with `presets` adds one warning that they were not imported.

### Backups

New backup kind `presets`, with the whole option. `divi_restore_backup` restores the presets and defaults in the backup, and **keeps the presets created later**, as it does with global variables. Restoring needs `confirm_in_use` when it changes a preset in use.

### Open Visual Builder

A Visual Builder that is already open keeps its own copy of all presets and sends all of them when it saves one. It could undo a change made here. The tool cannot detect this, so the result and the guide tell Claude to ask the user to reload any open Visual Builder.

### Reference and limits

A new reference, `divi://guide/presets`, holds the details and examples. Each input schema stays under 4,000 bytes and the total under 30,000. If the total does not fit, shorten descriptions; do not raise the limit.

New error codes: `presets_changed`, `unknown_preset`, `preset_in_use`, `duplicate_name`, `presets_write_failed`.

## Tests

- Create from a module: style in, text and link out; the original page is byte for byte the same.
- Create from scratch; content paths and unknown module types refused.
- Front end: a module with the preset and no local styles looks like the source; after editing the preset, both modules change.
- Change one path: the rest of that preset, every other preset and every group preset stay the same.
- Old hash, preset in use, default preset, duplicate name, dry run.
- First preset of a module type does not change modules without a preset.
- `preset` in a tree: helper values give way and `attrs` stays. `set_preset` with and without `clear_styles`, a stack, null, and a preset of another module type.
- Missing ids give a warning in each tool. An export with `presets` gives one.
- Restore brings back the old style and keeps later presets.
- A user without `edit_theme_options`.
- Slashes, quotes, Unicode, `{}` and `$variable(...)$` survive saving.

Before the release, the owner tries it on the Divi 5.14 site: create a preset, use it in a draft, open and save it in the Visual Builder.

## Confirmed on 2026-12-23

Tried on a local site, with presets saved through `GlobalPreset`:

1. An empty `default` works on the front end in 5.21.0 and 5.9.0: modules without a preset do not change. In 5.21.0 the Visual Builder opens and saves the page and keeps the preset. The Visual Builder of 5.9.0 was not tried.
2. The style mapping is available outside the Visual Builder in both versions, for all ten modules tried.
3. Editing a preset changes a page that was already cached, in both versions.
4. **Limit:** in 5.9.0 the text alignment of a preset loses to the default `text-align:start` of the Text module. In 5.21.0 it works. The version that fixed it is unknown, so 5.14 has to be checked.
5. `prepare_data()` adds `authorId` in 5.21.0 and not in 5.9.0. The read-back check ignores it.

There is no Divi 5.14 copy here. The Divi 5.9.0 used for this is a copy of the one in another project, which was not changed.

## Left to the builder

- Class names and how the code is split. Suggestion: a `Presets` class for Divi's data, next to `Globals`, and pure functions for style and paths.
- Wording of descriptions and warnings.
