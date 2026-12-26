# Easy Fields

Create custom fields for posts and pages without code. Easy Fields is built on WordPress core: the fields use the
components of the block editor, your values stay core data, and you can adapt it with filters.

Developers can add the same fields to their own blocks and options pages in PHP. Easy Fields needs WordPress 7.2+ and
PHP 8.1+.

![A field group with five fields, made in the WordPress admin](assets/screenshot.png)

## A block is a folder

Put two files in your theme. There is no `block.json` and nothing to build; the folder registers the block.

`blocks/card/block.php`

```php
<?php
return array(
	'name'        => 'acme/card',
	'title'       => 'Card',
	'easy_fields' => array(
		'image' => array( 'type' => 'image', 'label' => 'Image' ),
		'title' => array( 'type' => 'string', 'label' => 'Title' ),
		'url'   => array( 'type' => 'link', 'label' => 'Link' ),
	),
);
```

`blocks/card/render.php`

```php
<div <?php echo get_block_wrapper_attributes(); ?>>
	<?php echo easy_fields_get( 'image', $block, array( 'html' => true ) ); ?>
	<h3><?php echo esc_html( (string) easy_fields_get( 'title', $block ) ); ?></h3>
	<?php echo easy_fields_get( 'url', $block, array( 'html' => true ) ); ?>
</div>
```

With `'html' => true` a value comes back escaped. All other values are clean but not escaped, so escape them where
you print them. More blocks and fields are in [examples](examples).

## Field types

| What you want | `'type' =>` |
|---|---|
| One line of text, a longer text, rich text | `string`, `textarea`, `wysiwyg` |
| Number, whole number | `number`, `integer` |
| Yes or no | `true_false` |
| One choice, several choices | `select`, `radio`, `button_group`, `checkbox` |
| Image, file, embedded video | `image`, `file`, `oembed` |
| Link, web address, email, phone number | `link`, `url`, `email`, `tel` |
| Color | `color` |
| Date, date with time, time | `date_picker`, `date_time_picker`, `time_picker` |
| Tabs, sections and notes in the form | `tab`, `accordion`, `message` |

With WP-CLI, `wp easy-fields scaffold block acme/card --fields="photo:image,claim:string"` prints a block to start from
and `wp easy-fields check` finds mistakes in it.

## Install

Download this repository as a ZIP, or clone it into `wp-content/plugins/easy-fields`, then activate **Easy Fields**.

## Documentation and tools

- [Handbook](https://support.unleash-wp.com/en/guides/easy-fields/introduction)
- [easy-fields-dev-setup](https://github.com/unleash-wp/easy-fields-dev-setup): templates to copy into your theme
- [easy-fields-vscode](https://github.com/unleash-wp/easy-fields-vscode): snippets for Visual Studio Code

## Help and contributing

- Bugs and ideas: [issues](../../issues)
- Changes: [CONTRIBUTING](CONTRIBUTING.md)
- Security: [SECURITY](SECURITY.md), never a public issue

This repository is updated with each release.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
