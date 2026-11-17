<?php
/**
 * "This week's tasks": one prioritised, finite list built from every part of PaydarPress and
 * limited by the content policy, so the owner always knows what to do next.
 *
 * @package PaydarWP\PaydarPress
 */

namespace PaydarWP\PaydarPress\Tasks;

use PaydarWP\PaydarPress\Ai\PromptBuilder;
use PaydarWP\PaydarPress\Audit\AuditEngine;
use PaydarWP\PaydarPress\Core\Settings;
use PaydarWP\PaydarPress\Database\Schema;
use PaydarWP\PaydarPress\Gsc\GscRepository;
use PaydarWP\PaydarPress\Import\ImportService;
use PaydarWP\PaydarPress\Policy\ReviewGate;
use PaydarWP\PaydarPress\Profile\ProfileRepository;
use PaydarWP\PaydarPress\Text\PersianNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Tasks are recomputed from current data; the owner's "done" and "later" marks are kept in an
 * option and hide a task for a while (it returns if the problem is still there).
 */
final class TaskBoard {

	public const OPTION    = 'paydarpress_tasks';
	public const CACHE     = 'paydarpress_tasks_cache';
	public const WEEK_SIZE = 7;

	private const HIDE_DONE_DAYS   = 14;
	private const HIDE_LATER_DAYS  = 7;

	/**
	 * Board for the UI.
	 *
	 * @return array{week: array, later: array, done_week: int, policy: array}
	 */
	public static function board(): array {
		$state = self::state();
		$now   = time();
		$open  = array();
		$seen  = array();
		foreach ( self::build() as $task ) {
			// The same item can come from two sources (e.g. Search Console and refresh score).
			if ( isset( $seen[ $task['key'] ] ) ) {
				continue;
			}
			$seen[ $task['key'] ] = true;
			$mark = $state[ $task['key'] ] ?? null;
			if ( $mark && (int) $mark['until'] > $now ) {
				continue;
			}
			$open[] = $task;
		}
		usort( $open, static fn( $a, $b ) => array( $b['impact'], $a['minutes'] ) <=> array( $a['impact'], $b['minutes'] ) );

		// Variety: at most 3 tasks of one kind in the week, so one long kind of work does not
		// push quick wins out of sight; the rest stay in "later".
		$week    = array();
		$later   = array();
		$per     = array();
		$budget  = (int) \PaydarWP\PaydarPress\Core\Settings::get( 'improve.weekly_minutes', 120 );
		$minutes = 0;
		foreach ( $open as $task ) {
			$per[ $task['type'] ] = ( $per[ $task['type'] ] ?? 0 ) + 1;
			// Weekly time budget (at least 3 tasks so there is always something to do).
			$fits = count( $week ) < 3 || $minutes + (int) $task['minutes'] <= $budget;
			if ( count( $week ) < self::WEEK_SIZE && $per[ $task['type'] ] <= 3 && $fits ) {
				$week[]   = $task;
				$minutes += (int) $task['minutes'];
			} else {
				$later[] = $task;
			}
		}

		$done_week = count( array_filter( $state, static fn( $m ) => 'done' === $m['state'] && (int) $m['at'] > $now - 7 * DAY_IN_SECONDS ) );
		$result    = array(
			'week'      => $week,
			'later'     => array_slice( $later, 0, 30 ),
			'done_week' => $done_week,
			'minutes'   => $minutes,
			'budget'    => $budget,
			'policy'    => PromptBuilder::policy(),
			'stage'     => \PaydarWP\PaydarPress\Policy\SiteStage::info(),
		);
		set_transient( self::CACHE, count( $result['week'] ), HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * Number of tasks this week (cached; for the menu badge).
	 */
	public static function count(): int {
		$cached = get_transient( self::CACHE );
		return false === $cached ? count( self::board()['week'] ) : (int) $cached;
	}

	/**
	 * Marks a task done or for later, or reopens it.
	 *
	 * @param string $key    Task key.
	 * @param string $action done|later|reopen.
	 */
	public static function mark( string $key, string $action ): void {
		$key   = substr( preg_replace( '/[^a-z0-9_:\-]/i', '', $key ), 0, 80 );
		$state = self::state();
		if ( 'reopen' === $action ) {
			unset( $state[ $key ] );
		} else {
			$state[ $key ] = array(
				'state' => 'done' === $action ? 'done' : 'later',
				'at'    => time(),
				'until' => time() + ( 'done' === $action ? self::HIDE_DONE_DAYS : self::HIDE_LATER_DAYS ) * DAY_IN_SECONDS,
			);
		}
		// Keep the option small: forget marks older than a month.
		$state = array_filter( $state, static fn( $m ) => (int) $m['at'] > time() - 30 * DAY_IN_SECONDS );
		update_option( self::OPTION, $state, false );
		delete_transient( self::CACHE );
	}

	/**
	 * Weekly Search Console refresh (one key per import, so «later» hides it for a week and a
	 * new import starts the next cycle).
	 */
	public static function gsc_refresh_task(): array {
		$days   = (int) GscRepository::days_since();
		$import = GscRepository::latest_import();
		$stale  = GscRepository::is_stale();
		return self::task(
			'setup:gsc-refresh:' . (int) ( $import['id'] ?? 0 ),
			'setup',
			'داده سرچ کنسول را تازه کنید',
			sprintf( 'داده سرچ کنسول مال %s روز پیش است%s. هفته‌ای یک بار دو خروجی بگیرید و با هم وارد کنید: (۱) «Performance» ← بازه «Last 3 months» ← «Export» ← «Download CSV»؛ (۲) «Indexing» ← «Pages» ← ردیف «Not found (404)» ← «Export» ← «Download CSV». فرصت‌ها، افت کلیک، نتیجه تغییرات و آدرس‌های ۴۰۴ با داده تازه دقیق می‌شوند.', PersianNormalizer::fa_number( $days ), $stale ? '؛ پیشنهادهای گوگل بر اساس داده قدیمی‌اند' : '' ),
			$stale ? 75 : 62,
			3,
			array( 'route' => '/gsc', 'label' => 'ورود خروجی تازه' )
		);
	}

	/**
	 * Whether the owner put a task off («later») or finished it recently.
	 *
	 * @param string $key Task key.
	 */
	public static function is_hidden( string $key ): bool {
		$mark = self::state()[ $key ] ?? null;
		return is_array( $mark ) && (int) $mark['until'] > time();
	}

	/**
	 * Stored marks.
	 *
	 * @return array<string, array{state: string, at: int, until: int}>
	 */
	private static function state(): array {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * All candidate tasks.
	 */
	public static function build(): array {
		$tasks = array();
		$stats = get_option( AuditEngine::OPTION_STATS, array() );
		$stats = is_array( $stats ) ? $stats : array();

		// 1. Setup.
		if ( empty( $stats['audited_at'] ) ) {
			$tasks[] = self::task( 'setup:scan', 'setup', 'اولین اسکن سایت را اجرا کنید', 'بدون اسکن، پایدارپرس محتوای سایت را نمی‌شناسد و هیچ پیشنهادی نمی‌دهد.', 100, 2, array( 'route' => '/', 'label' => 'شروع اسکن' ) );
		}
		$completion = ProfileRepository::completion();
		if ( $completion['percent'] < 100 ) {
			$tasks[] = self::task( 'setup:profile', 'setup', 'پروفایل سایت را کامل کنید', sprintf( 'پروفایل %s٪ کامل است. همه پرامپت‌ها و پیشنهادها از پروفایل استفاده می‌کنند؛ پروفایل ناقص یعنی محتوای کلی‌تر.', PersianNormalizer::fa_number( $completion['percent'] ) ), 95, 10, array( 'route' => '/profile', 'label' => 'تکمیل پروفایل' ) );
		}
		if ( ! GscRepository::has_data() ) {
			$tasks[] = self::task( 'setup:gsc', 'setup', 'خروجی ۳ ماهه سرچ کنسول را وارد کنید', 'فرصت‌های نزدیک صفحه اول، افت کلیک و جست‌وجوهای بی‌مقاله فقط با داده سرچ کنسول پیدا می‌شوند.', 80, 3, array( 'route' => '/gsc', 'label' => 'ورود فایل سرچ کنسول' ) );
		} elseif ( GscRepository::needs_refresh() ) {
			$tasks[] = self::gsc_refresh_task();
		}

		// New sites: the pages that sell come before articles.
		if ( 'new' === \PaydarWP\PaydarPress\Policy\SiteStage::current() && count( ProfileRepository::key_page_ids() ) < 3 ) {
			$tasks[] = self::task( 'setup:key-pages', 'setup', 'صفحات کلیدی و صفحات خدمات/محصول را کامل کنید', 'سایت تازه است: پیش از مقاله‌نویسی، صفحه‌هایی که مشتری را به تماس یا خرید می‌رسانند (خدمات، محصول اصلی، تماس، درباره ما) باید کامل باشند و در پروفایل به‌عنوان صفحه کلیدی ثبت شوند؛ مقاله‌ها به آن‌ها لینک می‌دهند.', 92, 30, array( 'route' => '/profile', 'label' => 'صفحات کلیدی' ) );
		}

		// 2. Site-wide blockers.
		foreach ( self::findings( array( 'CRAWLER_BLOCKED', 'SITE_NOINDEX' ), 'site', 3 ) as $f ) {
			$tasks[] = self::task( 'site:' . $f['code'], 'fix', 'SITE_NOINDEX' === $f['code'] ? 'سایت برای موتورهای جست‌وجو بسته است' : 'خزنده‌های گوگل یا هوش مصنوعی مسدودند', 'تا این مشکل حل نشود، هیچ محتوایی در گوگل دیده نمی‌شود.', 99, 5, array( 'route' => '/visibility', 'label' => 'بررسی دسترسی' ) );
		}

		// 3. Automatic-mode replies and drafts waiting for the owner.
		$ai_ready = \PaydarWP\PaydarPress\Ai\AiJobs::ready_count();
		if ( $ai_ready > 0 ) {
			$tasks[] = self::task( 'ai:ready', 'publish', sprintf( '%s پاسخ هوش مصنوعی آماده بررسی است', PersianNormalizer::fa_number( $ai_ready ) ), 'ساخت خودکار تمام شده است. بررسی‌ها (تکراری بودن، لینک‌ها، نامک) را ببینید و موارد درست را به‌صورت پیش‌نویس وارد کنید؛ تا وارد نکنید چیزی در سایت تغییر نمی‌کند.', 93, 5, array( 'route' => '/auto', 'label' => 'بررسی پاسخ‌ها' ) );
		}

		// Drafts waiting for the owner.
		foreach ( self::imported_drafts() as $d ) {
			$review  = ReviewGate::needs_review( $d['id'] );
			$tasks[] = self::task(
				'draft:' . $d['id'],
				'publish',
				( $d['rewrite'] ? 'بازنویسی «' : 'بازبینی و انتشار «' ) . $d['title'] . '»',
				$review ? 'متن با هوش مصنوعی نوشته شده و سایت حساس است: پیش از انتشار با دقت بازبینی و «تأیید بازبینی» را بزنید.' : ( $d['rewrite'] ? 'نسخه تازه آماده است؛ بخوانید و «جایگزینی نوشته اصلی» را بزنید.' : 'پیش‌نویس آماده است؛ بخوانید، تصویر شاخص بگذارید و منتشر یا زمان‌بندی کنید.' ),
				90 - min( 20, $d['age_days'] ),
				20,
				array( 'url' => $d['edit_url'], 'label' => 'باز کردن در ویرایشگر' )
			);
		}

		// Valuable Search Console 404s (had traffic or internal links).
		$nf = \PaydarWP\PaydarPress\Gsc\NotFound::counts();
		if ( $nf['valuable'] > 0 ) {
			$tasks[] = self::task( 'gsc:notfound', 'fix', sprintf( '%s آدرس باارزش در گوگل ۴۰۴ می‌دهد', PersianNormalizer::fa_number( $nf['valuable'] ) ), 'این آدرس‌ها از گوگل بازدید داشته‌اند یا از داخل سایت به آن‌ها لینک داده شده، ولی صفحه‌ای ندارند. برای هر کدام ریدایرکت به مطلب جایگزین، بازگردانی از زباله‌دان یا اصلاح لینک پیشنهاد شده است.', 78, 10, array( 'route' => '/notfound', 'label' => 'بررسی ۴۰۴ها' ) );
		}

		// 4. Link queue.
		$pending = self::count_links( 'pending' );
		if ( $pending > 0 ) {
			$tasks[] = self::task( 'links:pending', 'links', sprintf( '%s پیشنهاد لینک داخلی را بررسی کنید', PersianNormalizer::fa_number( $pending ) ), 'هر پیشنهاد یک کلیک است: «درج»، «ویرایش متن» یا «رد». تا تأیید نکنید هیچ نوشته‌ای تغییر نمی‌کند.', 70, max( 3, min( 20, $pending ) ), array( 'route' => '/links', 'label' => 'صف لینک داخلی' ) );
		}
		$failed = self::count_links( 'failed' );
		if ( $failed > 0 ) {
			$tasks[] = self::task( 'links:failed', 'links', sprintf( '%s لینک درج نشد؛ دلیلش را ببینید', PersianNormalizer::fa_number( $failed ) ), 'معمولاً متن لنگر در مقاله نیست یا سقف سیاست محتوا پر شده؛ متن را اصلاح یا لینک را رد کنید.', 45, 5, array( 'route' => '/links?status=failed', 'label' => 'لینک‌های ناموفق' ) );
		}

		// Broken links, images and files: one card per page, the fix is in the card.
		$n = 0;
		foreach ( \PaydarWP\PaydarPress\Links\LinkFixer::posts( 6 ) as $pid => $count ) {
			if ( 'publish' !== get_post_status( $pid ) ) {
				continue;
			}
			$tasks[] = self::task( 'broken:' . $pid, 'fix', sprintf( '«%s» %s لینک یا تصویر خراب دارد', html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ), PersianNormalizer::fa_number( $count ) ), 'خواننده به صفحه خطا یا جای خالی می‌رسد و گوگل آن را نشانه صفحه رهاشده می‌بیند. اصلاح پیشنهادی هر مورد زیر آمده؛ با یک کلیک انجام می‌شود.', 72, max( 2, min( 10, $count * 2 ) ), array( 'url' => (string) get_edit_post_link( $pid, 'raw' ), 'label' => 'ویرایش' ) );
			if ( ++$n >= 3 ) {
				break;
			}
		}

		// Improvement program: addresses and tag clean-up.
		$slugs = \PaydarWP\PaydarPress\Improve\SlugProgram::state();
		if ( ! $slugs['paused'] && $slugs['quota'] > 0 ) {
			$ready = count( array_filter( $slugs['week'], static fn( $i ) => '' !== $i['new'] ) );
			if ( $ready > 0 ) {
				$tasks[] = self::task( 'improve:slugs', 'fix', sprintf( 'این هفته %s آدرس فارسی را انگلیسی کنید', PersianNormalizer::fa_number( $ready ) ), sprintf( '%s آدرس فارسی یا بی‌معنا مانده است. هر هفته چند صفحه کم‌بازدید با ریدایرکت ۳۰۱ و به‌روزرسانی لینک‌های داخلی؛ نامک‌ها را ببینید و تأیید کنید.', PersianNormalizer::fa_number( $slugs['poor'] ) ), 48, 5, array( 'route' => '/progress', 'label' => 'برنامه آدرس‌ها' ) );
			} elseif ( $slugs['needs_slug'] ) {
				$tasks[] = self::task( 'improve:slugnames', 'fix', 'نامک انگلیسی برای آدرس‌های فارسی بگیرید', sprintf( '%s آدرس فارسی یا بی‌معنا مانده است. هوش مصنوعی برای ۴۰ آدرس بعدی نامک کوتاه انگلیسی پیشنهاد می‌دهد؛ تا تأیید نکنید آدرسی عوض نمی‌شود.', PersianNormalizer::fa_number( $slugs['poor'] ) ), 40, 5, array( 'route' => '/progress', 'label' => 'برنامه آدرس‌ها' ), array( 'kind' => 'slugs', 'id' => 0, 'title' => '' ) );
			}
		}
		$over = \PaydarWP\PaydarPress\Improve\TagProgram::over_cap();
		if ( $over > 0 ) {
			$tasks[] = self::task( 'improve:tagclean', 'fix', sprintf( '%s مطلب یا محصول برچسب بیش از اندازه دارد', PersianNormalizer::fa_number( $over ) ), 'برچسب‌های زیاد و نامرتبط آرشیوهای کم‌ارزش می‌سازند. «پاک‌سازی برچسب‌ها» در طبقه‌بندی، برچسب‌های نامرتبط را با دلیل پیشنهاد می‌دهد؛ حذف فقط با تیک شما.', 42, 10, array( 'route' => '/taxonomies', 'label' => 'پاک‌سازی برچسب‌ها' ) );
		}

		// 5. Google opportunities (highest impressions first).
		foreach ( self::findings( array( 'GSC_CLICK_DROP' ), 'content', 2 ) as $f ) {
			$tasks[] = self::content_task( $f, 'refresh', 'افت کلیک: «%s» را بررسی و بازنویسی کنید', 'کلیک این صفحه نسبت به دوره قبل دست‌کم ۳۰٪ کم شده است.', 85, 40 );
		}
		foreach ( self::findings( array( 'GSC_NEAR_PAGE_ONE' ), 'content', 3 ) as $f ) {
			$tasks[] = self::content_task( $f, 'refresh', '«%s» را به صفحه اول برسانید', 'جایگاه ۸ تا ۲۰ با نمایش کافی؛ با تکمیل متن و ۱ تا ۲ لینک داخلی بیشترین بازده را دارد.', 80, 40 );
		}
		foreach ( self::findings( array( 'GSC_LOW_CTR' ), 'content', 2 ) as $f ) {
			$tasks[] = self::content_task( $f, 'meta', 'عنوان و توضیحات متای «%s» را جذاب‌تر کنید', 'رتبه خوب دارد اما کمتر از ۲٪ بینندگان کلیک می‌کنند. ۵ دقیقه کار، اثر سریع.', 75, 5 );
		}

		$policy = PromptBuilder::policy();

		// 6. Article program: rewrites (refresh share of the monthly capacity), the pages Google
		// already shows first; then one group of competing articles per week.
		$quota    = \PaydarWP\PaydarPress\Improve\ArticleProgram::quota() - \PaydarWP\PaydarPress\Improve\ArticleProgram::done_this_week();
		foreach ( $quota > 0 ? \PaydarWP\PaydarPress\Improve\ArticleProgram::items( $quota ) : array() as $r ) {
			$demand = $r['impressions'] > 0 ? sprintf( ' گوگل آن را %s بار در ۳ ماه نشان داده؛ بهتر شدنش زود دیده می‌شود.', PersianNormalizer::fa_number( $r['impressions'] ) ) : '';
			$why    = sprintf( 'امتیاز بازنویسی %s از ۱۰۰%s.%s', PersianNormalizer::fa_number( $r['score'] ), $r['reasons'] ? ' (' . implode( '، ', array_slice( $r['reasons'], 0, 3 ) ) . ')' : '', $demand );
			$tasks[] = self::task( 'refresh:' . $r['id'], 'refresh', 'بازنویسی «' . $r['title'] . '»', $why, 55 + min( 20, (int) ( $r['priority'] / 10 ) ), 40, array( 'url' => $r['edit_url'], 'label' => 'ویرایش' ), array( 'kind' => 'refresh', 'id' => $r['id'], 'title' => $r['title'], 'url' => $r['url'], 'type' => $r['type'], 'reasons' => $r['reasons'] ) );
		}
		$compete = \PaydarWP\PaydarPress\Improve\ArticleProgram::competing( 1 );
		if ( $compete ) {
			$g       = $compete[0];
			$tasks[] = self::task( 'compete:' . $g['keep']['id'], 'fix', sprintf( '%s مقاله با «%s» رقابت می‌کنند', PersianNormalizer::fa_number( count( $g['merge'] ) ), $g['keep']['title'] ), sprintf( '%s. دو مقاله برای یک جست‌وجو، رتبه هم را پایین می‌آورند. ادغام در مقاله قوی‌تر (با ریدایرکت ۳۰۱) یا «هر دو بمانند» اگر زاویه‌شان فرق دارد.', $g['why'] ), 58, 20, array( 'route' => '/progress?section=articles', 'label' => 'مقاله‌های رقیب' ) );
		}

		// 7. Orphans, within the weekly link budget.
		$orphans = max( 1, (int) floor( (int) Settings::get( 'policy.links_per_week', 15 ) / 5 ) );
		foreach ( self::findings( array( 'ORPHAN_POST', 'ORPHAN_PAGE', 'ORPHAN_PRODUCT' ), 'content', $orphans ) as $f ) {
			$tasks[] = self::content_task( $f, 'support', 'به «%s» لینک بدهید', 'هیچ صفحه‌ای به آن لینک نمی‌دهد؛ گوگل و خواننده پیدایش نمی‌کنند. از ۲ تا ۳ مقاله مرتبط لینک بدهید یا مقاله پشتیبان بنویسید.', 50, 10, '/orphans' );
		}

		// Link program: weekly discovery for articles below their inbound target.
		$lp = \PaydarWP\PaydarPress\Improve\LinkProgram::state();
		if ( $lp['below'] > 0 && 0 === $lp['pending'] && ( '' === $lp['next_run'] || $lp['next_run'] <= wp_date( 'Y-m-d' ) ) ) {
			$tasks[] = self::task( 'improve:links', 'links', sprintf( 'کشف لینک داخلی این هفته برای %s مطلب', PersianNormalizer::fa_number( min( $lp['below'], 60 ) ) ), sprintf( '%s مطلب کمتر از هدف لینک ورودی دارند (هدف: %s، صفحات کلیدی %s). پایدارپرس جمله‌هایی را پیدا می‌کند که همین حالا عبارت مقصد را دارند؛ تا تأیید نکنید چیزی درج نمی‌شود.', PersianNormalizer::fa_number( $lp['below'] ), PersianNormalizer::fa_number( $lp['target'] ), PersianNormalizer::fa_number( $lp['key_target'] ) ), 46, 3, array( 'route' => '/progress?section=links', 'label' => 'برنامه لینک داخلی' ) );
		}

		// 8. New content, within the monthly budget.
		$left = $policy['budget'] - $policy['published'];
		if ( $left > 0 ) {
			$week_new = max( 1, (int) ceil( $policy['budget'] / 4 ) );
			$topics   = self::topics( min( $left, $week_new ) );
			foreach ( $topics as $t ) {
				$in_cluster = ! empty( $t['cluster_id'] );
				$tasks[]    = self::task( 'topic:' . $t['id'], 'write', 'نوشتن مقاله «' . $t['title'] . '»', sprintf( 'موضوع %s%s. سهمیه این ماه: %s از %s مقاله.', 'accepted' === $t['status'] ? 'پذیرفته‌شده' : 'پیشنهادی', $in_cluster ? '، یک زیرموضوع خوشه محتوایی' : '', PersianNormalizer::fa_number( $policy['published'] ), PersianNormalizer::fa_number( $policy['budget'] ) ), ( 'accepted' === $t['status'] ? 48 : 40 ) + ( $in_cluster ? 4 : 0 ), 60, array( 'route' => '/topics', 'label' => 'موضوعات پیشنهادی' ), array( 'kind' => 'topic', 'id' => $t['id'], 'title' => $t['title'] ) );
			}
			// Money pages without enough supporting articles come first.
			foreach ( array_slice( array_filter( \PaydarWP\PaydarPress\Strategy\Structure::clusters(), static fn( $c ) => $c['gap'] > 0 ), 0, 2 ) as $c ) {
				$tasks[] = self::task( 'cluster:' . $c['id'], 'write', 'مقاله پشتیبان برای «' . $c['name'] . '»', sprintf( '%s %s مقاله پشتیبان دارد (هدف %s). هر مقاله پشتیبان یک پرسش مشتری را جواب می‌دهد و به این صفحه لینک می‌دهد؛ این صفحه را برای «%s» قوی‌تر می‌کند.', \PaydarWP\PaydarPress\Strategy\Structure::PAGE_TYPES[ $c['type'] ] ?? '', PersianNormalizer::fa_number( $c['supports'] ), PersianNormalizer::fa_number( $c['target'] ), '' !== $c['main_keyword'] ? $c['main_keyword'] : $c['name'] ), 'high' === $c['priority'] ? 52 : 46, 60, array( 'route' => '/profile', 'label' => 'صفحات کلیدی' ), array( 'kind' => 'support', 'id' => $c['id'], 'title' => $c['name'], 'url' => $c['url'], 'type' => 'page', 'reasons' => array() ) );
			}
			if ( ! $topics ) {
				$gap = array_values( array_filter( \PaydarWP\PaydarPress\Strategy\Structure::categories(), static fn( $c ) => $c['gap'] > 0 ) );
				if ( $gap ) {
					$c       = $gap[0];
					$tasks[] = self::task( 'category:' . $c['id'], 'write', 'موضوع تازه برای دسته «' . $c['name'] . '»', sprintf( 'این دسته %s مطلب دارد و هدفش %s است (نقش: %s). از هوش مصنوعی برای همین دسته موضوع بگیرید.', PersianNormalizer::fa_number( $c['count'] ), PersianNormalizer::fa_number( $c['target'] ), \PaydarWP\PaydarPress\Strategy\Structure::IMPORTANCE_LABELS[ $c['importance'] ] ), 38, 10, array( 'route' => '/taxonomies', 'label' => 'دسته‌ها' ), array( 'kind' => 'category', 'id' => $c['id'], 'title' => $c['name'] ) );
				}
			}
			if ( ! $topics && empty( $gap ) ) {
				$tasks[] = self::task( 'topics:new', 'write', 'موضوع تازه انتخاب کنید', sprintf( 'از سهمیه این ماه %s مقاله باقی است و موضوع پذیرفته‌شده‌ای ندارید. از جست‌وجوهای بی‌مقاله سرچ کنسول یا «پیشنهاد موضوع» شروع کنید.', PersianNormalizer::fa_number( $left ) ), 35, 10, array( 'route' => GscRepository::has_data() ? '/gsc?tab=gaps' : '/topics', 'label' => GscRepository::has_data() ? 'جست‌وجوهای بی‌مقاله' : 'موضوعات پیشنهادی' ), array( 'kind' => 'topics' ) );
			}
		}

		// Categories and tags waiting for the owner's decision (at most 3 a day).
		foreach ( \PaydarWP\PaydarPress\Strategy\TermDecisions::today() as $d ) {
			$tasks[] = self::task( 'term:' . $d['id'], 'fix', 'تصمیم درباره ' . $d['tax'] . ' «' . $d['name'] . '» (' . $d['reason'] . ')', 'نگه داشتن (با برنامه پر کردن)، ادغام در مورد مشابه، حذف با ریدایرکت، یا بعداً. جست‌وجوی گوگل و مطالب مناسب برای تصمیم کنارش نمایش داده می‌شود.', 42, 3, array( 'route' => '/decisions?term=' . $d['id'], 'label' => 'تصمیم' ) );
		}

		// Content clusters: a pillar first, then the pillar ↔ member links.
		foreach ( \PaydarWP\PaydarPress\Strategy\Clusters::all() as $c ) {
			if ( ! $c['pillar_ok'] && $c['published'] >= 2 ) {
				$tasks[] = self::task( 'cl:pillar:' . $c['id'], 'links', 'خوشه «' . $c['name'] . '» مقاله ستون ندارد', sprintf( '%s مقاله در این خوشه است ولی راهنمای جامعی که همه را به هم وصل کند ندارد. یک مقاله موجود را ستون کنید یا با «تکمیل نقشه با هوش مصنوعی» ستون تازه بگیرید.', PersianNormalizer::fa_number( $c['published'] ) ), 50, 10, array( 'route' => '/clusters', 'label' => 'خوشه‌ها' ) );
			} elseif ( $c['pillar_ok'] && $c['link_gaps'] > 0 ) {
				$tasks[] = self::task( 'cl:links:' . $c['id'], 'links', sprintf( 'خوشه «%s»: %s مقاله با ستون لینک دوطرفه ندارد', $c['name'], PersianNormalizer::fa_number( $c['link_gaps'] ) ), 'لینک ستون به زیرموضوع‌ها و برعکس، قدرت کل خوشه را بالا می‌برد. «ارسال به صف لینک» را بزنید و پیشنهادها را تأیید کنید.', 44, 5, array( 'route' => '/clusters', 'label' => 'خوشه‌ها' ) );
			}
		}

		// 8b. Shops: product pages or product category pages first, by shop size.
		foreach ( self::shop_tasks() as $t ) {
			$tasks[] = $t;
		}

		// 9. Batch fixes.
		$alt = (int) ( $stats['by_code']['IMG_MISSING_ALT'] ?? 0 );
		if ( $alt > 0 ) {
			$tasks[] = self::task( 'images:alt', 'fix', sprintf( 'برای تصاویر %s مطلب متن جایگزین بنویسید', PersianNormalizer::fa_number( $alt ) ), 'متن جایگزین به نابینایان، جست‌وجوی تصویری و فهم هوش مصنوعی از صفحه کمک می‌کند. هوش مصنوعی برای هر تصویر از سرتیتر و متن اطرافش متن مخصوص همان جا می‌نویسد.', 30, 15, array( 'route' => '/images', 'label' => 'سلامت تصاویر' ), array( 'kind' => 'alt', 'id' => 0, 'title' => '' ) );
		}
		$desc = (int) ( $stats['by_code']['EMPTY_CATEGORY_DESC'] ?? 0 );
		if ( $desc > 0 ) {
			$tasks[] = self::task( 'terms:desc', 'fix', sprintf( 'برای %s دسته متن معرفی بنویسید', PersianNormalizer::fa_number( $desc ) ), 'صفحه دسته بدون متن، برای گوگل یک فهرست خالی است.', 28, 15, array( 'route' => '/taxonomies', 'label' => 'دسته‌ها و برچسب‌ها' ) );
		}

		return $tasks;
	}

	/**
	 * WooCommerce tasks following the shop focus.
	 */
	private static function shop_tasks(): array {
		if ( ! \PaydarWP\PaydarPress\Strategy\ShopStrategy::active() ) {
			return array();
		}
		global $wpdb;
		$focus = \PaydarWP\PaydarPress\Strategy\ShopStrategy::current();
		$out   = array();

		$cats = 'product' === $focus ? 1 : 2;
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC', 'number' => 30 ) );
		foreach ( (array) $terms as $t ) {
			if ( count( $out ) >= $cats ) {
				break;
			}
			if ( $t instanceof \WP_Term && 'uncategorized' !== $t->slug && mb_strlen( trim( wp_strip_all_tags( (string) $t->description ) ) ) < 300 ) {
				$name  = html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' );
				$out[] = self::task( 'shopcat:' . $t->term_id, 'write', 'متن معرفی دسته محصول «' . $name . '»', sprintf( '%s محصول در این دسته است و صفحه دسته متن معرفی کافی ندارد. %s', PersianNormalizer::fa_number( (int) $t->count ), 'category' === $focus ? 'در فروشگاه شما صفحه دسته مهم‌ترین صفحه برای جست‌وجوهای خرید است.' : 'متن کوتاه و مفید کافی است.' ), 'category' === $focus ? 62 : 42, 15, array( 'url' => (string) get_edit_term_link( $t->term_id, 'product_cat' ), 'label' => 'ویرایش دسته' ), array( 'kind' => 'termtext', 'id' => (int) $t->term_id, 'title' => $name ) );
			}
		}

		$prods = 'category' === $focus ? 1 : 3;
		$inv   = Schema::table( 'inventory' );
		$added = 0;
		foreach ( \PaydarWP\PaydarPress\Strategy\ShopStrategy::top_products( 40 ) as $id ) {
			if ( $added >= $prods ) {
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$words = (int) $wpdb->get_var( $wpdb->prepare( "SELECT word_count FROM {$inv} WHERE object_id = %d", $id ) );
			if ( $words >= 150 ) {
				continue;
			}
			$name  = html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
			$out[] = self::task( 'product:' . $id, 'refresh', 'توضیحات محصول «' . $name . '» را کامل کنید', sprintf( 'از محصولات پرفروش است اما توضیحاتش %s کلمه است. توضیح کامل (کاربرد، مشخصات موجود، نگهداری، پرسش‌های خرید) هم فروش و هم دیده‌شدن را بهتر می‌کند.', PersianNormalizer::fa_number( $words ) ), 'product' === $focus ? 64 : 44, 25, array( 'url' => (string) get_edit_post_link( $id, 'raw' ), 'label' => 'ویرایش محصول' ), array( 'kind' => 'refresh', 'id' => $id, 'title' => $name, 'url' => (string) get_permalink( $id ), 'type' => 'product', 'reasons' => array( 'توضیحات کوتاه محصول پرفروش' ) ) );
			++$added;
		}
		return $out;
	}

	/**
	 * A task.
	 *
	 * @param string     $key     Stable key.
	 * @param string     $type    setup|fix|publish|links|refresh|meta|support|write.
	 * @param string     $title   Title.
	 * @param string     $why     Why it matters.
	 * @param int        $impact  0–100.
	 * @param int        $minutes Estimated minutes.
	 * @param array      $action  route|url, label.
	 * @param array|null $ai      AI command descriptor for the UI.
	 */
	private static function task( string $key, string $type, string $title, string $why, int $impact, int $minutes, array $action, ?array $ai = null ): array {
		return compact( 'key', 'type', 'title', 'why', 'impact', 'minutes', 'action', 'ai' );
	}

	/**
	 * Task about one content item from a finding.
	 *
	 * @param array  $f       Finding (object_id, code).
	 * @param string $kind    refresh|meta|support.
	 * @param string $title   Title pattern (%s = item title).
	 * @param string $why     Why.
	 * @param int    $impact  Impact.
	 * @param int    $minutes Minutes.
	 * @param string $route   Page route instead of the editor.
	 */
	private static function content_task( array $f, string $kind, string $title, string $why, int $impact, int $minutes, string $route = '' ): array {
		$id   = (int) $f['object_id'];
		$name = html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
		return self::task(
			$kind . ':' . $id,
			$kind,
			sprintf( $title, $name ),
			$why,
			$impact,
			$minutes,
			'' !== $route ? array( 'route' => $route, 'label' => 'محتوای یتیم' ) : array( 'url' => (string) get_edit_post_link( $id, 'raw' ), 'label' => 'ویرایش' ),
			array(
				'kind'    => $kind,
				'id'      => $id,
				'title'   => $name,
				'url'     => (string) get_permalink( $id ),
				'type'    => (string) get_post_type( $id ),
				'reasons' => array(),
			)
		);
	}

	/**
	 * Open findings, most important objects first (Search Console impressions, then id).
	 *
	 * @param string[] $codes Codes.
	 * @param string   $kind  Object kind.
	 * @param int      $limit Limit.
	 */
	private static function findings( array $codes, string $kind, int $limit ): array {
		global $wpdb;
		$table = Schema::table( 'audit_findings' );
		$in    = "'" . implode( "','", array_map( 'esc_sql', $codes ) ) . "'";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT code, object_id, data FROM {$table} WHERE code IN ({$in}) AND object_kind = %s AND state = 'open' ORDER BY id LIMIT 200", $kind ), ARRAY_A );
		if ( 'content' === $kind && $rows ) {
			$metrics = GscRepository::page_metrics();
			usort( $rows, static fn( $a, $b ) => ( $metrics[ (int) $b['object_id'] ]['impressions'] ?? 0 ) <=> ( $metrics[ (int) $a['object_id'] ]['impressions'] ?? 0 ) );
		}
		return array_slice( (array) $rows, 0, $limit );
	}

	/**
	 * Drafts created by imports that are not published yet.
	 */
	private static function imported_drafts(): array {
		$posts = get_posts(
			array(
				'post_type'      => array( 'post', 'page', 'product' ),
				'post_status'    => array( 'draft', 'pending' ),
				'posts_per_page' => 5,
				'meta_key'       => ImportService::META_IMPORT, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => 'date',
				'order'          => 'ASC',
			)
		);
		return array_map(
			static fn( $p ) => array(
				'id'       => $p->ID,
				'title'    => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
				'edit_url' => (string) get_edit_post_link( $p->ID, 'raw' ),
				'rewrite'  => '' !== (string) get_post_meta( $p->ID, '_paydarpress_rewrite_of', true ),
				'age_days' => (int) floor( ( time() - (int) get_post_modified_time( 'U', true, $p ) ) / DAY_IN_SECONDS ),
			),
			$posts
		);
	}

	/**
	 * Link suggestions by status.
	 *
	 * @param string $status Status.
	 */
	private static function count_links( string $status ): int {
		global $wpdb;
		$table = Schema::table( 'link_suggestions' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
	}

	/**
	 * Accepted topics first, then new ones.
	 *
	 * @param int $limit Limit.
	 */
	private static function topics( int $limit ): array {
		global $wpdb;
		$table = Schema::table( 'topics' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Cluster subtopics (pillars first) come before loose topics: they complete a structure.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, title, status, cluster_id, link_plan FROM {$table} WHERE status IN ('accepted','new') ORDER BY CASE WHEN link_plan LIKE '%%pillar%%' AND cluster_id IS NOT NULL THEN 0 WHEN cluster_id IS NOT NULL THEN 1 ELSE 2 END, CASE status WHEN 'accepted' THEN 0 ELSE 1 END, id LIMIT %d", max( 1, $limit ) ), ARRAY_A );
	}
}
