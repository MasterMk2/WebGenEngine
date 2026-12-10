<?php
/**
 * WGE Sample Classic: a synthetic classic theme for the migration plugin's tests (not a copy of any
 * real theme). Two menu locations, two widget areas, a logo, the theme's own stylesheet.
 *
 * @package WGE_Sample_Classic
 */

add_action(
	'after_setup_theme',
	static function () {
		add_theme_support( 'title-tag' );
		add_theme_support( 'post-thumbnails' );
		add_theme_support( 'custom-logo', array( 'height' => 96, 'width' => 96 ) );
		add_theme_support( 'html5', array( 'search-form', 'gallery', 'caption' ) );
		register_nav_menus(
			array(
				'primary' => 'メインメニュー',
				'footer'  => 'フッターメニュー',
			)
		);
	}
);

add_action(
	'widgets_init',
	static function () {
		foreach ( array( 'sidebar-1' => 'サイドバー', 'footer-1' => 'フッター' ) as $id => $name ) {
			register_sidebar(
				array(
					'id'            => $id,
					'name'          => $name,
					'before_widget' => '<section id="%1$s" class="widget %2$s">',
					'after_widget'  => '</section>',
					'before_title'  => '<h2 class="widget-title">',
					'after_title'   => '</h2>',
				)
			);
		}
	}
);

add_action(
	'wp_enqueue_scripts',
	static function () {
		wp_enqueue_style( 'wge-sample-classic', get_stylesheet_uri(), array(), '1.0.0' );
	}
);
