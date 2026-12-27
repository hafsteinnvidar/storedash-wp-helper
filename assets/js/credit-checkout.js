/**
 * Rewards credit — classic checkout.
 *
 * Posts the "use my credit" choice to wc-ajax, then asks WooCommerce to
 * recalculate totals so the negative fee shows up in the order review.
 * The box is re-rendered by WooCommerce on every update_checkout, so all
 * handlers are delegated.
 */
;(function ($) {
  'use strict'

  if (typeof storedash_credit_params === 'undefined') {
    return
  }

  var params = storedash_credit_params
  var amountTimer = null
  // The shopper's choice ({ apply, amount }) until the session holds it.
  var pending = null
  // Whether an apply call is running. One at a time, so an older choice can
  // never reach the session after a newer one.
  var sending = false
  // The choice the session holds; null when that is not known for sure.
  var saved = null

  // What the server rendered, not what the browser or the shopper made of it.
  function rendered() {
    var box = $('#storedash_credit_apply')[0]
    var amount = $('#storedash_credit_amount')[0]
    if (!box) {
      return null
    }
    return { apply: box.defaultChecked, amount: box.defaultChecked && amount ? amount.defaultValue : '' }
  }

  // Put a choice in the controls without firing change events.
  function show(choice) {
    if (!choice) {
      return
    }
    var $amount = $('#storedash_credit_amount')
    $('#storedash_credit_apply').prop('checked', choice.apply)
    if ($amount.val() !== choice.amount) {
      $amount.val(choice.amount)
    }
    $('.storedash-credit-box__amount-row').toggle(choice.apply)
  }

  function showError() {
    $('<p class="form-row storedash-credit-box__error" role="alert"></p>').text(params.error_text).appendTo('#storedash-credit-box')
  }

  function edit(apply, amount) {
    clearTimeout(amountTimer)
    amountTimer = null
    pending = { apply: apply, amount: apply ? amount : '' }
    $('.storedash-credit-box__error').remove()
  }

  // Post the pending choice now, unless a call is running (it sends it when done).
  function send() {
    clearTimeout(amountTimer)
    amountTimer = null
    if (sending || !pending) {
      return
    }
    if (saved && saved.apply === pending.apply && saved.amount === pending.amount) {
      pending = null
      return
    }

    var choice = pending
    sending = true
    $.ajax({
      type: 'POST',
      url: params.apply_url,
      timeout: 20000, // Place order waits for this call, so it must end.
      data: {
        nonce: params.nonce,
        apply: choice.apply ? 1 : 0,
        amount: choice.amount,
      },
      success: function () {
        sending = false
        saved = choice
        if (pending === choice) {
          pending = null
        } else if (!amountTimer) {
          send()
        }
        $(document.body).trigger('update_checkout')
      },
      error: function () {
        var last = saved || rendered()
        sending = false
        saved = null
        if (pending !== choice) {
          // The shopper changed it again meanwhile: try that one instead.
          if (!amountTimer) {
            send()
          }
          return
        }
        // WooCommerce skips a refresh whose HTML did not change, so put the
        // controls back here. The refresh covers a call that did get through.
        pending = null
        show(last)
        showError()
        $(document.body).trigger('update_checkout')
      },
    })
  }

  function currentAmount() {
    var raw = $('#storedash_credit_amount').val()
    return raw ? String(raw).trim() : ''
  }

  saved = rendered()

  $(document).on('change', '#storedash_credit_apply', function () {
    var apply = $(this).is(':checked')
    $('.storedash-credit-box__amount-row').toggle(apply)
    edit(apply, currentAmount())
    send()
  })

  $(document).on('input change', '#storedash_credit_amount', function () {
    if ($('#storedash_credit_apply').is(':checked')) {
      edit(true, currentAmount())
      amountTimer = setTimeout(send, 600)
    }
  })

  $(document.body).on('updated_checkout', function () {
    if (pending) {
      show(pending) // The refresh rendered the older session choice over it.
    } else {
      saved = rendered()
    }
  })

  // Place order before the choice is saved would use the old one. Save it
  // first; the totals then refresh and the shopper presses the button again.
  // Bound on the form itself: WooCommerce uses triggerHandler(), which does
  // not bubble.
  $('form.checkout').on('checkout_place_order', function (event) {
    send()
    if (pending) {
      event.stopImmediatePropagation() // A later handler must not allow it.
      return false
    }
  })

  // The amount field is session state: the server reads the choice only from
  // the wc-ajax call above and ignores the copy posted with the checkout form.

  // A failed submit (e.g. declined card) comes back with refresh=false, so
  // WooCommerce does not re-render the review table. Re-render it and the
  // credit box from the session so the page never shows a credit the next
  // attempt would not apply, and forget the last saved choice so the shopper
  // can re-send it (audit 2026-12-02 MF-1).
  $(document.body).on('checkout_error', function () {
    saved = null
    $(document.body).trigger('update_checkout')
  })
})(jQuery)
