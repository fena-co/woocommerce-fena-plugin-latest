/* EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package). */
(function () {
  var registry = window && window.wc && window.wc.wcBlocksRegistry;
  var wcSettings = window && window.wc && window.wc.wcSettings;
  var wpElement = window && window.wp && window.wp.element;

  if (!registry || !wcSettings || !wpElement) {
    return;
  }

  var registerPaymentMethod = registry.registerPaymentMethod;
  var getSetting = wcSettings.getSetting;
  var createElement = wpElement.createElement;
  var useEffect = wpElement.useEffect;
  var useState = wpElement.useState;

  var settings = getSetting('fena_payment_data', {});
  var labelText = settings.title || 'Fena';

  function Label(props) {
    var PaymentMethodLabel = props && props.components && props.components.PaymentMethodLabel;
    if (PaymentMethodLabel) {
      return createElement(PaymentMethodLabel, { text: labelText });
    }
    return createElement('span', null, labelText);
  }

  function Content(props) {
    // EU Banks Update — TEMP: force hide card/checkout in Blocks build.
    // Restore: card: !!settings.pay_by_card, checkout: !!settings.fena_checkout
    var enabled = {
      bank: !!settings.pay_by_bank,
      card: false,
      checkout: false,
    };

    var first = enabled.bank ? 'bank' : enabled.card ? 'card' : enabled.checkout ? 'checkout' : 'bank';

    var state = useState(first);
    var selectedMethod = state[0];
    var setSelectedMethod = state[1];

    var eventRegistration = props && props.eventRegistration;
    var emitResponse = props && props.emitResponse;

    useEffect(
      function () {
        if (!eventRegistration || !emitResponse || !eventRegistration.onPaymentProcessing) {
          return;
        }

        var unsubscribe = eventRegistration.onPaymentProcessing(function () {
          return {
            type: emitResponse.responseTypes.SUCCESS,
            meta: {
              paymentMethodData: {
                fena_payment_type: selectedMethod,
              },
            },
          };
        });

        return function () {
          if (typeof unsubscribe === 'function') {
            unsubscribe();
          }
        };
      },
      [eventRegistration, emitResponse, selectedMethod]
    );

    var children = [];

    if (settings.description) {
      children.push(createElement('p', { key: 'desc' }, settings.description));
    }

    function radio(key, value, text) {
      return createElement(
        'label',
        { key: key, style: { display: 'block' } },
        createElement('input', {
          type: 'radio',
          name: 'fena_payment_type',
          value: value,
          checked: selectedMethod === value,
          onChange: function () {
            setSelectedMethod(value);
          },
        }),
        ' ',
        text
      );
    }

    if (enabled.bank) {
      children.push(radio('bank', 'bank', 'Pay by Bank'));
    }

    // TEMP: card provider unavailable — restore by uncommenting below.
    /*
    if (enabled.card) {
      children.push(radio('card', 'card', 'Pay by Card'));
    }

    if (enabled.checkout) {
      children.push(radio('checkout', 'checkout', 'Fena Checkout'));
    }
    */

    if (settings.card_checkout_unavailable) {
      children.push(
        createElement(
          'p',
          { key: 'unavailable', style: { margin: '8px 0 0', color: '#b32d2e' } },
          settings.card_checkout_unavailable_message ||
            'Unavailable — please use Pay by Bank.'
        )
      );
    }

    return createElement('div', null, children);
  }

  registerPaymentMethod({
    name: 'fena_payment',
    label: createElement(Label, null),
    content: createElement(Content, null),
    edit: createElement(Content, null),
    canMakePayment: function () {
      return true;
    },
    ariaLabel: labelText,
    supports: {
      features: settings.supports || ['products'],
    },
  });
})();
