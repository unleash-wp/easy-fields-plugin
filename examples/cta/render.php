<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'easy_fields_get' ) ) {
	return;
}
$acme_link = (array) easy_fields_get( 'button_url', $block, array( 'format' => 'array' ) );
$acme_text = (string) ( $acme_link['title'] ?? '' );
$acme_url  = esc_url( (string) ( $acme_link['url'] ?? '' ) );
// Conditions only hide fields in the editor; switch and link text decide the output.
$acme_show = easy_fields_get( 'show_button', $block ) && '' !== $acme_text && '' !== $acme_url;
?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes it. ?>>
	<h2><?php echo esc_html( (string) easy_fields_get( 'heading', $block ) ); ?></h2>
	<?php if ( $acme_show ) : ?>
		<a class="wp-element-button" href="<?php echo $acme_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url above. ?>"><?php echo esc_html( $acme_text ); ?></a>
	<?php endif; ?>
</div>
