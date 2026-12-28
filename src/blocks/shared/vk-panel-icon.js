/**
 * 本体のブロックに足した設定パネルの見出しに付ける VK マーク。
 *
 * PanelBody の icon に渡す。VK Blocks の設定パネルと並んだときにそろうよう、
 * 形と寸法を VK Blocks の VkPanelIcon に合わせている。
 *
 * @param {Object}  props          コンポーネントの props。
 * @param {boolean} props.isActive 設定が入っているか。true なら背景を黒くする。
 * @return {JSX.Element} VK マーク。
 */
export const VkPanelIcon = ( { isActive = false } ) => (
	<svg
		className={ `vkbm-panel-icon${ isActive ? ' is-active' : '' }` }
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 25 24"
		width="24"
		height="24"
		aria-hidden="true"
		focusable="false"
	>
		<path
			fill="currentColor"
			d="M20.3 6.6h-4.8c-.1 0-.1 0-.1.1l-.4 1c0 .1 0 .2.1.2h1.8c.1 0 .2.2.1.3l-2.9 3.2 1.5 4.9c0 .1 0 .2-.1.2H14c-.1 0-.1 0-.1-.1l-.8-2.5c0-.2-.2-.2-.3 0l-.6 1.8v.1l.6 2.2c0 .1.1.1.1.1h4.8c.1 0 .2-.1.1-.2L16 11.6v-.2l4.4-4.6c.2 0 .1-.2-.1-.2z"
		/>
		<path
			fill="#d8141c"
			d="M14.7 4h-2.9c-.1 0-.1 0-.1.1l-.4 1c0 .1 0 .2.1.2h1.2c.1 0 .2.1.1.2l-3.4 9.8c-.1.1-.2.1-.3 0l-2.4-7c0-.1 0-.2.1-.2H8c.1 0 .1 0 .1.1l.9 2.6c.1.1.2.1.3 0l1.4-4c0-.1 0-.2-.1-.2H4.7c-.1 0-.2.1-.1.2l4.5 13.1c.1.1.2.1.3 0l5.5-15.7c0-.1-.1-.2-.2-.2z"
		/>
	</svg>
);
