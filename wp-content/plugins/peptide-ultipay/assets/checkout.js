/* 托管收银台：结账和跳转都由 WooCommerce 原生流程负责，这里只负责展示。 */
(() => {
	'use strict';
	const registry = window.wc?.wcBlocksRegistry;
	const settings = window.wc?.wcSettings;
	const element = window.wp?.element;
	if (!registry?.registerPaymentMethod || !settings?.getPaymentMethodData || !element?.createElement) return;

	const name = 'vc_ultipay';
	const data = settings.getPaymentMethodData(name, null);
	if (!data || typeof data.title !== 'string' || !data.title.trim() || typeof data.description !== 'string') return;

	const content = element.createElement('div', null,
		data.description ? element.createElement('p', null, data.description) : null);

	// 名称后面的卡组织图标：只收本插件自己给的那几个，排法和店铺原来的刷卡付款方式一样。
	const allowed = new Set(['american_express', 'mastercard', 'visa', 'discover']);
	const seen = new Set();
	const icons = Array.isArray(data.payment_icons) ? data.payment_icons.filter((icon) => {
		if (!icon || !allowed.has(icon.id) || seen.has(icon.id) || typeof icon.label !== 'string' || typeof icon.url !== 'string') return false;
		seen.add(icon.id);
		return true;
	}) : [];
	const label = element.createElement('span', {
		style: { display: 'inline-flex', flexWrap: 'wrap', alignItems: 'center', gap: '8px' },
	}, element.createElement('span', null, data.title), icons.length ? element.createElement('span', {
		role: 'img', 'aria-label': icons.map((icon) => icon.label).join(', '),
		style: { display: 'inline-flex', flexWrap: 'wrap', alignItems: 'center', gap: '6px' },
	}, icons.map((icon) => element.createElement('img', {
		key: icon.id, src: icon.url, alt: '', width: 48, height: 30,
		style: { display: 'block', width: '48px', height: '30px', margin: 0 },
	}))) : null);

	registry.registerPaymentMethod({
		name,
		label,
		content,
		edit: element.createElement('p', null, data.description),
		canMakePayment: () => true,
		ariaLabel: data.title,
		supports: { features: ['products'] },
	});
})();
