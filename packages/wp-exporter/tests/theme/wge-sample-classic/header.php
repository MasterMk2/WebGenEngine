<?php
/**
 * The header of WGE Sample Classic (a synthetic theme for tests).
 *
 * @package WGE_Sample_Classic
 */

?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link screen-reader-text" href="#primary">コンテンツへスキップ</a>
<div id="page" class="site">
	<header id="masthead" class="site-header">
		<div class="wrap">
			<div class="site-branding">
				<?php the_custom_logo(); ?>
				<div>
					<p class="site-title"><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php bloginfo( 'name' ); ?></a></p>
					<p class="site-description"><?php bloginfo( 'description' ); ?></p>
				</div>
			</div>
			<nav id="site-navigation" class="main-navigation" aria-label="メインメニュー">
				<button class="menu-toggle" aria-controls="primary-menu" aria-expanded="false">メニュー</button>
				<?php
				wp_nav_menu(
					array(
						'theme_location' => 'primary',
						'menu_id'        => 'primary-menu',
						'fallback_cb'    => false,
					)
				);
				?>
			</nav>
		</div>
	</header>
	<div id="content" class="site-content wrap">
