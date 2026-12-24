<?php
// A classic page template: the page's own fields, then its blocks.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
get_header();
$acme_page = get_post();
// Without the plugin the page keeps its title and content.
$acme_has = function_exists( 'easy_fields_get' );
?>
<main>
	<?php if ( ! $acme_has || easy_fields_get( 'acme_show_title', $acme_page ) ) : ?>
		<h1><?php echo esc_html( get_the_title( $acme_page ) ); ?></h1>
	<?php endif; ?>
	<?php if ( $acme_has ) : ?>
		<p class="lead"><?php echo easy_fields_get( 'acme_lead', $acme_page, array( 'html' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes it. ?></p>
		<?php echo easy_fields_get( 'acme_text', $acme_page, array( 'html' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes it. ?>
	<?php endif; ?>
	<?php the_content(); ?>
</main>
<?php
get_footer();
