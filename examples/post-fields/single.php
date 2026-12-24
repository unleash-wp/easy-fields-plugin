<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'easy_fields_get' ) ) {
	return;
}
$acme_subtitle = (string) easy_fields_get( 'acme_subtitle', get_post() );
$acme_source   = easy_fields_get( 'acme_source', get_post(), array( 'format' => 'array' ) );
$acme_url      = esc_url( (string) ( $acme_source['url'] ?? '' ) );
?>
<?php if ( '' !== $acme_subtitle ) : ?>
	<p><?php echo esc_html( $acme_subtitle ); ?></p>
<?php endif; ?>
<?php if ( '' !== $acme_url ) : ?>
	<a href="<?php echo $acme_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url above. ?>"><?php echo esc_html( '' !== $acme_source['title'] ? $acme_source['title'] : $acme_url ); ?></a>
<?php endif; ?>
