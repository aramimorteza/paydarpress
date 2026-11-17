<?php
/**
 * Rewrite drafts: an imported or generated rewrite is a separate draft linked to the original.
 * "Replace" copies it into the original (WordPress keeps a revision) and trashes the draft.
 *
 * @package PaydarWP\PaydarPress
 */

namespace PaydarWP\PaydarPress\Import;

use PaydarWP\PaydarPress\Core\Activity;
use PaydarWP\PaydarPress\Seo\SeoDetector;
use RuntimeException;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Admin action: admin-post.php?action=paydarpress_apply_rewrite&post=ID&_wpnonce=…
 */
final class Rewrites {

	public const META_OF   = '_paydarpress_rewrite_of';
	public const META_PREV = '_paydarpress_prev_content';
	public const ACTION    = 'paydarpress_apply_rewrite';
	public const META_PLAN = '_paydarpress_rewrite_plan';
	public const META_BASE = '_paydarpress_rewrite_base';
	/** Fingerprint of the original right after a replace (restore refuses if it changed since). */
	public const META_AFTER = '_paydarpress_rewrite_after';
	public const ACTION_RESTORE = 'paydarpress_restore_rewrite';
	public const ORIGINAL_CHANGED = 409;

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION_RESTORE, array( $this, 'handle_restore' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * URL of the replace action for a draft.
	 *
	 * @param int $draft_id Draft.
	 */
	public static function apply_url( int $draft_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&post=' . $draft_id ), self::ACTION . '_' . $draft_id );
	}

	/**
	 * The original a draft rewrites, or null.
	 *
	 * @param int $draft_id Draft.
	 */
	public static function original_of( int $draft_id ): ?WP_Post {
		$id   = (int) get_post_meta( $draft_id, self::META_OF, true );
		$post = $id > 0 ? get_post( $id ) : null;
		return $post instanceof WP_Post && 'trash' !== $post->post_status ? $post : null;
	}

	/**
	 * Handles the replace action.
	 */
	public function handle(): void {
		$draft_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		check_admin_referer( self::ACTION . '_' . $draft_id );
		$force = ! empty( $_GET['force'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.

		try {
			$original = self::apply( $draft_id, $force );
		} catch ( RuntimeException $e ) {
			$more = self::ORIGINAL_CHANGED === $e->getCode()
				? sprintf( '<p><a class="button button-primary" href="%s">%s</a></p>', esc_url( add_query_arg( 'force', 1, self::apply_url( $draft_id ) ) ), esc_html( 'با این حال جایگزین کن (تغییرات تازه نسخه اصلی در بازنگری‌ها می‌ماند)' ) )
				: '';
			wp_die( '<p>' . esc_html( $e->getMessage() ) . '</p>' . $more, '', array( 'back_link' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both parts escaped above.
		}
		wp_safe_redirect( add_query_arg( 'paydarpress_rewritten', 1, (string) get_edit_post_link( $original, 'raw' ) ) );
		exit;
	}

	/**
	 * Copies the draft into the original.
	 *
	 * @param int $draft_id Draft.
	 * @return int Original post ID.
	 * @throws RuntimeException On failure.
	 */
	public static function apply( int $draft_id, bool $force = false ): int {
		$draft    = get_post( $draft_id );
		$original = self::original_of( $draft_id );
		if ( ! $draft instanceof WP_Post || null === $original || ! in_array( $draft->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			throw new RuntimeException( 'این پیش‌نویس بازنویسی نیست یا نوشته اصلی حذف شده است.' );
		}
		if ( ! current_user_can( 'edit_post', $draft->ID ) || ! current_user_can( 'edit_post', $original->ID ) ) {
			throw new RuntimeException( 'اجازه ویرایش این نوشته‌ها را ندارید.' );
		}
		$base = (string) get_post_meta( $draft->ID, self::META_BASE, true );
		if ( ! $force && '' !== $base && self::fingerprint( $original->ID ) !== $base ) {
			throw new RuntimeException( '«' . html_entity_decode( get_the_title( $original ), ENT_QUOTES, 'UTF-8' ) . '» پس از ساخت این بازنویسی ویرایش شده است؛ جایگزینی آن تغییرات را از متن برمی‌دارد. اول نسخه فعلی را ببینید و اگر مطمئنید، جایگزینی را تأیید کنید.', self::ORIGINAL_CHANGED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		if ( \PaydarWP\PaydarPress\Policy\ReviewGate::needs_review( $draft->ID ) ) {
			throw new RuntimeException( \PaydarWP\PaydarPress\Policy\ReviewGate::message() );
		}
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$lock = wp_check_post_lock( $original->ID );
		if ( $lock && (int) $lock !== get_current_user_id() ) {
			throw new RuntimeException( 'نوشته اصلی هم‌اکنون توسط کاربر دیگری ویرایش می‌شود. پس از بسته شدن ویرایشگر دوباره تلاش کنید.' );
		}

		$seo_before = SeoDetector::adapter()->post( $original->ID );
		update_post_meta(
			$original->ID,
			self::META_PREV,
			array(
				'title'      => $original->post_title,
				'content'    => $original->post_content,
				'excerpt'    => $original->post_excerpt,
				'seo'        => array_filter(
					array(
						'title'            => (string) ( $seo_before['seo_title'] ?? '' ),
						'meta_description' => (string) ( $seo_before['meta_description'] ?? '' ),
						'focus_keyword'    => (string) ( $seo_before['focus_keyword'] ?? '' ),
					)
				),
				'replaced_at' => gmdate( 'c' ),
			)
		);

		$update = array(
			'ID'           => $original->ID,
			'post_title'   => $draft->post_title,
			'post_content' => $draft->post_content,
		);
		if ( '' !== trim( $draft->post_excerpt ) ) {
			$update['post_excerpt'] = $draft->post_excerpt;
		}
		// wp_update_post stores a revision of the old version (posts and pages).
		$r = wp_update_post( wp_slash( $update ), true );
		if ( is_wp_error( $r ) ) {
			throw new RuntimeException( 'ذخیره نوشته اصلی ناموفق بود: ' . $r->get_error_message() );
		}

		$adapter = SeoDetector::adapter();
		$seo     = $adapter->post( $draft->ID );
		$stored  = get_post_meta( $draft->ID, ImportService::META_SEO, true );
		$values  = array_filter(
			array(
				'title'            => (string) ( $seo['seo_title'] ?? ( is_array( $stored ) ? ( $stored['title'] ?? '' ) : '' ) ),
				'meta_description' => (string) ( $seo['meta_description'] ?? ( is_array( $stored ) ? ( $stored['meta_description'] ?? '' ) : '' ) ),
				'focus_keyword'    => (string) ( $seo['focus_keyword'] ?? ( is_array( $stored ) ? ( $stored['focus_keyword'] ?? '' ) : '' ) ),
			)
		);
		if ( $values ) {
			$adapter->write_post( $original->ID, $values );
		}

		$plan    = get_post_meta( $draft->ID, self::META_PLAN, true );
		$applied = is_array( $plan ) ? self::apply_plan( $original->ID, $plan ) : array();

		clean_post_cache( $original->ID );
		update_post_meta( $original->ID, self::META_AFTER, self::fingerprint( $original->ID ) );
		wp_trash_post( $draft->ID );
		\PaydarWP\PaydarPress\Strategy\ChangeLog::record( 'rewrite', $original->ID, 'متن بازنویسی جایگزین شد' . ( $draft->post_title !== $original->post_title ? '؛ عنوان: «' . $draft->post_title . '»' : '' ) . ( $applied ? '؛ ' . implode( '؛ ', $applied ) : '' ) );
		Activity::log( 'import.rewrite_applied', 'بازنویسی «' . html_entity_decode( get_the_title( $original ), ENT_QUOTES, 'UTF-8' ) . '» جایگزین متن قبلی شد (نسخه قبلی در «بازنگری‌ها» هست).', 'post', $original->ID );

		return $original->ID;
	}

	/**
	 * Fingerprint of what a rewrite replaces: title, content and excerpt.
	 *
	 * @param int $post_id Post.
	 */
	public static function fingerprint( int $post_id ): string {
		$p = get_post( $post_id );
		return $p instanceof WP_Post ? md5( $p->post_title . "\0" . $p->post_content . "\0" . $p->post_excerpt ) : '';
	}

	/**
	 * Whether the version before the last rewrite can be put back.
	 *
	 * @param int $post_id Original.
	 */
	public static function can_restore( int $post_id ): bool {
		$prev = get_post_meta( $post_id, self::META_PREV, true );
		return is_array( $prev ) && isset( $prev['content'] );
	}

	/**
	 * Puts back the title, text, short description and SEO fields saved before the last rewrite
	 * (products have no WordPress revisions). Tag, category and address changes are not undone.
	 * Refuses when the post was edited after the rewrite, unless forced.
	 *
	 * @param int  $post_id Original.
	 * @param bool $force   Owner confirmed after the warning.
	 * @throws RuntimeException When nothing can be restored or the post changed since.
	 */
	public static function restore( int $post_id, bool $force = false ): void {
		$post = get_post( $post_id );
		$prev = get_post_meta( $post_id, self::META_PREV, true );
		if ( ! $post instanceof WP_Post || ! is_array( $prev ) || ! isset( $prev['content'] ) ) {
			throw new RuntimeException( 'نسخه قبل از بازنویسی برای این مطلب ذخیره نشده است.' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			throw new RuntimeException( 'اجازه ویرایش این مطلب را ندارید.' );
		}
		$after = (string) get_post_meta( $post_id, self::META_AFTER, true );
		if ( ! $force && '' !== $after && self::fingerprint( $post_id ) !== $after ) {
			throw new RuntimeException( 'این مطلب پس از بازنویسی دوباره ویرایش شده است؛ برگرداندن، آن ویرایش‌ها را هم برمی‌دارد. اگر مطمئنید، برگرداندن را تأیید کنید.', self::ORIGINAL_CHANGED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$r = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_title'   => (string) $prev['title'],
					'post_content' => (string) $prev['content'],
					'post_excerpt' => (string) $prev['excerpt'],
				)
			),
			true
		);
		if ( is_wp_error( $r ) ) {
			throw new RuntimeException( 'ذخیره ناموفق بود: ' . $r->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		if ( ! empty( $prev['seo'] ) && is_array( $prev['seo'] ) ) {
			SeoDetector::adapter()->write_post( $post_id, $prev['seo'] );
		}
		clean_post_cache( $post_id );
		if ( self::fingerprint( $post_id ) !== md5( $prev['title'] . "\0" . $prev['content'] . "\0" . $prev['excerpt'] ) ) {
			throw new RuntimeException( 'وردپرس نسخه قبلی را کامل ذخیره نکرد (احتمالاً فیلتر محتوا)؛ متن فعلی را بررسی کنید.' );
		}
		delete_post_meta( $post_id, self::META_PREV );
		delete_post_meta( $post_id, self::META_AFTER );
		\PaydarWP\PaydarPress\Strategy\ChangeLog::record( 'rewrite', $post_id, 'بازگشت به نسخه پیش از بازنویسی (برچسب، دسته و آدرس دست نخورد)' );
		Activity::log( 'import.rewrite_restored', 'نسخه پیش از بازنویسی «' . html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ) . '» برگردانده شد.', 'post', $post_id );
	}

	/**
	 * URL of the restore action.
	 *
	 * @param int  $post_id Original.
	 * @param bool $force   Confirmed.
	 */
	public static function restore_url( int $post_id, bool $force = false ): string {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_RESTORE . '&post=' . $post_id ), self::ACTION_RESTORE . '_' . $post_id );
		return $force ? add_query_arg( 'force', 1, $url ) : $url;
	}

	/**
	 * Handles the restore action from the editor box.
	 */
	public function handle_restore(): void {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		check_admin_referer( self::ACTION_RESTORE . '_' . $post_id );
		$force = ! empty( $_GET['force'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
		try {
			self::restore( $post_id, $force );
		} catch ( RuntimeException $e ) {
			$more = self::ORIGINAL_CHANGED === $e->getCode()
				? sprintf( '<p><a class="button button-primary" href="%s">%s</a></p>', esc_url( self::restore_url( $post_id, true ) ), esc_html( 'با این حال برگردان' ) )
				: '';
			wp_die( '<p>' . esc_html( $e->getMessage() ) . '</p>' . $more, '', array( 'back_link' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both parts escaped above.
		}
		wp_safe_redirect( add_query_arg( 'paydarpress_restored', 1, (string) get_edit_post_link( $post_id, 'raw' ) ) );
		exit;
	}

	/**
	 * Human lines describing a chosen plan (preview, result and the editor box).
	 *
	 * @param array $plan Chosen plan.
	 * @return string[]
	 */
	public static function plan_lines( array $plan ): array {
		$lines = array();
		if ( ! empty( $plan['add'] ) || ! empty( $plan['new'] ) ) {
			$lines[] = 'افزودن برچسب: ' . implode( '، ', array_merge( (array) $plan['add'], array_map( static fn( $n ) => $n . ' (تازه)', (array) ( $plan['new'] ?? array() ) ) ) );
		}
		if ( ! empty( $plan['remove'] ) ) {
			$lines[] = 'حذف برچسب: ' . implode( '، ', (array) $plan['remove'] );
		}
		if ( ! empty( $plan['category'] ) ) {
			$lines[] = 'افزودن دسته: ' . $plan['category']['name'];
		}
		if ( ! empty( $plan['slug'] ) ) {
			$lines[] = 'آدرس: ' . $plan['slug']['from'] . ' ← ' . $plan['slug']['to'] . ' (با ریدایرکت ۳۰۱)';
		}
		return $lines;
	}

	/**
	 * Applies the ticked tag / category / address changes to the original.
	 *
	 * @param int   $post_id Original.
	 * @param array $plan    Chosen plan.
	 * @return string[] What was done.
	 */
	public static function apply_plan( int $post_id, array $plan ): array {
		$done = array();
		$tax  = (string) ( $plan['taxonomy'] ?? '' );
		if ( '' !== $tax && taxonomy_exists( $tax ) ) {
			$remove = array();
			foreach ( (array) ( $plan['remove'] ?? array() ) as $name ) {
				$t = get_term_by( 'name', (string) $name, $tax );
				if ( $t instanceof \WP_Term ) {
					$remove[] = (int) $t->term_id;
				}
			}
			if ( $remove ) {
				wp_remove_object_terms( $post_id, $remove, $tax );
				$done[] = 'حذف ' . count( $remove ) . ' برچسب';
			}
			$add = array();
			foreach ( (array) ( $plan['add'] ?? array() ) as $name ) {
				$t = get_term_by( 'name', (string) $name, $tax );
				if ( $t instanceof \WP_Term ) {
					$add[] = (int) $t->term_id;
				}
			}
			foreach ( (array) ( $plan['new'] ?? array() ) as $name ) {
				$t = term_exists( (string) $name, $tax );
				$t = $t ? $t : wp_insert_term( (string) $name, $tax );
				if ( is_array( $t ) && isset( $t['term_id'] ) ) {
					$add[] = (int) $t['term_id'];
				}
			}
			if ( $add ) {
				wp_set_object_terms( $post_id, $add, $tax, true );
				$done[] = 'افزودن ' . count( $add ) . ' برچسب';
			}
		}
		if ( ! empty( $plan['category'] ) ) {
			wp_set_post_categories( $post_id, array( (int) $plan['category']['id'] ), true );
			$done[] = 'افزودن دسته «' . $plan['category']['name'] . '»';
		}
		if ( ! empty( $plan['slug'] ) ) {
			$to  = sanitize_title( (string) $plan['slug']['to'] );
			$res = \PaydarWP\PaydarPress\Improve\SlugProgram::valid( $to ) ? \PaydarWP\PaydarPress\Improve\SlugProgram::change( $post_id, $to ) : array( 'error' => 'نامک معتبر نیست.' );
			$done[] = '' === $res['error'] ? 'آدرس تازه با ریدایرکت ۳۰۱' . ( $res['links'] ? ' و ' . $res['links'] . ' لینک داخلی اصلاح‌شده' : '' ) : 'آدرس عوض نشد: ' . $res['error'];
		}
		return $done;
	}

	/**
	 * Success notice after replacing.
	 */
	public function notice(): void {
		// On a rewrite draft: say plainly that this is not the live page.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $screen && 'post' === $screen->base && $id > 0 && empty( $_GET['paydarpress_rewritten'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$original = self::original_of( $id );
			$draft    = get_post( $id );
			if ( null !== $original && $draft instanceof WP_Post && in_array( $draft->post_status, array( 'draft', 'pending' ), true ) ) {
				printf(
					'<div class="notice notice-info" dir="rtl"><p><strong>%s</strong> %s <a href="%s" target="_blank" rel="noopener">%s</a>. %s</p></div>',
					esc_html( 'پیش‌نویس بازنویسی:' ),
					esc_html( 'این صفحه نسخه اصلی نیست. آدرس، دسته‌ها و برچسب‌های نهایی همان' ),
					esc_url( (string) get_permalink( $original ) ),
					esc_html( '«' . html_entity_decode( get_the_title( $original ), ENT_QUOTES, 'UTF-8' ) . '»' ),
					esc_html( 'است، مگر تغییری که در جعبه «پایدارپرس: بازنویسی» آمده. پس از بررسی، «جایگزینی نسخه اصلی» را بزنید.' )
				);
			}
		}
		if ( ! empty( $_GET['paydarpress_restored'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible" dir="rtl"><p>' . esc_html( 'نسخه پیش از بازنویسی برگردانده شد (عنوان، متن، توضیح کوتاه و سئو).' ) . '</p></div>';
		}
		if ( empty( $_GET['paydarpress_rewritten'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		echo '<div class="notice notice-success is-dismissible" dir="rtl"><p>' . esc_html( 'بازنویسی جایگزین شد و پیش‌نویس به زباله‌دان رفت. نسخه قبلی با «برگرداندن نسخه قبل از بازنویسی» در جعبه پایدارپرس همین صفحه قابل بازگشت است.' ) . '</p></div>';
	}
}
