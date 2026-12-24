# Divi presets

A preset is a style that many modules of one type share: font, colors, spacing, borders. Change the
preset and every module that uses it changes. Text, links, images and structure are never part of
a preset. Work with presets when the user wants the same look in several places, or when the site
already has them.

These tools need `edit_theme_options` (an administrator) and access to the Visual Builder in Divi's
role editor.

## 1. Rules

- **Look first.** `divi_list_presets` gives the ids. Reuse a preset of the site before creating one.
- A preset belongs to one module type: a `divi/text` preset does nothing on a `divi/heading`.
- What wins, from weakest to strongest: the default preset of the type, only when the module names
  none; the presets the module names; the module's own values. Among several presets the one with
  the highest `priority` wins (the list shows it when it is not Divi's default, 10), and with the
  same priority the last one.
- **Default presets** also style every module that names none. Changing one affects the whole site.
- A preset that is the default, or that published content uses, needs `confirm_in_use: true`: the
  change is visible at once. Ask the user first, and say where it is used.
- **Ask the user to close or reload every open Visual Builder** after a change. The Builder keeps
  its own copy of the presets, and saving a preset there would undo yours.
- These tools never delete a preset, never change which one is the default, and only list option
  group presets (`group` in the list, such as typography or border). Those are done in Divi.

## 2. Steps

### List
`divi_list_presets`:

```json
{"module": "divi/text"}
```

With `id` you also get the attributes of that preset and `usage`: the pages, library items and Theme
Builder layouts that name it.

### Create one from a module
The best way: the module already looks right. `ref` and `base_hash` come from `divi_inspect_page`
(`content_hash`). `left_out` in the result lists what is not style. The styles that the module gets
from its own presets are copied too.

`divi_save_preset`:

```json
{
  "name": "Lead paragraph",
  "from": {"post_id": 12, "ref": "1.1.1.1", "base_hash": "<content_hash>"}
}
```

The module you copied does not change. To make it, and others, use the preset, continue with the
next step.

### Use it on existing modules
`set_preset` in `divi_edit_layout`. Values of the module's own win over the preset, so pass
`clear_styles: true` to remove the ones that the preset sets. `preset` also takes a list of ids, and
`null` to use none.

`divi_edit_layout`:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {"op": "set_preset", "ref": "1.1.1.1", "preset": "<preset_id>", "clear_styles": true},
    {"op": "set_preset", "ref": "1.1.1.2", "preset": "<preset_id>", "clear_styles": true}
  ]
}
```

### Use it in new blocks
Every helper of a layout tree takes `preset` (patterns do not). The preset replaces the style
options of the helper that it also sets; values in `attrs` stay and win over the preset.

`divi_edit_layout`:

```json
{
  "post_id": 12,
  "base_hash": "<content_hash>",
  "operations": [
    {
      "op": "insert", "position": "last_child", "ref": "1.1.1",
      "layout": {"blocks": [{"text": {"html": "<p>Same look.</p>", "preset": "<preset_id>"}}]}
    }
  ]
}
```

### Change it
Take `presets_hash` from `divi_list_presets`. `set` and `unset` change only the paths you give, with
the same paths and value helpers as `update` in `divi_edit_layout`. `from` with `id` replaces the
whole style. Data in the preset that is not style always stays. `dry_run: true` shows the result
first, and warns when saving will need `confirm_in_use`.

`divi_save_preset`:

```json
{
  "id": "<preset_id>",
  "presets_hash": "<presets_hash>",
  "set": {
    "content.decoration.bodyFont.body.font.desktop.value.size": "22px",
    "content.decoration.bodyFont.body.font.phone.value.size": "18px"
  }
}
```

### Create one from scratch
Give `module` and `set` instead of `from`:

`divi_save_preset`:

```json
{
  "name": "Boxed text",
  "module": "divi/text",
  "set": {
    "module.decoration.background.desktop.value.color": "#f5f7fa",
    "module.decoration.spacing.desktop.value.padding": {"$box": ["24px", "24px"]}
  }
}
```

## 3. Undo

Every change backs up all presets first and returns `backup_id`. `divi_restore_backup` puts the
presets and defaults of the backup back, and keeps the presets created later.

## 4. Limits

- Old versions of Divi (5.9, for example) ignore the text alignment of a preset on Text modules. Look
  at the page after assigning one, and set the alignment on the module if it is missing.
- A warning about the site's default option group presets means that Divi applies those over the
  preset. Tell the user which values; they are changed in the Visual Builder.
- Presets inside a Divi export are not imported by `divi_apply_layout`. A layout that names a preset
  the site does not have gives a warning, and the module shows without that style.

## 5. Errors

| Error | What to do |
|---|---|
| `unknown_preset` | No preset with that id, or it is for another module type. List again; an account that cannot list presets has to ask an administrator for the id |
| `presets_changed` | Someone changed the presets after you listed them. List again and look at the new values |
| `preset_in_use` | The change would be visible at once. Ask the user, then pass `confirm_in_use: true` |
| `duplicate_name` | That module type already has a preset with this name. Change it, or use another name |
| `not_supported` | Option group preset: change it in the Visual Builder |
| `unsupported_content` | The module uses option group presets, whose style cannot be copied. Choose another module |
| `content_changed` | The page of `from` changed after you inspected it. Inspect again |
| `forbidden` | The user lacks the permissions named above |
