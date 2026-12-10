<?php
/**
 * Title: 合成のヘッダー
 * Slug: synthetic-cafe/header
 * Categories: header
 * Block Types: core/template-part/header
 * Description: 試験のために手で書いた合成のヘッダー。
 *
 * @package Synthetic_Cafe
 */

?>
<!-- wp:group {"backgroundColor":"accent-1","layout":{"type":"constrained"}} -->
<div class="wp-block-group has-accent-1-background-color has-background">
	<!-- wp:group {"layout":{"type":"flex","justifyContent":"space-between","verticalAlignment":"top"}} -->
	<div class="wp-block-group">
		<!-- wp:site-title {"level":0,"isLink":false} /-->
		<!-- wp:paragraph -->
		<p><?php esc_html_e( '本日も営業中', 'synthetic-cafe' ); ?></p>
		<!-- /wp:paragraph -->
		<!-- wp:buttons -->
		<div class="wp-block-buttons"><!-- wp:button -->
		<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="#"><?php echo esc_html__( 'ご予約', 'synthetic-cafe' ); ?></a></div>
		<!-- /wp:button --></div>
		<!-- /wp:buttons -->
		<!-- wp:image -->
		<figure class="wp-block-image"><img src="<?php echo esc_url( get_template_directory_uri() ); ?>/assets/images/cup.webp" alt="<?php esc_attr_e( 'コーヒーカップ', 'synthetic-cafe' ); ?>"/></figure>
		<!-- /wp:image -->
		<!-- wp:paragraph -->
		<p><?php printf( esc_html__( 'Brewed with %s', 'synthetic-cafe' ), '<a href="https://example.org/">a synthetic theme</a>' ); ?></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->
</div>
<!-- /wp:group -->
