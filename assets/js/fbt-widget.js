/**
 * FBT (Frequently Bought Together) widget — hook-mode behaviour.
 *
 * Binds to the markup produced by FBT_Renderer:
 *   - recomputes the "extras" and grand-total rows on checkbox change
 *     (server-rendered numbers stay correct without a round-trip), and
 *   - drives the standalone "Add selected to cart" button through the
 *     `storedash_fbt_add_bundle` admin-ajax action.
 *
 * The initialisation guard (`_storedashFBTInitialized`) is deliberately the
 * SAME flag the storedash-essentials fbt-widget.js sets: if both plugins are
 * active and both scripts load on a page, whichever runs first owns the
 * container and the second is a no-op — never a double-binding.
 *
 * Price formatting: the server is the source of truth. FBT_Placement localizes
 * WooCommerce's real format as `storedashFbt.price` (decimals, separators,
 * symbol, symbol position), so recomputed totals read exactly like the
 * wc_price() output they replace. The essentials-style global
 * (accounting.js + woocommerce_price_format) is only a fallback for a page
 * that carries no `price` data.
 */

(function () {
	'use strict';

	var config = window.storedashFbt || {};

	/**
	 * Round to `precision` decimals the way PHP's number_format() does (half
	 * up on the decimal value), e.g. 1.005 -> "1.01" where toFixed gives "1.00".
	 */
	function toFixedHalfUp(amount, precision) {
		var rounded = Number(Math.round(Number(amount + 'e' + precision)) + 'e-' + precision);

		return (isFinite(rounded) ? rounded : amount).toFixed(precision);
	}

	function formatPrice(amount) {
		var own = config.price || null;
		var fmt = own || (typeof woocommerce_price_format !== 'undefined' ? woocommerce_price_format : null);

		if (!own && typeof accounting !== 'undefined' && fmt) {
			try {
				return accounting.formatMoney(amount, {
					symbol: fmt.currency_symbol || '',
					decimal: fmt.decimal_separator || '.',
					thousand: fmt.thousand_separator || ',',
					precision: parseInt(fmt.decimals, 10) || 0,
					format: fmt.price_format || '%v %s'
				});
			} catch (e) {
				/* fall through to manual formatting */
			}
		}

		var precision = fmt && fmt.decimals !== undefined ? parseInt(fmt.decimals, 10) || 0 : 0;
		// An empty thousand separator is a real store setting: keep it empty.
		var thousandSep = fmt && typeof fmt.thousand_separator === 'string' ? fmt.thousand_separator : ',';
		var decimalSep = (fmt && fmt.decimal_separator) || '.';
		var symbol = (fmt && fmt.currency_symbol) || '';
		var pattern = (fmt && fmt.price_format) || '%v %s';

		var parts = toFixedHalfUp(amount, precision).split('.');
		parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousandSep);
		var formatted = parts.length > 1 ? parts[0] + decimalSep + parts[1] : parts[0];

		// Function replacers: a "$" in the symbol must never be read as a
		// replacement pattern.
		return pattern
			.replace('%v', function () {
				return formatted;
			})
			.replace('%s', function () {
				return symbol;
			})
			.trim();
	}

	function FBTWidget(element) {
		if (!element) return;

		this.element = element;
		this.productId = parseInt(element.dataset.productId, 10) || 0;
		this.productType = element.dataset.productType || '';
		this.discount = parseFloat(element.dataset.discount) || 0;

		element._fbtWidgetInstance = this;

		this.bindEvents();

		// The server already rendered the totals with wc_price() for the
		// checkboxes as it printed them. Only recompute when the browser
		// restored a different selection (reload, back/forward).
		if (!this.isServerSelection()) {
			this.updateTotal();
		}
	}

	/**
	 * Whether every checkbox still has the state the server rendered it with.
	 */
	FBTWidget.prototype.isServerSelection = function () {
		var checkboxes = this.element.querySelectorAll('.storedash-fbt-checkbox');

		for (var i = 0; i < checkboxes.length; i++) {
			if (checkboxes[i].checked !== checkboxes[i].defaultChecked) {
				return false;
			}
		}

		return true;
	};

	FBTWidget.prototype.bindEvents = function () {
		var self = this;

		this.element.addEventListener('change', function (e) {
			if (e.target.classList.contains('storedash-fbt-checkbox')) {
				self.updateTotal();
			}
		});

		var button = this.element.querySelector('.storedash-fbt-add-button');
		if (button) {
			button.addEventListener('click', function () {
				self.addToCart(button);
			});
		}
	};

	/**
	 * Selected companions as [{ id, qty }] — variation id when present.
	 * Public API, same contract as the essentials widget's
	 * getSelectedProducts(): the essentials Add-to-Cart widget calls it when
	 * it owns the container.
	 */
	FBTWidget.prototype.getSelectedProducts = function () {
		var selected = [];

		this.element
			.querySelectorAll('.storedash-fbt-checkbox:checked')
			.forEach(function (checkbox) {
				var item = checkbox.closest('.storedash-fbt-compact-item');
				if (!item) return;

				var variationId = parseInt(item.dataset.variationId, 10) || 0;
				var productId = parseInt(item.dataset.productId, 10) || 0;

				selected.push({
					productId: variationId > 0 ? variationId : productId,
					quantity: parseInt(item.dataset.quantity, 10) || 1
				});
			});

		return selected;
	};

	FBTWidget.prototype.getDiscount = function () {
		return this.discount;
	};

	/**
	 * A variable main product can only be added as one of its variations.
	 */
	FBTWidget.prototype.isVariableProduct = function () {
		return this.productType === 'variable' || this.productType === 'variable-subscription';
	};

	/**
	 * The variation the shopper chose in the product's own WooCommerce
	 * variations form, as { id, attributes } — or null when none is chosen
	 * (or the page has no such form). Read at click time from the fields
	 * WooCommerce itself submits: `variation_id` and every `attribute_*`.
	 */
	FBTWidget.prototype.getChosenVariation = function () {
		var forms = document.querySelectorAll('form.variations_form');

		for (var i = 0; i < forms.length; i++) {
			var form = forms[i];
			if (parseInt(form.getAttribute('data-product_id'), 10) !== this.productId) continue;

			var idInput = form.querySelector('input[name="variation_id"]');
			var variationId = idInput ? parseInt(idInput.value, 10) || 0 : 0;
			if (variationId <= 0) continue;

			var attributes = {};
			var fields = form.querySelectorAll('[name^="attribute_"]');
			for (var j = 0; j < fields.length; j++) {
				var field = fields[j];
				// Swatch plugins use radios: only the picked one counts.
				if ((field.type === 'radio' || field.type === 'checkbox') && !field.checked) continue;
				attributes[field.name] = field.value;
			}

			return { id: variationId, attributes: attributes };
		}

		return null;
	};

	FBTWidget.prototype.updateTotal = function () {
		var itemsTotalEl = this.element.querySelector('.storedash-fbt-items-total');
		var grandTotalEl = this.element.querySelector('.storedash-fbt-total-price');

		if (!itemsTotalEl && !grandTotalEl) return;

		var mainPrice = grandTotalEl ? parseFloat(grandTotalEl.dataset.mainPrice) || 0 : 0;
		var multiplier = this.discount > 0 ? (100 - this.discount) / 100 : 1;
		var itemsTotal = 0;

		this.element
			.querySelectorAll('.storedash-fbt-checkbox:checked')
			.forEach(function (checkbox) {
				var item = checkbox.closest('.storedash-fbt-compact-item');
				if (item) {
					itemsTotal += parseFloat(item.dataset.price) || 0;
				}
			});

		var itemsDiscounted = itemsTotal * multiplier;
		var hasItems = itemsTotal > 0.009;

		if (itemsTotalEl) {
			if (this.discount > 0 && hasItems) {
				// DOM nodes, not innerHTML: the formatted price carries the
				// store's currency symbol and must only ever be text.
				var original = document.createElement('del');
				original.textContent = formatPrice(itemsTotal);

				itemsTotalEl.textContent = '';
				itemsTotalEl.appendChild(original);
				itemsTotalEl.appendChild(document.createTextNode(' ' + formatPrice(itemsDiscounted)));
			} else {
				itemsTotalEl.textContent = formatPrice(itemsTotal);
			}

			var itemsRow = this.element.querySelector('.storedash-fbt-items-total-row');
			if (itemsRow) itemsRow.classList.toggle('storedash-fbt-hidden', !hasItems);
		}

		if (grandTotalEl) {
			grandTotalEl.textContent = formatPrice(mainPrice + itemsDiscounted);

			var totalRow = this.element.querySelector('.storedash-fbt-total');
			if (totalRow) totalRow.classList.toggle('storedash-fbt-hidden', !hasItems);
		}
	};

	FBTWidget.prototype.addToCart = function (button) {
		var self = this;
		var messageEl = this.element.querySelector('.storedash-fbt-message');

		var items = this.getSelectedProducts().map(function (item) {
			return { id: item.productId, qty: item.quantity };
		});

		// Variable main product: without a chosen variation there is nothing
		// valid to add — say so instead of sending the bare parent id.
		var variation = null;
		if (this.isVariableProduct()) {
			variation = this.getChosenVariation();
			if (!variation) {
				var chooseOptions =
					(config.strings && config.strings.choose_options) ||
					'Please choose product options before adding to cart.';
				this.showMessage(messageEl, chooseOptions, false);
				return;
			}
		}

		button.disabled = true;
		button.textContent = button.dataset.addingLabel || button.dataset.label || '…';
		if (messageEl) messageEl.style.display = 'none';

		var body = new URLSearchParams();
		body.set('action', 'storedash_fbt_add_bundle');
		body.set('nonce', config.nonce || '');
		body.set('product_id', String(this.productId));
		if (variation) {
			body.set('variation_id', String(variation.id));
			body.set('variation', JSON.stringify(variation.attributes));
		}
		body.set('items', JSON.stringify(items));

		var ajaxUrl = config.ajax_url || '/wp-admin/admin-ajax.php';

		function post() {
			return fetch(ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			});
		}

		post()
			.then(function (response) {
				if (response.status !== 403) return response;

				// A full-page cache served a nonce past its lifetime. Fetch a
				// live one and retry once; the cached HTML can be any age.
				return fetch(ajaxUrl + '?action=storedash_fbt_refresh', { credentials: 'same-origin' })
					.then(function (res) {
						return res.ok ? res.json() : null;
					})
					.then(function (json) {
						if (!json || !json.success || !json.data || !json.data.nonce) return response;
						config.nonce = json.data.nonce;
						body.set('nonce', config.nonce);
						return post();
					})
					.catch(function () {
						return response;
					});
			})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error((json && json.data && json.data.message) || '');
				}

				// The main product is in the cart, but the cart refused some
				// ticked extras (sold out meanwhile, a store rule…): say so
				// instead of "Added to cart".
				var failed = json.data && json.data.failed;
				if (failed && failed.length) {
					var partial =
						(config.strings && config.strings.partial) ||
						'Some items could not be added to your cart.';
					self.showMessage(messageEl, partial, false);
				} else {
					self.showMessage(messageEl, messageEl ? messageEl.dataset.addedMessage : '', true);
				}

				// Let the theme refresh mini-cart fragments where it can.
				if (window.jQuery) {
					window
						.jQuery(document.body)
						.trigger('wc_fragment_refresh')
						.trigger('added_to_cart', [{}, json.data.cart_hash || '', window.jQuery(button)]);
				}
			})
			.catch(function (error) {
				var fallback = (config.strings && config.strings.error_general) || 'Error';
				self.showMessage(messageEl, error.message || fallback, false);
			})
			.finally(function () {
				button.disabled = false;
				button.textContent = button.dataset.label || '';
			});
	};

	FBTWidget.prototype.showMessage = function (messageEl, text, success) {
		if (!messageEl || !text) return;

		messageEl.textContent = text;
		messageEl.classList.toggle('storedash-fbt-message--success', success);
		messageEl.classList.toggle('storedash-fbt-message--error', !success);
		messageEl.style.display = '';
	};

	function initAll() {
		document
			.querySelectorAll('.storedash-fbt-widget-container')
			.forEach(function (container) {
				if (!container._storedashFBTInitialized) {
					container._storedashFBTInitialized = true;
					new FBTWidget(container);
				}
			});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAll);
	} else {
		initAll();
	}
})();
