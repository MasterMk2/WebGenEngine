<?php
/**
 * The footer of WGE Sample Classic (a synthetic theme for tests).
 *
 * @package WGE_Sample_Classic
 */

?>
	</div>
	<footer id="colophon" class="site-footer">
		<div class="wrap">
			<?php dynamic_sidebar( 'footer-1' ); ?>
			<?php
			wp_nav_menu(
				array(
					'theme_location' => 'footer',
					'fallback_cb'    => false,
					'depth'          => 1,
				)
			);
			?>
			<div class="site-info">&copy; <?php bloginfo( 'name' ); ?></div>
		</div>
	</footer>
</div>
<?php wp_footer(); ?>
</body>
</html>
