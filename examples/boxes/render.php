<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'easy_fields_get' ) ) {
	return;
}
$acme_title   = (string) easy_fields_get( 'title', $block );
$acme_columns = (int) easy_fields_get( 'columns', $block );
?>
<section <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes it. ?>>
	<?php if ( '' !== $acme_title ) : ?>
		<h2><?php echo esc_html( $acme_title ); ?></h2>
	<?php endif; ?>
	<div class="acme-boxes" style="display:grid;gap:1.5rem;grid-template-columns:repeat(<?php echo esc_attr( (string) $acme_columns ); ?>,minmax(0,1fr))">
		<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the inner blocks, rendered by WordPress. ?>
	</div>
</section>
