/**
 * 電話欄に発信先として使える数字が含まれるかを判定する。
 * 数字のない文字列を電話番号ありと扱うと、空の tel: リンクができる。
 *
 * @param {string} providerPhone 事業者の電話欄。
 * @return {boolean} 数字を含む場合は true。
 */
export const hasProviderPhoneNumber = ( providerPhone ) =>
	/\d/.test( providerPhone );
