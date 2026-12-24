<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'easy_fields_get' ) ) {
	return;
}
$acme_title = (string) easy_fields_get( 'title', $block );
$acme_url   = esc_url( (string) easy_fields_get( 'url', $block ) );
?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes it. ?>>
	<?php echo easy_fields_get( 'image', $block, array( 'html' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes it. ?>
	<?php if ( '' !== $acme_title ) : ?>
		<h3>
			<?php if ( '' !== $acme_url ) : ?>
				<a href="<?php echo $acme_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url above. ?>"><?php echo esc_html( $acme_title ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $acme_title ); ?>
			<?php endif; ?>
		</h3>
	<?php endif; ?>
</div>
