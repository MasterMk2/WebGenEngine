<?php
/**
 * The export screen and its requests (docs/design/classic-theme-import.md §1.4.1, §1.4.5).
 *
 * The screen is under "Tools". Only a user who may both export and manage options (an administrator)
 * reaches it, its requests or its download; each is asked of them again. Every request that changes
 * something is a POST with the screen's nonce. The export goes in steps, each a request of its own, so
 * that a large site stays within PHP's time and memory: the pages are measured in the browser (the
 * screen's iframe), then the server writes the WXR files a part at a time, the table of their items,
 * the site's settings, the plugins' data and the manifest. The zip is written as it is handed over, by
 * a POST to admin-post.php, and the job is removed once it is.
 *
 * Nothing is sent anywhere: the zip is downloaded, and that is all.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The screen, its requests, and what the other classes share.
 */
class WGE_Exporter {

	/** The screen's slug (tools.php?page=…). */
	const PAGE = 'wge-exporter';
	/** The nonce's action of the screen's requests and its download. */
	const NONCE = 'wge_exporter';
	/** The steps the server goes through after the measuring, in order. */
	const STEPS = array( 'plan', 'wxr', 'links', 'site', 'plugins', 'package' );
	/** How long one step's request goes on, in seconds, at most. */
	const SLICE = 8;
	/** Frames a job gives for each of its pages and widths, at most (do=frame). */
	const FRAMES = 3;
	/** The largest measured page taken, in bytes (wp-export-core.mjs LIMITS.bytes.page). */
	const PAGE_BYTES = 33554432;
	/** The widths measured, and the height of the frame at each. */
	const SIZES = array(
		1280 => 800,
		375  => 812,
	);
	/** Keys never written into the JSON files (they could reach an object's prototype in a reader). */
	const FORBIDDEN = array( '__proto__', 'constructor', 'prototype' );

	/** Hooks. */
	public static function init() {
		WGE_Exporter_Measure::hooks();
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_ajax_wge_exporter', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_wge_exporter_download', array( __CLASS__, 'download' ) );
		add_action( WGE_Exporter_Job::CLEANUP, array( 'WGE_Exporter_Job', 'cleanup' ) );
		// The hourly clean-up made again if it is gone (WP-Cron's list lost, the plugin copied in).
		add_action( 'admin_init', array( 'WGE_Exporter_Job', 'activate' ) );
	}

	/**
	 * Whether the current user may export: both "export" and "manage_options" (an administrator).
	 *
	 * @return bool
	 */
	public static function allowed() {
		return current_user_can( 'export' ) && current_user_can( 'manage_options' );
	}

	// ------------------------------------------------------------ JSON

	/**
	 * A value as JSON may carry it: strings as UTF-8, numbers finite, arrays as lists or objects,
	 * objects of PHP left out (null), keys that could reach a prototype left out, $depth levels at most.
	 *
	 * @param mixed $value A value.
	 * @param int   $depth How deep it may go.
	 * @return mixed
	 */
	public static function plain( $value, $depth = 24 ) {
		if ( is_string( $value ) ) {
			return wp_check_invalid_utf8( $value, true );
		}
		if ( is_int( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value ) ? $value : null;
		}
		if ( ! is_array( $value ) || $depth <= 0 ) {
			return null;
		}
		if ( array() === $value ) {
			return array();
		}
		if ( array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			$out = array();
			foreach ( $value as $v ) {
				$out[] = self::plain( $v, $depth - 1 );
			}
			return $out;
		}
		return self::map( $value, $depth );
	}

	/**
	 * An array as a JSON object (even when it is empty or a list), its values plain().
	 *
	 * @param mixed $value An array.
	 * @param int   $depth How deep it may go.
	 * @return stdClass
	 */
	public static function map( $value, $depth = 24 ) {
		$out = new stdClass();
		if ( ! is_array( $value ) ) {
			return $out;
		}
		foreach ( $value as $k => $v ) {
			$k = wp_check_invalid_utf8( (string) $k, true );
			if ( '' === $k || in_array( $k, self::FORBIDDEN, true ) || strlen( $k ) > 1000 ) {
				continue;
			}
			$out->$k = self::plain( $v, $depth - 1 );
		}
		return $out;
	}

	/**
	 * A value as JSON text.
	 *
	 * @param mixed $value The value (already plain()).
	 * @param int   $flags More json_encode flags.
	 * @return string
	 */
	public static function json( $value, $flags = 0 ) {
		$text = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | $flags );
		return ( false === $text ? 'null' : $text ) . "\n";
	}

	// ------------------------------------------------------------ the screen

	/** The screen under "Tools". */
	public static function menu() {
		$hook = add_management_page( 'WebGenEngine へエクスポート', 'WebGenEngine へエクスポート', 'export', self::PAGE, array( __CLASS__, 'render' ) );
		// Refused before anything of the screen is written, so that the answer is a 403.
		add_action(
			'load-' . $hook,
			static function () {
				if ( ! self::allowed() ) {
					wp_die( esc_html( 'このページにアクセスする権限がありません。' ), 403 );
				}
				// What is too old goes whenever the screen is opened, not only when WP-Cron runs.
				WGE_Exporter_Job::cleanup();
			}
		);
		add_action(
			'admin_print_styles-' . $hook,
			static function () {
				wp_enqueue_style( 'wge-exporter', plugins_url( 'assets/admin.css', WGE_EXPORTER_FILE ), array(), WGE_EXPORTER_VERSION );
			}
		);
	}

	/**
	 * The pages that can be measured, for the screen to choose from: kind => list of { value, id,
	 * title, url } (the first is chosen at first).
	 *
	 * @return array
	 */
	public static function candidates() {
		$front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		$posts_id = (int) get_option( 'page_for_posts' );
		$title    = static function ( $id ) {
			return html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
		};
		$out      = array(
			'front'  => array(
				array(
					'value' => 'front',
					'id'    => $front_id,
					'title' => $front_id > 0 ? $title( $front_id ) : 'ホーム',
					'url'   => home_url( '/' ),
				),
			),
			'single' => array(),
			'page'   => array(),
			'list'   => array(),
		);
		$recent   = static function ( $type, $exclude ) {
			return get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => 20,
					'orderby'        => 'date',
					'order'          => 'DESC',
					'post__not_in'   => $exclude,
					'has_password'   => false,
					'fields'         => 'ids',
				)
			);
		};
		foreach ( $recent( 'post', array() ) as $id ) {
			$out['single'][] = array(
				'value' => 'post:' . $id,
				'id'    => (int) $id,
				'title' => $title( $id ),
				'url'   => (string) get_permalink( $id ),
			);
		}
		foreach ( $recent( 'page', array_filter( array( $front_id, $posts_id ) ) ) as $id ) {
			$out['page'][] = array(
				'value' => 'page:' . $id,
				'id'    => (int) $id,
				'title' => $title( $id ),
				'url'   => (string) get_permalink( $id ),
			);
		}
		if ( $posts_id > 0 ) {
			$out['list'][] = array(
				'value' => 'posts',
				'id'    => 0,
				'title' => $title( $posts_id ) . '（投稿ページ）',
				'url'   => (string) get_permalink( $posts_id ),
			);
		} elseif ( 0 === $front_id ) {
			$out['list'][] = array(
				'value' => 'home',
				'id'    => 0,
				'title' => 'ホーム（最新の投稿）',
				'url'   => home_url( '/' ),
			);
		}
		$categories = get_categories(
			array(
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => 10,
				'hide_empty' => true,
			)
		);
		foreach ( $categories as $category ) {
			$out['list'][] = array(
				'value' => 'category:' . $category->term_id,
				'id'    => 0,
				'title' => 'カテゴリー: ' . $category->name,
				'url'   => (string) get_category_link( $category->term_id ),
			);
		}
		return $out;
	}

	/** The screen. */
	public static function render() {
		if ( ! self::allowed() ) {
			wp_die( esc_html( 'このページにアクセスする権限がありません。' ), 403 );
		}
		$candidates = self::candidates();
		$labels     = array(
			'front'  => 'トップページ',
			'single' => '投稿（記事）',
			'page'   => '固定ページ',
			'list'   => '一覧ページ',
		);
		$config     = array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( self::NONCE ),
			'pageBytes' => self::page_bytes(),
			'sizes'     => self::SIZES,
		);
		?>
		<div class="wrap wge-exporter">
			<h1>WebGenEngine へエクスポート</h1>
			<p>このサイトの本文・テーマの見た目・主要プラグインのデータを、WebGenEngine の「WordPress からインポート」で読み込める zip ファイル 1 つにまとめてエクスポートします。</p>
			<div class="notice notice-info inline">
				<p>この zip には、コメントを書いた人のメールアドレスと IP アドレス、作成者のメールアドレスが含まれます（WordPress の「ツール → エクスポート」と同じです）。取り扱いに注意し、インポートが終わったら削除してください。</p>
				<p>WebGenEngine は、コメントと、メールアドレス・IP アドレスをインポートしません。WebGenEngine には残りません。作成者は表示名（表示名が無いときはログイン名）だけをインポートの記録に残します。</p>
				<p>画像などのメディアのファイルは zip に含まれません（WordPress の「ツール → エクスポート」と同じです）。WebGenEngine では仮の写真になり、元の画像のアドレスが一覧に表示されます。</p>
			</div>
			<?php if ( WGE_Exporter_Job::in_public() ) : ?>
				<div class="notice notice-warning inline">
					<p>WordPress の一時フォルダが、サイトの公開フォルダ（wp-content など）の中にあります。エクスポートの途中のファイルは暗号化して Web から読めない形で置き、ダウンロードしたあとに削除しますが、wp-config.php の <code>WP_TEMP_DIR</code> で公開されない場所を一時フォルダに指定することをお勧めします。設定はサーバー管理者に依頼してください。</p>
				</div>
			<?php endif; ?>
			<h2>測定するページ</h2>
			<p>テーマの見た目を移すため、次のページをこの画面の中で開き、幅 1280px（PC）と 375px（スマホ表示）で測ります。ページはログインしていない人が見る形で表示されます。ただし、ログインしている人に合わせて表示を変えるプラグインがあると、管理者向けの表示が混じることがあります。サイトを見ている人の表示は変わりません。</p>
			<table class="form-table" role="presentation">
				<tbody>
				<?php foreach ( $labels as $kind => $label ) : ?>
					<tr>
						<th scope="row"><label for="wge-page-<?php echo esc_attr( $kind ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<select id="wge-page-<?php echo esc_attr( $kind ); ?>" name="<?php echo esc_attr( $kind ); ?>">
								<?php foreach ( $candidates[ $kind ] as $c ) : ?>
									<option value="<?php echo esc_attr( $c['value'] ); ?>"><?php echo esc_html( $c['title'] ); ?></option>
								<?php endforeach; ?>
								<option value="none">測定しない</option>
							</select>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="submit">
				<button type="button" class="button button-primary" id="wge-start">エクスポートを開始</button>
				<button type="button" class="button" id="wge-cancel" hidden>キャンセル</button>
			</p>
			<div id="wge-progress" class="wge-progress" role="status" aria-live="polite"></div>
			<div id="wge-frames" class="wge-frames" aria-hidden="true"></div>
			<div id="wge-result" class="wge-result" hidden>
				<p id="wge-result-text"></p>
				<ul id="wge-result-notes"></ul>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wge-download">
					<input type="hidden" name="action" value="wge_exporter_download">
					<input type="hidden" name="job" value="">
					<?php wp_nonce_field( self::NONCE, 'nonce', false ); ?>
					<button type="submit" class="button button-primary">ダウンロード</button>
				</form>
			</div>
			<script type="application/json" id="wge-exporter-config"><?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
			<script type="module" src="<?php echo esc_url( plugins_url( 'assets/admin.js', WGE_EXPORTER_FILE ) . '?ver=' . WGE_EXPORTER_VERSION ); ?>"></script>
		</div>
		<?php
	}

	/**
	 * The largest measured page a request can carry here (the server's post_max_size, less room).
	 *
	 * @return int
	 */
	private static function page_bytes() {
		$post = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$post = $post > 0 ? $post - 65536 : self::PAGE_BYTES;
		return max( 0, min( self::PAGE_BYTES, $post ) );
	}

	// ------------------------------------------------------------ the requests

	/**
	 * Says an error and stops.
	 *
	 * @param int    $status  The HTTP status.
	 * @param string $code    A code.
	 * @param string $message What to say.
	 */
	private static function fail( $status, $code, $message ) {
		wp_send_json_error(
			array(
				'code'    => $code,
				'message' => $message,
			),
			$status
		);
	}

	/** admin-ajax.php?action=wge_exporter: start, page, step, cancel. */
	public static function ajax() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			self::fail( 405, 'method', 'この操作は受け付けていません。' );
		}
		if ( false === check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			self::fail( 403, 'nonce', '画面の有効期限が切れました。ページを再読み込みしてから、もう一度お試しください。' );
		}
		if ( ! self::allowed() ) {
			self::fail( 403, 'forbidden', 'エクスポートする権限がありません。' );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'start' === $do ) {
			self::start();
		}
		$job = WGE_Exporter_Job::load( isset( $_POST['job'] ) ? sanitize_key( wp_unslash( $_POST['job'] ) ) : '' );
		if ( null === $job ) {
			self::fail( 404, 'job', 'エクスポートの途中のデータが見つかりません。もう一度最初からエクスポートしてください。' );
		}
		if ( 'frame' === $do ) {
			self::frame( $job );
		} elseif ( 'page' === $do ) {
			self::page( $job );
		} elseif ( 'step' === $do ) {
			self::step( $job );
		} elseif ( 'cancel' === $do ) {
			WGE_Exporter_Job::remove( $job->id );
			wp_send_json_success( array( 'cancelled' => true ) );
		}
		self::fail( 400, 'do', 'この操作は受け付けていません。' );
	}

	/** Starts an export: the pages chosen, and where to measure them. */
	private static function start() {
		$raw = isset( $_POST['pages'] ) ? wp_unslash( $_POST['pages'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing
		if ( ! is_string( $raw ) ) {
			self::fail( 400, 'pages', '測定するページを読めませんでした。ページを再読み込みしてから、もう一度お試しください。' );
		}
		$chosen     = json_decode( $raw, true );
		$chosen     = is_array( $chosen ) ? $chosen : array();
		$candidates = self::candidates();
		$pages      = array();
		$measured   = array();
		foreach ( array_keys( $candidates ) as $kind ) {
			$value = isset( $chosen[ $kind ] ) && is_string( $chosen[ $kind ] ) ? $chosen[ $kind ] : 'none';
			$found = null;
			foreach ( $candidates[ $kind ] as $c ) {
				if ( $c['value'] === $value ) {
					$found = $c;
				}
			}
			if ( null === $found ) {
				foreach ( self::SIZES as $width => $height ) {
					$measured[ $kind . '-' . $width ] = array(
						'ok'     => false,
						'reason' => array() === $candidates[ $kind ] ? 'no-page' : 'skipped',
					);
				}
				continue;
			}
			$pages[ $kind ] = array(
				'id'    => (int) $found['id'],
				'title' => (string) $found['title'],
				'url'   => (string) $found['url'],
			);
		}
		$job = WGE_Exporter_Job::create(
			array(
				'pages'    => $pages,
				'measured' => $measured,
				'step'     => 0,
				'cursor'   => 0,
				'files'    => 0,
				'warnings' => array(),
				'done'     => false,
			)
		);
		if ( is_wp_error( $job ) ) {
			self::fail( 500, $job->get_error_code(), $job->get_error_message() );
		}
		$targets = array();
		foreach ( $pages as $kind => $page ) {
			foreach ( self::SIZES as $width => $height ) {
				$targets[] = array(
					'page'   => $kind,
					'title'  => $page['title'],
					'width'  => $width,
					'height' => $height,
					'url'    => $page['url'],
				);
			}
		}
		wp_send_json_success(
			array(
				'job'     => $job->id,
				'targets' => $targets,
			)
		);
	}

	/**
	 * The frame of one of the job's pages: the page's address (the job's, never the screen's) with a mark
	 * for one request, the values its two metas will carry, and, in this answer, the HttpOnly cookie that
	 * goes with the mark (WGE_Exporter_Measure::frame()). The screen asks for it just before it opens the
	 * page. A job gives FRAMES frames for each of its pages and widths, no more.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 */
	private static function frame( WGE_Exporter_Job $job ) {
		$kind = isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax().
		if ( ! isset( $job->state['pages'][ $kind ]['url'] ) || ! preg_match( '#^https?://#', (string) $job->state['pages'][ $kind ]['url'] ) ) {
			self::fail( 400, 'page', 'このページは測定の対象ではありません。' );
		}
		$given = isset( $job->state['frames'] ) ? (int) $job->state['frames'] : 0;
		if ( $given >= count( $job->state['pages'] ) * count( self::SIZES ) * self::FRAMES ) {
			self::fail( 429, 'frames', 'このエクスポートで測定のために開けるページの数を超えました。もう一度最初からエクスポートしてください。' );
		}
		$job->state['frames'] = $given + 1;
		if ( ! $job->save() ) {
			self::fail( 500, 'frames', 'エクスポートの途中のデータを書き込めませんでした。' );
		}
		wp_send_json_success( WGE_Exporter_Measure::frame( (string) $job->state['pages'][ $kind ]['url'] ) );
	}

	/**
	 * One measured page (or why it was not measured).
	 *
	 * @param WGE_Exporter_Job $job The job.
	 */
	private static function page( WGE_Exporter_Job $job ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax().
		$kind  = isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : '';
		$width = isset( $_POST['width'] ) ? (int) $_POST['width'] : 0;
		if ( ! isset( $job->state['pages'][ $kind ] ) || ! array_key_exists( $width, self::SIZES ) ) {
			self::fail( 400, 'page', 'このページは測定の対象ではありません。' );
		}
		$key = $kind . '-' . $width;
		if ( isset( $_POST['failed'] ) ) {
			$reason                         = sanitize_key( wp_unslash( $_POST['failed'] ) );
			$job->state['measured'][ $key ] = array(
				'ok'     => false,
				'reason' => in_array( $reason, array( 'frame-refused', 'timeout', 'too-large', 'error' ), true ) ? $reason : 'error',
			);
			$job->save();
			wp_send_json_success( array( 'page' => $key ) );
		}
		$data = isset( $_POST['data'] ) ? (string) wp_unslash( $_POST['data'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, checked below and by WGE.
		// phpcs:enable
		$box = strlen( $data ) <= self::PAGE_BYTES ? json_decode( $data, true, 512 ) : null;
		if ( ! is_array( $box ) || 1 !== ( isset( $box['version'] ) ? $box['version'] : null ) || ( isset( $box['page'] ) ? $box['page'] : '' ) !== $kind || ( isset( $box['viewport'] ) ? $box['viewport'] : 0 ) !== $width ) {
			$job->state['measured'][ $key ] = array(
				'ok'     => false,
				'reason' => 'error',
			);
			$job->save();
			self::fail( 400, 'page-data', '測定した結果を読めませんでした。' );
		}
		$job->write( 'pages/' . $key . '.json', $data );
		$job->state['measured'][ $key ] = array( 'ok' => true );
		$job->save();
		wp_send_json_success( array( 'page' => $key ) );
	}

	/**
	 * The server's next step, for at most SLICE seconds: what is done, and what is next.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 */
	private static function step( WGE_Exporter_Job $job ) {
		$until = microtime( true ) + self::SLICE;
		while ( ! $job->state['done'] && microtime( true ) < $until ) {
			$name   = self::STEPS[ $job->state['step'] ];
			$result = self::run( $job, $name, $job->state['cursor'] );
			if ( is_wp_error( $result ) ) {
				$job->save();
				self::fail( 500, $result->get_error_code(), $result->get_error_message() );
			}
			if ( null === $result ) {
				++$job->state['step'];
				$job->state['cursor'] = 0;
				$job->state['done']   = $job->state['step'] >= count( self::STEPS );
			} else {
				$job->state['cursor'] = $result;
			}
			$job->save();
			// export_wp() declares its helper functions when it runs: a second call in the same
			// request would declare them again (a fatal error). One WXR file a request.
			if ( 'wxr' === $name ) {
				break;
			}
		}
		$label = $job->state['done'] ? 'zip ファイルを作成しました。' : self::label( $job );
		$out   = array(
			'done'  => $job->state['done'],
			'label' => $label,
			'step'  => $job->state['step'],
			'steps' => count( self::STEPS ),
		);
		if ( $job->state['done'] ) {
			$out['name']     = WGE_Exporter_Package::zip_name();
			$out['warnings'] = $job->state['warnings'];
			$out['measured'] = $job->state['measured'];
		}
		wp_send_json_success( $out );
	}

	/**
	 * What the screen says the server is doing.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return string
	 */
	private static function label( WGE_Exporter_Job $job ) {
		$name = self::STEPS[ $job->state['step'] ];
		switch ( $name ) {
			case 'plan':
				return 'エクスポートの準備をしています…';
			case 'wxr':
				return sprintf( 'WordPress のエクスポートファイルを作成しています（%d / %d）…', min( (int) $job->state['cursor'] + 1, (int) $job->state['files'] ), (int) $job->state['files'] );
			case 'links':
				return '記事とページのアドレスの一覧を作成しています…';
			case 'site':
				return 'サイトの設定・メニュー・ウィジェットを書き出しています…';
			case 'plugins':
				return 'プラグインのデータを書き出しています…';
			default:
				return '目録を作成しています…';
		}
	}

	/**
	 * Runs a step from its cursor: the next cursor, null when the step is done, or an error.
	 *
	 * @param WGE_Exporter_Job $job    The job.
	 * @param string           $name   The step.
	 * @param mixed            $cursor Where it is.
	 * @return mixed
	 */
	private static function run( WGE_Exporter_Job $job, $name, $cursor ) {
		switch ( $name ) {
			case 'plan':
				$job->state['files'] = WGE_Exporter_Content::plan( $job );
				if ( $job->state['files'] > 1 ) {
					$job->state['warnings'][] = array(
						'code'    => 'wxr-split',
						'message' => sprintf( '記事が多いため、WordPress のエクスポートファイルを %d 個に分けました。', $job->state['files'] ),
					);
				}
				return null;
			case 'wxr':
				$written = WGE_Exporter_Content::write_file( $job, (int) $cursor );
				if ( is_wp_error( $written ) ) {
					return $written;
				}
				return (int) $cursor + 1 < (int) $job->state['files'] ? (int) $cursor + 1 : null;
			case 'links':
				return WGE_Exporter_Content::write_links( $job, (int) $cursor );
			case 'site':
				WGE_Exporter_Site::write( $job );
				return null;
			case 'plugins':
				$active = WGE_Exporter_Plugins::active();
				// The cursor: which plugin (its place in the list) and, for Yoast and All in One SEO, the last
				// post's id written (0 at first).
				$at = is_array( $cursor ) ? $cursor : array( 0, 0 );
				if ( $at[0] >= count( $active ) ) {
					return null;
				}
				$plugin = $active[ $at[0] ];
				if ( 'yoast' === $plugin || 'aioseo' === $plugin ) {
					$next = 'yoast' === $plugin ? WGE_Exporter_Plugins::write_yoast( $job, (int) $at[1] ) : WGE_Exporter_Plugins::write_aioseo( $job, (int) $at[1] );
					if ( is_wp_error( $next ) ) {
						return $next;
					}
					return null === $next ? array( $at[0] + 1, 0 ) : array( $at[0], $next );
				}
				if ( 'cf7' === $plugin ) {
					WGE_Exporter_Plugins::write_cf7( $job );
				} else {
					WGE_Exporter_Plugins::write_acf( $job );
				}
				return array( $at[0] + 1, 0 );
			default:
				$checked = WGE_Exporter_Package::write_manifest( $job );
				return true === $checked ? null : $checked;
		}
	}

	/**
	 * admin-post.php?action=wge_exporter_download (POST): the zip, written as it goes, then nothing of the
	 * job is left (also when the download is broken off: the request goes on to the end, with no time
	 * limit where PHP lets it be lifted). A job that cannot be zipped whole is refused before anything is
	 * sent (WGE_Exporter_Package::check()).
	 */
	public static function download() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html( 'この操作は受け付けていません。' ), 405 );
		}
		check_admin_referer( self::NONCE, 'nonce' );
		if ( ! self::allowed() ) {
			wp_die( esc_html( 'エクスポートする権限がありません。' ), 403 );
		}
		$job = WGE_Exporter_Job::load( isset( $_POST['job'] ) ? sanitize_key( wp_unslash( $_POST['job'] ) ) : '' );
		if ( null === $job || empty( $job->state['done'] ) || ! $job->has( 'manifest.json' ) ) {
			wp_die( esc_html( 'ダウンロードするファイルが見つかりません。もう一度エクスポートしてください。' ), 404 );
		}
		$checked = WGE_Exporter_Package::check( $job );
		if ( is_wp_error( $checked ) ) {
			wp_die( esc_html( $checked->get_error_message() ), 500 );
		}
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		ignore_user_abort( true );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . WGE_Exporter_Package::zip_name() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		WGE_Exporter_Package::stream( $job );
		WGE_Exporter_Job::remove( $job->id );
		exit;
	}
}
