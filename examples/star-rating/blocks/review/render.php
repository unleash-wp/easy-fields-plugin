<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'easy_fields_get' ) ) {
	return;
}
$acme_rating = (int) easy_fields_get( 'rating', $block );
?>
<figure <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes it. ?>>
	<blockquote><?php echo esc_html( (string) easy_fields_get( 'quote', $block ) ); ?></blockquote>
	<?php if ( $acme_rating > 0 ) : ?>
		<figcaption><?php echo esc_html( str_repeat( '★', $acme_rating ) ); ?></figcaption>
	<?php endif; ?>
</figure>
