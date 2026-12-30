/* global jQuery, fenaAgeCheckout */
(function ($) {
  'use strict';

  if (typeof fenaAgeCheckout === 'undefined') {
    return;
  }

  var state = {
    verified: false,
    checkId: '',
    resultToken: '',
    verifyUrl: '',
    pollTimer: null,
    externalCallbacks: null,
  };

  function gatewaySelected() {
    var classic = $('input[name="payment_method"]:checked').val();
    if (classic === fenaAgeCheckout.gatewayId) {
      return true;
    }
    var blocks = $('input[name="radio-control-wc-payment-method-options"]:checked').val();
    if (blocks === fenaAgeCheckout.gatewayId) {
      return true;
    }
    return false;
  }

  function placeOrderButtons() {
    return $('#place_order, .wc-block-components-checkout-place-order-button');
  }

  function setPlaceOrderEnabled(enabled) {
    var $btn = placeOrderButtons();
    if (!$btn.length) {
      return;
    }
    if (enabled) {
      $('body').removeClass('fena-age-locked');
      $btn.prop('disabled', false).removeAttr('aria-disabled').removeAttr('disabled');
    } else {
      $('body').addClass('fena-age-locked');
      $btn.prop('disabled', true).attr('aria-disabled', 'true').attr('disabled', 'disabled');
    }
  }

  function syncGate() {
    if (!gatewaySelected()) {
      setPlaceOrderEnabled(true);
      return;
    }
    setPlaceOrderEnabled(!!state.verified);
  }

  function setStatus(msg, ok) {
    var $el = $('#fena-age-status');
    if ($el.length) {
      $el.text(msg || '');
      $el.toggleClass('is-ok', !!ok);
      $el.toggleClass('is-err', !ok && !!msg);
    }
  }

  function fillHidden() {
    $('#fena_age_check_id').val(state.checkId || '');
    $('#fena_age_result_token').val(state.resultToken || '');
  }

  function emitCustom(name, detail) {
    try {
      document.dispatchEvent(new CustomEvent(name, { detail: detail || {} }));
    } catch (e) {
      // ignore
    }
  }

  function markVerified(payload) {
    state.verified = true;
    state.checkId = payload.check_id || state.checkId;
    state.resultToken = payload.result_token || state.resultToken;
    fillHidden();
    setStatus(fenaAgeCheckout.i18n.verified, true);
    $('#fena-age-verify-btn').text(fenaAgeCheckout.i18n.verified).addClass('is-verified');
    closeModal();
    syncGate();
    emitCustom('fena-age-verified', {
      check_id: state.checkId,
      result_token: state.resultToken,
      status: 'approved',
    });
    if (state.externalCallbacks && typeof state.externalCallbacks.onVerified === 'function') {
      state.externalCallbacks.onVerified({
        check_id: state.checkId,
        result_token: state.resultToken,
        status: 'approved',
      });
      state.externalCallbacks = null;
    }
  }

  function markDeclined() {
    state.verified = false;
    state.resultToken = '';
    fillHidden();
    setStatus(fenaAgeCheckout.i18n.declined, false);
    syncGate();
    emitCustom('fena-age-declined', { status: 'declined' });
    if (state.externalCallbacks && typeof state.externalCallbacks.onDeclined === 'function') {
      state.externalCallbacks.onDeclined();
      state.externalCallbacks = null;
    }
  }

  function closeModal() {
    if (state.pollTimer) {
      clearInterval(state.pollTimer);
      state.pollTimer = null;
    }
    $('.fena-age-modal-backdrop').remove();
  }

  function openModal(contentHtml) {
    closeModal();
    var $backdrop = $('<div class="fena-age-modal-backdrop" role="dialog" aria-modal="true"></div>');
    var $modal = $('<div class="fena-age-modal"></div>');
    $modal.html(contentHtml);
    $backdrop.append($modal);
    $('body').append($backdrop);
    $backdrop.on('click', function (e) {
      if (e.target === $backdrop[0]) {
        closeModal();
      }
    });
    $modal.find('[data-fena-age-close]').on('click', closeModal);
  }

  function billingIdentity() {
    return {
      email:
        $('#billing_email').val() ||
        $('#email').val() ||
        $('input[id*="email"]').first().val() ||
        '',
      phone: $('#billing_phone').val() || $('#phone').val() || '',
      first_name: $('#billing_first_name').val() || '',
      last_name: $('#billing_last_name').val() || '',
    };
  }

  function startSession(cb) {
    var id = billingIdentity();
    $.ajax({
      url: fenaAgeCheckout.ajaxUrl,
      method: 'POST',
      dataType: 'json',
      data: {
        action: 'fena_age_start_session',
        nonce: fenaAgeCheckout.nonce,
        email: id.email,
        phone: id.phone,
        first_name: id.first_name,
        last_name: id.last_name,
      },
    })
      .done(function (res) {
        if (!res || !res.success || !res.data) {
          setStatus((res && res.data && res.data.message) || fenaAgeCheckout.i18n.error, false);
          return;
        }
        cb(res.data);
      })
      .fail(function (xhr) {
        var msg = fenaAgeCheckout.i18n.error;
        if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
          msg = xhr.responseJSON.data.message;
        } else if (xhr.responseText && xhr.responseText !== '0' && xhr.responseText !== '-1') {
          try {
            var parsed = JSON.parse(xhr.responseText);
            if (parsed && parsed.data && parsed.data.message) {
              msg = parsed.data.message;
            }
          } catch (e) {
            if (xhr.status === 400 && String(xhr.responseText).trim() === '0') {
              msg = 'Age verification AJAX is not registered. Please update/reinstall the Fena plugin.';
            }
          }
        } else if (xhr.status === 400 && String(xhr.responseText || '').trim() === '0') {
          msg = 'Age verification AJAX is not registered. Please update/reinstall the Fena plugin.';
        }
        setStatus(msg, false);
        if (window.console && console.error) {
          console.error('[fena-age]', xhr.status, xhr.responseText);
        }
      });
  }

  function pollSession(checkId, clientToken) {
    if (state.pollTimer) {
      clearInterval(state.pollTimer);
    }
    state.pollTimer = setInterval(function () {
      $.ajax({
        url: fenaAgeCheckout.ajaxUrl,
        method: 'POST',
        dataType: 'json',
        data: {
          action: 'fena_age_poll_session',
          nonce: fenaAgeCheckout.nonce,
          check_id: checkId,
          client_token: clientToken,
        },
      }).done(function (res) {
        var data = (res && res.data) || {};
        var status = String(data.status || '').toLowerCase();
        if (status === 'approved') {
          markVerified({
            check_id: data.check_id || checkId,
            result_token: data.result_token || state.resultToken,
          });
        } else if (status === 'declined') {
          markDeclined();
          closeModal();
        }
      });
    }, 2500);
  }

  function modalShell(innerHtml) {
    return (
      '<button type="button" class="fena-age-modal__x" data-fena-age-close aria-label="Close">&times;</button>' +
      '<div class="fena-age-modal__badge">Fena Age Check</div>' +
      innerHtml
    );
  }

  function showChooser() {
    openModal(
      modalShell(
        '<h3 class="fena-age-modal__title">' +
          fenaAgeCheckout.i18n.verify +
          '</h3><p class="fena-age-modal__lead">Choose how to continue. Minimum age: <strong>' +
          fenaAgeCheckout.minimumAge +
          '</strong>.</p><div class="fena-age-actions">' +
          '<button type="button" class="fena-age-choice fena-age-choice--primary" data-fena-age-desktop>' +
          '<span class="fena-age-choice__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="14" rx="2"/><path d="M8 21h8"/></svg></span>' +
          '<span class="fena-age-choice__body"><strong>' +
          fenaAgeCheckout.i18n.desktop +
          '</strong><span>Use your camera on this screen</span></span></button>' +
          '<button type="button" class="fena-age-choice" data-fena-age-qr>' +
          '<span class="fena-age-choice__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3z"/><path d="M14 14h3v3h-3zM20 14h1v1h-1zM17 17h1v1h-1zM20 20h1v1h-1zM14 20h3v1h-3z"/></svg></span>' +
          '<span class="fena-age-choice__body"><strong>' +
          fenaAgeCheckout.i18n.qr +
          '</strong><span>Open the secure link on your phone</span></span></button>' +
          '</div><div class="fena-age-modal__footer"><button type="button" class="fena-age-close" data-fena-age-close>Close</button></div>'
      )
    );

    $('[data-fena-age-desktop]').on('click', function () {
      startSession(function (data) {
        state.checkId = data.check_id;
        state.verifyUrl = data.verify_url;
        state.resultToken = data.result_token || '';
        fillHidden();
        if (data.status === 'approved' && data.result_token) {
          markVerified(data);
          return;
        }
        openModal(
          modalShell(
            '<h3 class="fena-age-modal__title">' +
              fenaAgeCheckout.i18n.verify +
              '</h3><p class="fena-age-modal__lead">Keep your face centred and well lit.</p><iframe src="' +
              data.verify_url +
              '" title="Fena age verification" allow="camera; microphone"></iframe>' +
              '<div class="fena-age-modal__footer"><button type="button" class="fena-age-close" data-fena-age-close>Close</button></div>'
          )
        );
        pollSession(data.check_id, data.client_token);
      });
    });

    $('[data-fena-age-qr]').on('click', function () {
      startSession(function (data) {
        state.checkId = data.check_id;
        state.verifyUrl = data.verify_url;
        state.resultToken = data.result_token || '';
        fillHidden();
        if (data.status === 'approved' && data.result_token) {
          markVerified(data);
          return;
        }
        var qrSrc =
          'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=' +
          encodeURIComponent(data.verify_url);
        openModal(
          modalShell(
            '<h3 class="fena-age-modal__title">' +
              fenaAgeCheckout.i18n.qr +
              '</h3><p class="fena-age-modal__lead">' +
              fenaAgeCheckout.i18n.waiting +
              '</p><div class="fena-age-qr"><img alt="QR code" src="' +
              qrSrc +
              '" /><p class="fena-age-qr__url">' +
              $('<div/>').text(data.verify_url).html() +
              '</p></div><div class="fena-age-modal__footer"><button type="button" class="fena-age-close" data-fena-age-close>Close</button></div>'
          )
        );
        pollSession(data.check_id, data.client_token);
      });
    });
  }

  window.fenaAgeVerify = {
    openChooser: function (callbacks) {
      state.externalCallbacks = callbacks || null;
      showChooser();
    },
    isVerified: function () {
      return !!state.verified;
    },
    getResult: function () {
      return {
        check_id: state.checkId,
        result_token: state.resultToken,
        verified: state.verified,
      };
    },
  };

  $(document).on('click', '#fena-age-verify-btn', function (e) {
    e.preventDefault();
    showChooser();
  });

  window.addEventListener('message', function (event) {
    var data = event.data;
    if (!data || data.source !== 'fena-age-verify') {
      return;
    }
    if (data.type === 'age_verified' && data.status === 'approved') {
      markVerified(data);
    } else if (data.type === 'age_declined') {
      markDeclined();
      closeModal();
    }
  });

  $(document.body).on('updated_checkout payment_method_selected', syncGate);
  $(document).on('change', 'input[name="payment_method"], input[name="radio-control-wc-payment-method-options"]', syncGate);

  $(document.body).on('checkout_place_order_fena_payment', function () {
    if (!gatewaySelected()) {
      return true;
    }
    if (!state.verified || !$('#fena_age_result_token').val()) {
      setStatus(fenaAgeCheckout.i18n.required, false);
      syncGate();
      return false;
    }
    return true;
  });

  // Keep locking place-order if Blocks re-renders the button.
  var observer = null;
  function watchPlaceOrder() {
    if (observer || typeof MutationObserver === 'undefined') {
      return;
    }
    observer = new MutationObserver(function () {
      syncGate();
    });
    observer.observe(document.body, { childList: true, subtree: true });
  }

  $(function () {
    syncGate();
    watchPlaceOrder();
  });
})(jQuery);
