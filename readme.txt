=== Easy Fields ===
Contributors: Benjamin_Zekavica
Tags: blocks, custom fields, block editor, options page, fields
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create custom fields for posts and pages without code. Built on WordPress core, quick to set up and easy to adapt.

== Description ==

Easy Fields adds your own fields to posts and pages, for example a price, an address or an email. You make them in the admin, fill them in next to the post and show them in a paragraph or heading.

= Built on WordPress core =

Easy Fields uses what WordPress already has and only fills the gaps:

* The fields and the screen where you make them use the components of the block editor, so they look and work like the rest of WordPress.
* Values are normal post meta, block attributes and options. There are no extra tables and no shortcodes, and the values stay when you remove the plugin.
* You show the texts and numbers of a post in the paragraphs and headings of WordPress, through block bindings.
* You can adapt it: choose where fields appear, sort them, switch them off, add field types of your own and change groups with filters.

= Make fields without code =

1. Open "Easy Fields" in the admin menu and choose "Add group".
2. Give the group a name, choose where it appears and add your fields. All field types listed below are there, except tabs, accordions and messages.
3. Edit a post. The fields are in the sidebar or in a meta box below the content.
4. To show a text, number, email, phone, URL, link, dropdown, radio button or button group, add a paragraph or heading, open the options next to Attributes in the block settings, choose "content" and connect it to your field.

Images, files, colors, dates, rich text, embeds, checkboxes and yes/no fields are shown by your theme with `easy_fields_get()`.

Text values can be shown on your site and are part of the public REST API once the post is published. Turn on "Internal" for a field to keep its value private. When you delete a field or a group, its values stay in the database. A group you delete goes to the Trash first, so you can bring it back.

= For developers =

Do all your fields come from code? Hide the screen with one line. Groups made on it keep working:

    add_filter( 'easy_fields_show_screen', '__return_false' );

Do you have a field type of your own? Register it with the filter `unleashwp_fields_types` and it is in the list of field types by itself, as long as it works without options. Add `label`, `category` and `icon` to say how it looks there. The filter `easy_fields_screen_types` moves, renames or leaves out field types and categories.

The filter `easy_fields_screen_group` changes a field group before it registers, for example to add a post type. The actions `easy_fields_group_saved` and `easy_fields_group_removed` tell you when one changes.

You can also list, save, trash and restore field groups through the Abilities API of WordPress: `easy-fields/list-field-groups`, `easy-fields/save-field-group`, `easy-fields/trash-field-group` and `easy-fields/restore-field-group`, for administrators only.

You can also register PHP-only blocks. The editor draws simple standard fields for them, and Easy Fields adds an image picker, a link search or a date picker. You need no build step.

What you get in code:

* Options pages with tabs at the top or on the left, in the look of the WordPress settings screens.
* A link field that can show as a button.
* An image field that works like the featured image, with drag and drop.
* Required fields, with the messages of WordPress and of the browser.
* Style panels and assets for block folders: color, spacing, typography and border settings, and `style.css` or scripts named in `block.php`.

= A block is a folder =

Put two files in your theme: `blocks/<slug>/block.php` and `blocks/<slug>/render.php`. `block.php` returns the block args with an `easy_fields` array. `render.php` renders the block with core's `$attributes`, `$content` and `$block`. You need no `block.json` and no build step. The folder registers the block.

    return array(
        'name'        => 'acme/card',
        'title'       => 'Card',
        'easy_fields' => array(
            'image' => array( 'type' => 'image', 'label' => 'Image' ),
            'title' => array( 'type' => 'string', 'label' => 'Title' ),
            'url'   => array( 'type' => 'link', 'label' => 'Link' ),
        ),
    );

In `render.php`, `easy_fields_get( 'title', $block )` reads a value. Values are clean, not escaped, so escape them where you print them. With `array( 'html' => true )` you get a value that is escaped and ready to print. Styling comes from theme.json and the block supports.

In a Timber theme, `easy_fields_get()` and `easy_fields_get_option()` work in Twig templates too.

With Polylang, new translations start with the values of your fields, and images, files, links and options come in the language of the page.

A plugin can add its own block folders with the filter `easy_fields_block_folders`.

= Field types =

* Text, number and true/false
* Textarea and rich text
* Select, radio, button group and checkbox
* Image, file and link
* Color
* Date, date and time, time
* oEmbed
* Email, URL and phone number
* Tabs, accordions and messages to group fields

Conditions show a field only when another field has a certain value. They work in blocks, post fields and options pages.

= Post fields and options pages =

Put `fields/<post-type>/<field>/field.php` in your theme, or call `easy_fields_register_group()` in PHP. The fields show in the post sidebar and are stored as post meta. `easy_fields_get( '<field>', $post )` reads them.

Options pages work the same way with `easy_fields_register_options_page()` and `easy_fields_register_options_fields()`. The values are stored as options.

= Where you fill in the fields =

Each block picks its edit mode with `edit_mode`:

* `sidebar`: in the block settings, as before.
* `inline`: inside the block, once you choose Edit.
* `panel`: in a dialog, opened from the block.
* `live`: type text right in the preview. Other fields open in the dialog.

The mode never changes the stored content.

= Fields on blocks of others =

Add fields to a block you did not write, for example `core/button`. Use `'extends' => 'core/button'` in a block folder, or call `easy_fields_extend_block()`. The block keeps its own look and output. Your fields join its settings in the editor. To show a value on the page, read it yourself with `easy_fields_get()` in your own render code, for example in a `render_block` filter.

= Checks in WP-CLI =

`wp easy-fields check` looks for mistakes in your blocks and fields. Each problem names where it is, what is wrong and how to fix it. The command also reads `render.php`: it finds unknown field names, values printed without escaping, images without alt text and links without text. It does not recognize every output: a value inside another function counts as handled, and a `render.php` over 256 KB is reported, not checked. With `--content` it compares stored values with your field definitions.

`wp easy-fields render <block>` prints the HTML of a block with sample values.

= Accessibility =

A link that opens a new tab tells screen readers so. A file link names its type and size. The image field can ask for alt text in the editor with `alt_required`. The check warns about images and links in `render.php` that screen readers cannot use.

= Your data stays core data =

Values are block attributes in the post content, post meta and options. They stay when you deactivate or delete the plugin, and core reads them with `parse_blocks()`, `get_post_meta()` and `get_option()`. There is no data format of our own.

== Installation ==

1. In your admin, go to Plugins, Add Plugin, Upload Plugin, and choose the ZIP file. Or upload the folder `easy-fields` to `wp-content/plugins`.
2. Activate Easy Fields.
3. Open "Easy Fields" in the admin menu and add your first field group.

Developers can add a folder `blocks/<slug>/` with `block.php` and `render.php` to their theme instead. The block shows up in the inserter, and `wp easy-fields check` tells if it is right.

== Frequently Asked Questions ==

= Do I need a build step or Node? =

No. You make fields for posts and pages in the admin. Developers can also write blocks and fields as PHP files, without a build step.

= What happens to my content when I deactivate the plugin? =

Values are core block attributes, post meta and options, so they stay. A block you register with `register_block_type()` keeps rendering when its render guards each call with `function_exists( 'easy_fields_get' )`. When someone saves a post in the editor while Easy Fields is off, the values of such a block stay, as a copy in the block's metadata, and come back with the plugin. Folder blocks are registered by Easy Fields, so they show nothing until the plugin is active again.

= What happens to fields I added to a block of others? =

The value is stored twice in the block: as an attribute and as a copy in the block's metadata. A value equal to the field's default is not copied, a field you emptied is. If someone edits the block without Easy Fields, the copy stays. When Easy Fields is back, it reads the value from the copy.

= How do I check a block? =

Run `wp easy-fields check` from the site root. With no path it checks every block and field folder. The command ends with exit code 0 when it finds no error; notices do not change that, so you can use it in your deploy scripts.

= Does it work on a multisite? =

Yes. You can activate it on one site or for the whole network. Each site reads the blocks and fields of its own active theme.

= Can I translate the plugin? =

Yes. The text domain is `easy-fields`, and German ships with the plugin. For your own labels, use the usual `__()` in `block.php` and `field.php`.

= Where do the styles come from? =

From your theme: theme.json and the block supports. Easy Fields adds fields, not styles.

= Where is the source code? =

The editor code is in `src/` and `library/src/`. The files in `build/` and `library/build/` are built from them. To build, run `npm install` and then `npm run build` in the plugin folder.

== External services ==

Two field types can ask the provider of a URL (for example YouTube or Vimeo) for the embed code:

* The oEmbed field, when a URL is entered in the editor, a field with a stored URL is opened, or the field is shown on the site or in the preview of its block in the editor. The request goes through the oEmbed proxy of WordPress (`/oembed/1.0/proxy`) or `wp_oembed_get()`.
* The WYSIWYG field, when its formatted value is shown on the site or in the preview of its block in the editor, and the text holds a URL on a line of its own or an `[embed]` shortcode. WordPress embeds it as in a post.

This happens only on a site that uses one of these fields. Your server sends the provider of that URL the URL itself, the wanted width and height and, as with every request of WordPress, the WordPress version and the address of your site. An embed shown on your site or in the editor is loaded by the browser from the provider. The terms and the privacy policy of that provider apply, for example the [YouTube terms](https://www.youtube.com/t/terms) and [Google privacy policy](https://policies.google.com/privacy), or the [Vimeo terms](https://vimeo.com/terms) and [privacy policy](https://vimeo.com/privacy).

The abilities `import-media`, `build-page` and `set-block-values` can take the public address of a picture. Only then does your server download that picture from the address, for a user who may upload files. The server of that address sees your server's IP address and, as with every request of WordPress, the WordPress version and the address of your site.

== Screenshots ==

1. A field group with five fields, made in the admin without code.
2. The field types you can choose from.
3. The fields in the sidebar of a post. The subtitle and the price also appear in the text.
4. A required field that is empty: saving is paused and a notice names the field.
5. A block made by a developer, with an image, a title, a text and a link field.
6. An options page with the tabs on the left and an image field.

== Changelog ==

= 1.1.0 =
* Fields can stand side by side in the editor: give them a width in percent with `field_width`.
* A post field group can open in a window instead of filling the sidebar, with `'position' => 'modal'`.
* Help texts and messages can hold links.
* A theme can draw the block of a plugin that allows it, without copying the block.
* `wp easy-fields scaffold` prints or writes the files of a new block, post fields, options page or field type. It never overwrites a file.
* `wp easy-fields check` understands everyday names such as "date" or "dropdown" and says how dates and times are written.
* Building pages through the Abilities API: accordions and query loops, and a default value that was sent is stored.
* A block whose fields all stand in its toolbar no longer shows an empty "Settings" panel.
* Fewer database queries after a plugin with block folders was switched off.

= 1.0.2 =
* Field values are saved again in blocks that use `autoRegister` of WordPress and also have Easy Fields fields. The Save button turns on as soon as you change such a field.
* You can rename a block that holds a field value again and save it.
* A saved link in a meta box below the content now shows its preview, as it does in the sidebar.
* The list for connecting a block to a field offers only fields that visitors see. Connections you made before stay.
* A block that shows nothing yet now tells you in the editor to fill in its fields, with a button to edit them. Before, some blocks showed only "Block rendered as empty."
* Security: rich text that another plugin writes into an autosave by its entry ID is cleaned like every other save.

= 1.0.0 =
* Initial release.
