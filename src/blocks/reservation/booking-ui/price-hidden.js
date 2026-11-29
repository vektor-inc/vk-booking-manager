/**
 * REST の料金非表示フラグを予約画面で判定する。
 *
 * @param {Object|null} menu 選択中のメニュー。
 * @return {boolean} 料金を表示しない場合に true。
 */
export const isMenuPriceHidden = ( menu ) => menu?.price_hidden === true;
