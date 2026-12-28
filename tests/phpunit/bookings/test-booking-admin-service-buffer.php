<?php
/**
 * 予約編集でのサービス後バッファの保持と競合判定。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Bookings;

use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Bookings\Booking_Admin;
use VKBookingManager\Bookings\Lodging_Booking;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_UnitTestCase;

/** @group bookings */
class Booking_Admin_Service_Buffer_Test extends WP_UnitTestCase {
	/** @var mixed 復元する基本設定。 */
	private $original_settings;

	/** @var string 復元するタイムゾーン。 */
	private string $original_timezone;

	/** @var int 復元する操作ユーザー。 */
	private int $original_user;

	/** テストごとに操作権限と設定を用意する。 */
	public function set_up(): void {
		parent::set_up();
		$this->original_settings = get_option( Settings_Repository::OPTION_KEY, false );
		$this->original_timezone = (string) get_option( 'timezone_string' );
		$this->original_user = get_current_user_id();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$user = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$user->add_cap( Capabilities::MANAGE_RESERVATIONS );
		wp_set_current_user( $user->ID );
		$this->set_settings();
	}

	/** 保存操作の入力と設定を片付ける。 */
	public function tear_down(): void {
		$_POST = array();
		update_option( 'timezone_string', $this->original_timezone );
		wp_set_current_user( $this->original_user );
		if ( false === $this->original_settings ) {
			delete_option( Settings_Repository::OPTION_KEY );
		} else {
			update_option( Settings_Repository::OPTION_KEY, $this->original_settings );
		}
		Staff_Editor::clear_nomination_enabled_cache();
		parent::tear_down();
	}

	/**
	 * 保存条件ごとの占有終了を、実際の save_post() で確認する。
	 *
	 * @dataProvider provide_save_post
	 * @param array $case 条件と期待値。
	 */
	public function test_save_post( array $case ): void {
		$this->set_settings( $case['settings'] ?? array() );
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		$menu = $this->create_menu( $case['buffer'] ?? 20 );
		$id = $this->create_booking( $staff, $menu );
		foreach ( $case['saved'] ?? array() as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $id, '_vkbm_booking_' . $key );
			} else {
				update_post_meta( $id, '_vkbm_booking_' . $key, $value );
			}
		}
		if ( ! empty( $case['new'] ) ) {
			delete_post_meta( $id, '_vkbm_booking_status' );
		}
		if ( ! empty( $case['auto_draft'] ) ) {
			wp_update_post( array( 'ID' => $id, 'post_status' => 'auto-draft' ) );
		}
		if ( ! empty( $case['stay'] ) ) {
			update_post_meta( $id, Lodging_Booking::META_NIGHTS, 1 );
		}
		$fields = $case['input'] ?? array();
		if ( ! empty( $case['menu_change'] ) ) {
			$fields['allow_service_change'] = '1';
			$fields['service_id_select'] = $this->create_menu( $case['buffer'] ?? 20 );
		}
		if ( ! empty( $case['staff_change'] ) ) {
			$fields['resource_id'] = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		}
		$this->save_booking( $id, $staff, $menu, $fields );
		$this->assertSame( $case['expected'], get_post_meta( $id, '_vkbm_booking_total_end', true ) );
		// 連続保存でバッファが増減しないことも同じ条件で確かめる。
		$this->save_booking( $id, $staff, $menu, $fields );
		$this->assertSame( $case['expected'], get_post_meta( $id, '_vkbm_booking_total_end', true ) );
	}

	/** @return array 保存条件と占有終了の期待値。 */
	public static function provide_save_post(): array {
		$day = '2099-06-15 ';
		return array(
			'メモだけで保持' => array( array( 'input' => array( 'note' => '変更したメモ' ), 'expected' => $day . '11:20:00' ) ),
			'仮予約から確定でも保持' => array( array( 'saved' => array( 'status' => 'pending' ), 'expected' => $day . '11:20:00' ) ),
			'担当だけでも保持' => array( array( 'staff_change' => true, 'expected' => $day . '11:20:00' ) ),
			'設定変更後も保持' => array( array( 'buffer' => 45, 'expected' => $day . '11:20:00' ) ),
			'日時変更で保存済みの差を移す' => array( array( 'input' => array( 'start_time' => '12:00', 'end_time' => '13:00' ), 'buffer' => 45, 'expected' => $day . '13:20:00' ) ),
			'差は秒単位' => array( array( 'saved' => array( 'total_end' => $day . '11:20:35' ), 'input' => array( 'end_time' => '12:00' ), 'expected' => $day . '12:20:35' ) ),
			'差ゼロの日時変更は設定を適用' => array( array( 'saved' => array( 'total_end' => $day . '11:00:00' ), 'input' => array( 'end_time' => '12:00' ), 'expected' => $day . '12:20:00' ) ),
			'差ゼロのメモ保存は補修しない' => array( array( 'saved' => array( 'total_end' => $day . '11:00:00' ), 'expected' => $day . '11:00:00' ) ),
			'秒は日時変更に数えない' => array( array( 'saved' => array( 'service_start' => $day . '10:00:25', 'service_end' => $day . '11:00:25', 'total_end' => $day . '11:20:25' ), 'expected' => $day . '11:20:25' ) ),
			'T区切りは日時変更に数えない' => array( array( 'saved' => array( 'service_start' => '2099-06-15T10:00', 'service_end' => '2099-06-15T11:00', 'total_end' => '2099-06-15T11:20' ), 'expected' => '2099-06-15T11:20' ) ),
			'新規の個別バッファ' => array( array( 'new' => true, 'expected' => $day . '11:20:00' ) ),
			'新規は残存total_endだけで判定しない' => array( array( 'new' => true, 'buffer' => 35, 'expected' => $day . '11:35:00' ) ),
			'auto-draftは残存メタがあっても新規' => array( array( 'auto_draft' => true, 'buffer' => 35, 'expected' => $day . '11:35:00' ) ),
			'新規の基本設定継承' => array( array( 'new' => true, 'buffer' => '', 'settings' => array( 'provider_service_menu_buffer_after_minutes' => 35 ), 'expected' => $day . '11:35:00' ) ),
			'新規の明示ゼロ' => array( array( 'new' => true, 'buffer' => 0, 'settings' => array( 'provider_service_menu_buffer_after_minutes' => 35 ), 'expected' => $day . '11:00:00' ) ),
			'新規はスロット幅を下限にする' => array( array( 'new' => true, 'buffer' => 0, 'settings' => array( 'provider_slot_step_minutes' => 30 ), 'input' => array( 'end_time' => '10:10' ), 'expected' => $day . '10:30:00' ) ),
			'新規は手入力の終了から計算' => array( array( 'new' => true, 'input' => array( 'end_time' => '12:10' ), 'expected' => $day . '12:30:00' ) ),
			'メニュー変更は新しい設定' => array( array( 'menu_change' => true, 'buffer' => 40, 'expected' => $day . '11:40:00' ) ),
			'メニュー変更は基本設定継承' => array( array( 'menu_change' => true, 'buffer' => '', 'settings' => array( 'provider_service_menu_buffer_after_minutes' => 35 ), 'expected' => $day . '11:35:00' ) ),
			'メニュー変更は明示ゼロ' => array( array( 'menu_change' => true, 'buffer' => 0, 'expected' => $day . '11:00:00' ) ),
			'メニュー変更でもスロット下限' => array( array( 'menu_change' => true, 'buffer' => 0, 'settings' => array( 'provider_slot_step_minutes' => 30 ), 'input' => array( 'end_time' => '10:10' ), 'expected' => $day . '10:30:00' ) ),
			'メニュー変更でも手入力の終了を使用' => array( array( 'menu_change' => true, 'input' => array( 'end_time' => '12:10' ), 'expected' => $day . '12:30:00' ) ),
			'既存の欠損total_endは補修しない' => array( array( 'saved' => array( 'total_end' => null ), 'expected' => '' ) ),
			'既存の不正total_endは設定で補修しない' => array( array( 'saved' => array( 'total_end' => 'invalid' ), 'expected' => 'invalid' ) ),
			'負の差はサービス終了までに留める' => array( array( 'saved' => array( 'total_end' => $day . '10:50:00' ), 'expected' => $day . '11:00:00' ) ),
			'欠損total_endでも日時変更で再計算' => array( array( 'saved' => array( 'total_end' => null ), 'input' => array( 'end_time' => '12:00' ), 'expected' => $day . '12:20:00' ) ),
			'不正total_endでも日時変更で再計算' => array( array( 'saved' => array( 'total_end' => 'invalid' ), 'input' => array( 'end_time' => '12:00' ), 'expected' => $day . '12:20:00' ) ),
			'負の差でも日時変更で再計算' => array( array( 'saved' => array( 'total_end' => $day . '10:50:00' ), 'input' => array( 'end_time' => '12:00' ), 'expected' => $day . '12:20:00' ) ),
			'不正日付を一致としない' => array( array( 'saved' => array( 'service_start' => '2099-02-30 10:00:00' ), 'expected' => $day . '11:20:00' ) ),
			'終了が欠損したままなら設定を補修しない' => array( array( 'saved' => array( 'service_end' => null ), 'input' => array( 'end_time' => '' ), 'expected' => $day . '11:20:00' ) ),
			'空の日時どうしを一致としない' => array( array( 'saved' => array( 'service_start' => null, 'service_end' => null, 'total_end' => null ), 'input' => array( 'date' => '', 'start_time' => '', 'end_time' => '' ), 'expected' => '' ) ),
			'終了を空にしたら古い占有終了を残さない' => array( array( 'input' => array( 'end_time' => '' ), 'expected' => '' ) ),
			'日付を変えて終了を空にしても古い占有終了を残さない' => array( array( 'input' => array( 'date' => '2099-06-10', 'end_time' => '' ), 'expected' => '' ) ),
			'メニュー変更でも秒を含むサービス終了より前にしない' => array( array( 'menu_change' => true, 'buffer' => 0, 'saved' => array( 'service_start' => $day . '10:00:25', 'service_end' => $day . '11:00:25', 'total_end' => $day . '11:20:25' ), 'expected' => $day . '11:00:25' ) ),
			'不正終了を明示的に変えたら再計算' => array( array( 'saved' => array( 'service_end' => 'invalid' ), 'expected' => $day . '11:20:00' ) ),
			'泊の占有終了を保持' => array( array( 'stay' => true, 'saved' => array( 'service_end' => '2099-06-16 10:00:00', 'total_end' => '2099-06-16 11:00:00' ), 'expected' => '2099-06-16 11:00:00' ) ),
		);
	}

	/**
	 * バッファ部分だけの競合とサービス時間の競合で保存可否を分ける。
	 *
	 * @dataProvider provide_conflicts
	 * @param array $case 条件と期待値。
	 */
	public function test_save_post_conflicts( array $case ): void {
		// 無料版は定員1固定のため、人数2の保存はバッファの競合より先に定員超過で止まる。
		if ( isset( $case['input']['guests'] ) && Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ではスキップする。' );
		}
		$this->set_settings( array( 'provider_allow_staff_overlap_admin' => $case['allow'] ?? false, 'slot_capacity_enabled' => true ) );
		$menu = $this->create_menu( 20 );
		update_post_meta( $menu, '_vkbm_max_capacity', 2 );
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		$id = $this->create_booking( $staff, $menu );
		if ( ! empty( $case['zero_buffer'] ) ) {
			update_post_meta( $id, '_vkbm_booking_total_end', '2099-06-15 11:00:00' );
		}
		$other = $this->create_booking( $staff, $this->create_menu( 20 ) );
		foreach ( array( 'service_start' => $case['other_start'], 'service_end' => $case['other_end'], 'total_end' => $case['other_total'], 'status' => $case['other_status'] ?? 'confirmed' ) as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $other, '_vkbm_booking_' . $key );
				continue;
			}
			update_post_meta( $other, '_vkbm_booking_' . $key, 'status' === $key ? $value : '2099-06-15 ' . $value );
		}
		$fields = array_merge( array( 'note' => '保存の目印' ), $case['input'] ?? array() );
		if ( ! empty( $case['menu_change'] ) ) {
			$fields['allow_service_change'] = '1';
			$fields['service_id_select'] = $this->create_menu( 20 );
		}
		if ( isset( $case['previous_status'] ) ) {
			update_post_meta( $id, '_vkbm_booking_status', $case['previous_status'] );
		}
		if ( ! empty( $case['staff_change'] ) ) {
			update_post_meta( $id, '_vkbm_booking_resource_id', 99999 );
		}
		if ( ! empty( $case['new'] ) ) {
			delete_post_meta( $id, '_vkbm_booking_status' );
		}
		$before = get_post_meta( $id );
		$this->save_booking( $id, $staff, $menu, $fields );
		if ( ! $case['save'] ) {
			$this->assertSame( $before, get_post_meta( $id ), '拒否時には予約メタを更新しない' );
		}
		$this->assertSame( $case['save'] ? '保存の目印' : '', get_post_meta( $id, '_vkbm_booking_note', true ) );
		$this->assertSame( '2099-06-15 ' . ( ! empty( $case['zero_buffer'] ) ? '11:00:00' : '11:20:00' ), get_post_meta( $id, '_vkbm_booking_total_end', true ) );
		$notice = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
		if ( $case['notice'] ?? true ) {
			$this->assertIsArray( $notice );
			$this->assertStringContainsString( __( 'The post-service buffer is also included in this check.', 'vk-booking-manager' ), $notice['notices'][0]['message'] );
			$this->assertSame( $case['save'] ? 'warning' : 'error', $notice['notices'][0]['type'] );
		} else {
			$this->assertFalse( $notice );
		}
	}

	/** @return array 競合条件と保存可否。 */
	public static function provide_conflicts(): array {
		$own = array( 'other_start' => '11:10:00', 'other_end' => '12:00:00', 'other_total' => '12:00:00' );
		$peer = array( 'other_start' => '09:00:00', 'other_end' => '09:50:00', 'other_total' => '10:10:00' );
		$rows = array(
			'自分のバッファだけの競合はメモ保存と警告' => array_merge( $own, array( 'save' => true ) ),
			'相手のバッファだけの競合はメモ保存と警告' => array_merge( $peer, array( 'save' => true ) ),
			'担当変更で自分のバッファ競合を拒否' => array_merge( $own, array( 'staff_change' => true, 'save' => false ) ),
			'自分のバッファなしでも相手のバッファを警告' => array_merge( $peer, array( 'zero_buffer' => true, 'save' => true ) ),
			'担当変更で相手のバッファ競合を拒否' => array_merge( $peer, array( 'staff_change' => true, 'save' => false ) ),
			'状態変更でバッファ競合を拒否' => array_merge( $own, array( 'input' => array( 'status' => 'pending' ), 'save' => false ) ),
			'仮予約から確定でバッファ競合を拒否' => array_merge( $own, array( 'previous_status' => 'pending', 'save' => false ) ),
			'メニュー変更でバッファ競合を拒否' => array_merge( $own, array( 'menu_change' => true, 'save' => false ) ),
			'人数変更でバッファ競合を拒否' => array_merge( $own, array( 'input' => array( 'guests' => 2 ), 'save' => false ) ),
			'日時変更でバッファ競合を拒否' => array_merge( $own, array( 'input' => array( 'start_time' => '10:10' ), 'save' => false ) ),
			'新規のバッファ競合を拒否' => array_merge( $own, array( 'new' => true, 'save' => false ) ),
			'許可オンは変更ありでも警告' => array_merge( $own, array( 'staff_change' => true, 'allow' => true, 'save' => true ) ),
			'サービス時間の競合はメモだけでも拒否' => array( 'other_start' => '10:50:00', 'other_end' => '12:00:00', 'other_total' => '12:00:00', 'save' => false ),
			'サービス終了が欠けた相手との重なりはメモだけでも拒否' => array_merge( $peer, array( 'other_end' => null, 'save' => false ) ),
			'占有終了ちょうどの開始は保存可能' => array( 'other_start' => '11:20:00', 'other_end' => '12:00:00', 'other_total' => '12:00:00', 'staff_change' => true, 'save' => true, 'notice' => false ),
			'相手の占有終了ちょうども保存可能' => array( 'other_start' => '09:00:00', 'other_end' => '09:40:00', 'other_total' => '10:00:00', 'staff_change' => true, 'save' => true, 'notice' => false ),
			'キャンセル相手は対象外' => array_merge( $own, array( 'other_status' => 'cancelled', 'save' => true, 'notice' => false ) ),
			'無断キャンセル相手は対象外' => array_merge( $peer, array( 'other_status' => 'no_show', 'save' => true, 'notice' => false ) ),
			'自分のキャンセル保存は対象外' => array_merge( $own, array( 'input' => array( 'status' => 'cancelled' ), 'save' => true, 'notice' => false ) ),
		);
		return array_map( static fn( array $row ): array => array( $row ), $rows );
	}

	/** 担当入力欄の初期表示と AJAX が同じ占有終了と警告条件を使う。 */
	public function test_ajax_conflicting_staff(): void {
		$menu = $this->create_menu( 20 );
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		$id = $this->create_booking( $staff, $menu );
		$other = $this->create_booking( $staff, $this->create_menu( 0 ) );
		update_post_meta( $other, '_vkbm_booking_service_start', '2099-06-15 11:10:00' );
		update_post_meta( $other, '_vkbm_booking_service_end', '2099-06-15 12:00:00' );
		update_post_meta( $other, '_vkbm_booking_total_end', '2099-06-15 12:00:00' );
		$admin = new Booking_Admin();
		$preview = new \ReflectionMethod( $admin, 'get_staff_conflict_preview' );
		$preview->setAccessible( true );
		$initial = $preview->invoke( $admin, $id, '2099-06-15 10:00:00', '2099-06-15 11:00:00', $menu, 1, 'confirmed' );
		$this->assertContains( $staff, $initial['ids'] );
		$this->assertContains( $staff, $initial['warning_ids'] );
		$this->assertContains( $staff, $initial['buffer_ids'] );
		// 実際の初期 HTML も、保存できるバッファ重複を警告として出す。
		ob_start();
		$admin->render_meta_box( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'data-warning-staff-ids="' . $staff . '"', $html );
		$this->assertStringContainsString( 'data-buffer-staff-ids="' . $staff . '"', $html );

		// 人数欄が無い予約（定員1で人数3）でも、画面が送る人数1を変更と数えない。
		update_post_meta( $id, '_vkbm_booking_guests', 3 );
		foreach ( array( 'confirmed' => true, 'pending' => false ) as $status => $warning ) {
			$data = $this->request_conflicting_staff( $admin, array( 'post_id' => $id, 'service_id' => $menu, 'status' => $status ) );
			$this->assertContains( $staff, $data['ids'] );
			$this->assertSame( $warning, in_array( $staff, $data['warning_ids'], true ) );
			$this->assertContains( $staff, $data['buffer_ids'] );
			$this->assertArrayNotHasKey( 'service_time_conflict_ids', $data );
		}
	}

	/**
	 * メニュー未選択なら、保存・初期表示・AJAX がどれもバッファ0分で判定する。
	 *
	 * 編集画面ではグローバルの $post が編集中の予約になり、get_post( 0 ) がその予約を返す。
	 */
	public function test_no_menu_uses_same_occupancy(): void {
		$this->set_settings( array( 'provider_service_menu_buffer_after_minutes' => 35 ) );
		$cases = array(
			'新規' => array( 'new' => true, 'end' => '11:00' ),
			'日時変更' => array( 'new' => false, 'end' => '11:05' ),
		);
		$original_post = $GLOBALS['post'] ?? null;
		try {
			foreach ( $cases as $label => $case ) {
				$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
				$id = $this->create_booking( $staff, 0 );
				update_post_meta( $id, '_vkbm_booking_total_end', '2099-06-15 11:00:00' );
				if ( $case['new'] ) {
					delete_post_meta( $id, '_vkbm_booking_status' );
				}
				// 基本設定の35分を足したときだけ重なる位置へ、別の予約を置く。
				$other = $this->create_booking( $staff, $this->create_menu( 0 ) );
				update_post_meta( $other, '_vkbm_booking_service_start', '2099-06-15 11:10:00' );
				update_post_meta( $other, '_vkbm_booking_service_end', '2099-06-15 12:00:00' );
				update_post_meta( $other, '_vkbm_booking_total_end', '2099-06-15 12:00:00' );

				$admin = new Booking_Admin();
				// admin-ajax ではグローバルの投稿が無い。
				$GLOBALS['post'] = null;
				$data = $this->request_conflicting_staff( $admin, array( 'post_id' => $id, 'service_id' => 0, 'end_time' => $case['end'] ) );
				$this->assertNotContains( $staff, $data['ids'], $label . ' AJAX' );

				// 編集画面と保存では、編集中の予約がグローバルの投稿になる。
				$GLOBALS['post'] = get_post( $id );
				$preview = new \ReflectionMethod( $admin, 'get_staff_conflict_preview' );
				$preview->setAccessible( true );
				$initial = $preview->invoke( $admin, $id, '2099-06-15 10:00:00', '2099-06-15 ' . $case['end'] . ':00', 0, 1, 'confirmed' );
				$this->assertSame( $data, $initial, $label . ' 初期表示' );
				$this->save_booking( $id, $staff, 0, array( 'end_time' => $case['end'], 'note' => $label ) );
				$this->assertSame( $label, get_post_meta( $id, '_vkbm_booking_note', true ), $label . ' 保存' );
				$this->assertSame( '2099-06-15 ' . $case['end'] . ':00', get_post_meta( $id, '_vkbm_booking_total_end', true ), $label );
			}
		} finally {
			$GLOBALS['post'] = $original_post;
		}
	}

	/**
	 * 担当欄の AJAX を認可・入力解決も通して呼び、応答の data を返す。
	 *
	 * @param Booking_Admin $admin 予約編集。
	 * @param array         $input 既定から変える入力。
	 * @return array 応答の data。
	 */
	private function request_conflicting_staff( Booking_Admin $admin, array $input ): array {
		// wp_send_json の終了だけを捕捉する。
		$die = static function () { throw new \RuntimeException( 'ajax_done' ); };
		$handler = static fn() => $die;
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_handler', $handler );
		add_filter( 'wp_die_ajax_handler', $handler );
		$_POST = array_merge( array( 'nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'date' => '2099-06-15', 'start_time' => '10:00', 'end_time' => '11:00', 'guests' => 1, 'status' => 'confirmed' ), $input );
		ob_start();
		try {
			$admin->ajax_conflicting_staff();
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'ajax_done', $exception->getMessage() );
		} finally {
			$output = ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_handler', $handler );
			remove_filter( 'wp_die_ajax_handler', $handler );
		}
		$response = json_decode( $output, true );
		$this->assertTrue( $response['success'] );
		return $response['data'];
	}

	/**
	 * 基本設定を各ケース向けに初期化する。
	 *
	 * @param array $overrides 上書き値。
	 */
	private function set_settings( array $overrides = array() ): void {
		update_option( Settings_Repository::OPTION_KEY, array_merge( ( new Settings_Repository() )->get_default_settings(), array( 'provider_allow_staff_overlap_admin' => false ), $overrides ) );
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * サービスメニューを作る。
	 *
	 * @param int|string $buffer バッファ分数。空文字は未指定。
	 * @return int メニューID。
	 */
	private function create_menu( $buffer ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish' ) );
		update_post_meta( $id, '_vkbm_duration_minutes', 60 );
		update_post_meta( $id, '_vkbm_buffer_after_minutes', $buffer );
		return $id;
	}

	/**
	 * 保存済みの時間枠予約を作る。
	 *
	 * @param int $staff 担当ID。
	 * @param int $menu メニューID。
	 * @return int 予約ID。
	 */
	private function create_booking( int $staff, int $menu ): int {
		$_POST = array();
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
		foreach ( array( 'service_start' => '2099-06-15 10:00:00', 'service_end' => '2099-06-15 11:00:00', 'total_end' => '2099-06-15 11:20:00', 'resource_id' => $staff, 'service_id' => $menu, 'guests' => 1, 'status' => 'confirmed' ) as $key => $value ) {
			update_post_meta( $id, '_vkbm_booking_' . $key, $value );
		}
		return $id;
	}

	/**
	 * 管理画面の入力を用意し実際の保存処理を呼ぶ。
	 *
	 * @param int $id 予約ID。
	 * @param int $staff 担当ID。
	 * @param int $menu メニューID。
	 * @param array $fields 変更入力。
	 */
	private function save_booking( int $id, int $staff, int $menu, array $fields = array() ): void {
		$_POST = array(
			'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
			'vkbm_booking' => array_merge( array( 'date' => '2099-06-15', 'start_time' => '10:00', 'end_time' => '11:00', 'resource_id' => $staff, 'service_id' => $menu, 'guests' => 1, 'status' => 'confirmed' ), $fields ),
		);
		( new Booking_Admin() )->save_post( $id, get_post( $id ) );
	}
}
