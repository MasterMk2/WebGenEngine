<?php
/**
 * Every page of WGE Sample Classic (a synthetic theme for tests): a post or a page in full, a list as
 * cards with excerpts and its page links (which carry the address's query on: the measuring's nonce
 * must not reach the export), the sidebar on posts and lists.
 *
 * @package WGE_Sample_Classic
 */

get_header();
$wge_list = ! is_singular();
?>
<main id="primary" class="site-main">
	<?php if ( $wge_list ) : ?>
		<header class="page-header"><h1 class="page-title"><?php echo is_home() ? esc_html( get_bloginfo( 'name' ) ) : wp_kses_post( get_the_archive_title() ); ?></h1></header>
		<div class="posts">
	<?php endif; ?>
	<?php
	while ( have_posts() ) :
		the_post();
		?>
		<article id="post-<?php the_ID(); ?>" <?php post_class(); ?>>
			<?php if ( $wge_list ) : ?>
				<?php if ( has_post_thumbnail() ) : ?>
					<a class="post-thumbnail" href="<?php the_permalink(); ?>"><?php the_post_thumbnail( 'medium' ); ?></a>
				<?php endif; ?>
				<h2 class="entry-title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
				<div class="entry-summary"><?php the_excerpt(); ?></div>
			<?php else : ?>
				<header class="entry-header">
					<?php the_title( '<h1 class="entry-title">', '</h1>' ); ?>
					<?php if ( is_single() ) : ?>
						<div class="entry-meta"><time class="entry-date"><?php echo esc_html( get_the_date() ); ?></time> <?php the_category( ', ' ); ?></div>
					<?php endif; ?>
				</header>
				<div class="entry-content"><?php the_content(); ?></div>
				<?php edit_post_link( '編集' ); ?>
				<?php
				if ( is_single() ) {
					the_post_navigation();
				}
				?>
			<?php endif; ?>
		</article>
	<?php endwhile; ?>
	<?php if ( $wge_list ) : ?>
		</div>
		<?php the_posts_pagination(); ?>
	<?php endif; ?>
</main>
<?php
if ( ! is_page() ) {
	echo '<aside id="secondary" class="widget-area" aria-label="サイドバー">';
	dynamic_sidebar( 'sidebar-1' );
	echo '</aside>';
}
get_footer();
