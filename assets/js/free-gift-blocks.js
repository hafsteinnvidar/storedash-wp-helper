/**
 * Free gift — Cart / Checkout blocks.
 *
 * No build step: plain wp.element calls. Reads what the Store API extension
 * (namespace storedash_discounts) already sends:
 * - cart item `is_free_gift` + `free_gift_label`: label after the gift's name,
 *   no remove link (quantity is locked server-side);
 * - cart `gift_offers`: "unlocked" / "almost there" banners in the order
 *   summary (ExperimentalOrderMeta). Sold-out gifts are never in the list.
 */
;(function () {
  'use strict'

  var wc = window.wc || {}
  var wp = window.wp || {}
  var checkout = wc.blocksCheckout

  if (!checkout) {
    return
  }

  function giftLine(args) {
    var item = args && args.cartItem
    var data = item && item.extensions && item.extensions.storedash_discounts
    return data && data.is_free_gift ? data : null
  }

  if (typeof checkout.registerCheckoutFilters === 'function') {
    checkout.registerCheckoutFilters('storedash-free-gift', {
      itemName: function (defaultValue, extensions, args) {
        var gift = giftLine(args)
        return gift && gift.free_gift_label ? defaultValue + ' — ' + gift.free_gift_label : defaultValue
      },
      showRemoveItemLink: function (defaultValue, extensions, args) {
        return giftLine(args) ? false : defaultValue
      },
    })
  }

  var Fill = checkout.ExperimentalOrderMeta
  if (!Fill || !wp.plugins || !wp.element) {
    return
  }

  var el = wp.element.createElement

  // The fill clones its child with { cart, extensions, context }.
  function GiftBanners(props) {
    var data = props.extensions && props.extensions.storedash_discounts
    var offers = (data && data.gift_offers) || []
    if (!offers.length) {
      return null
    }
    return el(
      'div',
      { className: 'storedash-gift-banners wc-block-components-totals-wrapper' },
      offers.map(function (offer) {
        return el(
          'div',
          {
            key: offer.rule_id,
            className: 'storedash-gift-notice storedash-gift-notice--' + offer.status,
            style: {
              background: offer.background,
              color: offer.text_color,
              padding: '10px 12px',
              borderRadius: '8px',
              lineHeight: 1.45,
              whiteSpace: 'pre-line',
            },
          },
          offer.message
        )
      })
    )
  }

  wp.plugins.registerPlugin('storedash-free-gift', {
    render: function () {
      return el(Fill, null, el(GiftBanners, null))
    },
    scope: 'woocommerce-checkout',
  })
})()
