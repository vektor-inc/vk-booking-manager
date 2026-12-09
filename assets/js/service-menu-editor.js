( function ( $ ) {
	'use strict';

	// i18n strings localized via wp_localize_script. / wp_localize_script で渡された翻訳文字列.
	const i18n =
		window.vkbmServiceMenuEditor && window.vkbmServiceMenuEditor.i18n
			? window.vkbmServiceMenuEditor.i18n
			: {};
	const labelDelete = i18n.delete || 'Delete';

	const hourOptions = ( function () {
		let options = '';
		for ( let h = 0; h <= 23; h++ ) {
			const val = h < 10 ? '0' + h : '' + h;
			options += '<option value="' + val + '">' + val + '</option>';
		}
		return options;
	} )();

	const minuteOptions = ( function () {
		let options = '';
		[ '00', '10', '20', '30', '40', '50' ].forEach( function ( m ) {
			options += '<option value="' + m + '">' + m + '</option>';
		} );
		return options;
	} )();

	function buildRow() {
		return $(
			'<div class="vkbm-fixed-start-time-row">' +
				'<select name="vkbm_service_menu[fixed_start_times][]" class="vkbm-fixed-start-hour">' +
				hourOptions +
				'</select>' +
				'<span>:</span>' +
				'<select name="vkbm_service_menu[fixed_start_minutes][]" class="vkbm-fixed-start-minute">' +
				minuteOptions +
				'</select>' +
				'<button type="button" class="vkbm-button vkbm-button__sm vkbm-button-outline vkbm-button-outline__danger vkbm-fixed-start-time-remove">' +
				$( '<span>' ).text( labelDelete ).html() +
				'</button>' +
				'</div>'
		);
	}

	$( document ).on( 'click', '#vkbm-fixed-start-time-add', function () {
		$( '#vkbm-fixed-start-times-list' ).append( buildRow() );
	} );

	$( document ).on( 'click', '.vkbm-fixed-start-time-remove', function () {
		$( this ).closest( '.vkbm-fixed-start-time-row' ).remove();
	} );

	// 料金区分（大人料金・子供料金など）のリピータUI.
	// 料金欄の単位（通貨記号＋税込ラベル）。税込ラベルが空でも通貨記号は常時表示する。
	const priceUnit =
		window.vkbmServiceMenuEditor && window.vkbmServiceMenuEditor.priceUnit
			? String( window.vkbmServiceMenuEditor.priceUnit )
			: '';
	const labelPlaceholder = i18n.priceTierLabelPlaceholder || '';
	const labelAria = i18n.priceTierLabelAria || '';
	const priceAria = i18n.priceTierPriceAria || '';

	// 宿泊のサイトでは、区分ごとの料金を「平日・休前日・特定日」の 3 つにする（#737）。
	const supportsLodging = !! i18n.supportsLodging;

	/**
	 * 料金区分の行に入れる料金の欄（見出し＋入力）を作る。
	 *
	 * 見出しは入力欄の上に置く見た目用で、読み上げ用の名前は入力欄の aria-label が担う。
	 * 見出しは泊の予約単位のときだけ見せる（時間枠のメニューでは平日の料金だけを見せる）。
	 *
	 * @param {string}  caption   見出しの文言。
	 * @param {jQuery}  $input    料金の入力欄。
	 * @param {boolean} isNight   予約の単位が「泊」を選択中か。
	 * @param {boolean} nightOnly 欄ごと泊のときだけ見せるか（false は欄を常に見せ、見出しだけ泊のときに見せる）。
	 * @return {jQuery} 料金の欄。
	 */
	function buildPriceTierRateField( caption, $input, isNight, nightOnly ) {
		const $field = $( '<span class="vkbm-night-rate-field"></span>' );
		const $caption = $(
			'<span class="vkbm-night-rate-caption" aria-hidden="true"></span>'
		).text( caption );

		if ( nightOnly ) {
			$field
				.addClass( 'vkbm-booking-unit-night-only' )
				.prop( 'hidden', ! isNight );
		} else {
			$caption
				.addClass( 'vkbm-booking-unit-night-only' )
				.prop( 'hidden', ! isNight );
		}

		// 入力欄と単位は 1 つのまとまりにして、狭い幅でも単位だけが次の行に落ちないようにする。
		const $inputRow = $(
			'<span class="vkbm-night-rate-input-row"></span>'
		).append( $input );
		if ( priceUnit !== '' ) {
			$inputRow.append(
				$( '<span class="vkbm-price-tier-unit"></span>' ).text(
					priceUnit
				)
			);
		}

		return $field.append( $caption, $inputRow );
	}

	/**
	 * 休前日・特定日の料金の欄の定義を返す。
	 *
	 * @return {Array<{key: string, caption: string, ariaLabel: string}>} 保存キー・見出し・読み上げ用の名前。
	 */
	function priceTierExtraRates() {
		return [
			{
				key: 'pre_holiday_price',
				caption: i18n.ratePreHoliday || '',
				ariaLabel: i18n.priceTierPreHolidayAria || '',
			},
			{
				key: 'special_price',
				caption: i18n.rateSpecial || '',
				ariaLabel: i18n.priceTierSpecialAria || '',
			},
		];
	}

	/**
	 * 休前日・特定日の料金の入力欄を作る。
	 *
	 * @param {string} key       保存キー（pre_holiday_price / special_price）。
	 * @param {string} ariaLabel 読み上げ用の名前。
	 * @return {jQuery} 料金の入力欄。
	 */
	function buildPriceTierExtraInput( key, ariaLabel ) {
		return $( '<input type="number" min="0" step="1" />' )
			.attr( 'name', 'vkbm_service_menu[price_tiers][' + key + '][]' )
			.addClass( 'small-text vkbm-price-input vkbm-price-tier-extra' )
			.attr( 'aria-label', ariaLabel );
	}

	function buildPriceTierRow() {
		const row = $( '<div class="vkbm-price-tier-row"></div>' );
		const isNight = isNightUnitSelected();

		$( '<input type="text" />' )
			.attr( 'name', 'vkbm_service_menu[price_tiers][label][]' )
			.addClass( 'regular-text vkbm-price-tier-label' )
			.attr( 'placeholder', labelPlaceholder )
			.attr( 'aria-label', labelAria )
			.appendTo( row );

		const $rates = $( '<span class="vkbm-night-rate-fields"></span>' );

		const $weekdayInput = $( '<input type="number" min="0" step="1" />' )
			.attr( 'name', 'vkbm_service_menu[price_tiers][price][]' )
			.addClass( 'small-text vkbm-price-input vkbm-price-tier-price' )
			.attr( 'aria-label', priceAria );
		if ( supportsLodging ) {
			$rates.append(
				buildPriceTierRateField(
					i18n.rateRegular || '',
					$weekdayInput,
					isNight,
					false
				)
			);

			priceTierExtraRates().forEach( function ( rate ) {
				$rates.append(
					buildPriceTierRateField(
						rate.caption,
						buildPriceTierExtraInput( rate.key, rate.ariaLabel ),
						isNight,
						true
					)
				);
			} );
		} else {
			$rates.append(
				buildPriceTierRateField( '', $weekdayInput, false, false )
			);
		}
		row.append( $rates );

		$(
			'<button type="button" class="vkbm-button vkbm-button__sm vkbm-button-outline vkbm-button-outline__danger vkbm-price-tier-remove"></button>'
		)
			.text( labelDelete )
			.appendTo( row );

		return row;
	}

	// 平日の料金を入力すると、休前日・特定日の空欄に灰色で出す平日の金額も合わせて更新する（#737）。
	$( document ).on( 'input', '.vkbm-price-tier-price', function () {
		$( this )
			.closest( '.vkbm-price-tier-row' )
			.find( '.vkbm-price-tier-extra' )
			.attr( 'placeholder', $( this ).val() );
	} );
	$( document ).on( 'input', '#vkbm_service_menu_base_price', function () {
		$( '.vkbm-night-base-price-extra' ).attr(
			'placeholder',
			$( this ).val()
		);
	} );

	$( document ).on( 'click', '#vkbm-price-tier-add', function () {
		$( '#vkbm-price-tiers-list' ).append( buildPriceTierRow() );
		syncBasePriceOverride();
		syncHidePriceFields();
	} );

	$( document ).on( 'click', '.vkbm-price-tier-remove', function () {
		$( this ).closest( '.vkbm-price-tier-row' ).remove();
		syncBasePriceOverride();
	} );

	// 区分名の入力に合わせて即時に判定し直す（デリゲートで動的追加した行にも効かせる）。
	$( document ).on(
		'input',
		'.vkbm-price-tier-label',
		syncBasePriceOverride
	);

	// 基本料金入力欄のグレーアウトに使う aria-describedby の id（PHP側の render_base_price_field() と一致させる）。
	const BASE_PRICE_OVERRIDDEN_DESCRIPTION_ID =
		'vkbm-base-price-overridden-description';
	// 基本料金の後ろに出す泊単位の単位表記の id（PHP側の render_base_price_field() と一致させる）。
	const BASE_PRICE_UNIT_ID = 'vkbm-base-price-unit';
	// 基本料金の後ろに出す時間枠のメニューの単位表記（/ 1名・/ 1ツアー）の id（PHP側の render_base_price_field() と一致させる）。
	const BASE_PRICE_SLOT_UNIT_ID = 'vkbm-base-price-slot-unit';

	// 予約の単位が「泊」を選択中か（宿泊のサイトで、予約の単位ラジオがあるときだけ true）。
	function isNightUnitSelected() {
		return (
			$(
				'input[name="vkbm_service_menu[booking_unit]"]:checked'
			).val() === 'night'
		);
	}

	// 宿泊のサイトで、予約の単位が「泊」を選択中か。
	function isNightPlanSelected() {
		return supportsLodging && isNightUnitSelected();
	}

	// 泊単位で、料金の単位が「1室1泊あたり」を選択中か。
	function isPerRoomNightSelected() {
		return (
			isNightUnitSelected() &&
			$(
				'input[name="vkbm_service_menu[night_price_unit]"]:checked'
			).val() === 'per_room'
		);
	}

	// アクティビティのサイトで、料金の単位が「1ツアーあたり」を選択中か（#1002）。
	// 「1ツアーあたり」は貸し切り予約と複数人一括予約を常に有効として扱い、料金区分と予約者による貸切指定を使わない。
	function isPerBookingSelected() {
		return (
			Boolean( i18n.supportsPerBookingPrice ) &&
			$( 'input[name="vkbm_service_menu[price_unit]"]:checked' ).val() ===
				'per_booking'
		);
	}

	// 1室1泊あたりで、規定人数を超えた分の追加料金のチェックが入っているか（#934）。
	function isNightExtraGuestFeeSelected() {
		return (
			isPerRoomNightSelected() &&
			$( '#vkbm_service_menu_night_extra_guest_enabled' ).prop(
				'checked'
			)
		);
	}

	// 1ツアーあたりで、規定人数を超えた人数分の追加料金のチェックが入っているか（#1003）。
	function isTourExtraGuestFeeSelected() {
		return (
			isPerBookingSelected() &&
			$( '#vkbm_service_menu_extra_guest_enabled' ).prop( 'checked' )
		);
	}

	// 規定人数を超えた分の追加料金（1室1泊あたり・1ツアーあたり）のチェックが入っているか。
	// 入っているときは、料金区分を超過1名あたりの追加料金として使い、基本料金は区分で上書きされない。
	function isExtraGuestFeeSelected() {
		return isNightExtraGuestFeeSelected() || isTourExtraGuestFeeSelected();
	}

	/**
	 * 区分名が「有効」（保存対象になる）かどうかを、保存側の判定基準に合わせて判定する。
	 *
	 * 保存側は Price_Tiers::sanitize_tiers() で `sanitize_text_field( $label )` してから
	 * `trim()` し、空文字なら保存対象から除外する（#514レビュー対応・安藤 LOW）。
	 * JS ではこれと完全には同じ処理ができないため、判定結果に効く2点だけを近似で合わせる。
	 * 完全再現できない理由は各手順のコメントを参照。
	 *
	 * @param {unknown} rawValue 判定する区分名。
	 */
	function isPriceTierLabelActive( rawValue ) {
		// 1) タグを除去する。sanitize_text_field() は HTML タグを取り除くため、
		//    "<b></b>" のようなタグだけの値は空扱いになり保存されない。ここでも
		//    正規表現でタグを除去してから判定する（完全な HTML パーサーではないため、
		//    不正な閉じ忘れなどの厳密な再現はしていない）。
		const withoutTags = String( rawValue ).replace( /<[^>]*>/g, '' );

		// 2) ASCII の空白だけを trim する。PHP の trim() は既定で ASCII 空白
		//    （半角スペース・タブ・改行・NUL・垂直タブ）だけを対象とし、全角スペース
		//    （U+3000）は取り除かない。一方 JS の String.prototype.trim() は Unicode の
		//    空白文字（全角スペースを含む）まで取り除くため、全角スペースだけの区分名で
		//    PHP と判定が食い違う。ASCII 空白だけを対象にした正規表現で置き換えることで揃える。
		const trimmedAsciiOnly = withoutTags.replace(
			/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g,
			''
		);

		return trimmedAsciiOnly !== '';
	}

	// 基本料金の入力欄：料金区分の行が表示中（hidden でない）かつ、有効な区分名
	// （isPriceTierLabelActive() が true）を持つ行が1件以上あるときは、基本料金は
	// 使われないため readonly にしてグレーアウト表示し、理由の説明文を出す（#514）。
	// disabled ではなく readonly にする理由：disabled は入力値が送信されず、保存処理
	// （save_post）で基本料金メタが削除されてしまうため（readonly なら値は保持されたまま
	// 送信される）。
	function syncBasePriceOverride() {
		const $input = $( '#vkbm_service_menu_base_price' );
		if ( $input.length === 0 ) {
			return;
		}
		const $description = $( '#' + BASE_PRICE_OVERRIDDEN_DESCRIPTION_ID );

		const $tiersField = $( '#vkbm-price-tiers-field' );
		// 料金区分の行自体が非表示（無料版・複数人一括予約の条件未達など）のときは、
		// 基本料金が常に使われるため上書き扱いにしない。
		const tiersFieldVisible =
			$tiersField.length > 0 && ! $tiersField.prop( 'hidden' );

		let hasActiveTier = false;
		if ( tiersFieldVisible ) {
			$( '.vkbm-price-tier-label' ).each( function () {
				if ( isPriceTierLabelActive( $( this ).val() ) ) {
					hasActiveTier = true;
					return false;
				}
			} );
		}

		// 1室1泊あたりのプランは料金区分を使わないため、基本料金は常に有効（#572）。
		// 1ツアーあたりも区分は超過分の追加料金で、基本料金は常に有効（#1003）。
		const overridden =
			tiersFieldVisible &&
			hasActiveTier &&
			! isPerRoomNightSelected() &&
			! isPerBookingSelected();
		const hidePrice =
			$( '#vkbm-hide-price' ).prop( 'checked' ) &&
			! isNightUnitSelected();
		$input.prop( 'readonly', overridden || hidePrice );
		$input.toggleClass(
			'vkbm-base-price-overridden',
			overridden || hidePrice
		);
		// 休前日・特定日の基本料金も、料金区分があるときは使われないため同じ見た目にする（#737）。
		$( '.vkbm-night-base-price-extra' )
			.prop( 'readonly', overridden || hidePrice )
			.toggleClass(
				'vkbm-base-price-overridden',
				overridden || hidePrice
			);
		// #514レビュー対応（安藤 LOW）: aria-describedby はグレーアウト中（＝説明文が実際に
		// 表示されている）ときだけ付与する。常時付与すると、非表示の説明文を支援技術に
		// 関連付けてしまう。PHP側（render_base_price_field()）の初期出力とも合わせている。
		// 泊単位のときは単位表記（「/ 1名・1泊」など）も説明として関連付ける（#572）。
		const describedBy = [];
		if (
			isNightUnitSelected() &&
			$( '#' + BASE_PRICE_UNIT_ID ).length > 0
		) {
			describedBy.push( BASE_PRICE_UNIT_ID );
		}
		if ( $( '#' + BASE_PRICE_SLOT_UNIT_ID ).length > 0 ) {
			describedBy.push( BASE_PRICE_SLOT_UNIT_ID );
		}
		if ( overridden ) {
			describedBy.push( BASE_PRICE_OVERRIDDEN_DESCRIPTION_ID );
		}
		if ( hidePrice ) {
			describedBy.push( 'vkbm-hide-price-editing' );
		}
		if ( describedBy.length > 0 ) {
			$input.attr( 'aria-describedby', describedBy.join( ' ' ) );
		} else {
			$input.removeAttr( 'aria-describedby' );
		}
		if ( $description.length > 0 ) {
			$description.prop( 'hidden', ! overridden );
		}
	}

	// 人数の下限・予約枠の定員の欄の文言を「指名を使う」扱いにするかを返す（#935）。
	// 受付処理（Availability_Service::get_menu_nomination_min_guests()）と同じ条件で、1室1泊あたりは対象外。
	function isMinGuestsCopyApplied() {
		if ( isPerRoomNightSelected() ) {
			return false;
		}
		const $useNomination = $( '#vkbm_service_menu_use_nomination' );
		// 泊単位では指名のチェックボックスを隠していても、保存値を保持した input が DOM に残っているため、その値を見る。
		return $useNomination.length > 0 && $useNomination.prop( 'checked' );
	}

	// 複数人一括予約に関連する欄を出す条件（複数人予約 ON かつ 最大受付数が2以上）を満たすかを返す（#320・#393・#440）。
	// 1室1泊あたりのプランは複数人一括予約を常に ON として扱う（#831）。
	function isMultiGuestDependentShown() {
		const $checkbox = $( '#vkbm_service_menu_allow_multiple_guests' );
		if ( $checkbox.length === 0 ) {
			return false;
		}
		const $maxCapacity = $( '#vkbm_service_menu_max_capacity' );
		let maxCapacity = 1;
		if ( $maxCapacity.length > 0 ) {
			const parsed = parseInt( $maxCapacity.val(), 10 );
			maxCapacity = isNaN( parsed ) ? 1 : parsed;
		}
		return (
			( $checkbox.prop( 'checked' ) ||
				isPerRoomNightSelected() ||
				isPerBookingSelected() ) &&
			maxCapacity >= 2
		);
	}

	// 「貸し切り予約」が有効か（#968）。サーバー（Availability_Service::is_menu_exclusive_when_booked()）と同じく、
	// チェックONに加えて複数人一括予約ON・定員2以上を満たし、1室1泊あたりは対象外とする。
	function isExclusiveMinGuestsApplied() {
		if ( isPerRoomNightSelected() ) {
			return false;
		}
		// 1ツアーあたりは貸し切り予約が自動で有効になる（#1002）。
		if ( isPerBookingSelected() ) {
			return isMultiGuestDependentShown();
		}
		const $exclusiveWhenBooked = $(
			'#vkbm_service_menu_exclusive_when_booked'
		);
		return (
			$exclusiveWhenBooked.length > 0 &&
			$exclusiveWhenBooked.prop( 'checked' ) &&
			isMultiGuestDependentShown()
		);
	}

	// 「このメニューで指名を使う」チェックの切り替えに連動して、「Nomination fee」欄の表示を
	// 即座に切り替える（#412 B-4）。
	// #392: 予約枠の定員（vkbm-max-capacity-field）・複数人一括予約（vkbm-allow-multiple-guests-field）は
	// 指名を使うメニューでも利用できるようになったため、この関数では表示を切り替えなくなった
	// （常に表示。PHP側も同様に hidden 属性を付けない）。
	// #393: 最少催行人数（指名を使うメニューでは「最低申し込み人数」という意味に変わる）・
	// 料金区分・貸し切り予約・予約者による貸切指定はいずれも指名を使うメニューで引き続き
	// 意味を持つため、表示の切り替えは行わない。ただし最少催行人数欄のラベル・説明文
	// （syncMinCapacityFieldCopy）は指名の有無で文言そのものが変わるため、引き続き
	// syncMultipleGuestsDependentFields() 経由で再評価する。
	function syncNominationDependentFields() {
		const $useNomination = $( '#vkbm_service_menu_use_nomination' );
		if ( $useNomination.length === 0 ) {
			return;
		}
		const inUse = $useNomination.prop( 'checked' );

		// 「Nomination fee」欄：指名を使う間だけ表示する。
		$( '#vkbm-disable-nomination-fee-field' ).prop( 'hidden', ! inUse );

		// #393: 表示・非表示の切り替えは不要だが、最少催行人数欄のラベル・説明文
		// （syncMinCapacityFieldCopy）は指名の有無で文言が変わるため、それを含む
		// syncMultipleGuestsDependentFields() を呼んで即時反映する。
		syncMultipleGuestsDependentFields();
	}

	// 宿泊の泊単位プランではメニュー単位のリソース指定欄を隠す。input は DOM に残し、保存値を保持する。
	function syncResourceSelectionField() {
		if ( ! supportsLodging ) {
			return;
		}
		$( '#vkbm-use-nomination-field' ).prop(
			'hidden',
			isNightUnitSelected()
		);
	}

	// 泊単位では指定欄を使わないため、貸し切り欄の説明から指定を前提とする条件節を外す。
	function syncResourceSelectionCopy() {
		if ( ! supportsLodging ) {
			return;
		}
		const isNight = isNightUnitSelected();
		$( '#vkbm-exclusive-when-booked-resource-description' ).text(
			isNight
				? i18n.exclusiveWhenBookedNight
				: i18n.exclusiveWhenBookedSlot
		);
		$( '#vkbm-exclusive-user-selectable-resource-description' ).text(
			isNight
				? i18n.exclusiveUserSelectableNight
				: i18n.exclusiveUserSelectableSlot
		);
	}

	// 最少催行人数／最低申し込み人数欄のラベル・説明文を「このメニューで指名を使う」チェックの
	// 状態に合わせて即時切り替える（#393）。PHP 初期描画（class-service-menu-editor.php）と
	// 同じ文言を wp_localize_script 経由の i18n オブジェクトから取得して差し替える。
	function syncMinCapacityFieldCopy() {
		const $label = $( '#vkbm-min-capacity-label' );
		const $description = $( '#vkbm-min-capacity-description' );
		if ( $label.length === 0 || $description.length === 0 ) {
			return;
		}
		const isExclusive = isExclusiveMinGuestsApplied();
		// 最少人数欄だけは、指名を使わなくても貸し切り予約が有効なら受付制限の表記にする（#968）。
		const isNomination = isMinGuestsCopyApplied() || isExclusive;
		const isNightPlan = isNightPlanSelected();

		const labelText = isNomination
			? i18n.minCapacityNominationLabel
			: i18n.minCapacityDefaultLabel;
		if ( labelText ) {
			$label.text( labelText );
		}

		const lines = isNomination
			? [
					isNightPlan
						? i18n.minCapacityNightDescription1
						: isExclusive
						? i18n.minCapacityExclusiveDescription1
						: i18n.minCapacityNominationDescription1,
					i18n.minCapacityNominationDescription2,
					i18n.minCapacityNominationDescription3,
					isNightPlan
						? i18n.minCapacityDefaultDescription3
						: i18n.minCapacityNominationDescription4,
			  ]
			: [
					i18n.minCapacityDefaultDescription1,
					i18n.minCapacityDefaultDescription2,
					i18n.minCapacityDefaultDescription3,
			  ];

		$description.empty();
		let isFirstLine = true;
		lines.forEach( function ( line ) {
			if ( ! line ) {
				return;
			}
			if ( ! isFirstLine ) {
				$description.append( '<br>' );
			}
			$description.append( document.createTextNode( line ) );
			isFirstLine = false;
		} );
	}

	// 「複数人予約を許可」チェックと「最大予約受付数」入力に連動して、複数人一括予約に関連する欄
	// （最少催行人数・料金区分・貸し切り予約・予約者による貸切指定）の表示を切り替える
	// （#320・#412 B-4）。#393・#440: これら4欄はすべて「複数人予約 ON かつ 最大受付数が2以上」の
	// 同じ2条件だけで出し分ける。指名の有無は表示条件に含めない（指名を使うメニューでも
	// 貸切設定を利用できるようにする仕様変更のため）。これ以外は欄ごと隠す。条件未達のまま
	// 入力 → 保存で値が削除され入力が消える事故を防ぐため。
	function syncMultipleGuestsDependentFields() {
		const $checkbox = $( '#vkbm_service_menu_allow_multiple_guests' );
		if ( $checkbox.length === 0 ) {
			return;
		}
		// 最大予約受付数の実効値。未入力・不正値は既定1とみなす。
		const $maxCapacity = $( '#vkbm_service_menu_max_capacity' );
		let maxCapacity = 1;
		if ( $maxCapacity.length > 0 ) {
			const parsed = parseInt( $maxCapacity.val(), 10 );
			maxCapacity = isNaN( parsed ) ? 1 : parsed;
		}
		// 1室1泊あたりのプランは複数人一括予約を常に ON として扱い、チェックボックスの行は隠す（#831）。
		// 1ツアーあたりのメニューも同じく、複数人一括予約を常に ON として扱い、行を隠す（#1002）。
		const isPerRoom = isPerRoomNightSelected();
		const isPerBooking = isPerBookingSelected();
		const allowMultipleGuests =
			$checkbox.prop( 'checked' ) || isPerRoom || isPerBooking;
		const meetsCapacity = maxCapacity >= 2;
		$( '#vkbm-allow-multiple-guests-field' ).prop(
			'hidden',
			isPerRoom || isPerBooking
		);
		syncMaxCapacityCopy( isPerRoom );

		// #393・#440: 最少催行人数／最低申し込み人数欄・料金区分欄・貸し切り予約・予約者による
		// 貸切指定は、指名を使うメニューでも意味を持つ（予約画面・予約確定処理は #392／#440の
		// 時点で「指名を使わない」条件を外して適用済みのため、編集画面もそれに合わせる）ため、
		// 「指名を使わない」を表示条件に含めない。表示条件は「複数人予約 ON かつ 最大受付数が
		// 2以上」の2つだけ。
		const showMultiGuestDependentFields =
			allowMultipleGuests && meetsCapacity;
		const hiddenMultiGuestDependentFields = ! showMultiGuestDependentFields;
		// 1室1泊あたりのプランは、規定人数を超えた分の追加料金を使うときだけ料金区分を使う（#572、#934）。
		// 1ツアーあたりも、規定人数を超えた分の追加料金を使うときだけ料金区分を使う（#1002、#1003）。
		const hiddenPriceTiers =
			hiddenMultiGuestDependentFields ||
			( ( isPerBooking || isPerRoomNightSelected() ) &&
				! isExtraGuestFeeSelected() );
		$( '#vkbm-min-capacity-field' ).prop(
			'hidden',
			hiddenMultiGuestDependentFields || isPerRoomNightSelected()
		);
		syncMinCapacityFieldCopy();
		$( '#vkbm-price-tiers-field' ).prop( 'hidden', hiddenPriceTiers );

		// 貸し切り予約・予約者による貸切指定も、最少催行人数・料金区分と同じ条件で出し分ける
		// （以前は「指名を使わない」も条件に加えていたが、指名を使うメニューでも貸切設定を
		// 利用できるようにする仕様変更で撤廃した）。
		const $exclusiveWhenBookedField = $(
			'#vkbm-exclusive-when-booked-field'
		);
		if ( $exclusiveWhenBookedField.length > 0 ) {
			// 1室1泊あたりのプランは部屋ごとに1組だけが泊まるため、欄を出さない（#831）。
			// 1ツアーあたりのメニューは貸し切り予約が自動で有効になるため、同じく欄を出さない（#1002）。
			$exclusiveWhenBookedField.prop(
				'hidden',
				hiddenMultiGuestDependentFields || isPerRoom || isPerBooking
			);
		}
		// 泊単位のプランでは予約者が選ぶ貸切の欄を出さない（#572）。
		const $exclusiveUserSelectableField = $(
			'#vkbm-exclusive-user-selectable-field'
		);
		if ( $exclusiveUserSelectableField.length > 0 ) {
			$exclusiveUserSelectableField.prop(
				'hidden',
				hiddenMultiGuestDependentFields ||
					isNightUnitSelected() ||
					isPerBooking
			);
		}

		// 料金区分の行の表示・非表示が変わったタイミングで、基本料金のグレーアウト表示も
		// 再評価する（#514）。
		syncBasePriceOverride();
	}

	// 「ユーザーによる貸し切り指定を受け付ける」チェックと、第二段（貸し切り料金・適用外人数）の表示を連動させる。
	// チェック OFF のときは料金欄を隠し、OFF のまま入力 → 保存で削除され入力が消える事故を防ぐ。
	function syncExclusiveFeeFields() {
		const $checkbox = $( '#vkbm_service_menu_exclusive_user_selectable' );
		const $fields = $( '#vkbm-exclusive-fee-fields' );
		if ( $checkbox.length === 0 || $fields.length === 0 ) {
			return;
		}
		$fields.prop( 'hidden', ! $checkbox.prop( 'checked' ) );
	}

	// 「貸し切り予約」ONのときは「予約者による貸切指定」と、その配下の貸し切り料金・適用外人数の
	// 入力欄を操作不可（disabled）にする（#388）。両方ONで保存されると、予約者の指定有無に関わらず
	// 枠全体が貸切扱いになるのに、指定した予約者だけ貸し切り料金を負担する不整合が起きるため、
	// 管理画面の時点で片方しか選べないようにする。保存側（class-service-menu-editor.php）にも
	// 同じ排他のガードがあり、こちらはその事故を未然に防ぐための表示側の対策。
	// disabled にした input はフォーム送信されないため、保存側の削除処理と矛盾なく揃う。
	//
	// input の disabled だけではラベルの文言や貸切料金欄の見出し・単位（通貨記号／人）は通常色の
	// ままになり、どこまで無効化されているか一見して分からない。そのため、チェックボックスを囲む
	// ラベルと貸切料金欄のコンテナに .is-disabled を付け外しし、SCSS（admin-core.scss）側で
	// opacity を下げて見た目も揃える（.vkbm-button.is-disabled 等の既存パターンに合わせる）。
	function syncExclusiveWhenBookedExclusivity() {
		const $exclusiveWhenBooked = $(
			'#vkbm_service_menu_exclusive_when_booked'
		);
		const $userSelectable = $(
			'#vkbm_service_menu_exclusive_user_selectable'
		);
		const $userSelectableLabel = $(
			'.vkbm-exclusive-user-selectable-label'
		);
		const $feeFields = $( '#vkbm-exclusive-fee-fields' );
		if (
			$exclusiveWhenBooked.length === 0 ||
			$userSelectable.length === 0
		) {
			return;
		}
		const disable = $exclusiveWhenBooked.prop( 'checked' );
		$userSelectable.prop( 'disabled', disable );
		$( '#vkbm_service_menu_exclusive_fee_per_person' ).prop(
			'disabled',
			disable
		);
		$( '#vkbm_service_menu_exclusive_fee_exempt_guests' ).prop(
			'disabled',
			disable
		);
		$userSelectableLabel.toggleClass( 'is-disabled', disable );
		$feeFields.toggleClass( 'is-disabled', disable );
	}

	$( document ).on(
		'change',
		'#vkbm_service_menu_allow_multiple_guests',
		syncMultipleGuestsDependentFields
	);

	// 最大予約受付数の数値変更にも連動させる（保存・再読込なしで切り替わる）。
	// input は手入力・スピナー双方を拾い、change は確定時の保険として両方を購読する。
	$( document ).on(
		'input change',
		'#vkbm_service_menu_max_capacity',
		syncMultipleGuestsDependentFields
	);

	$( document ).on(
		'change',
		'#vkbm_service_menu_exclusive_user_selectable',
		syncExclusiveFeeFields
	);

	$( document ).on(
		'change',
		'#vkbm_service_menu_exclusive_when_booked',
		syncExclusiveWhenBookedExclusivity
	);

	// 「貸し切り予約」の切り替えで、最少人数欄のラベル・説明文も即時に切り替える（#968）。
	$( document ).on(
		'change',
		'#vkbm_service_menu_exclusive_when_booked',
		syncMinCapacityFieldCopy
	);

	// 「このメニューで指名を使う」チェックの切り替えに連動させる（#412 B-4）。
	$( document ).on(
		'change',
		'#vkbm_service_menu_use_nomination',
		syncNominationDependentFields
	);

	// 初期表示時にも現在のチェック状態へ揃える（PHP 側の初期 hidden と二重化しても無害）。
	// syncNominationDependentFields が内部で syncMultipleGuestsDependentFields も呼ぶため、
	// 単独の syncMultipleGuestsDependentFields 呼び出しは不要（チェックボックス自体が無い
	// 画面では syncNominationDependentFields は何もしないため、念のため両方呼んでおく）。
	$( syncNominationDependentFields );
	$( syncResourceSelectionField );
	$( syncResourceSelectionCopy );
	$( syncMultipleGuestsDependentFields );
	$( syncExclusiveFeeFields );
	$( syncExclusiveWhenBookedExclusivity );

	// ── 予約可能日：曜日指定／日付指定 ──────────────────────────────
	// プルダウンの選択に応じて、曜日指定・日付指定の詳細パネルを排他で出し分ける。
	// 非表示側の入力値は DOM に残して保持する（保存側で選択中の種別のみ有効化）。

	// テンプレート要素（<template>）の中身 HTML を取得する。
	function getTemplateHtml( id ) {
		const tpl = document.getElementById( id );
		if ( ! tpl ) {
			return '';
		}
		return ( tpl.innerHTML || '' ).trim();
	}

	// 曜日指定行の連番インデックス（同一送信内で name のキー衝突を避けるためだけに使う。
	// 保存側で array_values により振り直されるため、連続でなくてよい）。
	let weekdayRowIndex = $(
		'#vkbm-reservation-custom-weekday-rows'
	).children().length;
	let dateRowIndex = $( '#vkbm-reservation-custom-date-rows' ).children()
		.length;

	// 今日の日付を YYYY-MM-DD（ローカル）で返す。日付入力の min（過去日抑止）に使う。
	function todayStr() {
		const d = new Date();
		const mm = String( d.getMonth() + 1 ).padStart( 2, '0' );
		const dd = String( d.getDate() ).padStart( 2, '0' );
		return d.getFullYear() + '-' + mm + '-' + dd;
	}

	// 行内の最初の操作可能要素へフォーカスを移す（キーボード/SR 利用者の迷子防止）。
	function focusFirstField( $row ) {
		const $field = $row
			.find( 'select, input' )
			.filter( ':visible' )
			.first();
		if ( $field.length ) {
			$field.trigger( 'focus' );
		}
	}

	// 行削除後のフォーカス移動先を決めて移す。前行→次行→「追加」ボタンの順で探す。
	function focusAfterRemove( $row, $addButton ) {
		const $prev = $row.prev();
		const $next = $row.next();
		if ( $prev.length ) {
			focusFirstField( $prev );
		} else if ( $next.length ) {
			focusFirstField( $next );
		} else if ( $addButton && $addButton.length ) {
			$addButton.trigger( 'focus' );
		}
	}

	// 日付指定の1行に、過去日・start>end を UI 段階で防ぐ制約（min）を適用する。
	// 既存の入力値は縛らない（保存済みの値を無効表示にしないため、空欄のときだけ min=今日）。
	// 終了日は開始日以降（開始日未入力時は今日以降）に制限する。
	function syncDateRowConstraints( $row ) {
		const today = todayStr();
		const $single = $row.find(
			'.vkbm-reservation-custom-date-single-input'
		);
		const $start = $row.find( '.vkbm-reservation-custom-date-start' );
		const $end = $row.find( '.vkbm-reservation-custom-date-end' );

		if ( $single.length && ! $single.val() ) {
			$single.attr( 'min', today );
		}
		if ( $start.length && ! $start.val() ) {
			$start.attr( 'min', today );
		}
		if ( $end.length ) {
			$end.attr( 'min', $start.val() || today );
		}
	}

	// 曜日指定の行を1行追加する。$focus=true のとき新規行へフォーカスを移す。
	function addWeekdayRow( focus ) {
		const html = getTemplateHtml(
			'vkbm-reservation-custom-weekday-row-template'
		);
		if ( ! html ) {
			return;
		}
		const rowHtml = html.replace( /__INDEX__/g, String( weekdayRowIndex ) );
		weekdayRowIndex += 1;
		const $row = $( rowHtml );
		$( '#vkbm-reservation-custom-weekday-rows' ).append( $row );
		if ( focus ) {
			focusFirstField( $row );
		}
	}

	// 日付指定の行を1行追加する。$focus=true のとき新規行へフォーカスを移す。
	function addDateRow( focus ) {
		const html = getTemplateHtml(
			'vkbm-reservation-custom-date-row-template'
		);
		if ( ! html ) {
			return;
		}
		const rowHtml = html.replace( /__INDEX__/g, String( dateRowIndex ) );
		dateRowIndex += 1;
		const $row = $( rowHtml );
		$( '#vkbm-reservation-custom-date-rows' ).append( $row );
		syncDateRowConstraints( $row );
		if ( focus ) {
			focusFirstField( $row );
		}
	}

	// 選択中の種別に応じてパネルを出し分ける。表示するパネルが空なら最低1行用意する
	// （0件のまま保存すると「常に予約不可」になるのを避け、入力を促す）。
	// $focusOnAdd=true（ユーザー操作起点）のとき、自動追加した行へフォーカスを移す。
	function syncReservationDayPanels( focusOnAdd ) {
		const $select = $( '#vkbm_service_menu_reservation_day_type' );
		if ( $select.length === 0 ) {
			return;
		}
		const value = $select.val();
		const showWeekday = value === 'custom_weekday';
		const showDate = value === 'custom_date';

		$( '#vkbm-reservation-custom-weekday-panel' ).prop(
			'hidden',
			! showWeekday
		);
		$( '#vkbm-reservation-custom-date-panel' ).prop( 'hidden', ! showDate );

		if (
			showWeekday &&
			$( '#vkbm-reservation-custom-weekday-rows' ).children().length === 0
		) {
			addWeekdayRow( !! focusOnAdd );
		}
		if (
			showDate &&
			$( '#vkbm-reservation-custom-date-rows' ).children().length === 0
		) {
			addDateRow( !! focusOnAdd );
		}
	}

	// 種別変更はユーザー操作起点なので、自動追加した行へフォーカスを移す。
	$( document ).on(
		'change',
		'#vkbm_service_menu_reservation_day_type',
		function () {
			syncReservationDayPanels( true );
		}
	);

	$( document ).on(
		'click',
		'#vkbm-reservation-custom-weekday-add',
		function () {
			addWeekdayRow( true );
		}
	);

	$( document ).on(
		'click',
		'.vkbm-reservation-custom-weekday-remove',
		function () {
			const $row = $( this ).closest( 'tr' );
			const $addButton = $( '#vkbm-reservation-custom-weekday-add' );
			// 削除前に移動先を決めてから行を除去し、フォーカスを移す。
			focusAfterRemove( $row, $addButton );
			$row.remove();
		}
	);

	$( document ).on(
		'click',
		'#vkbm-reservation-custom-date-add',
		function () {
			addDateRow( true );
		}
	);

	$( document ).on(
		'click',
		'.vkbm-reservation-custom-date-remove',
		function () {
			const $row = $( this ).closest(
				'.vkbm-reservation-custom-date-row'
			);
			const $addButton = $( '#vkbm-reservation-custom-date-add' );
			focusAfterRemove( $row, $addButton );
			$row.remove();
		}
	);

	// 日付指定の行の「単日／期間」切替に応じて、対応する入力欄を出し分ける。
	$( document ).on(
		'change',
		'.vkbm-reservation-custom-date-type',
		function () {
			const $row = $( this ).closest(
				'.vkbm-reservation-custom-date-row'
			);
			const isRange = this.value === 'range';
			$row.find( '.vkbm-reservation-custom-date-single' ).prop(
				'hidden',
				isRange
			);
			$row.find( '.vkbm-reservation-custom-date-range' ).prop(
				'hidden',
				! isRange
			);
		}
	);

	// 開始日の変更に応じて、終了日の min を開始日以降へ動的連動させる（start>end を UI で防ぐ）。
	$( document ).on(
		'change input',
		'.vkbm-reservation-custom-date-start',
		function () {
			syncDateRowConstraints(
				$( this ).closest( '.vkbm-reservation-custom-date-row' )
			);
		}
	);

	// 初期表示時に現在の選択へ揃える（初期化なのでフォーカスは移さない）。
	$( function () {
		syncReservationDayPanels( false );
		// 既存の日付行にも min 制約を適用する。
		$( '.vkbm-reservation-custom-date-row' ).each( function () {
			syncDateRowConstraints( $( this ) );
		} );
	} );

	// ---------------------------------------------------------------------
	// 担当できるリソース（#485）
	// 「すべて」「選ぶ」のラジオに連動して個別チェックリストの表示を切り替え、
	// 「選ぶ」かつチェック0件のときだけ role="status" 領域へ案内文を入れる。
	// PHP（class-service-menu-editor.php の render_staff_meta_box）の初期描画と同じ判定。
	// ---------------------------------------------------------------------

	// 「すべてのリソースが担当できる」ラジオが選ばれているかを返す。
	// ラジオ自体が無い（無料版など、メタボックス非表示）場合は false。
	function isAllStaffAssigned() {
		const $all = $( '#vkbm-service-menu-staff-all' );
		return $all.length > 0 && $all.prop( 'checked' );
	}

	// 案内文（role="status"）を現在の状態に合わせて更新する。フォーカスは動かさない。
	function syncStaffUnselectedNotice() {
		const $status = $( '#vkbm-service-menu-staff-status' );
		if ( $status.length === 0 ) {
			return;
		}
		const $checkboxes = $( '.vkbm-service-menu-staff__checkbox' );
		const checkedCount = $checkboxes.filter( ':checked' ).length;
		// リソースが1件も無い（チェックボックス自体が無い）ときは「チェックを入れる」が実行できないため
		// 案内を出さない（PHP 側の $show_unselected_notice と同じ条件）。
		const showNotice =
			! isAllStaffAssigned() &&
			$checkboxes.length > 0 &&
			checkedCount === 0;
		const notice =
			window.vkbmServiceMenuEditor &&
			window.vkbmServiceMenuEditor.i18n &&
			window.vkbmServiceMenuEditor.i18n.staffUnselectedNotice
				? window.vkbmServiceMenuEditor.i18n.staffUnselectedNotice
				: '';
		// 文言が変わらないときは書き換えない（スクリーンリーダーへの不要な再通知を避ける）。
		const nextText = showNotice ? notice : '';
		if ( $status.text() !== nextText ) {
			$status.text( nextText );
		}
	}

	// ラジオの選択に合わせて個別チェックリストを hidden で出し分ける
	// （disabled の灰色表示にはしない。チェック済みと未チェックが灰色で混在すると
	// 「すべてのはずなのに一部外れている」と読まれるため）。
	function syncStaffAssignmentFields() {
		const $list = $( '#vkbm-service-menu-staff-list' );
		if ( $list.length === 0 ) {
			return;
		}
		$list.prop( 'hidden', isAllStaffAssigned() );
		syncStaffUnselectedNotice();
	}

	$( document ).on(
		'change',
		'input[name="vkbm_service_menu[staff_all]"], .vkbm-service-menu-staff__checkbox',
		syncStaffAssignmentFields
	);

	// 初期表示時にも現在の選択へ揃える（PHP 側の初期 hidden・案内文と二重化しても無害）。
	$( syncStaffAssignmentFields );

	// 「選ぶ」でチェックが0件かを返す（#1144）。ラジオが無い（無料版など）ときは false。
	function isStaffSelectionEmpty() {
		const $choose = $( '#vkbm-service-menu-staff-choose' );
		return (
			$choose.length > 0 &&
			$choose.prop( 'checked' ) &&
			$( '.vkbm-service-menu-staff__checkbox:checked' ).length === 0
		);
	}

	// ブロックエディタで「選ぶ」かつチェック0件のまま保存しようとしたら、保存を止めて案内する（#1144）。
	// editor.preSavePost で例外を投げると、投稿もメタボックスも保存されず、
	// エディタ上部に「更新に失敗しました。」に続けて案内文のエラー通知が出る。
	// 自動保存（下書きの自動保存・プレビュー）は止めない（操作していないのにエラーが出ないように）。
	if ( window.wp && window.wp.hooks && window.wp.hooks.addFilter ) {
		window.wp.hooks.addFilter(
			'editor.preSavePost',
			'vk-booking-manager/service-menu-staff-selection',
			function ( edits, options ) {
				// プレビューは isAutosave なし・isPreview のみで来る経路（下書きのプレビュー）もあるため両方で判定する。
				if ( options && ( options.isAutosave || options.isPreview ) ) {
					return edits;
				}
				if ( isStaffSelectionEmpty() ) {
					throw new Error( i18n.staffUnselectedNotice || '' );
				}
				return edits;
			}
		);
	}

	// 予約の単位（時間枠／泊）に合わせて行を hidden で出し分ける（#570）。
	// 値は DOM に残すため、切り替えても入力は消えず、保存時にもそのまま送られる。
	function syncBookingUnitFields() {
		const $radios = $( 'input[name="vkbm_service_menu[booking_unit]"]' );
		if ( $radios.length === 0 ) {
			return;
		}
		const isNight = $radios.filter( ':checked' ).val() === 'night';
		$( '.vkbm-booking-unit-slot-only' ).prop( 'hidden', isNight );
		$( '.vkbm-booking-unit-night-only' ).prop( 'hidden', ! isNight );
		syncNightPriceUnitFields();
	}

	// 「予約枠の定員」のラベルと説明文を、1室1泊あたりのときは「1室の最大人数」用に、それ以外は元の文言に切り替える（#831）。
	// 元の文言は指名の有無で異なるため、最少催行人数の欄（syncMinCapacityFieldCopy）と同じく、現在の指名の状態から組み立てる。
	function syncMaxCapacityCopy( isPerRoom ) {
		const $label = $( '#vkbm-max-capacity-label' );
		const $description = $( '#vkbm-max-capacity-description' );
		if ( $label.length === 0 || $description.length === 0 ) {
			return;
		}

		let labelText = i18n.maxCapacityDefaultLabel;
		let lines = [
			i18n.maxCapacityDefaultDescription1,
			i18n.maxCapacityDefaultDescription2,
		];
		if ( isPerBookingSelected() ) {
			// 1ツアーあたりは「1ツアーの最大人数」の表記にする（#1002）。
			labelText = i18n.maxCapacityPerTourLabel;
			lines = [
				i18n.maxCapacityPerTourDescription1,
				i18n.maxCapacityPerTourDescription2,
				isExtraGuestFeeSelected()
					? i18n.maxCapacityPerTourExtraGuestNote
					: i18n.maxCapacityPerTourDescription3,
			];
		} else if ( isPerRoom ) {
			labelText = i18n.maxCapacityPerRoomLabel;
			lines = [
				i18n.maxCapacityPerRoomDescription1,
				i18n.maxCapacityPerRoomDescription2,
				isExtraGuestFeeSelected()
					? i18n.maxCapacityExtraGuestNote
					: i18n.maxCapacityPerRoomDescription3,
			];
		} else if ( isMinGuestsCopyApplied() ) {
			lines = isNightPlanSelected()
				? [ i18n.maxCapacityNightDescription1 ]
				: [
						i18n.maxCapacityNominationDescription1,
						i18n.maxCapacityNominationDescription2,
				  ];
		}
		lines.push( i18n.maxCapacityDefaultNote );

		if ( labelText ) {
			$label.text( labelText );
		}
		$description.empty();
		lines.forEach( function ( line, index ) {
			if ( ! line ) {
				return;
			}
			if ( index > 0 ) {
				$description.append( '<br>' );
			}
			$description.append( document.createTextNode( line ) );
		} );
	}

	// 泊単位の料金の単位（1名1泊あたり／1室1泊あたり）に合わせて、単位表記・料金区分の列見出し・
	// 複数人一括予約の説明文を切り替え、料金区分と基本料金の表示も再評価する（#572）。
	function syncNightPriceUnitFields() {
		const isNight = isNightUnitSelected();
		const isPerRoom = isPerRoomNightSelected();

		const $suffix = $( '#' + BASE_PRICE_UNIT_ID );
		if ( $suffix.length > 0 && i18n.nightPriceUnitPerGuest ) {
			$suffix.text(
				isPerRoom
					? i18n.nightPriceUnitPerRoom
					: i18n.nightPriceUnitPerGuest
			);
		}

		// 1室1泊あたりで追加料金を使うときだけ、追加料金のチェックと基本料金に含まれる人数の欄を出す（#934）。
		const isNightExtraGuestFee = isNightExtraGuestFeeSelected();
		$( '#vkbm-night-extra-guest-fields' ).prop( 'hidden', ! isPerRoom );
		$( '#vkbm-night-included-guests-field' ).prop(
			'hidden',
			! isNightExtraGuestFee
		);
		// 1ツアーあたりも同じく、追加料金を使うときだけ基本料金に含まれる人数の欄を出す（#1003）。
		const isTourExtraGuestFee = isTourExtraGuestFeeSelected();
		$( '#vkbm-extra-guest-fields' ).prop(
			'hidden',
			! isPerBookingSelected()
		);
		$( '#vkbm-included-guests-field' ).prop(
			'hidden',
			! isTourExtraGuestFee
		);
		// 料金区分の説明文は、追加料金を使わない・1室1泊あたりの追加料金・1ツアーあたりの追加料金の3通りで切り替える。
		$( '.vkbm-price-tiers-description-default' ).prop(
			'hidden',
			isNightExtraGuestFee || isTourExtraGuestFee
		);
		$( '.vkbm-price-tiers-description-extra-guest' ).prop(
			'hidden',
			! isNightExtraGuestFee
		);
		$( '.vkbm-price-tiers-description-extra-guest-tour' ).prop(
			'hidden',
			! isTourExtraGuestFee
		);

		const $head = $( '.vkbm-price-tier-head-price' );
		if ( $head.length > 0 && i18n.priceHeadDefault ) {
			let headText = isNight
				? i18n.priceHeadNight
				: i18n.priceHeadDefault;
			if ( isNightExtraGuestFee && i18n.priceHeadExtraGuest ) {
				headText = i18n.priceHeadExtraGuest;
			}
			if ( isTourExtraGuestFee && i18n.priceHeadExtraGuestPerTour ) {
				headText = i18n.priceHeadExtraGuestPerTour;
			}
			$head.text( headText );
		}

		const $note = $( '#vkbm-multiple-guests-price-note' );
		if ( $note.length > 0 && i18n.multipleGuestsPriceNoteDefault ) {
			$note.text(
				isPerRoom || isPerBookingSelected()
					? i18n.multipleGuestsPriceNotePerRoom
					: i18n.multipleGuestsPriceNoteDefault
			);
		}

		syncMultipleGuestsDependentFields();
	}

	// 料金の単位（1名あたり／1ツアーあたり）に合わせて、基本料金の後ろの単位表記を切り替え、連動する欄の表示も再評価する（#1002）。
	function syncPriceUnitFields() {
		const $suffix = $( '#' + BASE_PRICE_SLOT_UNIT_ID );
		if ( $suffix.length > 0 && i18n.priceUnitSuffixPerGuest ) {
			$suffix.text(
				isPerBookingSelected()
					? i18n.priceUnitSuffixPerBooking
					: i18n.priceUnitSuffixPerGuest
			);
		}

		// 複数人一括予約の説明文・最大人数のラベル・貸し切り関連の欄・料金区分・基本料金のグレーアウトをまとめて更新する。
		syncNightPriceUnitFields();
	}

	$( document ).on(
		'change',
		'input[name="vkbm_service_menu[booking_unit]"]',
		function () {
			syncBookingUnitFields();
			syncHidePriceFields();
			syncResourceSelectionField();
			syncResourceSelectionCopy();
			syncMultipleGuestsDependentFields();
		}
	);
	// 料金を隠す間も値を送信できるよう、入力欄は readonly と見た目のグレー表示を使う。
	function syncHidePriceFields() {
		const night = isNightUnitSelected();
		const $checkbox = $( '#vkbm-hide-price' );
		$(
			'#vkbm-hide-price-control, #vkbm-hide-price-description, #vkbm-hide-price-fees'
		).prop( 'hidden', night );
		$checkbox.prop( 'disabled', night );
		const hidden = ! night && $checkbox.prop( 'checked' );
		$( '#vkbm-hide-price-editing' ).prop( 'hidden', ! hidden );
		$(
			'#vkbm-price-tiers-field input[type="number"], #vkbm-price-tiers-field input[type="text"], input[name="vkbm_service_menu[exclusive_fee_per_person]"], input[name="vkbm_service_menu[exclusive_fee_exempt_guests]"]'
		)
			.prop( 'readonly', hidden )
			.toggleClass( 'vkbm-price-hidden-readonly', hidden )
			.each( function () {
				const $input = $( this );
				const descriptions = ( $input.attr( 'aria-describedby' ) || '' )
					.split( /\s+/ )
					.filter(
						( id ) =>
							id &&
							id !== 'vkbm-hide-price-fees' &&
							id !== 'vkbm-hide-price-editing'
					);
				if ( hidden ) {
					descriptions.push( 'vkbm-hide-price-editing' );
				}
				$input.attr(
					'aria-describedby',
					descriptions.join( ' ' ) || null
				);
			} );
		$( '#vkbm-price-tier-add, .vkbm-price-tier-remove' ).prop(
			'disabled',
			hidden
		);
		const $nominationFee = $(
			'input[name="vkbm_service_menu[disable_nomination_fee]"]'
		);
		const nominationDescriptions = (
			$nominationFee.attr( 'aria-describedby' ) || ''
		)
			.split( /\s+/ )
			.filter(
				( id ) =>
					id &&
					id !== 'vkbm-hide-price-fees' &&
					id !== 'vkbm-hide-price-editing'
			);
		if ( hidden ) {
			nominationDescriptions.push( 'vkbm-hide-price-editing' );
		}
		$nominationFee
			.attr( 'aria-disabled', hidden ? 'true' : null )
			.attr(
				'aria-describedby',
				nominationDescriptions.join( ' ' ) || null
			)
			.closest( 'label' )
			.toggleClass( 'vkbm-price-hidden-readonly', hidden );
		syncBasePriceOverride();
	}
	$( document ).on(
		'click',
		'input[name="vkbm_service_menu[disable_nomination_fee]"]',
		function ( event ) {
			if ( $( this ).attr( 'aria-disabled' ) === 'true' ) {
				event.preventDefault();
			}
		}
	);
	$( document ).on( 'change', '#vkbm-hide-price', syncHidePriceFields );
	$( syncHidePriceFields );
	$( document ).on(
		'change',
		'input[name="vkbm_service_menu[night_price_unit]"], #vkbm_service_menu_night_extra_guest_enabled, #vkbm_service_menu_extra_guest_enabled',
		syncNightPriceUnitFields
	);
	$( document ).on(
		'change',
		'input[name="vkbm_service_menu[price_unit]"]',
		syncPriceUnitFields
	);
	$( syncBookingUnitFields );
	$( syncPriceUnitFields );

	// 提供期間: 終了日の最小値を開始日に連動させ、開始日が終了日より後のときはエラー文を出す。
	// 終了日が今日より前のときは、終了済みの案内を出す。
	function syncServicePeriod() {
		const $start = $( '#vkbm_service_menu_service_period_start' );
		const $end = $( '#vkbm_service_menu_service_period_end' );
		if ( $start.length === 0 || $end.length === 0 ) {
			return;
		}

		const start = String( $start.val() || '' );
		const end = String( $end.val() || '' );
		const today =
			window.vkbmServiceMenuEditor &&
			window.vkbmServiceMenuEditor.servicePeriodToday
				? String( window.vkbmServiceMenuEditor.servicePeriodToday )
				: '';
		const isNight =
			$(
				'input[name="vkbm_service_menu[booking_unit]"]:checked'
			).val() === 'night';
		const isSingle =
			! isNight &&
			$(
				'input[name="vkbm_service_menu[service_period_mode]"]:checked'
			).val() === 'single';
		$( '#vkbm-service-period-mode' ).prop( 'hidden', isNight );
		$( '#vkbm-service-period-range-help' ).prop( 'hidden', isSingle );
		$( '.vkbm-service-period-end-group' ).prop( 'hidden', isSingle );
		const hasEndDate = ( isSingle ? start : end ) !== '';
		$( '#vkbm-keep-ended-in-list-field' ).prop( 'hidden', ! hasEndDate );
		// 単日の日付が空なら期間保存が見送られるため、チェック値は送信する。
		$( '#vkbm-keep-ended-in-list' ).prop(
			'disabled',
			! isSingle && ! hasEndDate
		);
		const keepEnded = $( '#vkbm-keep-ended-in-list' ).prop( 'checked' );
		$( '#vkbm-service-period-ended-default' ).prop( 'hidden', keepEnded );
		$( '#vkbm-service-period-ended-kept' ).prop( 'hidden', ! keepEnded );
		$(
			'#vkbm-service-period-single-help, #vkbm-reservation-day-field'
		).each( function () {
			$( this ).prop(
				'hidden',
				this.id === 'vkbm-reservation-day-field' ? isSingle : ! isSingle
			);
		} );
		$start.attr(
			'aria-label',
			isSingle
				? $start.data( 'single-label' )
				: $start.data( 'range-label' )
		);
		const isReversed =
			! isSingle && start !== '' && end !== '' && start > end;

		if ( ! isSingle && start !== '' ) {
			$end.attr( 'min', start );
		} else {
			$end.removeAttr( 'min' );
		}

		$( '#vkbm-service-period-error' ).prop( 'hidden', ! isReversed );
		if ( isReversed ) {
			$start.add( $end ).attr( {
				'aria-invalid': 'true',
				'aria-describedby': 'vkbm-service-period-error',
			} );
		} else {
			$start.add( $end ).removeAttr( 'aria-invalid aria-describedby' );
		}

		$( '#vkbm-service-period-ended-label' ).text(
			isSingle
				? $( '#vkbm-service-period-ended' ).data( 'single-text' )
				: $( '#vkbm-service-period-ended' ).data( 'range-text' )
		);
		$( '#vkbm-service-period-ended' ).prop(
			'hidden',
			! (
				( isSingle ? start : end ) !== '' &&
				today !== '' &&
				( isSingle ? start : end ) < today
			)
		);
	}

	$( document ).on(
		'input change',
		'#vkbm_service_menu_service_period_start, #vkbm_service_menu_service_period_end, #vkbm-keep-ended-in-list, input[name="vkbm_service_menu[service_period_mode]"], input[name="vkbm_service_menu[booking_unit]"]',
		syncServicePeriod
	);
	$( syncServicePeriod );

	// 「時」で「設定しない」（空の値）を選んでいる間は、対応する「分」を無効にする（#1125 最終チェックイン時刻）。
	// 無効にした「分」は送信されないため、保存側は「時」の空の値だけで未設定と判定する。
	function syncUnsetTimeMinute( hourSelect ) {
		const $hour = $( hourSelect );
		$( $hour.data( 'vkbm-minute-target' ) ).prop(
			'disabled',
			$hour.val() === ''
		);
	}

	$( document ).on( 'change', 'select[data-vkbm-minute-target]', function () {
		syncUnsetTimeMinute( this );
	} );
	$( function () {
		$( 'select[data-vkbm-minute-target]' ).each( function () {
			syncUnsetTimeMinute( this );
		} );
	} );
} )( jQuery );
