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

	registry.registerPaymentMethod({
		name,
		label: element.createElement('span', null, data.title),
		content,
		edit: element.createElement('p', null, data.description),
		canMakePayment: () => true,
		ariaLabel: data.title,
		supports: { features: ['products'] },
	});
})();
